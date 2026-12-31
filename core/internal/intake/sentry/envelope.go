package sentry

import (
	"bufio"
	"bytes"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"time"

	"lensd/internal/event"
)

const (
	maxHeader = 16 << 10  // a real one has less than 1 KB
	maxEvent  = 256 << 10 // a real one has a few KB; long ones take long to mask
	maxBlank  = 5         // blank lines before a header
	maxItems  = 20        // an SDK sends a few; many with long headers would take long to read
)

// ErrTooLong is about an event or a header; how long an envelope may be is up to who gives it to Read.
var ErrTooLong = errors.New("longer than its limit")

// Browsers send half characters and broken UTF-8: they become U+FFFD. A name that is there twice is
// not worth losing an error for either.
var lenient = json.JoinOptions(jsontext.AllowInvalidUTF8(true), jsontext.AllowDuplicateNames(true))

type envelopeHeader struct {
	EventID text        `json:"event_id"`
	SentAt  moment      `json:"sent_at"`
	SDK     maybe[sdk]  `json:"sdk"`
	Trace   maybe[link] `json:"trace"`
}

type itemHeader struct {
	Type   text   `json:"type"`
	Length *int64 `json:"length"`
}

// Read returns the event in an envelope, or nil when it has none, and how many items it passed over. What
// is wrong after the event does not matter any more: the error is kept. now is the time it arrived.
func Read(body io.Reader, now time.Time) (found *event.Event, skipped int, err error) {
	in := bufio.NewReader(body)
	var head envelopeHeader
	if err := readHeader(in, &head); err != nil {
		return nil, 0, fmt.Errorf("envelope header: %w", err)
	}
	for n := 0; ; n++ {
		var item itemHeader
		err := readHeader(in, &item)
		if err == io.EOF {
			return found, skipped, nil
		}
		if n == maxItems {
			return found, skipped + 1, nil // the rest counts as one, as nobody reads how many there are
		}
		if err == nil && item.Type == "event" && found == nil {
			found, err = readEvent(in, item.Length, head, now)
		} else if err == nil {
			skipped++
			err = skip(in, item.Length)
		}
		if err != nil && found != nil {
			return found, skipped, nil
		}
		if err != nil {
			return nil, skipped, fmt.Errorf("item %.20q: %w", item.Type, err)
		}
	}
}

// readHeader returns io.EOF when nothing is left.
func readHeader(in *bufio.Reader, header any) error {
	for range maxBlank {
		line, err := readLine(in, maxHeader)
		if err != nil {
			return err
		}
		if len(line) > 0 { // SDKs differ in how many newlines they end with
			return json.Unmarshal(line, header, lenient)
		}
	}
	return errors.New("too many blank lines")
}

func readEvent(in *bufio.Reader, length *int64, head envelopeHeader, now time.Time) (*event.Event, error) {
	data, err := readContent(in, length)
	if err != nil {
		return nil, err
	}
	var p payload
	if err := json.Unmarshal(data, &p, lenient); err != nil {
		return nil, err
	}
	e, err := p.translate(head, now)
	if err != nil {
		return nil, err
	}
	return &e, nil
}

func readContent(in *bufio.Reader, length *int64) ([]byte, error) {
	if length == nil {
		return readLine(in, maxEvent)
	}
	if *length > maxEvent {
		return nil, ErrTooLong
	}
	if *length < 0 {
		return nil, errors.New("a length below 0")
	}
	// Not made at its full length at once: the length is only what the sender says.
	var data bytes.Buffer
	if _, err := io.CopyN(&data, in, *length); err != nil {
		return nil, cutOff(err)
	}
	return data.Bytes(), endLine(in)
}

func skip(in *bufio.Reader, length *int64) error {
	if length == nil {
		for {
			_, err := in.ReadSlice('\n')
			if err == io.EOF {
				return nil
			}
			if err != bufio.ErrBufferFull {
				return err
			}
		}
	}
	if *length < 0 {
		return errors.New("a length below 0")
	}
	if _, err := io.CopyN(io.Discard, in, *length); err != nil {
		return cutOff(err)
	}
	return endLine(in)
}

// endLine reads the newline after a content with a length. The last one can be left out.
func endLine(in *bufio.Reader) error {
	next, err := in.ReadByte()
	if err == io.EOF || err == nil && next == '\n' {
		return nil
	}
	if err != nil {
		return err
	}
	return errors.New("longer than its length says")
}

func cutOff(err error) error {
	if err == io.EOF {
		return io.ErrUnexpectedEOF
	}
	return err
}

// readLine returns a line without its newline, and io.EOF when nothing is left.
func readLine(in *bufio.Reader, limit int) ([]byte, error) {
	var line []byte
	for {
		part, err := in.ReadSlice('\n')
		if len(line)+len(part) > limit+1 {
			return nil, ErrTooLong
		}
		line = append(line, part...)
		if err == bufio.ErrBufferFull {
			continue
		}
		if err == io.EOF && len(line) > 0 {
			err = nil
		}
		return bytes.TrimSuffix(line, []byte("\n")), err
	}
}
