package inbox

import (
	"bufio"
	"bytes"
	"errors"
	"fmt"
	"io"

	"lensd/internal/event"
)

// A batch ends at whichever comes first. The bytes keep memory low when messages are large.
const (
	maxBatchMessages = 500
	maxBatchBytes    = 2 << 20
)

type lines struct {
	in     *bufio.Reader
	offset int64  // where the next line begins
	text   []byte // reused for each line
}

type line struct {
	text   []byte // without the newline, and never more than the limit; valid until the next line is read
	length int    // of the whole line
	ended  bool   // by a newline, not by the end of the file
}

func newLines(file io.ReadSeeker, offset int64) (*lines, error) {
	if _, err := file.Seek(offset, io.SeekStart); err != nil {
		return nil, err
	}
	return &lines{in: bufio.NewReaderSize(file, 64<<10), offset: offset}, nil
}

// next returns io.EOF after the last line. What is over the limit is passed over, not kept in memory.
func (l *lines) next() (line, error) {
	l.text = l.text[:0]
	length := 0
	for {
		part, err := l.in.ReadSlice('\n')
		l.offset += int64(len(part))
		text, ended := bytes.CutSuffix(part, []byte("\n"))
		length += len(text)
		l.text = append(l.text, text[:min(len(text), event.MaxLine-len(l.text))]...)
		if errors.Is(err, bufio.ErrBufferFull) {
			continue
		}
		if err == io.EOF && length > 0 {
			err = nil
		}
		return line{l.text, length, ended}, err
	}
}

type batch struct {
	events  []event.Event
	refused []error // one for each line that is not a message
	end     int64   // where the next batch begins
}

// nextBatch reads up to the limits. It returns io.EOF when the file has nothing more.
func (l *lines) nextBatch() (batch, error) {
	begin := l.offset
	var b batch
	for len(b.events)+len(b.refused) < maxBatchMessages && l.offset-begin < maxBatchBytes {
		line, err := l.next()
		if err == io.EOF {
			break
		}
		if err != nil {
			return batch{}, err
		}
		if line.length == 0 {
			continue // an SDK writes a newline before each message too
		}
		if e, err := parse(line); err != nil {
			b.refused = append(b.refused, err)
		} else {
			b.events = append(b.events, e)
		}
	}
	b.end = l.offset
	if b.end == begin {
		return batch{}, io.EOF
	}
	return b, nil
}

func parse(l line) (event.Event, error) {
	if l.length > event.MaxLine {
		return event.Event{}, fmt.Errorf("line: %d bytes, the limit is %d", l.length, event.MaxLine)
	}
	// Nobody writes to the file any more, so the rest will not come: the disk was full, or the writer
	// was killed. The SDK did not count this message as kept, even when only the newline is missing.
	if !l.ended {
		return event.Event{}, errors.New("line: cut off, the file ends before it does")
	}
	return event.Parse(l.text)
}
