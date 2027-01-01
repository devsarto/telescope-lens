package mail

import (
	"bufio"
	"crypto/tls"
	"crypto/x509"
	"io"
	"maps"
	"net"
	"net/http/httptest"
	"net/textproto"
	"strings"
	"sync"
	"testing"

	"lensd/internal/alert"
)

// standIn is a mail server that says what a test wants. No test asks a real one.
type standIn struct {
	encryption string            // as in the settings
	offers     []string          // beside STARTTLS, such as AUTH PLAIN
	answers    map[string]string // by the beginning of a command; "": the greeting, ".": the end of a mail
	silentAt   string            // the command that gets no answer

	address  string
	trusted  *x509.CertPool
	config   *tls.Config
	stopped  chan struct{}
	mutex    sync.Mutex
	commands []string // with "tls " before those that came encrypted
	mails    []string
}

func (s *standIn) start(t *testing.T) *standIn {
	t.Helper()
	borrowed := httptest.NewUnstartedServer(nil) // for its certificate, which is for 127.0.0.1 and example.com
	borrowed.StartTLS()
	borrowed.Close()
	s.config = &tls.Config{Certificates: borrowed.TLS.Certificates}
	s.trusted = x509.NewCertPool()
	s.trusted.AddCert(borrowed.Certificate())
	s.stopped = make(chan struct{})

	listener, err := net.Listen("tcp4", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	s.address = listener.Addr().String()
	var running sync.WaitGroup
	running.Go(func() {
		for {
			conn, err := listener.Accept()
			if err != nil {
				return
			}
			running.Go(func() {
				defer conn.Close()
				s.talk(conn)
			})
		}
	})
	t.Cleanup(func() {
		close(s.stopped)
		listener.Close()
		running.Wait()
	})
	return s
}

func (s *standIn) talk(conn net.Conn) {
	secure := ""
	if s.encryption == fromTheStart {
		conn, secure = tls.Server(conn, s.config), "tls "
	}
	lines := bufio.NewReader(conn)
	if !s.say(conn, "", "220 mail.example.com ready") {
		return
	}
	for {
		line, err := lines.ReadString('\n')
		if err != nil {
			return
		}
		line = strings.TrimSuffix(line, "\r\n")
		s.mutex.Lock()
		s.commands = append(s.commands, secure+line)
		s.mutex.Unlock()

		word, _, _ := strings.Cut(line, " ")
		answer := "250 2.0.0 fine"
		switch word {
		case "EHLO":
			offers := append([]string{"mail.example.com"}, s.offers...)
			if s.encryption == startTLS && secure == "" {
				offers = []string{"mail.example.com", "STARTTLS"}
			}
			last := len(offers) - 1
			answer = "250 " + offers[last]
			if last > 0 {
				answer = "250-" + strings.Join(offers[:last], "\r\n250-") + "\r\n" + answer
			}
		case "STARTTLS":
			answer = "220 go on"
		case "AUTH":
			answer = "235 2.7.0 welcome"
			if line == "AUTH LOGIN" {
				answer = "334 VXNlcm5hbWU6"
			}
		case "dXNlcg==": // user
			answer = "334 UGFzc3dvcmQ6"
		case "c2VjcmV0": // secret
			answer = "235 2.7.0 welcome"
		case "DATA":
			answer = "354 go on"
		case "QUIT":
			answer = "221 bye"
		}
		if !s.say(conn, line, answer) {
			return
		}
		switch {
		case word == "QUIT":
			return
		case word == "STARTTLS" && s.answers[word] == "":
			conn, secure = tls.Server(conn, s.config), "tls "
			lines = bufio.NewReader(conn)
		case word == "DATA" && s.answers[word] == "":
			mail, err := io.ReadAll(textproto.NewReader(lines).DotReader())
			if err != nil {
				return
			}
			s.mutex.Lock()
			s.mails = append(s.mails, string(mail))
			s.mutex.Unlock()
			if !s.say(conn, ".", "250 2.0.0 taken") {
				return
			}
		}
	}
}

// say is false when nothing more is said.
func (s *standIn) say(conn net.Conn, command, answer string) bool {
	if s.silentAt != "" && strings.HasPrefix(command, s.silentAt) {
		<-s.stopped
		return false
	}
	for begin, other := range s.answers {
		if begin == command || begin != "" && strings.HasPrefix(command, begin) {
			answer = other
		}
	}
	_, err := io.WriteString(conn, answer+"\r\n")
	return err == nil && !strings.HasPrefix(answer, "421")
}

// got is what came in, one command on a line, and the mails.
func (s *standIn) got() (commands string, mails []string) {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	return strings.Join(s.commands, "\n"), append([]string(nil), s.mails...)
}

// settings are good ones for this server. others replace some of them.
func (s *standIn) settings(others map[string]string) map[string]string {
	host, port, _ := net.SplitHostPort(s.address)
	given := map[string]string{"server": host, "port": port, "encryption": s.encryption, "user": "", "password": "",
		"from": "Lens <lens@example.com>", "to": "a@example.com, B <b@example.com>"}
	maps.Copy(given, others)
	return given
}

func (s *standIn) channel(t *testing.T, others map[string]string) alert.Channel {
	t.Helper()
	given := s.settings(others)
	if err := Kind().Check(given); err != nil {
		t.Fatal(err)
	}
	c := Kind().Connect(given, true).(channel)
	c.roots = s.trusted
	return c
}
