package webhook

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/json/v2"
	"errors"
	"fmt"
	"net"
	"net/http"
	"net/url"
	"time"

	"lensd/internal/alert"
)

const timeout = 10 * time.Second

// Webhook is an alert.Channel.
type Webhook struct {
	address string
	client  http.Client
}

// Check says what is wrong with an address, without repeating it.
func Check(address string) error {
	parsed, err := url.Parse(address)
	if err != nil || parsed.Hostname() == "" || parsed.Scheme != "https" && parsed.Scheme != "http" {
		return errors.New("this is not an address that begins with https:// or http://")
	}
	return nil
}

func New(address string) *Webhook {
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.DisableKeepAlives = true // the next notice may be days away
	return &Webhook{address: address, client: http.Client{
		Timeout:       timeout,
		Transport:     transport,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}}
}

type body struct {
	Text   string        `json:"text"`
	Issues []alert.Issue `json:"issues"`
	More   int           `json:"more"`
}

func (w *Webhook) Send(ctx context.Context, n alert.Notice) error {
	data, err := json.Marshal(body{Text: text(n), Issues: n.Issues, More: n.More})
	if err != nil {
		return fmt.Errorf("write the notice as JSON: %w", err)
	}
	request, err := http.NewRequestWithContext(ctx, http.MethodPost, w.address, bytes.NewReader(data))
	if err != nil {
		return errors.New("the address cannot be used")
	}
	request.Header.Set("Content-Type", "application/json")
	request.Header.Set("User-Agent", "lensd")
	answer, err := w.client.Do(request)
	if err != nil {
		return withoutAddress(err)
	}
	answer.Body.Close()
	return check(answer.StatusCode)
}

func check(status int) error {
	if status/100 == 2 {
		return nil
	}
	err := fmt.Errorf("the webhook answered %d %s", status, http.StatusText(status))
	if status/100 == 4 && status != http.StatusRequestTimeout && status != http.StatusTooManyRequests {
		return fmt.Errorf("%w: %w", alert.ErrRefused, err)
	}
	return err
}

// withoutAddress says what went wrong in words of our own: many of Go's errors contain the address or its host.
func withoutAddress(err error) error {
	var late net.Error
	var name *net.DNSError
	var certificate *tls.CertificateVerificationError
	var network *net.OpError
	switch {
	case errors.As(err, &name):
		return errors.New("the name of the webhook's server was not found")
	case errors.As(err, &late) && late.Timeout():
		return fmt.Errorf("the webhook did not answer in %v", timeout)
	case errors.As(err, &certificate):
		return errors.New("the certificate of the webhook's server is not valid")
	case errors.As(err, &network):
		return fmt.Errorf("the webhook cannot be reached: %w", network.Err) // such as connection refused
	}
	return errors.New("the webhook did not give a proper answer")
}
