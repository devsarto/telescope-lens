package clock

import (
	"errors"
	"time"
	_ "time/tzdata"
)

// Layout is how the hour is written, such as 09:00.
const Layout = "15:04"

// Last is the newest hour that has come.
func Last(hour, zone string, now time.Time) (time.Time, error) {
	return at(hour, zone, now, func(t time.Time) bool { return !t.After(now) }, -1)
}

// Next is the first one after now.
func Next(hour, zone string, now time.Time) (time.Time, error) {
	return at(hour, zone, now, func(t time.Time) bool { return t.After(now) }, 1)
}

// at looks at the day of now, and then at those before or after it.
func at(hour, zone string, now time.Time, ok func(time.Time) bool, step int) (time.Time, error) {
	clock, wrong := time.Parse(Layout, hour)
	place, err := time.LoadLocation(zone)
	if err := errors.Join(wrong, err); err != nil {
		return time.Time{}, err
	}
	year, month, day := now.In(place).Date()
	for ; ; day += step {
		if t := time.Date(year, month, day, clock.Hour(), clock.Minute(), 0, 0, place); ok(t) {
			return t, nil
		}
	}
}
