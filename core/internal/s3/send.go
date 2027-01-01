package s3

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"time"
)

// Storage is a folder in a bucket. Names are those of the files in it, such as a.backup.
type Storage struct {
	place  Place
	root   *url.URL
	client *http.Client
	stall  time.Duration   // a try ends when nothing has moved for so long
	Pauses []time.Duration // before each further try
}

// New takes what Complete gave.
func New(place Place) (*Storage, error) {
	place, err := place.Complete()
	if err != nil {
		return nil, err
	}
	root, err := place.root()
	if err != nil {
		return nil, err
	}
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.DisableCompression = true // or the size of an answer is not known
	return &Storage{place: place, root: root, stall: 2 * time.Minute,
		client: &http.Client{
			Transport:     transport,
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }, // the signature is for one address
		},
		Pauses: []time.Duration{time.Second, 4 * time.Second, 15 * time.Second, 30 * time.Second}}, nil
}

// Once does not try again, for somebody who is waiting and can do that.
func (s *Storage) Once() *Storage {
	once := *s
	once.Pauses = nil
	return &once
}

// Through makes all connections with a dialer. Without near a proxy of this server is not used: it would connect for us,
// to an address that the dialer does not see.
func (s *Storage) Through(dialer *net.Dialer, near bool) {
	transport := s.client.Transport.(*http.Transport)
	transport.DialContext = dialer.DialContext
	if !near {
		transport.Proxy = nil
	}
}

// call is one request.
type call struct {
	doing  string // for the error, such as "writing a file"
	method string
	name   string // of a file, or empty for the bucket
	values url.Values
	body   *io.SectionReader // or nil; each try reads it on its own, because the one before may not have ended yet
	from   int64             // the first byte that is wanted
}

// repeat makes the same request until it works, or will not work. read gets the answer and can be nil.
func (s *Storage) repeat(ctx context.Context, c call, read func(*http.Response) error) error {
	return s.again(ctx, func() error { return s.once(ctx, c, read) })
}

func (s *Storage) again(ctx context.Context, try func() error) error {
	for n := 0; ; n++ {
		err := try()
		var failure *failure
		if !errors.As(err, &failure) || !failure.again || n == len(s.Pauses) || !wait(ctx, s.Pauses[n]) {
			return err
		}
	}
}

func (s *Storage) once(ctx context.Context, c call, read func(*http.Response) error) error {
	answer, err := s.send(ctx, c)
	if err != nil {
		return err
	}
	defer answer.Body.Close()
	if read == nil {
		return nil
	}
	if err := read(answer); err != nil {
		return noAnswer(c.doing, err)
	}
	return nil
}

func wait(ctx context.Context, pause time.Duration) bool {
	select {
	case <-ctx.Done():
		return false
	case <-time.After(pause):
		return true
	}
}

// send returns an answer that is a success. Its body has to be closed.
func (s *Storage) send(ctx context.Context, c call) (*http.Response, error) {
	hash, err := hashOf(c.body)
	if err != nil {
		return nil, fmt.Errorf("read what is sent: %w", err)
	}
	address := *s.root
	if c.name != "" {
		address.Path += "/" + s.place.Folder + "/" + c.name
	}
	if address.Path == "" { // as it is sent, and so as it has to be signed
		address.Path = "/"
	}
	address.RawPath, address.RawQuery = escapePath(address.Path), query(c.values)

	ctx, cancel := context.WithCancelCause(ctx)
	stalled := time.AfterFunc(s.stall, func() { cancel(errStalled) })
	end := func() { stalled.Stop(); cancel(nil) }
	request, err := http.NewRequestWithContext(ctx, c.method, address.String(), nil)
	if err != nil {
		end()
		return nil, errAddress
	}
	if c.body != nil {
		// Each piece that the network takes starts the time again.
		sent := fromStart(c.body)
		request.Body = io.NopCloser(readerFunc(func(p []byte) (int, error) { stalled.Reset(s.stall); return sent.Read(p) }))
		request.ContentLength = c.body.Size()
	}
	if c.from > 0 {
		request.Header.Set("Range", fmt.Sprintf("bytes=%d-", c.from))
	}
	request.Header.Set("User-Agent", "lensd")
	sign(request, s.place, hash, time.Now())

	answer, err := s.client.Do(request)
	if err != nil {
		err = because(ctx, err)
		end()
		return nil, noAnswer(c.doing, err)
	}
	stalled.Stop()
	answer.Body = &body{ReadCloser: answer.Body, ctx: ctx, stalled: stalled, stall: s.stall, end: end}
	if err := refusal(c.doing, answer); err != nil {
		answer.Body.Close()
		return nil, err
	}
	return answer, nil
}

func fromStart(body *io.SectionReader) io.Reader { return io.NewSectionReader(body, 0, body.Size()) }

func hashOf(body *io.SectionReader) (string, error) {
	hash := sha256.New()
	if body != nil {
		if _, err := io.Copy(hash, fromStart(body)); err != nil {
			return "", err
		}
	}
	return hex.EncodeToString(hash.Sum(nil)), nil
}

type readerFunc func([]byte) (int, error)

func (r readerFunc) Read(p []byte) (int, error) { return r(p) }

// body is an answer that is being read. Only waiting for the network counts, not what the reader does in between.
type body struct {
	io.ReadCloser
	ctx     context.Context
	stalled *time.Timer
	stall   time.Duration
	end     func()
}

func (b *body) Read(p []byte) (int, error) {
	b.stalled.Reset(b.stall)
	n, err := b.ReadCloser.Read(p)
	b.stalled.Stop()
	if err != nil && err != io.EOF {
		err = because(b.ctx, err)
	}
	return n, err
}

func (b *body) Close() error {
	err := b.ReadCloser.Close()
	b.end()
	return err
}

// because finds out that it was the time limit.
func because(ctx context.Context, err error) error {
	if errors.Is(context.Cause(ctx), errStalled) {
		return errStalled
	}
	return err
}
