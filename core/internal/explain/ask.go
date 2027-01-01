package explain

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"strconv"
	"strings"

	"lensd/internal/mask"
	"lensd/internal/reach"
)

const (
	// maxTokens is for what the model thinks and says together. With less, one that thinks long would be paid for nothing.
	maxTokens  = 8000
	maxBody    = 1 << 20  // bytes of an answer that are read
	maxRefusal = 64 << 10 // of one that is no success
	maxShown   = 12_000   // bytes of an answer that are kept
	maxWords   = 300      // characters of what a provider says about an error
	setCommand = "lensd ai set"
)

// send asks a provider once, and waits. Its error is for people, and has neither the address nor any part of the key.
func send(ctx context.Context, p provider, q Question) (reply, error) {
	kind, _ := kindOf(p.Kind)
	client := newClient(p.Near)
	status, header, data, err := post(ctx, client, kind, p, q, false)
	if (status == http.StatusBadRequest || status == http.StatusUnprocessableEntity) && bytes.Contains(data, []byte("max_completion_tokens")) {
		status, header, data, err = post(ctx, client, kind, p, q, true) // it was refused, so nothing was paid
	}
	if err != nil {
		return reply{}, err
	}
	if status/100 != 2 {
		return reply{}, refusal(p, status, header, data)
	}
	if len(data) > maxBody {
		return reply{}, fmt.Errorf("the answer of %s was larger than %d MB, and was not read. It can have cost something all the same", p.host(), maxBody>>20)
	}
	r, err := kind.read(data)
	if r.Text, err = checked(p, kind, r, err, data); err != nil {
		return reply{}, fmt.Errorf("%w%s", err, costOf(r))
	}
	if len(r.Text) > maxShown {
		r.Text, r.Cut = cutText(r.Text, maxShown), true
	}
	return r, nil
}

// costOf is for an answer that cannot be shown: it was paid all the same.
func costOf(r reply) string {
	if r.In == 0 && r.Out == 0 {
		return ". It can have cost something all the same"
	}
	return fmt.Sprintf(". It used %d tokens for the question and %d for the answer all the same", r.In, r.Out)
}

// checked returns what a person can read of an answer, or why there is nothing. unread is why it could not be read.
func checked(p provider, kind Kind, r reply, unread error, data []byte) (string, error) {
	text := visible(r.Text)
	words, isError := wordsOf(data, p.Key)
	switch {
	case leaks(r.Text, p.Key) || leaks(text, p.Key):
		return "", fmt.Errorf("the answer of %s had the key in it, so it was not kept", p.host())
	case r.Refused:
		return "", errors.New("the model refused to answer this")
	case text == "" && words != "":
		return "", fmt.Errorf("%s had a fault. It said: “%s”", p.host(), words)
	case text == "" && (isError || r.Broken):
		return "", fmt.Errorf("%s had a fault", p.host())
	case unread != nil: // the cause could repeat anything
		return "", fmt.Errorf("the answer of %s is not one that Lens can read: is the address right, and does it speak as %s does", p.host(), kind.Title)
	case text == "" && r.Cut:
		return "", fmt.Errorf("the model used all of the %d tokens that it may use before it said anything: try a model that thinks less", maxTokens)
	case text == "":
		return "", errors.New("the answer had no text in it")
	}
	return text, nil
}

func newClient(near bool) *http.Client {
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.DialContext = reach.Dialer(near, setCommand).DialContext
	if !near { // a proxy of this network would connect for us, to an address that nobody checks
		transport.Proxy = nil
	}
	transport.DisableKeepAlives = true
	transport.MaxResponseHeaderBytes = 64 << 10
	return &http.Client{
		Transport:     transport,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }, // the key would go along
	}
}

// post reads one byte more than is allowed, so that an answer that is too long is known.
func post(ctx context.Context, client *http.Client, kind Kind, p provider, q Question, old bool) (status int, header http.Header, data []byte, err error) {
	body, err := json.Marshal(kind.body(p.Model, q, old))
	if err != nil {
		return 0, nil, nil, errors.New("the question cannot be written as JSON")
	}
	request, err := http.NewRequestWithContext(ctx, http.MethodPost, p.Address+kind.path, bytes.NewReader(body))
	if err != nil {
		return 0, nil, nil, errors.New("the address cannot be used")
	}
	if p.Key != "" {
		request.Header.Set("Authorization", "Bearer "+p.Key)
	}
	for name, value := range kind.headers {
		request.Header.Set(name, value)
	}
	request.Header.Set("Content-Type", "application/json")
	request.Header.Set("Accept", "application/json")
	request.Header.Set("User-Agent", "lensd")
	answer, err := client.Do(request)
	if err != nil {
		return 0, nil, nil, withoutAddress(p.host(), err)
	}
	defer answer.Body.Close()
	limit := int64(maxBody + 1)
	if answer.StatusCode/100 != 2 {
		limit = maxRefusal
	}
	data, err = io.ReadAll(io.LimitReader(answer.Body, limit))
	if err != nil && answer.StatusCode/100 == 2 {
		if late := withoutAddress(p.host(), err); ctx.Err() != nil {
			return 0, nil, nil, late
		}
		return 0, nil, nil, fmt.Errorf("the answer of %s was cut off on its way. It can have cost something all the same", p.host())
	}
	return answer.StatusCode, answer.Header, data, nil
}

