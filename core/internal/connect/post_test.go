package connect

import (
	"context"
	"errors"
	"io"
	"log"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"lensd/internal/alert"
)

func TestAnswers(t *testing.T) {
	for status, refused := range map[int]bool{301: false, 302: false, 307: false, 308: false, 400: true, 401: true, 404: true, 408: false, 410: true, 429: false, 500: false, 503: false} {
		requests := 0
		server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			requests++
			w.Header().Set("Location", "/elsewhere")
			w.WriteHeader(status)
			io.WriteString(w, "why\n")
		}))
		text, err := Post(t.Context(), "it", server.URL, true, "x")
		if err == nil || errors.Is(err, alert.ErrRefused) != refused || requests != 1 || text != "why" {
			t.Errorf("%d: got %q %v after %d requests", status, text, err, requests)
		}
		server.Close()
	}
}

func TestRetryAfter(t *testing.T) {
	for _, test := range []struct {
		status int
		header string
		want   time.Duration // 0: it did not say
	}{
		{429, "30", 30 * time.Second}, {503, "7", 7 * time.Second}, {429, "", 0}, {429, "-5", 0}, {429, "soon", 0},
		{429, "999999999999", 24 * time.Hour}, {404, "30", 0},
	} {
		server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			w.Header().Set("Retry-After", test.header)
			w.WriteHeader(test.status)
		}))
		_, err := Post(t.Context(), "it", server.URL, true, "x")
		busy, ok := errors.AsType[*alert.BusyError](err)
		if ok != (test.want > 0) || ok && busy.Pause != test.want {
			t.Errorf("%d %q: got %v %+v", test.status, test.header, err, busy)
		}
		server.Close()
	}
}

func TestErrorsDoNotContainTheAddress(t *testing.T) {
	secure := httptest.NewUnstartedServer(http.NotFoundHandler())
	secure.Config.ErrorLog = log.New(io.Discard, "", 0)
	secure.StartTLS()
	defer secure.Close()
	gone := httptest.NewServer(http.NotFoundHandler())
	gone.Close()
	odd := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		conn, _, err := w.(http.Hijacker).Hijack()
		if err != nil {
			t.Error(err)
			return
		}
		io.WriteString(conn, "what is "+r.URL.Path+"\r\n\r\n")
		conn.Close()
	}))
	defer odd.Close()
	wait := make(chan struct{})
	slow := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { <-wait }))
	defer slow.Close()
	defer close(wait)

	for want, address := range map[string]string{
		"not found":              "http://secret-host.invalid",
		"refused":                gone.URL,
		"certificate":            secure.URL,
		"proper answer":          odd.URL,
		"did not answer in time": slow.URL,
	} {
		ctx, cancel := t.Context(), func() {}
		if address == slow.URL { // only there: a slow machine can need long for the others
			ctx, cancel = context.WithTimeout(ctx, time.Second)
		}
		_, err := Post(ctx, "it", address+"/secret-path?secret=key", true, "x")
		cancel()
		_, port, _ := strings.Cut(strings.TrimPrefix(address, "https://"), "127.0.0.1:")
		if err == nil || !strings.Contains(err.Error(), want) || strings.Contains(err.Error(), "secret") ||
			strings.Contains(err.Error(), "127.0.0.1") || port != "" && strings.Contains(err.Error(), port) {
			t.Errorf("%s: got %v", want, err)
		}
	}
}

func TestCheckAddress(t *testing.T) {
	for address, ok := range map[string]bool{
		"https://hooks.example.com/a/b": true, "http://127.0.0.1:8080": true, "HTTPS://example.com": true, "http://[::1]:80/x": true,
		"": false, "example.com": false, "ftp://example.com": false, "file:///etc/passwd": false, "javascript:alert(1)": false,
		"https://": false, "https:///path": false, "https://a b/": false, "https://example.com/\x01": false, "http://:80": false,
	} {
		err := CheckAddress(address)
		if (err == nil) != ok {
			t.Errorf("%q: got %v", address, err)
		}
	}
}

func TestCodeCannotPingAnybody(t *testing.T) {
	for given, want := range map[string]string{
		"<!channel> hi":                    "`&lt;!channel&gt; hi`",
		"`<!here>` a & b":                  "`'&lt;!here&gt;' a &amp; b`",
		"a\nb\r\n\tc\u2028d":               "`a b c d`",
		"see <https://evil.example|here>":  "`see &lt;https://evil.example|here&gt;`",
		"\u202eevil\u200b\x1b[31m":         "`evil[31m`",
		"\u200b\u202e":                     "`?`",
		"\u200b \x01":                      "`?`",
		strings.Repeat("é", 250):           "`" + strings.Repeat("é", 200) + "…`",
		strings.Repeat("<", 250):           "`" + strings.Repeat("&lt;", 200) + "…`",
		strings.Repeat("é", 200):           "`" + strings.Repeat("é", 200) + "`",
		"@channel @here @everyone <@U123>": "`@channel @here @everyone &lt;@U123&gt;`",
	} {
		if got := Code(given, 200); got != want {
			t.Errorf("%q: got %q, want %q", given, got, want)
		}
	}
}
