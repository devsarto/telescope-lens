package webhook

import (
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

var one = alert.Notice{Issues: []alert.Issue{{ID: 7, Class: "Declined", Message: "no <card>", Place: "app/Pay.php:12", Environment: "production",
	Release: "1.4.2", CameBack: true, FirstSeen: time.Date(2027, 1, 31, 10, 0, 0, 0, time.UTC), Count: 3}}, More: 37}

func TestWhatIsSent(t *testing.T) {
	var got, kind, method string
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		data, _ := io.ReadAll(r.Body)
		got, kind, method = string(data), r.Header.Get("Content-Type"), r.Method
		w.WriteHeader(http.StatusNoContent)
	}))
	defer server.Close()
	if err := New(server.URL+"/secret").Send(t.Context(), one); err != nil {
		t.Fatal(err)
	}
	want := `{"text":"Came back: ` + "`Declined: no &lt;card&gt;` in `app/Pay.php:12`, `production`, release `1.4.2`" + `\nand 37 more",` +
		`"issues":[{"id":7,"class":"Declined","message":"no <card>","place":"app/Pay.php:12","environment":"production","release":"1.4.2",` +
		`"came_back":true,"first_seen":"2027-01-31T10:00:00Z","count":3}],"more":37}`
	if got != want || kind != "application/json" || method != "POST" {
		t.Errorf("got %s %s\n%s\nwant\n%s", method, kind, got, want)
	}
}

func TestAnswers(t *testing.T) {
	for status, refused := range map[int]bool{301: false, 302: false, 307: false, 308: false, 400: true, 401: true, 404: true, 408: false, 410: true, 429: false, 500: false, 503: false} {
		requests := 0
		server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			requests++
			w.Header().Set("Location", "/elsewhere")
			w.WriteHeader(status)
		}))
		err := New(server.URL).Send(t.Context(), one)
		if err == nil || errors.Is(err, alert.ErrRefused) != refused || requests != 1 {
			t.Errorf("%d: got %v after %d requests", status, err, requests)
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
		"not found":         "http://secret-host.invalid",
		"refused":           gone.URL,
		"certificate":       secure.URL,
		"proper answer":     odd.URL,
		"did not answer in": slow.URL,
	} {
		hook := New(address + "/secret-path?secret=key")
		hook.client.Timeout = time.Second
		err := hook.Send(t.Context(), one)
		_, port, _ := strings.Cut(strings.TrimPrefix(address, "https://"), "127.0.0.1:")
		if err == nil || !strings.Contains(err.Error(), want) || strings.Contains(err.Error(), "secret") ||
			strings.Contains(err.Error(), "127.0.0.1") || port != "" && strings.Contains(err.Error(), port) {
			t.Errorf("%s: got %v", want, err)
		}
	}
}

func TestCheck(t *testing.T) {
	for address, ok := range map[string]bool{
		"https://hooks.example.com/a/b": true, "http://127.0.0.1:8080": true, "HTTPS://example.com": true, "http://[::1]:80/x": true,
		"": false, "example.com": false, "ftp://example.com": false, "file:///etc/passwd": false, "javascript:alert(1)": false,
		"https://": false, "https:///path": false, "https://a b/": false, "https://example.com/\x01": false, "http://:80": false,
	} {
		err := Check(address)
		if (err == nil) != ok {
			t.Errorf("%q: got %v", address, err)
		}
	}
}

func TestTextCannotPingAnybody(t *testing.T) {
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
		if got := code(given, 200); got != want {
			t.Errorf("%q: got %q, want %q", given, got, want)
		}
	}
}

func TestTheLongestTextIsShortEnough(t *testing.T) {
	long := strings.Repeat("&", 2000)
	n := alert.Notice{More: 980}
	for range 20 {
		n.Issues = append(n.Issues, alert.Issue{Class: long, Message: long, Place: long, Environment: long, Release: long})
	}
	if got := len(text(n)); got > 40_000 {
		t.Errorf("%d characters", got)
	}
}
