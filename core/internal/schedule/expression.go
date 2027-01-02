package schedule

import (
	"strconv"
	"strings"
	"time"
	_ "time/tzdata" // for a server that has none of its own
)

// expression is a cron expression of five fields, each as the set of its values: bit 5 for 5.
type expression struct {
	minute, hour, day, month, weekday uint64
	// When neither says "any", a day needs to be in only one of the two.
	eachDay, eachWeekday bool
}

var (
	months   = []string{"", "jan", "feb", "mar", "apr", "may", "jun", "jul", "aug", "sep", "oct", "nov", "dec"}
	weekdays = []string{"sun", "mon", "tue", "wed", "thu", "fri", "sat"}
)

// parse reads what Laravel's own methods make, and what most people write. It refuses the rest, such as L, W and #.
func parse(text string) (e expression, ok bool) {
	fields := strings.Fields(strings.ToLower(text))
	if len(fields) != 5 {
		return e, false
	}
	e.eachDay, e.eachWeekday = strings.HasPrefix(fields[2], "*"), strings.HasPrefix(fields[4], "*")
	for n, f := range []struct {
		into      *uint64
		low, high int
		names     []string
	}{{&e.minute, 0, 59, nil}, {&e.hour, 0, 23, nil}, {&e.day, 1, 31, nil}, {&e.month, 1, 12, months}, {&e.weekday, 0, 7, weekdays}} {
		if *f.into, ok = parseField(strings.ReplaceAll(fields[n], "?", "*"), f.low, f.high, f.names); !ok {
			return e, false
		}
	}
	e.weekday |= e.weekday >> 7 // 7 is Sunday too
	return e, true
}

func parseField(text string, low, high int, names []string) (set uint64, ok bool) {
	for part := range strings.SplitSeq(text, ",") {
		values, stepText, hasStep := strings.Cut(part, "/")
		first, last, step := low, high, 1
		if values != "*" {
			from, to, isRange := strings.Cut(values, "-")
			if first, ok = parseValue(from, names); !ok {
				return 0, false
			}
			switch {
			case isRange:
				if last, ok = parseValue(to, names); !ok {
					return 0, false
				}
			case !hasStep:
				last = first
			}
		}
		if hasStep {
			n, err := strconv.Atoi(stepText)
			if err != nil || n < 1 {
				return 0, false
			}
			step = n
		}
		if first < low || last > high || first > last {
			return 0, false
		}
		for v := first; v <= last; v += step {
			set |= 1 << v
		}
	}
	return set, true
}

func parseValue(text string, names []string) (int, bool) {
	for n, name := range names {
		if name != "" && text == name {
			return n, true
		}
	}
	n, err := strconv.Atoi(text)
	return n, err == nil
}

func has(set uint64, value int) bool { return set>>value&1 == 1 }

func (e expression) isOn(day time.Time) bool {
	if !has(e.month, int(day.Month())) {
		return false
	}
	inMonth, inWeek := has(e.day, day.Day()), has(e.weekday, int(day.Weekday()))
	if e.eachDay || e.eachWeekday {
		return inMonth && inWeek
	}
	return inMonth || inWeek
}

// lastDue is the last time up to now that a task had to start, and not ok when nobody can tell or that is over a year ago.
func lastDue(text, zone string, now time.Time) (due time.Time, ok bool) {
	e, ok := parse(text)
	if !ok {
		return due, false
	}
	place, err := time.LoadLocation(zone)
	if err != nil {
		return due, false
	}
	now = now.In(place)
	for ago := range 366 {
		day := time.Date(now.Year(), now.Month(), now.Day()-ago, 0, 0, 0, 0, place)
		if !e.isOn(day) {
			continue
		}
		for minute := 24*60 - 1; minute >= 0; minute-- {
			if !has(e.hour, minute/60) || !has(e.minute, minute%60) {
				continue
			}
			at := time.Date(day.Year(), day.Month(), day.Day(), minute/60, minute%60, 0, 0, place)
			if at.Hour() != minute/60 || at.After(now) { // a time that the clock skipped that night
				continue
			}
			return at, true
		}
	}
	return due, false
}
