package mail

import (
	"context"
	"encoding/base64"
	"errors"
	"io"
	"maps"
	"mime"
	"mime/quotedprintable"
	"net"
	netmail "net/mail"
	"slices"
	"strings"
	"syscall"
	"testing"
	"time"

	"lensd/internal/alert"
)

var (
	new1  = alert.Issue{ID: 7, Class: "PaymentDeclined", Message: "no card", Place: "app/Gateway.php:88", Environment: "production", Release: "1.4.2", Count: 1, Link: "https://lens.test/issues/7"}
	back2 = alert.Issue{ID: 8, Class: "TypeError", CameBack: true, Count: 41, Link: "https://lens.test/issues/8"}
	one   = alert.Notice{Issues: []alert.Issue{new1}}
	user  = map[string]string{"user": "user", "password": "secret"}
)

// opened reads a mail as a mail program does.
func opened(t *testing.T, mail string) (header netmail.Header, subject, text string) {
	t.Helper()
	m, err := netmail.ReadMessage(strings.NewReader(mail))
	if err != nil {
		t.Fatalf("%v in\n%s", err, mail)
	}
	subject, err = new(mime.WordDecoder).DecodeHeader(m.Header.Get("Subject"))
	if err != nil {
		t.Error(err)
	}
	body, err := io.ReadAll(quotedprintable.NewReader(m.Body))
	if err != nil {
		t.Error(err)
	}
	return m.Header, subject, strings.ReplaceAll(string(body), "\r\n", "\n")
}

func TestWhatIsSent(t *testing.T) {
	bare, reached := new1, new1
	bare.Link = ""
	reached.Reached, reached.FirstSeen = true, time.Date(2026, 12, 1, 10, 0, 0, 0, time.UTC)
	for _, test := range []struct {
		notice        alert.Notice
		subject, text string
	}{
		{one, "New: PaymentDeclined in app/Gateway.php:88",
			"New issue\n\n  PaymentDeclined: no card\n  in app/Gateway.php:88, on production, release 1.4.2, once\n\nOpen it in Lens: https://lens.test/issues/7\n"},
		{alert.Notice{Issues: []alert.Issue{bare}}, "New: PaymentDeclined in app/Gateway.php:88",
			"New issue\n\n  PaymentDeclined: no card\n  in app/Gateway.php:88, on production, release 1.4.2, once\n"},
		{alert.Notice{Issues: []alert.Issue{back2}}, "Came back: TypeError",
			"Came back after it was resolved\n\n  TypeError\n  41 times\n\nOpen it in Lens: https://lens.test/issues/8\n"},
		{alert.Notice{Issues: []alert.Issue{bare, back2}, More: 36, Link: "https://lens.test/issues"}, "38 issues are new or came back",
			"38 issues are new or came back\n\n- New: PaymentDeclined: no card\n  in app/Gateway.php:88, on production, release 1.4.2, once\n\n" +
				"- Came back: TypeError\n  41 times\n  https://lens.test/issues/8\n\nand 36 more: https://lens.test/issues\n"},
		{alert.Notice{Issues: []alert.Issue{reached}}, "A known issue has reached production: PaymentDeclined in app/Gateway.php:88",
			"A known issue has reached production\n\n  PaymentDeclined: no card\n  in app/Gateway.php:88, on production, release 1.4.2, known since 1 Dec 2026, 10:00 UTC, once\n\nOpen it in Lens: https://lens.test/issues/7\n"},
		{alert.Notice{Issues: []alert.Issue{reached, back2}}, "2 issues are new, came back or reached another environment",
			"2 issues are new, came back or reached another environment\n\n- A known issue has reached production: PaymentDeclined: no card\n  in app/Gateway.php:88, on production, release 1.4.2, known since 1 Dec 2026, 10:00 UTC, once\n  https://lens.test/issues/7\n\n" +
				"- Came back: TypeError\n  41 times\n  https://lens.test/issues/8\n"},
		{alert.Notice{Issues: []alert.Issue{new1}, Link: "https://lens.test/issues", Summary: &alert.Summary{Since: time.Date(2027, 1, 30, 9, 0, 0, 0, time.UTC), New: 3, CameBack: 1, Open: 12}},
			"Daily summary: 3 new, 1 came back, 12 open",
			"Daily summary: 3 new, 1 came back, 12 open\n\nSince 30 January, 09:00 these came in most often:\n\n- PaymentDeclined: no card\n  in app/Gateway.php:88, on production, release 1.4.2, once\n" +
				"  https://lens.test/issues/7\n\nAll issues: https://lens.test/issues\n"},
	} {
		server := (&standIn{encryption: none}).start(t)
		before := time.Now().Truncate(time.Second)
		if err := server.channel(t, nil).Send(t.Context(), test.notice); err != nil {
			t.Fatal(err)
		}
		commands, mails := server.got()
		want := "EHLO [127.0.0.1]\nMAIL FROM:<lens@example.com>\nRCPT TO:<a@example.com>\nRCPT TO:<b@example.com>\nDATA\nQUIT"
		if commands != want || len(mails) != 1 {
			t.Fatalf("%d mails, got\n%s", len(mails), commands)
		}
		header, subject, text := opened(t, mails[0])
		if subject != test.subject || text != test.text {
			t.Errorf("got %q\n%s\nwant %q\n%s", subject, text, test.subject, test.text)
		}
		if date, err := header.Date(); err != nil || date.Before(before) || date.After(time.Now()) {
			t.Errorf("got %v %v", date, err)
		}
		if id := header.Get("Message-ID"); !strings.HasPrefix(id, "<") || !strings.HasSuffix(id, "@example.com>") || len(id) < 30 {
			t.Errorf("got %s", id)
		}
		for name, want := range map[string]string{"From": `"Lens" <lens@example.com>`, "To": `<a@example.com>, "B" <b@example.com>`,
			"Auto-Submitted": "auto-generated", "Mime-Version": "1.0", "Content-Type": "text/plain; charset=utf-8"} {
			if got := header.Get(name); got != want {
				t.Errorf("%s: got %s", name, got)
			}
		}
	}
}

