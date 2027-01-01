package mail

import (
	"bytes"
	"crypto/rand"
	"fmt"
	"mime"
	"mime/quotedprintable"
	"strings"
	"time"

	"lensd/internal/alert"
)

// message is the whole mail. missing are the receivers that do not get it.
func (s settings) message(n alert.Notice, missing []string, now time.Time) []byte {
	var to []string
	for _, address := range s.to {
		to = append(to, address.String())
	}
	_, domain, _ := strings.Cut(s.from.Address, "@")

	var mail bytes.Buffer
	for _, header := range [][2]string{
		{"Date", now.Format(time.RFC1123Z)},
		{"From", s.from.String()},
		{"To", strings.Join(to, ",\r\n ")},
		{"Subject", encode(subject(n))},
		{"Message-ID", "<" + rand.Text() + "@" + domain + ">"},
		{"Auto-Submitted", "auto-generated"}, // so that no holiday message comes back
		{"MIME-Version", "1.0"},
		{"Content-Type", "text/plain; charset=utf-8"},
		{"Content-Transfer-Encoding", "quoted-printable"},
	} {
		// What is encoded comes in pieces of 75 signs. Each goes on a line of its own: a line may not pass 998.
		fmt.Fprintf(&mail, "%s: %s\r\n", header[0], strings.ReplaceAll(header[1], "?= =?", "?=\r\n =?"))
	}
	mail.WriteString("\r\n")
	body := quotedprintable.NewWriter(&mail)    // it makes \r\n of \n, and short lines of long ones
	_, _ = body.Write([]byte(text(n, missing))) // a buffer takes everything
	_ = body.Close()
	return mail.Bytes()
}

// encode is for a header. Text that only looks encoded would be decoded by a mail program, so it is taken apart.
func encode(text string) string {
	return mime.QEncoding.Encode("utf-8", strings.ReplaceAll(text, "=?", "= ?"))
}
