package httpin

import (
	"context"
	"errors"
	"io"
	"sync"
	"time"
)

// maxNames keeps a flood from very many addresses out of memory.
const maxNames = 100_000

// perMinute counts for each name how often it came in this minute. It begins anew each minute, so around
// that moment twice the limit can pass in a short time: that is fine for what it protects.
type perMinute struct {
	limit int
	mutex sync.Mutex
	began time.Time
	names map[string]int
}

func newPerMinute(limit int) *perMinute {
	return &perMinute{limit: limit, names: map[string]int{}}
}

// take returns 0 when name may go on, and otherwise how long it has to wait.
func (p *perMinute) take(name string, now time.Time) (wait time.Duration) {
	p.mutex.Lock()
	defer p.mutex.Unlock()
	if now.Sub(p.began) >= time.Minute {
		p.began, p.names = now, map[string]int{}
	}
	n, known := p.names[name]
	if n >= p.limit || !known && len(p.names) >= maxNames {
		return p.began.Add(time.Minute).Sub(now)
	}
	p.names[name] = n + 1
	return 0
}

// room is for the requests that are being read and stored: each can hold its largest message in memory. One
// address gets only a part, so that a few slow connections from it do not stop the others.
type room struct {
	mutex sync.Mutex
	all   int
	by    map[string]int
}

const (
	maxOpen          = 32
	maxOpenByAddress = 8
	waitForRoom      = 5 * time.Second
)

// enter waits a while, holding almost no memory: a page can send many errors at the same moment.
func (r *room) enter(ctx context.Context, address string) bool {
	for end := time.Now().Add(waitForRoom); !r.tryEnter(address); {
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