func TestEncryptionAndPassword(t *testing.T) {
	plain := "AUTH PLAIN " + base64.StdEncoding.EncodeToString([]byte("\x00user\x00secret"))
	for _, test := range []struct{ encryption, offer, want string }{
		{fromTheStart, "AUTH LOGIN PLAIN", "tls EHLO [127.0.0.1]\ntls " + plain + "\ntls MAIL"},
		{fromTheStart, "AUTH LOGIN XOAUTH2", "tls EHLO [127.0.0.1]\ntls AUTH LOGIN\ntls dXNlcg==\ntls c2VjcmV0\ntls MAIL"},
		{startTLS, "AUTH PLAIN", "EHLO [127.0.0.1]\nSTARTTLS\ntls EHLO [127.0.0.1]\ntls " + plain + "\ntls MAIL"},
		{none, "AUTH PLAIN", "EHLO [127.0.0.1]\n" + plain + "\nMAIL"}, // this machine itself
	} {
		server := (&standIn{encryption: test.encryption, offers: []string{"8BITMIME", test.offer}}).start(t)
		if err := server.channel(t, user).Send(t.Context(), one); err != nil {
			t.Errorf("%v: %v", test, err)
		}
		if commands, mails := server.got(); !strings.HasPrefix(commands, test.want) || len(mails) != 1 {
			t.Errorf("%v: %d mails, got\n%s", test, len(mails), commands)
		}
	}
}

