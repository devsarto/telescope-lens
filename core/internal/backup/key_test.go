package backup

import (
	"math/rand/v2"
	"net"
	"net/http"
	"testing"
	"time"
)

func (x *test) storedKey() string {
	x.Helper()
	set, err := x.read(x.Context(), x.store)
	if err != nil {
		return ""
	}
	return writeRecovery(set.Recovery)
}

// Two clicks on the button. Only the answer to the second one is seen, whatever the first one still does.
func TestTheKeyThatWasSeenIsStored(t *testing.T) {
	t.Parallel()
	x := setUpEmpty(t)
	x.Dialer = func(bool) *net.Dialer { return &net.Dialer{} }
	type answer struct {
		done WasSet
		err  error
	}
	send := func() answer {
		done, err := x.SetFromPage(t.Context(), placeOf(x.server))
		return answer{done, err}
	}
	check := func(when string, first, second answer) {
		t.Helper()
		if second.err != nil || second.done.Recovery == "" || second.done.Recovery != x.storedKey() {
			t.Errorf("%s: the second answer has %q %v, and %q is stored", when, second.done.Recovery, second.err, x.storedKey())
		}
		if first.done.Recovery == second.done.Recovery {
			t.Errorf("%s: both have one key", when)
		}
	}
	first := send()
	check("one after the other", first, send())

	// The second one is done before the first one has finished its try.
	var second answer
	x.server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
		if r.Method == "PUT" {
			x.server.SetBefore(nil)
			second = send()
		}
		return false
	})
	first = send()
	check("the second is faster", first, second)
	if first.err == nil {
		t.Error("the first one saved something after the second")
	}

	for range 40 {
		x.exec("DELETE FROM state")
		ended, before := make(chan answer), 0
		x.live.change(func() { before = x.live.forms })
		go func() { ended <- send() }()
		for begun := false; !begun; time.Sleep(10 * time.Microsecond) {
			x.live.change(func() { begun = x.live.forms > before })
		}
		time.Sleep(rand.N(6 * time.Millisecond))
		second = send()
		check("at the same time", <-ended, second)
	}

	// With a copy there, that one needs the key from before.
	key := x.storedKey()
	x.now()
	if done, err := x.SetFromPage(t.Context(), placeOf(x.server)); err != nil || done.Recovery != "" || x.storedKey() != key {
		t.Errorf("with a copy there: got %+v %v", done, err)
	}
}
