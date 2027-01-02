package metric

import (
	"database/sql/driver"
	"encoding/binary"
	"fmt"
	"math"

	"modernc.org/sqlite"
)

const (
	// timeSteps and stepRatio reach ten minutes. A percentile is right to less than one step.
	timeSteps = 96
	stepRatio = 1.15
)

// Times says how many runs took how long: in the first step those under a millisecond, in each other one those up to
// stepRatio times longer than in the step before, and in the last all that took longer.
type Times [timeSteps]uint32

func (t *Times) count(ms float64, runs int64) { t[stepOf(ms)] += uint32(runs) }

func (t *Times) add(more *Times) {
	for i, n := range more {
		t[i] += n
	}
}

func stepOf(ms float64) int {
	if !(ms >= 1) { // also for what is not a number
		return 0
	}
	return min(1+int(math.Log(ms)/math.Log(stepRatio)), timeSteps-1)
}

// beginOf is the shortest time of a step.
func beginOf(step int) float64 {
	if step == 0 {
		return 0
	}
	return math.Pow(stepRatio, float64(step-1))
}

// Percentile is the time that a share of the runs did not take longer than, such as 0.95. Inside its step it goes by
// the place among the runs there.
func (n Numbers) Percentile(share float64) float64 {
	var all float64
	for _, runs := range n.Times {
		all += float64(runs)
	}
	target, seen := share*all, 0.0
	for i, runs := range n.Times {
		if runs == 0 || seen+float64(runs) < target {
			seen += float64(runs)
			continue
		}
		low, high := beginOf(i), beginOf(i+1)
		if i == timeSteps-1 {
			high = max(n.MaxMs, low)
		}
		return min(low+(high-low)*(target-seen)/float64(runs), n.MaxMs)
	}
	return 0 // no runs, or they were counted before there were steps
}

// pack writes the steps that have runs: the number of the step, and how many.
func (t *Times) pack() []byte {
	packed := []byte{}
	for i, n := range t {
		if n > 0 {
			packed = binary.AppendUvarint(append(packed, byte(i)), uint64(n))
		}
	}
	return packed
}

// unpack leaves out the rest of what is damaged: the other numbers of the row are still right.
func (t *Times) unpack(packed []byte) {
	*t = Times{}
	for len(packed) > 1 {
		n, length := binary.Uvarint(packed[1:])
		if length <= 0 || int(packed[0]) >= timeSteps {
			return
		}
		t[packed[0]] = uint32(n)
		packed = packed[1+length:]
	}
}

// add_times puts two packed ones together inside a statement, so that no row is read before it is written.
func init() {
	sqlite.MustRegisterDeterministicScalarFunction("add_times", 2, func(_ *sqlite.FunctionContext, values []driver.Value) (driver.Value, error) {
		var sum, more Times
		for i, into := range []*Times{&sum, &more} {
			packed, ok := values[i].([]byte)
			if !ok && values[i] != nil {
				return nil, fmt.Errorf("add_times: got %T", values[i])
			}
			into.unpack(packed)
		}
		sum.add(&more)
		return sum.pack(), nil
	})
}
