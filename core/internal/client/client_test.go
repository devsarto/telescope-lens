package client

import (
	"fmt"
	"net/http/httptest"
	"testing"
	"time"
)

func TestAddress(t *testing.T) {
	for _, test := range []struct {
		from      string
		forwarded []string
		want      string
	}{
		{"203.0.113.5:1", nil, "203.0.113.5"},
		{"203.0.113.5:1", []string{"6.6.6.6"}, "203.0.113.5"}, // not from a proxy of the user
		{"127.0.0.1:1", nil, "127.0.0.1"},
		{"127.0.0.1:1", []string{"198.51.100.7"}, "198.51.100.7"},
		{"10.0.0.2:1", []string{"6.6.6.6, 198.51.100.7"}, "198.51.100.7"},
		{"127.0.0.1:1", []string{"6.6.6.6", "7.7.7.7,198.51.100.7"}, "198.51.100.7"},
		{"127.0.0.1:1", []string{"198.51.100.7, nonsense"}, "127.0.0.1"},
		{"127.0.0.1:1", []string{""}, "127.0.0.1"},
		{"[::1]:1", []string{"2001:db8:1:2:3:4:5:6"}, "2001:db8:1:2::/64"},
		{"[2001:db8:1:2:9::1]:1", nil, "2001:db8:1:2::/64"},
		{"[::ffff:203.0.113.5]:1", nil, "203.0.113.5"},
		{"127.0.0.1:1", []string{"::ffff:203.0.113.5"}, "203.0.113.5"},
	} {
		r := httptest.NewRequest("POST", "/", nil)
		r.RemoteAddr = test.from
		for _, line := range test.forwarded {
			r.Header.Add("X-Forwarded-For", line)
		}
		if got := Address(r); got != test.want {
			t.Errorf("%s %q: got %s, want %s", test.from, test.forwarded, got, test.want)
		}
	}
}

func TestPerMinute(t *testing.T) {
	now := time.Now()
	p := NewPerMinute(2)
	p.Take("a", now)
	p.Take("a", now)
	if wait := p.Take("a", now.Add(20*time.Second)); wait != 40*time.Second {
		t.Errorf("waits %v", wait)
	}
	next := now.Add(time.Minute)
	if p.Take("b", now) != 0 || p.Take("a", next) != 0 {
		t.Error("refused")
	}
	for n := range maxNames {
		p.Take(fmt.Sprint(n), next)
	}
	// Full: a new name may go on and is not kept, and a known one keeps its limit.
	for range 3 {
		if p.Take("new", next) != 0 {
			t.Error("a new name was refused")
		}
	}
	if p.Take("a", next) != 0 || p.Take("a", next) == 0 || p.Look("a", next) == 0 || p.Look("b", next) != 0 || len(p.names) != maxNames {
		t.Errorf("%d names", len(p.names))
	}
}