// Nothing but the first words may reach a server that is not as it was chosen.
func TestNothingIsSentWithoutTheChosenEncryption(t *testing.T) {
	for name, test := range map[string]struct {
		server    *standIn
		others    map[string]string
		distrust  bool
		want, got string
	}{
		"STARTTLS is not offered":        {&standIn{encryption: none, offers: []string{"AUTH PLAIN"}}, map[string]string{"encryption": startTLS}, false, "does not offer STARTTLS", "EHLO [127.0.0.1]"},
		"STARTTLS is refused":            {&standIn{encryption: startTLS, answers: map[string]string{"STARTTLS": "454 4.7.0 not now"}}, nil, false, "454 4.7.0 to STARTTLS", "EHLO [127.0.0.1]\nSTARTTLS"},
		"unknown certificate":            {&standIn{encryption: fromTheStart}, nil, true, "certificate", ""},
		"unknown certificate, STARTTLS":  {&standIn{encryption: startTLS}, nil, true, "certificate", "EHLO [127.0.0.1]\nSTARTTLS"},
		"another name":                   {&standIn{encryption: fromTheStart}, map[string]string{"server": "localhost"}, false, "certificate", ""},
		"another name, STARTTLS":         {&standIn{encryption: startTLS}, map[string]string{"server": "localhost"}, false, "certificate", "EHLO [127.0.0.1]\nSTARTTLS"},
		"no TLS from the start":          {&standIn{encryption: none}, map[string]string{"encryption": fromTheStart}, false, "does not begin with TLS", ""},
		"no way to take the password":    {&standIn{encryption: fromTheStart}, nil, false, "does not offer to take a password", "tls EHLO [127.0.0.1]"},
		"only ways that we do not speak": {&standIn{encryption: fromTheStart, offers: []string{"AUTH XOAUTH2"}}, nil, false, "does not offer to take a password", "tls EHLO [127.0.0.1]"},
	} {
		t.Run(name, func(t *testing.T) {
			server := test.server.start(t)
			if test.distrust {
				server.trusted = nil
			}
			others := maps.Clone(user)
			maps.Copy(others, test.others)
			err := server.channel(t, others).Send(t.Context(), one)
			commands, mails := server.got()
			if err == nil || !strings.Contains(err.Error(), test.want) || errors.Is(err, alert.ErrRefused) {
				t.Errorf("got %v", err)
			}
			// Without TLS at the other end, the first bytes of it look like a strange command.
			if len(mails) != 0 || commands != test.got && name != "no TLS from the start" || strings.Contains(commands, "AUTH") {
				t.Errorf("%d mails, got\n%s", len(mails), commands)
			}
		})
	}
}

// elsewhere is a connection to this machine that says it goes to another one.
type elsewhere struct{ net.Conn }

func (elsewhere) RemoteAddr() net.Addr { return &net.TCPAddr{IP: net.IPv4(192, 0, 2, 1), Port: 25} }

// A hosts file can point localhost to another machine.
func TestThePasswordStaysHereWithoutEncryption(t *testing.T) {
	for _, test := range []struct {
		encryption string
		away, told bool
	}{{none, true, false}, {none, false, true}, {fromTheStart, true, true}, {startTLS, true, true}} {
		for _, way := range []string{"PLAIN", "LOGIN"} {
			server := (&standIn{encryption: test.encryption, offers: []string{"AUTH " + way}}).start(t)
			others := maps.Clone(user)
			if test.encryption == none {
				others["server"] = "localhost"
			}
			c := server.channel(t, others).(channel)
			s, err := read(c.given)
			if err != nil {
				t.Fatal(err)
			}
			conn, err := net.Dial("tcp4", server.address)
			if err != nil {
				t.Fatal(err)
			}
			if test.away {
				conn = elsewhere{conn}
			}
			err = c.talk(t.Context(), conn, s, one)
			conn.Close()
			commands, mails := server.got()
			if told := strings.Contains(commands, "AUTH"); told != test.told || (err == nil) != test.told || (len(mails) == 1) != test.told {
				t.Errorf("%+v %s: got %v after\n%s", test, way, err, commands)
			}
			if err != nil && (!strings.Contains(err.Error(), "not on this machine") || errors.Is(err, alert.ErrRefused)) {
				t.Errorf("got %v", err)
			}
		}
	}
}

// Nothing is between the two ends of a pipe, so what was written is what was read.
func TestServerThatDoesNotStopTalking(t *testing.T) {
	for name, line := range map[string]string{"one line": strings.Repeat("x", 1000), "many lines": "220-x\r\n"} {
		t.Run(name, func(t *testing.T) {
			here, there := net.Pipe()
			defer here.Close()
			written := make(chan int, 1)
			go func() {
				defer there.Close()
				total := 0
				for total < 4*maxRead { // so that the test ends without the limit too
					n, err := io.WriteString(there, line)
					if total += n; err != nil {
						break
					}
				}
				written <- total
			}()
			server := standIn{encryption: none, address: "127.0.0.1:25"}
			c := server.channel(t, nil).(channel)
			s, err := read(c.given)
			if err != nil {
				t.Fatal(err)
			}
			err = c.talk(t.Context(), here, s, one)
			here.Close()
			if total := <-written; total > maxRead || !errors.Is(err, errTooMuch) {
				t.Errorf("got %v after %d bytes", err, total)
			}
		})
	}
}

