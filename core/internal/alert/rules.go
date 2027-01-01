package alert

import (
	"context"
	"database/sql"
	_ "embed"
	"errors"
	"fmt"
	"slices"
	"strings"
	"time"
	_ "time/tzdata" // for a server without time zones of its own
	"unicode"
)

// Rules are what one connection hears of, and when. The zero value is all of it, at any time.
type Rules struct {
	News         News       `json:"news,omitzero"`
	Environments []string   `json:"environments,omitempty"` // such as production; empty: all
	Quiet        QuietHours `json:"quiet,omitzero"`
	Summary      string     `json:"summary,omitzero"` // when the daily summary comes, such as 09:00; empty: none comes
	Zone         string     `json:"zone,omitzero"`    // of the quiet hours and the summary, one of Zones; empty without them
}

// News is which issues are told.
type News string

const (
	AllNews  News = ""
	NewOnly  News = "new"
	BackOnly News = "back"
)

// QuietHours are from one time of the day to another, by the clock on the wall. They can go over midnight. What
// happens in them waits.
type QuietHours struct {
	From string `json:"from,omitzero"` // such as 22:00; empty: there are none
	To   string `json:"to,omitzero"`
}

// storedRules are beside the connection and not in it, so that new rules say nothing about how sending went, and are
// stored without its secrets.
type storedRules struct {
	Rules
	Changed int64 `json:"changed"` // unix milliseconds; what waits gets a whole day from then on
	lost    bool  // the row cannot be read
}

//go:embed zones.txt
var zoneNames string

// Zones are the time zones that can be chosen: those of zone.tab in the IANA time zone database, and UTC.
func Zones() []string { return strings.Fields(zoneNames) }

const (
	maxEnvironments = 20
	maxEnvironment  = 100 // bytes, as in the message format
	clockLayout     = "15:04"
)

// SetRules changes only what a connection hears of and when. What waits already is still sent, outside of the quiet
// hours that are set now.
func (a *Alerts) SetRules(ctx context.Context, id string, rules Rules) error {
	return inTransaction(ctx, a.db, func(tx *sql.Tx) error {
		c, err := readConnection(ctx, tx, id)
		if err != nil {
			return err
		}
		if kind, err := a.kindOf(c); err == nil && kind.MakesTasks() { // it hears of nothing
			return ErrNoConnection
		}
		if rules, err = rules.checked(); err != nil {
			return &WrongError{Err: err}
		}
		if secrets, err := a.secrets(c); err == nil && rules.repeat(secrets) { // these would be shown
			return &WrongError{Hide: rules.Environments, Err: errors.New("an environment has the text of a secret in it, and everybody who can log in would see it there")}
		}
		now := time.Now()
		if err := a.changeTally(ctx, tx, id, c.rules.Rules, rules, now); err != nil {
			return err
		}
		return storeRules(ctx, tx, id, storedRules{Rules: rules, Changed: now.UnixMilli()})
	})
}

// checked are the rules as they are stored, or what is wrong with them.
func (r Rules) checked() (Rules, error) {
	if !slices.Contains([]News{AllNews, NewOnly, BackOnly}, r.News) {
		return r, errors.New("choose which issues it hears of")
	}
	var environments []string
	for _, name := range r.Environments {
		name = strings.TrimSpace(name)
		same := func(other string) bool { return strings.EqualFold(name, other) }
		switch {
		case name == "" || slices.ContainsFunc(environments, same):
			continue
		case len(name) > maxEnvironment:
			return r, errors.New("the name of an environment is too long")
		case strings.Contains(name, "://"): // put in the wrong place, and everybody would see it
			return r, errors.New("an environment is a name such as production, and not an address")
		case strings.ContainsFunc(name, func(r rune) bool { return !unicode.IsPrint(r) }):
			return r, errors.New("the name of an environment has a character that cannot be shown")
		}
		environments = append(environments, name)
	}
	if len(environments) > maxEnvironments {
		return r, fmt.Errorf("these are more than %d environments", maxEnvironments)
	}
	r.Environments = environments
	var wrongQuiet, wrongSummary error
	if r.Quiet != (QuietHours{}) {
		r.Quiet, wrongQuiet = r.Quiet.checked()
	}
	if r.Summary != "" {
		var at time.Time
		at, wrongSummary = time.Parse(clockLayout, r.Summary)
		r.Summary = at.Format(clockLayout)
	}
	switch {
	case wrongQuiet != nil:
		return r, wrongQuiet
	case wrongSummary != nil:
		return r, errors.New("the time of the daily summary must be from 00:00 to 23:59")
	case r.Quiet == (QuietHours{}) && r.Summary == "":
		r.Zone = ""
		return r, nil
	case r.Zone == "":
		return r, errors.New("choose the time zone")
	case !slices.Contains(Zones(), r.Zone):
		return r, errors.New("this time zone is not known")
	}
	return r, nil
}

