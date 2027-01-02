package metric

import (
	"math"
	"math/rand/v2"
	"slices"
	"testing"

	"lensd/internal/event"
)

// plain leaves the two out that have tests of their own here.
func plain(list []Named) []Named {
	list = slices.Clone(list)
	for i := range list {
		list[i].Queries, list[i].Times = 0, Times{}
	}
	return list
}

func TestPercentilesAreCloseToTheRealOnes(t *testing.T) {
	random := rand.New(rand.NewPCG(1, 2))
	for name, next := range map[string]func() float64{
		"most are fast":  func() float64 { return math.Exp(random.NormFloat64()*0.8 + 4) },
		"two groups":     func() float64 { return []float64{20, 20, 900}[random.IntN(3)] * (1 + random.Float64()) },
		"up to a minute": func() float64 { return 1 + random.Float64()*60_000 },
	} {
		var n Numbers
		var all []float64
		for range 20_000 {
			ms := next()
			all = append(all, ms)
			one := Numbers{Count: 1, MaxMs: ms}
			one.Times.count(ms, 1)
			n.Add(one)
		}
		slices.Sort(all)
		for _, share := range []float64{0.5, 0.75, 0.95, 0.99} {
			real, got := all[int(share*float64(len(all)))], n.Percentile(share)
			if math.Abs(got-real)/real > 0.05 {
				t.Errorf("%s: %v of the runs: got %.1f ms, want %.1f", name, share, got, real)
			}
		}
	}
}

func TestPercentilesAtTheEnds(t *testing.T) {
	if got := (Numbers{Count: 3, MaxMs: 5}).Percentile(0.95); got != 0 { // counted before there were steps
		t.Errorf("without steps: got %v", got)
	}
	for _, ms := range []float64{0, 0.2, 1, 7, 599_000, 9_000_000, math.NaN()} {
		n := Numbers{Count: 1, MaxMs: ms}
		n.Times.count(ms, 1)
		if got := n.Percentile(0.99); got > ms || got < ms/stepRatio-1 && ms < 600_000 {
			t.Errorf("one run of %v ms: got %v", ms, got)
		}
	}
}

func TestPackedTimesComeBack(t *testing.T) {
	var want, got Times
	want[0], want[40], want[timeSteps-1] = 3, 1_000_000, 1
	got.unpack(want.pack())
	if got != want {
		t.Errorf("got %v", got)
	}
	got.unpack([]byte{200, 1, 0xff}) // damaged
	if got != (Times{}) {
		t.Errorf("damaged: got %v", got)
	}
}

// What is stored in several batches, and then added to a day, is the same as at once.
func TestTimesAndQueriesAddUp(t *testing.T) {
	m, _ := setUp(t)
	one, two := run(event.Request, "GET /", 0, 10, event.OK), run(event.Request, "GET /", hour, 1000, event.OK)
	one.Queries = []event.Query{{SQL: "select 1", N: 4, Ms: 8}}
	process(t, m, one)
	process(t, m, one, two)
	check := func(when string) {
		t.Helper()
		names, err := m.Names(t.Context(), "request", noon.Add(-12*3600e9), noon.Add(2*3600e9), ByTotal, 1)
		if err != nil || len(names.List) != 1 {
			t.Fatal(names, err)
		}
		n := names.List[0]
		if n.Queries != 8 || n.Percentile(0.5) > 12 || n.Percentile(0.99) < 800 {
			t.Errorf("%s: got %d queries, %.0f and %.0f ms", when, n.Queries, n.Percentile(0.5), n.Percentile(0.99))
		}
	}
	check("as hours")
	for {
		some, err := m.HoursToDays(t.Context(), noon.Add(40*24*3600e9))
		if err != nil {
			t.Fatal(err)
		}
		if !some {
			break
		}
	}
	check("as a day")
}
