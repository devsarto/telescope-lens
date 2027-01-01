package connect

import (
	"context"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
	"time"
	"unicode/utf16"

	"lensd/internal/alert"
)

const login = "Basic bG9naW4tc2VjcmV0"

func apiAt(address string) API {
	return API{Who: "It", Address: address, Login: login, Near: true, Secrets: []string{"t0ken-secret"},
		Words: func(answer []byte) string { return string(answer) }}
}

func isNotDone(err error) bool {
	_, ok := errors.AsType[*alert.NotDoneError](err)
	return ok
}

// With a 5xx, something in front of the service can have answered after the service did what it was asked for.
func TestWhatWasSurelyNotDone(t *testing.T) {
	for status, notDone := range map[int]bool{301: true, 302: true, 307: true, 308: true, 400: true, 401: true, 403: true, 404: true, 408: false, 422: true, 429: true, 500: false, 502: false, 503: false, 504: false} {
		requests := 0
		server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			requests++
			w.Header().Set("Location", "/elsewhere")
			w.WriteHeader(status)
			io.WriteString(w, "Team is required")
		}))
		err := apiAt(server.URL).Ask(t.Context(), "POST", "/x", "x", nil)
		if err == nil || isNotDone(err) != notDone || Status(err) != status || requests != 1 {
			t.Errorf("%d: got %v after %d requests", status, err, requests)
		}
		if says := strings.Contains(err.Error(), "Team is required"); says != (status/100 != 3 && status != 429) {
			t.Errorf("%d: got %v", status, err)
		}
		server.Close()
	}
}

func TestALostAnswerIsNotSurelyNotDone(t *testing.T) {
	gone := httptest.NewServer(http.NotFoundHandler())
	gone.Close()
	var requests atomic.Int64
	var leave atomic.Pointer[context.CancelFunc]
	lost := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		requests.Add(1)
		_, _ = io.Copy(io.Discard, r.Body)
		switch r.URL.Path {
		case "/slow": // the time is over when the service has begun, however slow this machine is
			(*leave.Load())()
			<-r.Context().Done()
		case "/broken":
			panic(http.ErrAbortHandler)
		case "/half":
			w.Header().Set("Content-Length", "100")
			io.WriteString(w, `{"key":`)
		case "/long":
			io.WriteString(w, `{"key":"`+strings.Repeat("x", maxAnswer)+`"}`)
		case "/page":
			io.WriteString(w, "<html>")
		}
	}))
	defer lost.Close()
	for path, want := range map[string]string{"/slow": "proper answer", "/broken": "proper answer", "/half": "cut off", "/long": "cut off", "/page": "can read"} {
		ctx, cancel := context.WithCancel(t.Context())
		leave.Store(&cancel)
		requests.Store(0)
		err := apiAt(lost.URL).Ask(ctx, "POST", path, "x", new(struct{}))
		cancel()
		if err == nil || !strings.Contains(err.Error(), want) || requests.Load() != 1 || isNotDone(err) {
			t.Errorf("%s: got %v after %d requests, surely not done: %v", path, err, requests.Load(), isNotDone(err))
		}
	}
	for address, near := range map[string]bool{gone.URL: true, lost.URL: false} {
		a := apiAt(address)
		a.Near = near
		requests.Store(0)
		if err := a.Ask(t.Context(), "POST", "/page", "x", nil); !isNotDone(err) || requests.Load() != 0 {
			t.Errorf("never reached: got %v after %d requests", err, requests.Load())
		}
	}
}

func TestTheLoginGoesNowhereElse(t *testing.T) {
	asked := false
	elsewhere := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { asked = true }))
	defer elsewhere.Close()
	got := ""
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		got = r.Header.Get("Authorization")
		http.Redirect(w, r, elsewhere.URL+"/"+got, http.StatusFound)
	}))
	defer server.Close()
	for _, method := range []string{"GET", "POST"} {
		err := apiAt(server.URL).Ask(t.Context(), method, "/x", nil, nil)
		if err == nil || asked || got != login || strings.Contains(err.Error(), "bG9naW4") || strings.Contains(err.Error(), "127.0.0.1") {
			t.Errorf("%s: asked another server: %v, login %q, %v", method, asked, got, err)
		}
	}
}

