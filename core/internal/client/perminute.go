package client

import (
	"sync"
	"time"
)

// maxNames keeps a flood from very many addresses out of memory. A name over it is not counted and may go on:
// refusing it would let made-up addresses shut out everybody.
const maxNames = 100_000

// PerMinute counts for each name how often it came in this minute. It begins anew each minute, so around
// that moment twice the limit can pass in a short time: that is fine for what it protects.
type PerMinute struct {
	Limit int
	mutex sync.Mutex
	began time.Time
	names map[string]int
}

func NewPerMinute(limit int) *PerMinute {
	return &PerMinute{Limit: limit, names: map[string]int{}}
}

// Take counts name and returns 0 when it may go on. Otherwise it returns how long to wait.
func (p *PerMinute) Take(name string, now time.Time) (wait time.Duration) {
	p.mutex.Lock()
	defer p.mutex.Unlock()
	if wait = p.wait(name, now); wait > 0 {
		return wait
	}
	if _, known := p.names[name]; known || len(p.names) < maxNames {
		p.names[name]++
	}
	return 0
}

// Look is Take without counting.
func (p *PerMinute) Look(name string, now time.Time) (wait time.Duration) {
	p.mutex.Lock()
	defer p.mutex.Unlock()
	return p.wait(name, now)
}

func (p *PerMinute) wait(name string, now time.Time) time.Duration {
	if now.Sub(p.began) >= time.Minute {
		p.began, p.names = now, map[string]int{}
	}
	if p.names[name] < p.Limit {
		return 0
	}
	return p.began.Add(time.Minute).Sub(now)
}
