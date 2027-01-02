package main

import (
	"bufio"
	"bytes"
	"fmt"
	"io"
	"net"
	"net/textproto"
	"net/url"
	"os"
	"strings"
	"testing"
)

// serveMail is a mail server that takes everything, but not for gone@example.com. What the mails are is tested in connect/mail.
func serveMail(t *testing.T) (port string, mails chan string) {
	t.Helper()
	listener, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { listener.Close() })
	mails = make(chan string, 100)
	go func() {
		for {
			conn, err := listener.Accept()
			if err != nil {
				return
			}
			go func() {
				defer conn.Close()
				takeMail(conn, mails)
			}()
		}
	}()
	_, port, _ = net.SplitHostPort(listener.Addr().String())
	return port, mails
}

func takeMail(conn net.Conn, mails chan<- string) {
	lines := textproto.NewReader(bufio.NewReader(conn))
	fmt.Fprint(conn, "220 ready\r\n")
	for {
		line, err := lines.ReadLine()
		if err != nil {
			return
		}
		switch word, _, _ := strings.Cut(line, " "); word {
		case "EHLO":
			fmt.Fprint(conn, "250-hello\r\n250 AUTH PLAIN\r\n")
		case "AUTH":
			fmt.Fprint(conn, "235 welcome\r\n")
		case "DATA":
			fmt.Fprint(conn, "354 go on\r\n")
			mail, err := io.ReadAll(lines.DotReader())
			if err != nil {
				return
			}
			mails <- string(mail)
			fmt.Fprint(conn, "250 taken\r\n")
		case "RCPT":
			if strings.Contains(line, "gone@") {
				fmt.Fprint(conn, "550 5.1.1 nobody here\r\n")
				continue
			}
			fmt.Fprint(conn, "250 fine\r\n")
		default:
			fmt.Fprint(conn, "250 fine\r\n")
		}
	}
}

func TestMailIsAKindOfConnection(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	port, mails := serveMail(t)
	l := start(t, p)
	l.waitForLog(t, "lensd started")

	settings := []string{"127.0.0.1", port, "none", "user", "secret-path", "Lens <lens@example.com>", "team@example.com"}
	id := p.connect(t, "mail", "Team", strings.Join(settings, "\n"))
	for action, words := range map[string][]string{"list": nil, "try": {id}} {
		if out, err := lensdConnection(p, "", action, words...); err != nil || strings.Contains(out, "secret-path") {
			t.Errorf("%s: got %v %s", action, err, out)
		}
	}
	p.putError(t, newID(0, 0), "First")
	l.waitForPage(t, "alerts_sent", 1.0)
	if len(mails) != 2 {
		t.Fatalf("%d mails", len(mails))
	}
	for _, want := range []string{"Subject: New: LensTest in ", "Subject: New: First in "} {
		if mail := <-mails; !strings.Contains(mail, want) || !strings.Contains(mail, "To: <team@example.com>") {
			t.Errorf("got\n%s", mail)
		}
	}
	l.checkNoSecret(t)
	l.stop(t)
}

// The password of a connection stays with its server, and the dashboard reaches no server on this machine.
func TestMailOnTheDashboard(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	port, mails := serveMail(t)
	l, address, browser := startWithDashboard(t, p)
	if out, err := lensdUser(password, "-db", p.database, "jane@example.com"); err != nil {
		t.Fatalf("%v %s", err, out)
	}
	post := func(want, path string, form url.Values) (at string) {
		t.Helper()
		answer, err := browser.PostForm(address+path, form)
		if page := read(t, answer, err); !strings.Contains(page, want) || strings.Contains(page, "secret-path") {
			t.Errorf("%s: %q is not on the page, or a secret is:\n%s", path, want, page)
		}
		return answer.Request.URL.Path
	}
	post("telescopeLensPage", "/login", url.Values{"email": {"jane@example.com"}, "password": {password}})
	form := url.Values{"name": {"Team"}, "field.server": {"localhost"}, "field.port": {port}, "field.encryption": {"none"}, "field.user": {"user"},
		"field.password": {"secret-path"}, "field.from": {"lens@example.com"}, "field.to": {"team@example.com"}}
	at := post("It is saved", "/connections/add?kind=mail", form)
	post("lensd connection add", at+"/test", nil)
	if len(mails) != 0 {
		t.Error("the dashboard reached a mail server on this machine")
	}

	settings := []string{"127.0.0.1", port, "none", "user", "secret-path", "lens@example.com", "team@example.com"}
	at = "/connections/" + p.connect(t, "mail", "On the server", strings.Join(settings, "\n"))
	form.Set("field.server", "127.0.0.1")
	form.Set("field.password", "")
	form.Set("field.to", "others@example.com")
	post("others@example.com", at, form) // who gets it can change, and the rest stays
	post("The test worked.", at+"/test", nil)
	form.Set("field.port", "25")
	post("entered again: Password", at, form)
	l.checkNoSecret(t)
	l.stop(t)
}

// Postmark and others have one token for both. It is nowhere to be read then.
func TestMailWithOneToken(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	port, mails := serveMail(t)
	l := start(t, p)
	l.waitForLog(t, "lensd started")
	settings := []string{"127.0.0.1", port, "none", "secret-path", "secret-path", "lens@example.com", "team@example.com"}
	id := p.connect(t, "mail", "Team", strings.Join(settings, "\n"))
	if out, err := lensdConnection(p, "", "try", id); err != nil || len(mails) != 1 {
		t.Errorf("got %v %s", err, out)
	}
	l.stop(t)
	for _, end := range []string{"", "-wal"} {
		if data, err := os.ReadFile(p.database + end); err == nil && bytes.Contains(data, []byte("secret-path")) {
			t.Errorf("the token can be read in the database%s", end)
		}
	}
}
