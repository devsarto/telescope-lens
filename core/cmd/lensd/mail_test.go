package main

import (
	"bufio"
	"fmt"
	"io"
	"net"
	"net/textproto"
	"strings"
	"testing"
)

// serveMail is a mail server that takes everything. What the mails are is tested in connect/mail.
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
