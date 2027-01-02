package mail

import (
	"context"
	"crypto/tls"
	"errors"
	"fmt"
	"io"
	"net"
	"net/textproto"
	"regexp"
	"strconv"
	"syscall"

	"lensd/internal/alert"
)

// explain says in words of our own what went wrong, and whether it was refused. to is what the server was told.
func explain(ctx context.Context, to string, err error) error {
	if err == nil {
		return nil
	}
	var answer *textproto.Error
	var certificate *tls.CertificateVerificationError
	var noTLS tls.RecordHeaderError
	var network *net.OpError
	var late net.Error
	switch {
	case errors.As(err, &answer) && answer.Code == 530:
		return fmt.Errorf("%w: the mail server answered %s to %s: it wants a user and a password first, or encryption", alert.ErrRefused, numbers(answer), to)
	case errors.As(err, &answer) && answer.Code/100 == 5:
		return fmt.Errorf("%w: the mail server answered %s to %s", alert.ErrRefused, numbers(answer), to)
	case errors.As(err, &answer):
		return fmt.Errorf("the mail server answered %s to %s", numbers(answer), to)
	case errors.Is(ctx.Err(), context.DeadlineExceeded), errors.As(err, &late) && late.Timeout():
		return errors.New("the mail server did not answer in time: are the port and the encryption right?")
	case errors.Is(err, errTooMuch):
		return errTooMuch
	case errors.As(err, &certificate):
		return errors.New("the certificate of the mail server is not valid: it is for another name, too old, or from somebody this machine does not trust")
	case errors.As(err, &noTLS):
		return errors.New("the mail server does not begin with TLS on this port: is it one for starttls?")
	case errors.Is(err, io.EOF), errors.Is(err, io.ErrUnexpectedEOF), errors.Is(err, syscall.ECONNRESET), errors.Is(err, syscall.EPIPE):
		return fmt.Errorf("the mail server ended the connection after %s", to)
	case errors.As(err, &network):
		return fmt.Errorf("the mail server cannot be reached: %w", network.Err) // such as connection refused
	}
	return fmt.Errorf("the mail server did not give a proper answer to %s", to)
}

var detail = regexp.MustCompile(`^[245]\.\d{1,3}\.\d{1,3}\b`)

// numbers are the code of an answer and the more exact one that many servers add, such as 550 5.1.1. People can look
// these up. The words after them can repeat anything.
func numbers(answer *textproto.Error) string {
	text := strconv.Itoa(answer.Code)
	if more := detail.FindString(answer.Msg); more != "" {
		text += " " + more
	}
	return text
}