// Some services repeat in their answer what they were sent.
func TestWordsGiveNoSecretAway(t *testing.T) {
	for answer, want := range map[string]string{
		"Team is\n <b>required</b>\x1b[1m\u202e": ": Team is <b>required</b>[1m", "no T0KEN-secret here": "", "got " + login: "", "": "",
		strings.Repeat("x", maxWords-8) + " t0ken-secret": "", // the cut is in the middle of it
		strings.Repeat("é", 2*maxWords):                   ": " + strings.Repeat("é", maxWords) + "…",
	} {
		server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
			w.WriteHeader(400)
			io.WriteString(w, answer)
		}))
		if err := apiAt(server.URL).Ask(t.Context(), "GET", "/", nil, nil); err == nil || err.Error() != "It answered 400 Bad Request"+want {
			t.Errorf("%q: got %v", answer, err)
		}
		server.Close()
	}
}

func TestHowLongToWait(t *testing.T) {
	for header, want := range map[string]string{"30": "30 seconds", "": "a minute", "-1": "a minute", "soon": "a minute",
		"3600": "3600 seconds", "3601": "more than an hour", "99999999999999999999": "more than an hour", "-99999999999999999999": "a minute"} {
		server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
			w.Header().Set("Retry-After", header)
			w.WriteHeader(429)
		}))
		if err := apiAt(server.URL).Ask(t.Context(), "GET", "/", nil, nil); err == nil || !strings.HasSuffix(err.Error(), "Try again in "+want) {
			t.Errorf("%q: got %v", header, err)
		}
		server.Close()
	}
}

func TestAnAnswerWithHalfAnEmoji(t *testing.T) {
	for _, half := range []string{`\ud83d`, `\ude00 and more`, "\xf0\x9f\x98"} {
		server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
			io.WriteString(w, `[{"text":"cut off `+half+`"},{"text":"lensabc"}]`)
		}))
		var got []struct {
			Text string `json:"text"`
		}
		if err := apiAt(server.URL).Ask(t.Context(), "GET", "/", nil, &got); err != nil || len(got) != 2 || got[1].Text != "lensabc" || !strings.HasPrefix(got[0].Text, "cut off ") {
			t.Errorf("%q: got %v %v", half, got, err)
		}
		server.Close()
	}
}

func TestTaskText(t *testing.T) {
	first := time.Date(2027, 1, 1, 9, 30, 0, 0, time.UTC)
	task := alert.Task{LastSeen: first.Add(time.Hour), Mark: "lensx", Issue: alert.Issue{Class: "Broken", Message: "no\nluck\u202e", Place: "app/A.php:3", Environment: "production", Count: 1, FirstSeen: first}}
	if got := strings.Join(TaskFacts(task), "|"); got != "Broken: no luck|Place: app/A.php:3|Environment: production|Happened: once, first 1 Jan 2027, 09:30 UTC, last 1 Jan 2027, 10:30 UTC" {
		t.Errorf("got %s", got)
	}
	task.Issue.Message = strings.Repeat("é", 300)
	if got := []rune(TaskTitle(task)); len(got) != maxTaskTitle+1 {
		t.Errorf("a title of %d characters", len(got))
	}
	task.Issue.Message = strings.Repeat("😀", 300) // each is two of the units in which Jira may count
	if got := len(utf16.Encode([]rune(TaskTitle(task)))); got < maxTaskTitle || got > 255 {
		t.Errorf("a title of %d units", got)
	}
	task.Issue.Class, task.Issue.Message = "\u200b", ""
	if got := TaskTitle(task); got != "An error without a name" {
		t.Errorf("got %q", got)
	}
}
