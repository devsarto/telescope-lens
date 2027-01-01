package connect

import (
	"bytes"
	"context"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"math"
	"net/http"
	"net/http/httptrace"
	"strconv"
	"strings"
	"sync/atomic"

	"lensd/internal/alert"
)

const (
	maxAnswer  = 3 << 20  // bytes: a hundred tasks of 30 KB. Many come at once, and one can take five times its size
	maxRefusal = 64 << 10 // bytes of an answer that is no success
	maxWords   = 300      // characters of what a service says
	maxPause   = 3600     // seconds that are said as they are
)

// API is a service that is asked with a login. Its answers are read, and can be shown in part: see Words.
type API struct {
	Who     string // the service in words, such as "Jira"
	Address string // what every path comes after
	Login   string // the header Authorization
	Near    bool   // what Tasks was given
	// Words finds in an answer why something was refused, in the words of the service. They are shown to people, as text,
	// unless one of the Secrets is in them.
	Words   func(answer []byte) string
	Secrets []string
}

// AnswerError is an answer that is no success.
type AnswerError struct {
	Status int
	text   string
}

func (e *AnswerError) Error() string { return e.text }

// Status is that of an answer that was no success, or 0 when none came.
func Status(err error) int {
	if answer, ok := errors.AsType[*AnswerError](err); ok {
		return answer.Status
	}
	return 0
}

// Ask sends what as JSON, or nothing when it is nil, and reads the answer into the variable that into points to.
//
// The error is an alert.NotDoneError only when the service surely did nothing: it was not reached, or refused. A redirect
// is not followed, because the login would go along. No error contains the address or the login.
func (a API) Ask(ctx context.Context, method, path string, what, into any) error {
	var body io.Reader
	if what != nil {
		data, err := json.Marshal(what)
		if err != nil {
			return &alert.NotDoneError{Err: fmt.Errorf("write it as JSON: %w", err)}
		}
		body = bytes.NewReader(data)
	}
	ctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	var reached atomic.Bool // after this it can have got the request
	ctx = httptrace.WithClientTrace(ctx, &httptrace.ClientTrace{GotConn: func(httptrace.GotConnInfo) { reached.Store(true) }})
	request, err := http.NewRequestWithContext(ctx, method, a.Address+path, body)
	if err != nil {
		return &alert.NotDoneError{Err: errors.New("the address cannot be used")}
	}
	request.Header.Set("Authorization", a.Login)
	request.Header.Set("Accept", "application/json")
	request.Header.Set("User-Agent", "lensd")
	if what != nil {
		request.Header.Set("Content-Type", "application/json")
	}
	answer, err := newClient(a.Near).Do(request)
	if err != nil {
		err = withoutAddress(a.Who, err)
		if !reached.Load() {
			return &alert.NotDoneError{Err: err}
		}
		return err
	}
	defer answer.Body.Close()
	if answer.StatusCode/100 != 2 {
		data, _ := io.ReadAll(io.LimitReader(answer.Body, maxRefusal)) // one that is cut off has no words
		return a.refusal(answer, data)
	}
	if ReadJSON(io.LimitReader(answer.Body, maxAnswer), into) != nil { // the cause could repeat anything
		return fmt.Errorf("the answer of %s was cut off, or is not one that Lens can read", a.Who)
	}
	return nil
}

// ReadJSON keeps only what is asked for, and not the whole answer. It takes half an emoji too, which is what a service
// can make of a long text: one such text must not make a hundred tasks unreadable.
func ReadJSON(from io.Reader, into any) error {
	return json.UnmarshalRead(from, into, jsontext.AllowInvalidUTF8(true))
}

func (a API) refusal(answer *http.Response, data []byte) error {
	status := answer.StatusCode
	err := &AnswerError{Status: status, text: fmt.Sprintf("%s answered %d %s", a.Who, status, http.StatusText(status))}
	switch {
	case status/100 == 3:
		err.text += ": it sent Lens on to another address, where Lens does not take the login. Is the address the one you see when it is open?"
	case status == http.StatusTooManyRequests:
		err.text += ": it was asked too much. Try again in " + pauseOf(answer)
	default:
		if words := a.words(data); words != "" {
			err.text += ": " + words
		}
	}
	if status/100 == 3 || status/100 == 4 && status != http.StatusRequestTimeout {
		return &alert.NotDoneError{Err: err}
	}
	return err // one behind it can have done it all the same
}

func pauseOf(answer *http.Response) string {
	seconds, err := strconv.Atoi(answer.Header.Get("Retry-After"))
	switch {
	case seconds > maxPause: // also when it is too large for a number
		return "more than an hour"
	case err != nil || seconds <= 0:
		return "a minute"
	}
	return fmt.Sprintf("%d seconds", seconds)
}

// words looks for a secret in all of it before it is cut: a part of one is too much too.
func (a API) words(data []byte) string {
	words := Line(a.Words(data), math.MaxInt)
	for _, secret := range append(a.Secrets, a.Login) {
		if secret != "" && strings.Contains(strings.ToLower(words), strings.ToLower(secret)) {
			return ""
		}
	}
	return Line(words, maxWords)
}