func TestAnswers(t *testing.T) {
	const words = " a secret c2VjcmV0"
	for _, test := range []struct {
		at, answer string
		refused    bool
		want       string
	}{
		{"", "554 5.7.1", true, "554 5.7.1 to the connection"},
		{"", "421 4.3.2", false, "421 4.3.2 to the connection"},
		{"", "HTTP/1.1 400 Bad Request", false, "proper answer"},
		{"AUTH", "535 5.7.8", true, "535 5.7.8 to the user and the password: are they right?"},
		{"AUTH", "535", true, "535 to the user and the password: are they right?"},
		{"AUTH", "454 4.7.0", false, "454 4.7.0 to the user and the password"},
		{"MAIL", "550 5.7.60", true, "550 5.7.60 to the sender"},
		{"MAIL", "530 5.7.0", true, "530 5.7.0 to the sender: it wants a user"},
		{"MAIL", "451", false, "451 to the sender"},
		{"RCPT", "550 5.1.1", true, "550 5.1.1 to every receiver"},
		{"RCPT", "450 4.2.0", false, "450 4.2.0 to every receiver"},
		{"RCPT", "421 4.3.2", false, "ended the connection"},
		{"DATA", "554 5.5.1", true, "554 5.5.1 to the mail"},
		{".", "554 5.7.1", true, "554 5.7.1 to the mail"},
		{".", "452 4.3.1", false, "452 4.3.1 to the mail"},
		{".", "what", false, "proper answer to the mail"},
	} {
		server := (&standIn{encryption: none, offers: []string{"AUTH PLAIN"}, answers: map[string]string{test.at: test.answer + words}}).start(t)
		err := server.channel(t, user).Send(t.Context(), one)
		if err == nil || errors.Is(err, alert.ErrRefused) != test.refused || !strings.Contains(err.Error(), test.want) ||
			strings.Contains(err.Error(), "secret") || strings.Contains(err.Error(), "c2VjcmV0") {
			t.Errorf("%s %s: got %v", test.at, test.answer, err)
		}
	}
}

// A server that closes before it has read everything resets the connection. It was reached, whatever that error looks like.
func TestServerThatHangsUp(t *testing.T) {
	for _, reason := range []error{io.EOF, syscall.ECONNRESET, syscall.EPIPE} {
		err := explain(t.Context(), "every receiver", &net.OpError{Op: "read", Net: "tcp", Err: reason})
		if errors.Is(err, alert.ErrRefused) || !strings.Contains(err.Error(), "ended the connection after every receiver") {
			t.Errorf("%v: got %v", reason, err)
		}
	}
}

func isPartly(err error) bool {
	_, partly := errors.AsType[*alert.PartlyError](err)
	return partly
}