// withoutAddress says what went wrong in words of our own: many of Go's errors contain the address.
func withoutAddress(who string, err error) error {
	var late net.Error
	var name *net.DNSError
	var certificate *tls.CertificateVerificationError
	var network *net.OpError
	switch {
	case errors.As(err, &network) && (errors.Is(network.Err, reach.ErrNear) || errors.Is(network.Err, reach.ErrNever)):
		return network.Err
	case errors.As(err, &name):
		return fmt.Errorf("the name %s was not found", who)
	case errors.As(err, &late) && late.Timeout():
		return fmt.Errorf("%s did not answer in time. It can have cost something all the same", who)
	case errors.As(err, &certificate):
		return fmt.Errorf("the certificate of %s is not valid", who)
	case errors.As(err, &network):
		return fmt.Errorf("%s cannot be reached: %w", who, network.Err) // such as connection refused
	}
	return fmt.Errorf("%s did not give a proper answer", who)
}

func refusal(p provider, status int, header http.Header, data []byte) error {
	text := strings.TrimSpace(fmt.Sprintf("%s answered %d %s", p.host(), status, http.StatusText(status)))
	switch {
	case status == http.StatusUnauthorized: // its words often have a part of the key
		return fmt.Errorf("%s: it does not accept the key", text)
	case status/100 == 3:
		return fmt.Errorf("%s: it sent Lens on to another address, where Lens does not take the key", text)
	case status == http.StatusNotFound:
		text += ": are the name of the model and the address right?"
	case status == http.StatusTooManyRequests:
		text += ": it was asked too much, or a limit or the credit of the account is used up."
		if seconds, err := strconv.Atoi(header.Get("Retry-After")); err == nil && seconds > 0 && seconds <= 24*60*60 {
			text += fmt.Sprintf(" It says to wait %d seconds.", seconds)
		}
	case status >= 500:
		text += ": it is overloaded or has a fault. Try again later."
	default:
		text += "."
	}
	if words, _ := wordsOf(data, p.Key); words != "" {
		text += fmt.Sprintf(" It said: “%s”", words)
	}
	return errors.New(text)
}

// wordsOf finds what a provider says about an error. Both kinds have it at the same place, some others at the top, and
// OpenRouter beside the half of an answer too. isError is also true when the words cannot be shown.
func wordsOf(data []byte, key string) (words string, isError bool) {
	type failure struct {
		Error jsontext.Value `json:"error"`
	}
	var answer struct {
		Error   jsontext.Value `json:"error"`
		Message string         `json:"message"`
		Choices []failure      `json:"choices"`
	}
	if readJSON(data, &answer) != nil {
		return "", false
	}
	said := answer.Error
	if isNothing(said) && len(answer.Choices) > 0 {
		said = answer.Choices[0].Error
	}
	words = answer.Message
	var inside struct {
		Message string `json:"message"`
	}
	switch said.Kind() {
	case '{':
		if readJSON(said, &inside) == nil {
			words = inside.Message
		}
	case '"':
		_ = readJSON(said, &words) // it stays empty
	}
	isError = !isNothing(said) || words != ""
	if leaks(words, key) || leaks(visible(words), key) { // looked for before it is cut: a part of it is too much too
		return "", isError
	}
	words = mask.Text(visibleLine(words))
	words = strings.Join(strings.Fields(words), " ")
	if short := []rune(words); len(short) > maxWords {
		words = string(short[:maxWords]) + "…"
	}
	return words, isError
}

func isNothing(v jsontext.Value) bool { return len(v) == 0 || v.Kind() == 'n' }

// partOfKey is how many characters of a key in a row are too much to show.
const partOfKey = 8

// leaks is true when a text has a part of the key in it.
func leaks(text, key string) bool {
	text, key = strings.ToLower(text), strings.ToLower(key)
	if len(key) <= partOfKey {
		return key != "" && strings.Contains(text, key)
	}
	for from := 0; from+partOfKey <= len(key); from++ {
		if strings.Contains(text, key[from:from+partOfKey]) {
			return true
		}
	}
	return false
}
