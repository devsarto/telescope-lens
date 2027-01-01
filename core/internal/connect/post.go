package connect

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"lensd/internal/alert"
	"lensd/internal/reach"
)

const (
	// timeout is long because of a webhook that first passes the notice on, and answers then: giving up before that
	// would have it do so again with each try.
	timeout = 30 * time.Second
	maxText = 1000 // bytes of an answer
)

// CheckAddress says what is wrong with an address, without repeating it.
func CheckAddress(address string) error {
	parsed, err := url.Parse(address)
	if err != nil || parsed.Hostname() == "" || parsed.Scheme != "https" && parsed.Scheme != "http" {
		return errors.New("this is not an address that begins with https:// or http://")
	}
	return nil
}

// Post sends what as JSON, and returns the beginning of the answer, also beside an error. who is the service in words,
// such as "Slack". near is what Connect was given. Any 2xx is a success. A redirect is not followed: the notice would go to a place nobody has chosen.
// No error contains any part of the address. The answer can: do not show it. It is empty when it was cut off.
func Post(ctx context.Context, who, address string, near bool, what any) (text string, err error) {
	data, err := json.Marshal(what)
	if err != nil {
		return "", fmt.Errorf("write the notice as JSON: %w", err)
	}
	ctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	request, err := http.NewRequestWithContext(ctx, http.MethodPost, address, bytes.NewReader(data))
	if err != nil {
		return "", errors.New("the address cannot be used")
	}
	request.Header.Set("Content-Type", "application/json")
	request.Header.Set("User-Agent", "lensd")
	answer, err := newClient(near).Do(request)
	if err != nil {
		return "", withoutAddress(who, err)
	}
	defer answer.Body.Close()
	body, err := io.ReadAll(io.LimitReader(answer.Body, maxText))
	if err != nil {
		body = nil // the status says whether it was taken
	}
	return strings.TrimSpace(string(body)), check(who, answer)
}

func newClient(near bool) *http.Client {
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.DialContext = Dialer(near).DialContext
	if !near { // a proxy of this network would connect for us, to an address that nobody checks
		transport.Proxy = nil
	}
	transport.DisableKeepAlives = true // the next notice may be days away
	return &http.Client{
		Transport:     transport,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}
}

func check(who string, answer *http.Response) error {
	status := answer.StatusCode
	if status/100 == 2 {
		return nil
	}
	err := fmt.Errorf("%s answered %d %s", who, status, http.StatusText(status))
	if status/100 == 4 && status != http.StatusRequestTimeout && status != http.StatusTooManyRequests {
		return fmt.Errorf("%w: %w", alert.ErrRefused, err)
	}
	if seconds, no := strconv.Atoi(answer.Header.Get("Retry-After")); no == nil && seconds > 0 {
		return &alert.BusyError{Err: err, Pause: time.Duration(min(seconds, 24*60*60)) * time.Second}
	}
	return err
}

// withoutAddress says what went wrong in words of our own: many of Go's errors contain the address or its host.
func withoutAddress(who string, err error) error {
	var late net.Error
	var name *net.DNSError
	var certificate *tls.CertificateVerificationError
	var network *net.OpError
	switch {
	case errors.As(err, &network) && (errors.Is(network.Err, reach.ErrNear) || errors.Is(network.Err, reach.ErrNever)):
		return network.Err
	case errors.As(err, &name):
		return fmt.Errorf("the name of %s's server was not found", who)
	case errors.As(err, &late) && late.Timeout():
		return fmt.Errorf("%s did not answer in time", who)
	case errors.As(err, &certificate):
		return fmt.Errorf("the certificate of %s's server is not valid", who)
	case errors.As(err, &network):
		return fmt.Errorf("%s cannot be reached: %w", who, network.Err) // such as connection refused
	}
	return fmt.Errorf("%s did not give a proper answer", who)
}