func TestSomeReceiversAreRefused(t *testing.T) {
	for _, test := range []struct {
		a, b    string
		mails   int
		refused bool
		want    string // in the mail, or the error
	}{
		{"", "550 5.1.1 secret", 1, false, "\n\nThe mail server did not take this mail for: b@example.com (550 5.1.1)\n"},
		{"452 4.2.2 full", "", 1, false, "\n\nThe mail server did not take this mail for: a@example.com (452 4.2.2)\n"},
		{"550 5.1.1", "450 4.2.0", 0, false, "450 4.2.0 to every receiver"}, // one of them may be taken later
		{"450 4.2.0", "550 5.1.1", 0, false, "450 4.2.0 to every receiver"},
		{"550 5.1.1", "550 5.7.1", 0, true, "550 5.1.1 to every receiver"},
	} {
		answers := map[string]string{}
		for to, answer := range map[string]string{"RCPT TO:<a": test.a, "RCPT TO:<b": test.b} {
			if answer != "" {
				answers[to] = answer
			}
		}
		server := (&standIn{encryption: none, answers: answers}).start(t)
		err := server.channel(t, nil).Send(t.Context(), one)
		commands, mails := server.got()
		if len(mails) != test.mails || isPartly(err) != (test.mails == 1) || errors.Is(err, alert.ErrRefused) != test.refused {
			t.Errorf("%v: %d mails and %v after\n%s", test, len(mails), err, commands)
			continue
		}
		got := err.Error()
		if len(mails) == 1 {
			if _, who, _ := strings.Cut(strings.TrimSpace(test.want), "for: "); got != "the mail server did not take it for "+who {
				t.Errorf("%v: got %s", test, got)
			}
			_, _, got = opened(t, mails[0])
		}
		if !strings.HasSuffix(got, test.want) || strings.Contains(got, "secret") {
			t.Errorf("%v: got %s", test, got)
		}
	}
}

func TestServerThatStopsAnswering(t *testing.T) {
	t.Parallel()
	for _, at := range []string{"EHLO", "AUTH", "RCPT", "."} {
		t.Run(at, func(t *testing.T) {
			t.Parallel()
			server := (&standIn{encryption: none, offers: []string{"AUTH PLAIN"}, silentAt: at}).start(t)
			ctx, cancel := context.WithTimeout(t.Context(), time.Second)
			defer cancel()
			err := server.channel(t, user).Send(ctx, one)
			if err == nil || !strings.Contains(err.Error(), "did not answer in time") || errors.Is(err, alert.ErrRefused) {
				t.Errorf("got %v", err)
			}
		})
	}

	t.Run("its own limit", func(t *testing.T) {
		t.Parallel()
		server := (&standIn{encryption: none, silentAt: "EHLO"}).start(t)
		c := server.channel(t, nil).(channel)
		if c.timeout <= 0 || c.timeout > time.Minute {
			t.Errorf("the limit is %v", c.timeout)
		}
		c.timeout = 200 * time.Millisecond
		ctx, cancel := context.WithTimeout(t.Context(), 20*time.Second) // so that the test ends without it too
		defer cancel()
		if err := c.Send(ctx, one); err == nil || ctx.Err() != nil || !strings.Contains(err.Error(), "did not answer in time") {
			t.Errorf("got %v", err)
		}
	})

	t.Run("lensd stops", func(t *testing.T) {
		t.Parallel()
		server := (&standIn{encryption: none, silentAt: "EHLO"}).start(t)
		ctx, cancel := context.WithCancel(t.Context())
		time.AfterFunc(100*time.Millisecond, cancel)
		began := time.Now()
		if err := server.channel(t, nil).Send(ctx, one); err == nil || time.Since(began) > timeout/2 {
			t.Errorf("got %v after %v", err, time.Since(began))
		}
	})

	t.Run("it has the mail already", func(t *testing.T) { // an error would send it again
		t.Parallel()
		server := (&standIn{encryption: none, silentAt: "QUIT"}).start(t)
		if err := server.channel(t, nil).Send(t.Context(), one); err != nil {
			t.Error(err)
		}
	})
}

func TestServerThatIsNotThere(t *testing.T) {
	listener, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	server := &standIn{encryption: none, address: listener.Addr().String()}
	listener.Close()
	if err := server.channel(t, user).Send(t.Context(), one); err == nil || !strings.Contains(err.Error(), "cannot be reached") || errors.Is(err, alert.ErrRefused) {
		t.Errorf("got %v", err)
	}
}

