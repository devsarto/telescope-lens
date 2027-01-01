package httpin

import (
	"context"
	"errors"
	"io"
	"sync"
	"time"
)

// room is for the requests that are being read and stored: each can hold its largest message in memory. One
// address gets only a part, so that a few slow connections from it do not stop the others.
type room struct {
	mutex sync.Mutex
	all   int
	by    map[string]int
	wait  time.Duration
}

const (
	maxOpen          = 32
	maxOpenByAddress = 8
)

// enter waits a while, holding almost no memory: a page can send many errors at the same moment.
func (r *room) enter(ctx context.Context, address string) bool {
	for end := time.Now().Add(r.wait); !r.tryEnter(address); {
		if ctx.Err() != nil || time.Now().After(end) {
			return false
		}
		time.Sleep(20 * time.Millisecond)
	}
	return true
}

func (r *room) tryEnter(address string) bool {
	r.mutex.Lock()
	defer r.mutex.Unlock()
	if r.all >= maxOpen || r.by[address] >= maxOpenByAddress {
		return false
	}
	r.all++
	r.by[address]++
	return true
}

func (r *room) leave(address string) {
	r.mutex.Lock()
	defer r.mutex.Unlock()
	r.all--
	if r.by[address]--; r.by[address] == 0 {
		delete(r.by, address)
	}
}

var errTooLarge = errors.New("the message is too large")

// limited fails when there is more than left, where io.LimitReader would make it look like the end.
type limited struct {
	from io.Reader
	left int64
}

func (l *limited) Read(p []byte) (int, error) {
	if l.left <= 0 {
		// At the limit exactly, the end can still follow.
		if n, err := l.from.Read(make([]byte, 1)); n == 0 {
			return 0, err
		}
		return 0, errTooLarge
	}
	n, err := l.from.Read(p[:min(int64(len(p)), l.left)])
	l.left -= int64(n)
	return n, err
}
