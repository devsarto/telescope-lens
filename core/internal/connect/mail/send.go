package mail

import (
	"context"
	"crypto/tls"
	"crypto/x509"
	"errors"
	"fmt"
	"net"
	"net/netip"
	"net/smtp"
	"net/textproto"
	"slices"
	"strings"
	"time"

	"lensd/internal/alert"
	"lensd/internal/connect"
)

const (
	// timeout is for everything together. A server may look for spam before it says that it has the mail.
	timeout = 50 * time.Second
	// goodbye is how long the server may take for its last word, when it has the mail already.
	goodbye = 2 * time.Second
	// maxRead is for everything a server says, certificates included. Go reads a line to its end, however long it is.
	maxRead = 1 << 20
)

type channel struct {
	given   map[string]string
	near    bool // as alert.Kind says
	timeout time.Duration
	roots   *x509.CertPool // who is trusted to sign certificates; nil: whom this machine trusts
}

func (c channel) Send(ctx context.Context, n alert.Notice) error {
	s, err := read(c.given)
	if err != nil {
		return err
	}
	ctx, cancel := context.WithTimeout(ctx, c.timeout)
	defer cancel()
	conn, err := connect.Dialer(c.near).DialContext(ctx, "tcp", net.JoinHostPort(s.server, s.port))
	if err != nil {
		return explain(ctx, "the connection", err)
	}
	defer conn.Close()
	return c.talk(ctx, conn, s, n)
}

func (c channel) talk(ctx context.Context, conn net.Conn, s settings, n alert.Notice) error {
	conn = &limited{Conn: conn, left: maxRead}
	defer context.AfterFunc(ctx, func() { conn.Close() })() // ends whatever waits for the server

	client, err := s.open(ctx, conn, &tls.Config{ServerName: s.server, RootCAs: c.roots})
	if err != nil {
		return err
	}
	if s.password != "" && s.encryption == none && !isLoopback(conn.RemoteAddr()) {
		return errors.New("the mail server is not on this machine, whatever its name says, so without encryption it is not told the password")
	}
	if err := s.logIn(ctx, client); err != nil {
		return err
	}
	err = s.deliver(ctx, client, n)
	if _, partly := errors.AsType[*alert.PartlyError](err); err != nil && !partly {
		return err
	}
	_ = conn.SetDeadline(time.Now().Add(goodbye))
	_ = client.Quit() // it has the mail, whatever it says now
	return err
}

// limited ends a connection to a server that does not stop talking.
type limited struct {
	net.Conn
	left int
}

var errTooMuch = errors.New("the mail server says too much")

func (l *limited) Read(into []byte) (int, error) {
	if l.left == 0 {
		return 0, errTooMuch
	}
	n, err := l.Conn.Read(into[:min(len(into), l.left)])
	l.left -= n
	return n, err
}

// isLoopback looks at where the connection really goes: a name such as localhost can lead anywhere.
func isLoopback(there net.Addr) bool {
	address, err := netip.ParseAddrPort(there.String())
	return err == nil && address.Addr().Unmap().IsLoopback()
}

// open ends with a connection that is encrypted as it was chosen, or an error.
func (s settings) open(ctx context.Context, conn net.Conn, config *tls.Config) (*smtp.Client, error) {
	here := conn.LocalAddr()
	if s.encryption == fromTheStart {
		secure := tls.Client(conn, config)
		if err := secure.HandshakeContext(ctx); err != nil {
			return nil, explain(ctx, "TLS", err)
		}
		conn = secure
	}
	client, err := smtp.NewClient(conn, s.server)
	if err != nil {
		return nil, explain(ctx, "the connection", err)
	}
	if err := client.Hello(ownName(here)); err != nil {
		return nil, explain(ctx, "EHLO", err)
	}
	if s.encryption != startTLS {
		return client, nil
	}
	if offered, _ := client.Extension("STARTTLS"); !offered {
		return nil, errors.New("the mail server does not offer STARTTLS, so nothing was sent: is the port right?")
	}
	return client, explain(ctx, "STARTTLS", client.StartTLS(config))
}

// ownName is this machine's address in the form that every server has to take. Some refuse a name without a dot.
func ownName(here net.Addr) string {
	address, err := netip.ParseAddrPort(here.String())
	switch ip := address.Addr().Unmap().WithZone(""); {
	case err != nil:
		return "localhost"
	case ip.Is6():
		return "[IPv6:" + ip.String() + "]"
	default:
		return "[" + ip.String() + "]"
	}
}

func (s settings) logIn(ctx context.Context, client *smtp.Client) error {
	if s.user == "" {
		return nil
	}
	_, offered := client.Extension("AUTH")
	ways := strings.Fields(strings.ToUpper(offered))
	var auth smtp.Auth
	switch {
	case slices.Contains(ways, "PLAIN"):
		auth = smtp.PlainAuth("", s.user, s.password, s.server)
	case slices.Contains(ways, "LOGIN"):
		auth = &login{answers: []string{s.user, s.password}}
	default:
		return errors.New("the mail server does not offer to take a password: is the port right, or does it need no user?")
	}
	err := explain(ctx, "the user and the password", client.Auth(auth))
	if errors.Is(err, alert.ErrRefused) {
		return fmt.Errorf("%w: are they right? Some services want a password that is made for one program", err)
	}
	return err
}

// login is an old way that some large services, such as Microsoft's, offer instead of PLAIN. talk has made
// sure that the connection is encrypted or stays on this machine.
type login struct{ answers []string }

func (l *login) Start(*smtp.ServerInfo) (way string, first []byte, err error) {
	return "LOGIN", nil, nil
}

func (l *login) Next(_ []byte, more bool) ([]byte, error) {
	if !more {
		return nil, nil
	}
	if len(l.answers) == 0 {
		return nil, errors.New("the mail server asks for more than a user and a password")
	}
	answer := l.answers[0]
	l.answers = l.answers[1:]
	return []byte(answer), nil
}

func (s settings) deliver(ctx context.Context, client *smtp.Client, n alert.Notice) error {
	if err := client.Mail(s.from.Address); err != nil {
		return explain(ctx, "the sender", err)
	}
	missing, err := s.nameReceivers(ctx, client)
	if err != nil {
		return err
	}
	to, err := client.Data()
	if err != nil {
		return explain(ctx, "the mail", err)
	}
	if _, err := to.Write(s.message(n, missing, time.Now())); err != nil {
		return explain(ctx, "the mail", err)
	}
	if err := to.Close(); err != nil || len(missing) == 0 {
		return explain(ctx, "the mail", err)
	}
	return &alert.PartlyError{Err: fmt.Errorf("the mail server did not take it for %s", strings.Join(missing, ", "))}
}

// nameReceivers returns those the server does not take, with its numbers. It is an error when it takes none.
func (s settings) nameReceivers(ctx context.Context, client *smtp.Client) (missing []string, err error) {
	var worst *textproto.Error
	for _, to := range s.to {
		err := client.Rcpt(to.Address)
		answer, ok := errors.AsType[*textproto.Error](err)
		switch {
		case err == nil:
			continue
		case !ok:
			return nil, explain(ctx, "the receivers", err)
		case worst == nil || answer.Code/100 == 4: // one that may be taken later is worth another try
			worst = answer
		}
		missing = append(missing, fmt.Sprintf("%s (%s)", to.Address, numbers(answer)))
	}
	if len(missing) == len(s.to) {
		return nil, explain(ctx, "every receiver", worst)
	}
	return missing, nil
}