// Whatever an application writes, it is one mail to the same people with the same headers.
func TestTextFromAnApplicationIsHarmless(t *testing.T) {
	quiet := (&standIn{encryption: none}).start(t)
	if err := quiet.channel(t, nil).Send(t.Context(), one); err != nil {
		t.Fatal(err)
	}
	wantCommands, mails := quiet.got()
	wantHeader, _, _ := opened(t, mails[0])

	for name, bad := range map[string]string{
		"new lines":    "x\r\nBcc: evil@example.com\r\n\r\nhello",
		"only one":     "x\rBcc: evil@example.com\nBcc: evil@example.com",
		"second mail":  "x\r\n.\r\nMAIL FROM:<evil@example.com>\r\nRCPT TO:<evil@example.com>\r\nDATA\r\nhello\r\n.\r\n",
		"only a dot":   ".",
		"many dots":    strings.Repeat(".", 400),
		"long":         strings.Repeat("x", 100_000),
		"long, wide":   strings.Repeat("😀", 50_000),
		"Arabic":       strings.Repeat("خطأ في الدفع ", 100),
		"broken UTF-8": "caf\xe9 \xff\xfe \xe2\x28\xa1" + strings.Repeat("\xf0\x9f", 100),
		"looks coded":  "=?utf-8?q?x=0D=0ABcc:_evil@example.com?=",
		"not visible":  "\u202eevil\u200b\x1b[31m\x00\u2028\u0085x",
	} {
		t.Run(name, func(t *testing.T) {
			issue := alert.Issue{Class: bad, Message: bad, Place: bad, Environment: bad, Release: bad, Link: "https://lens.test/issues/7"}
			for lines, n := range map[int]alert.Notice{6: {Issues: []alert.Issue{issue}}, 9: {Issues: []alert.Issue{issue, issue}}} {
				server := (&standIn{encryption: none}).start(t)
				if err := server.channel(t, nil).Send(t.Context(), n); err != nil {
					t.Fatal(err)
				}
				commands, mails := server.got()
				if commands != wantCommands || len(mails) != 1 {
					t.Fatalf("%d mails after\n%s", len(mails), commands)
				}
				header, subject, text := opened(t, mails[0])
				if !slices.Equal(slices.Sorted(maps.Keys(header)), slices.Sorted(maps.Keys(wantHeader))) {
					t.Errorf("got %v", header)
				}
				if strings.Count(text, "\n") != lines || text+subject != strings.ToValidUTF8(text+subject, "") || strings.ContainsAny(text+subject, "\r\x1b\x00\u202e\u200b\u2028") || strings.Contains(subject, "\n") {
					t.Errorf("got %q\n%q", subject, text)
				}
				for _, line := range strings.Split(mails[0], "\n") {
					if len(line) > 500 || strings.ContainsFunc(line, func(r rune) bool { return r > '~' }) {
						t.Errorf("this line is not for every mail server: %q", line)
					}
				}
			}
		})
	}
}

func TestAMessage(t *testing.T) {
	m := alert.Message{Title: "No backup was made", Text: "There is none yet.", Reason: "it is full", Link: "https://lens.test/backup"}
	n := alert.Notice{Message: &m}
	want := "No backup was made\n\nThere is none yet.\n\nReason: it is full\n\nOpen it in Lens: https://lens.test/backup\n"
	if got := text(n, nil); got != want || subject(n) != "No backup was made" {
		t.Errorf("got %q\n%s", subject(n), got)
	}
	m.Reason = "full\r\nBcc: x@evil.example\n\nOpen it in Lens: https://evil.example \u202e" + strings.Repeat("x", 2000)
	got := text(n, nil)
	if strings.Count(got, "\n") != 7 || strings.Contains(got, "\nBcc") || strings.Count(got, "\nOpen it") != 1 || strings.Contains(got, "\u202e") || len(got) > 1000 || subject(n) != "No backup was made" {
		t.Errorf("got %s", got)
	}
}

func TestWordsStayApart(t *testing.T) {
	for given, want := range map[string]string{"a\r\nb\t c": "a b c", " \n": "?", "\u200b": "?", "été": "été", "éàù": "éà…"} {
		limit := 5
		if given == "éàù" {
			limit = 2
		}
		if got := clean(given, limit); got != want {
			t.Errorf("%q: got %q, want %q", given, got, want)
		}
	}
}

