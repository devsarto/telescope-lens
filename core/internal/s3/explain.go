package s3

import (
	"context"
	"crypto/tls"
	"encoding/xml"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"regexp"
	"strings"
	"time"
)

var errStalled = errors.New("nothing has moved for a while")

// ErrNoFile is for a name that the storage does not have.
var ErrNoFile = errors.New("the storage has no such file")

// errNoUpload is for an upload that has ended.
var errNoUpload = errors.New("the storage has no such upload")

// failure is what a storage or the way to it did, in words of our own.
type failure struct {
	text  string
	again bool // it can work when the same is tried again
	cause error
}

func (f *failure) Error() string { return f.text }
func (f *failure) Unwrap() error { return f.cause }

// maxClockError is where storages begin to refuse a request.
const maxClockError = 15 * time.Minute

var goodCode = regexp.MustCompile(`^[A-Za-z0-9.]{1,60}$`)

// refusal is nil for a success.
func refusal(doing string, answer *http.Response) error {
	if answer.StatusCode/100 == 2 {
		return nil
	}
	var said struct {
		Code   string
		Region string
	}
	_ = xml.NewDecoder(io.LimitReader(answer.Body, 64<<10)).Decode(&said) // not every storage writes XML, nor each time
	if !goodCode.MatchString(said.Code) {
		said.Code = ""
	}
	if said.Region = strings.TrimSpace(said.Region); !goodCode.MatchString(strings.ReplaceAll(said.Region, "-", "")) {
		said.Region = ""
	}
	return explain(doing, answer.StatusCode, said.Code, said.Region, clockError(answer))
}

func explain(doing string, status int, code, region string, clock time.Duration) *failure {
	is := func(words ...string) bool {
		for _, word := range words {
			if strings.Contains(code, word) {
				return true
			}
		}
		return false
	}
	switch {
	case status/100 == 4 && clock.Abs() >= maxClockError || is("RequestTimeTooSkewed"):
		return &failure{text: clockText(clock)}
	case is("SignatureDoesNotMatch"):
		return &failure{text: "the storage does not take the signature: the secret is wrong, or belongs to another key id"}
	case is("InvalidAccessKeyId"), status == http.StatusUnauthorized:
		return &failure{text: "the storage does not know this key id"}
	case is("NoSuchBucket"):
		return &failure{text: "the storage has no bucket with this name: make it there first, or correct its name or the address"}
	case is("NoSuchUpload"):
		return &failure{text: errNoUpload.Error(), cause: errNoUpload}
	case is("AuthorizationHeaderMalformed", "Redirect", "IllegalLocation"), status/100 == 3:
		text := "the bucket is not where the address and the region say"
		if region != "" {
			text += ": its region is " + region
		}
		return &failure{text: text}
	case is("Quota", "StorageFull", "InsufficientStorage"), status == http.StatusInsufficientStorage:
		return &failure{text: "the storage is full: delete something there, or get more room"}
	case status == http.StatusForbidden:
		return &failure{text: fmt.Sprintf("the storage does not allow %s: the key needs the right to list, read, write and delete files in this bucket, and to list and end unfinished uploads. Some storages answer the same when the key id or the secret is wrong", doing)}
	case status == http.StatusNotFound && (code == "" || is("NoSuchKey")):
		return &failure{text: ErrNoFile.Error() + ", or the address is not one of a storage that speaks S3", cause: ErrNoFile}
	}
	return &failure{
		text:  strings.TrimSpace(fmt.Sprintf("the storage answered %d %s to %s", status, code, doing)),
		again: status/100 == 5 && status != http.StatusNotImplemented || status == http.StatusTooManyRequests || status == http.StatusRequestTimeout || is("RequestTimeout"),
	}
}

// clockError is how far this machine is ahead of the storage.
func clockError(answer *http.Response) time.Duration {
	theirs, err := http.ParseTime(answer.Header.Get("Date"))
	if err != nil {
		return 0
	}
	return time.Since(theirs).Round(time.Minute)
}

func clockText(ahead time.Duration) string {
	text := "the clock of this machine is wrong, and the storage refuses that: set it right"
	switch {
	case ahead > 0:
		text += fmt.Sprintf(". It is %v ahead of the storage", ahead)
	case ahead < 0:
		text += fmt.Sprintf(". It is %v behind the storage", -ahead)
	}
	return text
}

// noAnswer is for what went wrong before there was a whole answer. Many of Go's errors contain the address.
func noAnswer(doing string, err error) error {
	var known *failure
	var name *net.DNSError
	var certificate *tls.CertificateVerificationError
	var noTLS tls.RecordHeaderError
	var network *net.OpError
	var late net.Error
	f := &failure{again: true}
	switch {
	case errors.As(err, &known):
		return known
	case errors.Is(err, context.Canceled), errors.Is(err, context.DeadlineExceeded):
		return fmt.Errorf("stopped while %s", doing)
	case errors.Is(err, errStalled), errors.As(err, &late) && late.Timeout():
		f.text = "the storage did not answer in time to " + doing
	case errors.As(err, &name):
		f.text = "the name of the storage's server was not found"
	case errors.As(err, &certificate):
		f.text, f.again = "the certificate of the storage's server is not valid", false
	case errors.As(err, &noTLS):
		f.text, f.again = "the storage's server does not speak HTTPS on this port: does its address begin with http://?", false
	case errors.As(err, &network) && network.Op == "dial":
		f.text = fmt.Sprintf("the storage cannot be reached: %v", network.Err) // such as connection refused
	default:
		f.text = "the connection to the storage broke while " + doing
	}
	return f
}