func (q QuietHours) checked() (QuietHours, error) {
	from, wrongFrom := time.Parse(clockLayout, q.From)
	to, wrongTo := time.Parse(clockLayout, q.To)
	switch {
	case q.From == "" || q.To == "":
		return q, errors.New("quiet hours need both times: when they begin and when they end. Leave both empty for none")
	case wrongFrom != nil || wrongTo != nil:
		return q, errors.New("the times of the quiet hours must be from 00:00 to 23:59")
	case from.Equal(to):
		return q, errors.New("the quiet hours begin and end at the same time")
	}
	return QuietHours{From: from.Format(clockLayout), To: to.Format(clockLayout)}, nil
}

// heard is an issue as it is told, with an environment that was chosen, or false when it is not told.
func (r Rules) heard(i Issue) (Issue, bool) {
	if r.News == NewOnly && i.CameBack || r.News == BackOnly && !i.CameBack {
		return i, false
	}
	if len(r.Environments) > 0 {
		at, ok := r.chosenOf(append([]Seen{{i.Environment, i.Release}}, i.AlsoIn...))
		if !ok {
			return i, false
		}
		i.Environment, i.Release = at.Environment, at.Release
		i.Reached = len(i.Before) > 0 && !slices.ContainsFunc(i.Before, r.chose)
	}
	return i, i.Reached || len(i.Before) == 0
}

// chose is true for an error that does not say its environment: nobody would know that it was left out.
func (r Rules) chose(environment string) bool {
	return environment == "" || slices.ContainsFunc(r.Environments, func(one string) bool { return strings.EqualFold(one, environment) })
}

// chosenOf is the first that was chosen. One with a name says more, so it comes before one without.
func (r Rules) chosenOf(all []Seen) (at Seen, ok bool) {
	for _, one := range all {
		if r.chose(one.Environment) && (!ok || at.Environment == "") {
			at, ok = one, true
		}
	}
	return at, ok
}

func (r Rules) repeat(secrets map[string]string) bool {
	return slices.ContainsFunc(r.Environments, func(name string) bool {
		for _, secret := range secrets {
			if Repeats(name, secret) {
				return true
			}
		}
		return false
	})
}

// Sentence says it for people.
func (r Rules) Sentence() string {
	text := "It hears of " + map[News]string{AllNews: "new issues and of those that came back", NewOnly: "new issues only",
		BackOnly: "issues that came back only"}[r.News]
	if len(r.Environments) > 0 {
		text += ", in the environment " + strings.Join(r.Environments, " or ") + " or an unknown one"
	}
	if r.Quiet == (QuietHours{}) {
		text += ", at any time."
	} else {
		text += fmt.Sprintf(", but not from %s to %s (%s): what happens then comes as one message afterwards.", r.Quiet.From, r.Quiet.To, r.Zone)
	}
	if at, err := time.Parse(clockLayout, r.Summary); err == nil {
		if r.quietTime().covers(minuteOf(at)) {
			text += fmt.Sprintf(" A summary comes each day at %s, when the quiet hours end.", r.Quiet.To)
		} else {
			text += fmt.Sprintf(" A summary comes each day at %s (%s).", r.Summary, r.Zone)
		}
	}
	return text
}

// quietTime is QuietHours to count with.
type quietTime struct {
	from, to int            // minutes of the day
	zone     *time.Location // nil: there are no quiet hours
}

func (r Rules) quietTime() quietTime {
	if r.Quiet == (QuietHours{}) {
		return quietTime{}
	}
	from, wrongFrom := time.Parse(clockLayout, r.Quiet.From)
	to, wrongTo := time.Parse(clockLayout, r.Quiet.To)
	zone, wrongZone := time.LoadLocation(r.Zone)
	if errors.Join(wrongFrom, wrongTo, wrongZone) != nil {
		return quietTime{}
	}
	return quietTime{from: minuteOf(from), to: minuteOf(to), zone: zone}
}

func minuteOf(t time.Time) int { return t.Hour()*60 + t.Minute() }

// at looks at the clock on the wall only. So nothing is special in a night when that is changed.
func (q quietTime) at(t time.Time) bool {
	return q.zone != nil && q.covers(minuteOf(t.In(q.zone)))
}

// covers takes a minute of the day.
func (q quietTime) covers(minute int) bool {
	switch {
	case q.zone == nil:
		return false
	case q.from < q.to:
		return q.from <= minute && minute < q.to
	}
	return q.from <= minute || minute < q.to
}

// end is when the quiet hours are over that are on now; zero when they are not on.
func (q quietTime) end(now time.Time) time.Time {
	if !q.at(now) {
		return time.Time{}
	}
	end := now.Truncate(time.Minute).In(q.zone)
	for q.at(end) {
		end = end.Add(time.Minute)
	}
	return end
}

// before goes back from now until so much time has passed outside of the quiet hours.
func (q quietTime) before(now time.Time, passed time.Duration) time.Time {
	if q.zone == nil {
		return now.Add(-passed)
	}
	for passed > 0 {
		if now = now.Add(-time.Minute); !q.at(now) {
			passed -= time.Minute
		}
	}
	return now
}