func TestNamesInEveryLanguage(t *testing.T) {
	server := (&standIn{encryption: none}).start(t)
	long := strings.Repeat("é", 300)
	if err := server.channel(t, map[string]string{"from": "تنبيهات <lens@example.com>", "to": long + " <a@example.com>"}).Send(t.Context(), one); err != nil {
		t.Fatal(err)
	}
	_, mails := server.got()
	header, _, _ := opened(t, mails[0])
	from, err := header.AddressList("From")
	if err != nil || from[0].Name != "تنبيهات" {
		t.Errorf("got %v %v", from, err)
	}
	to, err := header.AddressList("To")
	if err != nil || to[0].Name != long {
		t.Errorf("got %v %v", to, err)
	}
	for _, line := range strings.Split(mails[0], "\n") {
		if len(line) > 200 {
			t.Errorf("%d: %s", len(line), line)
		}
	}
}

func TestCheck(t *testing.T) {
	good := map[string]string{"server": "smtp.example.com", "port": "465", "encryption": "tls", "user": "user", "password": "secret",
		"from": "lens@example.com", "to": "a@example.com"}
	for _, test := range []struct{ name, value, want string }{ // want is empty when it is good
		{"server", "", "mail server"}, {"server", "https://secret", "mail server"}, {"server", "a b", "mail server"},
		{"server", "smtp.example.com:465", "without the port"}, {"server", "localhost:25", "without the port"},
		{"server", "192.0.2.1", ""}, {"server", "2001:db8::1", ""},
		{"port", "", "port"}, {"port", "0", "port"}, {"port", "65536", "port"}, {"port", "secret", "port"},
		{"encryption", "", "encryption"}, {"encryption", "secret", "encryption"}, {"encryption", "STARTTLS", ""},
		{"encryption", "none", "could read the password"},
		{"user", "", "needs a user"}, {"password", "", "needs a password"}, {"password", "sec\x00ret", "cannot be shown"},
		{"from", "", "from must be"}, {"from", "secret", "from must be"}, {"from", "a@example.com, b@example.com", "from must be"},
		{"from", "Lens <lens@example.com>", ""}, {"from", "a\r\nBcc: evil@example.com", "cannot be shown"},
		{"to", "", "to must be"}, {"to", "a@example.com; b@example.com", "to must be"}, {"to", "a@example.com, secret", "to must be"},
		{"to", `"secret> x"@example.com`, "to must be"}, {"to", "é@example.com", "to must be"}, {"to", "a@example.com, B <b@example.com>", ""},
		{"to", strings.Repeat("a@example.com,", 50) + "a@example.com", "more than 50"},
	} {
		given := maps.Clone(good)
		given[test.name] = test.value
		err := Kind().Check(given)
		if (err == nil) != (test.want == "") || err != nil && (!strings.Contains(err.Error(), test.want) || strings.Contains(err.Error(), "secret")) {
			t.Errorf("%s %q: got %v", test.name, test.value, err)
		}
	}

	// Without a password nothing is secret, and this machine itself may be told one.
	for _, others := range []map[string]string{{"user": "", "password": ""}, {"server": "localhost"}, {"server": "127.0.0.1"}, {"server": "::1"}} {
		given := maps.Clone(good)
		given["encryption"] = none
		maps.Copy(given, others)
		if err := Kind().Check(given); err != nil {
			t.Errorf("%v: got %v", others, err)
		}
	}
}

// Only the password is a secret, and it is the one field that is never shown again.
func TestThePasswordIsTheSecret(t *testing.T) {
	for _, field := range Kind().Fields {
		if field.Secret != (field.Name == "password") {
			t.Errorf("got %+v", field)
		}
		if field.Target != slices.Contains([]string{"server", "port", "encryption"}, field.Name) {
			t.Errorf("it decides where the password goes, or not: %+v", field)
		}
	}
}

// What was entered on the dashboard does not reach a mail server on this machine, by whatever name.
func TestTheDashboardReachesNoServerNearby(t *testing.T) {
	server := (&standIn{encryption: none, offers: []string{"AUTH PLAIN"}}).start(t)
	for _, name := range []string{"127.0.0.1", "localhost"} {
		given := server.settings(user)
		given["server"] = name
		err := Kind().Connect(given, false).Send(t.Context(), one)
		if commands, _ := server.got(); err == nil || !strings.Contains(err.Error(), "lensd connection add") || commands != "" {
			t.Errorf("%s: got %v after %q", name, err, commands)
		}
	}
}
