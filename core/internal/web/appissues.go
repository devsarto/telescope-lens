package web

import (
	"cmp"
	"context"
	"encoding/json/v2"
	"errors"
	"io"
	"maps"
	"math"
	"net/http"
	"slices"
	"strconv"
	"strings"
	"time"

	"lensd/internal/event"
	"lensd/internal/issue"
	"lensd/internal/metric"
)

const (
	trendHours  = 24
	trendDays   = 14
	maxLoudest  = 5
	maxRecent   = 20 // occurrences on the page of an issue
	maxBulk     = 200
	maxTagShown = 8 // values of each tag
)

func (w *Web) addIssueAnswers(routes *http.ServeMux) {
	const one = apiPath + "/issues/{id}"
	routes.HandleFunc("GET "+apiPath+"/issues", w.answer(w.answerIssues))
	routes.HandleFunc("GET "+apiPath+"/issues/overview", w.answer(w.answerIssueOverview))
	routes.HandleFunc("GET "+one, w.answer(w.answerIssue))
	routes.HandleFunc("POST "+apiPath+"/issues/bulk", w.answer(w.changeIssues))
	routes.HandleFunc("POST "+one+"/status", w.answer(w.changeStatus))
	routes.HandleFunc("POST "+one+"/assign", w.answer(w.assignIssue))
	routes.HandleFunc("POST "+one+"/snooze", w.answer(w.snoozeIssue))
	routes.HandleFunc("POST "+one+"/comments", w.answer(w.commentIssue))
	routes.HandleFunc("DELETE "+one, w.answer(w.deleteIssue))
}

// statuses are the names that the page has for them.
var statuses = map[issue.Status]string{issue.Open: "unresolved", issue.Resolved: "resolved", issue.Ignored: "ignored"}

func statusOf(name string) issue.Status {
	for status, known := range statuses {
		if known == name {
			return status
		}
	}
	return ""
}

type issueAnswer struct {
	ID           int64         `json:"id"`
	Status       string        `json:"status"`
	Environment  string        `json:"environment"`
	App          string        `json:"app"`
	Type         event.Kind    `json:"type"`
	Level        string        `json:"level"`
	Handled      bool          `json:"handled"`
	Assignee     *string       `json:"assignee"`
	Snoozed      *snoozeAnswer `json:"snoozed"`
	NextRelease  bool          `json:"resolve_in_next_release"`
	Class        string        `json:"exception_class"`
	ShortClass   string        `json:"short_class"`
	Message      string        `json:"message"`
	File         string        `json:"file"`
	Line         *int          `json:"line"`
	Culprit      *string       `json:"culprit"`
	Occurrences  int64         `json:"occurrences"`
	Users        int64         `json:"users_affected"`
	FirstSeen    *string       `json:"first_seen_at"`
	LastSeen     *string       `json:"last_seen_at"`
	FirstRelease *string       `json:"first_release"`
	LastRelease  *string       `json:"last_release"`
	ResolvedAt   *string       `json:"resolved_at"`
	ResolvedBy   *string       `json:"resolved_by"`
	ResolvedIn   *string       `json:"resolved_in_release"`
	RegressedAt  *string       `json:"regressed_at"`
	Regressions  int64         `json:"regressions"`
	IsNew        bool          `json:"is_new"`
	IsRegression bool          `json:"is_regression"`
	LastBatch    *string       `json:"last_batch_id"`
	LastEntry    *string       `json:"last_entry_uuid"`
	HasAnalysis  bool          `json:"has_analysis"`
	Trend        []int64       `json:"trend,omitempty"`
}

type snoozeAnswer struct {
	Until       *string `json:"until"`
	Occurrences *int64  `json:"occurrences"`
	Users       *int64  `json:"users"`
}

func newIssueAnswer(i issue.Issue) issueAnswer {
	file, line := i.Place, 0
	if name, number, ok := cutLast(i.Place, ":"); ok {
		if n, err := strconv.Atoi(number); err == nil {
			file, line = name, n
		}
	}
	a := issueAnswer{ID: i.ID, Status: statuses[i.Status], Environment: i.Environment, Type: i.Source, Level: i.Level, Handled: i.Handled,
		Assignee: orNil(i.Assignee), NextRelease: i.NextRelease, Class: i.Class, ShortClass: shortClass(i.Class), Message: i.Message,
		File: file, Line: orNil(line), Culprit: orNil(i.Culprit), Occurrences: i.Count, Users: i.Users,
		FirstSeen: isoTime(i.FirstSeen), LastSeen: isoTime(i.LastSeen), FirstRelease: orNil(i.FirstRelease), LastRelease: orNil(i.LastRelease),
		ResolvedAt: isoTime(i.ResolvedAt), ResolvedBy: orNil(i.ResolvedBy), ResolvedIn: orNil(i.ResolvedIn), Regressions: i.Regressions,
		IsNew: i.Status == issue.Open && time.Since(i.FirstSeen) < 24*time.Hour, IsRegression: i.Status == issue.Open && i.Regressed}
	if a.IsRegression {
		a.RegressedAt = isoTime(i.RegressedAt)
	}
	if i.Snooze != (issue.Snooze{}) {
		a.Snoozed = &snoozeAnswer{Occurrences: orNil(i.Snooze.Count), Users: orNil(i.Snooze.Users)}
		if i.Snooze.Until > 0 {
			a.Snoozed.Until = isoTime(time.UnixMilli(i.Snooze.Until))
		}
	}
	return a
}

func cutLast(text, mark string) (before, after string, found bool) {
	i := strings.LastIndex(text, mark)
	if i < 0 {
		return text, "", false
	}
	return text[:i], text[i+len(mark):], true
}

func filterOf(r *http.Request) issue.Filter {
	q := r.URL.Query()
	return issue.Filter{Status: statusOf(q.Get("status")), Words: q.Get("q"), Environment: q.Get("environment"), Level: q.Get("level"),
		Source: q.Get("type"), Assignee: q.Get("assignee"), Handled: q.Get("handled"), Tag: q.Get("tag")}
}

// trends are how often each issue happened in each of the last trendHours hours, the oldest first.
func (w *Web) trends(ctx context.Context, now time.Time) (map[int64][]int64, error) {
	from := now.UTC().Truncate(time.Hour).Add(-(trendHours - 1) * time.Hour)
	trends := map[int64][]int64{}
	err := w.metrics.Each(ctx, metric.Issue, from, now.Add(time.Hour), func(at metric.At) {
		id, err := strconv.ParseInt(at.Name, 10, 64)
		place := int(at.Began.Sub(from) / time.Hour)
		if err != nil || place < 0 || place >= trendHours { // the rest of an hour with too many issues, or a clock that is ahead
			return
		}
		if trends[id] == nil {
			trends[id] = make([]int64, trendHours)
		}
		trends[id][place] += at.Count
	})
	return trends, err
}

func trendOf(trends map[int64][]int64, id int64) []int64 {
	if trends[id] == nil {
		return make([]int64, trendHours)
	}
	return trends[id]
}

// facets are the filters that say how many issues each of their values would show, with the column each goes by.
var facets = map[string]string{"level": "level", "type": "source", "environment": "environment", "assignee": "assignee"}

func (w *Web) answerIssues(r *http.Request, _ visitor) (any, error) {
	ctx, f := r.Context(), filterOf(r)
	page, perPage := wholeOf(r, "page", 1, 1, 100_000), wholeOf(r, "per_page", 25, 1, 100)
	list, all, err := w.issues.Page(ctx, f, issue.Sort(r.URL.Query().Get("sort")), (page-1)*perPage, perPage)
	if err != nil {
		return nil, err
	}
	trends, err := w.trends(ctx, time.Now())
	if err != nil {
		return nil, err
	}
	issues := make([]issueAnswer, len(list))
	for i, one := range list {
		issues[i] = newIssueAnswer(one)
		issues[i].Trend = trendOf(trends, one.ID)
	}
	byStatus, err := w.issues.CountBy(ctx, f, "status")
	if err != nil {
		return nil, err
	}
	counts := map[string]int64{}
	for status, name := range statuses {
		counts[name] = byStatus[string(status)]
	}
	counted := map[string]map[string]int64{"app": {}}
	for name, column := range facets {
		if counted[name], err = w.issues.CountBy(ctx, f, column); err != nil {
			return nil, err
		}
	}
	nobody := counted["assignee"]
	if n := nobody[""]; n > 0 {
		nobody[issue.None] = n
	}
	delete(nobody, "")
	environments, err := w.issues.CountBy(ctx, issue.Filter{}, "environment")
	if err != nil {
		return nil, err
	}
	people, err := w.issues.CountBy(ctx, issue.Filter{}, "assignee")
	if err != nil {
		return nil, err
	}
	delete(people, "")
	inbox := "" // where nothing arrives, for somebody who has not connected an application yet
	if len(list) == 0 {
		_, receives, err := w.traces.Last(ctx)
		if err != nil {
			return nil, err
		}
		if !receives {
			inbox = w.settings.Inbox
		}
	}
	return map[string]any{"issues": issues, "inbox": orNil(inbox), "total": all, "page": page, "per_page": perPage, "has_more": page*perPage < all, "counts": counts,
		"environments": slices.Sorted(maps.Keys(environments)), "apps": []string{}, "assignees": slices.Sorted(maps.Keys(people)), "facets": counted}, nil
}

func (w *Web) answerIssueOverview(r *http.Request, _ visitor) (any, error) {
	ctx, f, now := r.Context(), filterOf(r), time.Now()
	f.Status = ""
	trends, err := w.trends(ctx, now)
	if err != nil {
		return nil, err
	}
	ids, err := w.issues.IDs(ctx, f)
	if err != nil {
		return nil, err
	}
	type loud struct{ id, times int64 }
	var list []loud
	var all int64
	for id, hours := range trends {
		if ids[id] {
			one := loud{id: id}
			for _, n := range hours {
				one.times += n
			}
			all += one.times
			list = append(list, one)
		}
	}
	slices.SortFunc(list, func(a, b loud) int { return cmp.Or(cmp.Compare(b.times, a.times), cmp.Compare(b.id, a.id)) })
	loudest := []map[string]any{}
	for _, l := range list[:min(maxLoudest, len(list))] {
		one, err := w.issues.Get(ctx, l.id)
		if err != nil {
			return nil, err
		}
		loudest = append(loudest, map[string]any{"id": one.ID, "short_class": shortClass(one.Class), "message": shorten(one.Message), "level": one.Level,
			"status": statuses[one.Status], "culprit": one.Culprit, "environment": one.Environment, "events_24h": l.times})
	}
	isNew, cameBack, err := w.issues.News(ctx, f, now.Add(-24*time.Hour))
	if err != nil {
		return nil, err
	}
	open := f
	open.Status = issue.Open
	levels, err := w.issues.CountBy(ctx, open, "level")
	if err != nil {
		return nil, err
	}
	byStatus, err := w.issues.CountBy(ctx, f, "status")
	return map[string]any{"events_24h": all, "new_24h": isNew, "regressed_24h": cameBack, "unresolved": byStatus[string(issue.Open)],
		"by_level": levels, "loudest": loudest}, err
}

type issueDetail struct {
	issueAnswer
	Tags        map[string][]tagAnswer `json:"tags"`
	Repository  any                    `json:"repository"`
	ExternalURL *string                `json:"external_url"`
	Sample      *sampleAnswer          `json:"sample"`
	Analysis    *string                `json:"ai_analysis"`
	AnalysedAt  *string                `json:"ai_analysed_at"`
	Hourly      []int64                `json:"hourly"`
	HourlyFrom  *string                `json:"hourly_from"`
	Daily       []dayAnswer            `json:"daily"`
	Events      []occurrenceAnswer     `json:"events"`
	Trackers    []trackerAnswer        `json:"trackers"`
	Tickets     []ticketAnswer         `json:"more_tickets"` // beside the newest, which is ExternalURL
	TicketNotes []string               `json:"ticket_notes"` // where it is not known, or no task was made
	Related     *relatedAnswer         `json:"related"`
	Activity    []entryAnswer          `json:"activity"`
	Merged      []foldAnswer           `json:"merged"`
}

type tagAnswer struct {
	Value string `json:"value"`
	Times int    `json:"times"`
	Share int    `json:"share"`
}

type dayAnswer struct {
	Date  string `json:"date"`
	Count int64  `json:"count"`
}

type occurrenceAnswer struct {
	Entry      string            `json:"entry_uuid"`
	Batch      string            `json:"batch_id"`
	Level      string            `json:"level"`
	Tags       map[string]string `json:"tags"`
	User       *string           `json:"user_id"`
	Release    *string           `json:"release"`
	Culprit    *string           `json:"culprit"`
	Message    string            `json:"message"`
	OccurredAt *string           `json:"occurred_at"`
	IsKept     bool              `json:"in_telescope"`
}

type entryAnswer struct {
	issue.Entry
	At *string `json:"at"`
}

func newEntries(list []issue.Entry) []entryAnswer {
	entries := make([]entryAnswer, len(list))
	for i, e := range list {
		entries[i] = entryAnswer{e, isoTime(time.UnixMilli(e.At))}
	}
	return entries
}

func (w *Web) answerIssue(r *http.Request, _ visitor) (any, error) {
	id, err := issueID(r)
	if err != nil {
		return nil, err
	}
	return w.issueDetail(r.Context(), id)
}

func (w *Web) issueDetail(ctx context.Context, id int64) (d issueDetail, err error) {
	now := time.Now()
	one, err := w.issues.Get(ctx, id)
	if err != nil {
		return d, err
	}
	d.issueAnswer, d.Activity = newIssueAnswer(one), newEntries(one.Activity())
	if err = w.addTickets(ctx, &d); err != nil {
		return d, err
	}
	if d.Merged, err = w.foldsOf(ctx, id); err != nil {
		return d, err
	}
	x, err := w.settings.Explainer.Of(ctx, w.reader, id, one.LastSeen)
	if err != nil {
		return d, err
	}
	d.Analysis, d.AnalysedAt, d.HasAnalysis = orNil(x.Text), isoTime(x.Asked), x.Text != ""
	if d.Hourly, d.Daily, err = w.timesOf(ctx, id, now); err != nil {
		return d, err
	}
	d.HourlyFrom = isoTime(now.UTC().Truncate(time.Hour).Add(-(trendHours - 1) * time.Hour))

	kept, err := w.issues.Occurrences(ctx, id)
	if err != nil {
		return d, err
	}
	d.Tags = tagsOf(kept)
	if len(kept) > 0 { // these two are the same for all
		handled := "no"
		if one.Handled {
			handled = "yes"
		}
		d.Tags["level"], d.Tags["handled"] = []tagAnswer{{Value: one.Level, Times: len(kept), Share: 100}}, []tagAnswer{{Value: handled, Times: len(kept), Share: 100}}
	}
	var messages []string
	for _, o := range kept[:min(maxRecent, len(kept))] {
		messages = append(messages, o.MessageID)
	}
	here, err := w.traces.Kept(ctx, messages)
	if err != nil {
		return d, err
	}
	for _, o := range kept[:min(maxRecent, len(kept))] {
		d.Events = append(d.Events, occurrenceAnswer{Entry: o.MessageID, Batch: o.MessageID, Level: one.Level, Tags: o.Tags(), User: orNil(o.User), Release: orNil(o.App.Release),
			Culprit: orNil(o.Name), Message: firstError(o.Errors).Message, OccurredAt: isoTime(o.Time), IsKept: here[o.MessageID]})
	}
	if len(kept) > 0 {
		d.LastBatch, d.LastEntry = orNil(kept[0].MessageID), orNil(kept[0].MessageID)
		if d.Sample, err = w.sampleOf(ctx, kept[0], here[kept[0].MessageID]); err != nil {
			return d, err
		}
		related, err := w.relatedTo(ctx, kept[0])
		if err != nil {
			return d, err
		}
		d.Related = &related
	}
	return d, nil
}

// timesOf is how often an issue happened in each of the last hours and days.
func (w *Web) timesOf(ctx context.Context, id int64, now time.Time) (hourly []int64, daily []dayAnswer, err error) {
	hour, day := now.UTC().Truncate(time.Hour), now.UTC().Truncate(24*time.Hour)
	firstHour, firstDay := hour.Add(-(trendHours-1)*time.Hour), day.AddDate(0, 0, -(trendDays-1))
	hourly, daily = make([]int64, trendHours), make([]dayAnswer, trendDays)
	for i := range daily {
		daily[i].Date = firstDay.AddDate(0, 0, i).Format(time.DateOnly)
	}
	hours, err := w.metrics.Hours(ctx, metric.Issue, strconv.FormatInt(id, 10), firstDay, now.Add(time.Hour))
	for _, h := range hours {
		if i := int(h.Began.Sub(firstDay) / (24 * time.Hour)); i >= 0 && i < trendDays {
			daily[i].Count += h.Count
		}
		if i := int(h.Began.Sub(firstHour) / time.Hour); !h.Began.Before(firstHour) && i < trendHours {
			hourly[i] += h.Count
		}
	}
	return hourly, daily, err
}

// tagsOf says how often each value is in the occurrences that are kept, the most frequent first.
func tagsOf(kept []issue.Occurrence) map[string][]tagAnswer {
	times := map[string]map[string]int{}
	for _, o := range kept {
		for name, value := range o.Tags() {
			if times[name] == nil {
				times[name] = map[string]int{}
			}
			times[name][value]++
		}
	}
	tags := map[string][]tagAnswer{}
	for name, values := range times {
		all := 0
		for value, n := range values {
			tags[name] = append(tags[name], tagAnswer{Value: value, Times: n})
			all += n
		}
		slices.SortFunc(tags[name], func(a, b tagAnswer) int { return cmp.Or(cmp.Compare(b.Times, a.Times), cmp.Compare(a.Value, b.Value)) })
		for i := range tags[name] {
			tags[name][i].Share = int(math.Round(float64(tags[name][i].Times) / float64(all) * 100))
		}
		tags[name] = tags[name][:min(maxTagShown, len(tags[name]))]
	}
	return tags
}

// sampleAnswer is the newest occurrence.
type sampleAnswer struct {
	Frames      []frameAnswer     `json:"frames"`
	FramesTotal int               `json:"frames_total"`
	Hint        string            `json:"frames_hint"` // why they are not those of the sources, or nothing
	Chain       []chainAnswer     `json:"chain"`
	Code        map[string]string `json:"line_preview"` // by the number of the line
	Context     map[string]string `json:"context"`
	Request     map[string]any    `json:"request"`
	User        *string           `json:"user_id"`
	Host        *string           `json:"hostname"`
	Commit      *string           `json:"commit"` // null when nobody knows it, or the release says it
	Crumbs      []crumbAnswer     `json:"breadcrumbs"`
}

type frameAnswer struct {
	File   string  `json:"file"`
	Line   *int    `json:"line"`
	Symbol *string `json:"symbol"` // such as App\Cart@add, or pay
	InApp  bool    `json:"in_app"`
}

type chainAnswer struct {
	Class   string `json:"class"`
	Message string `json:"message"`
	File    string `json:"file"`
	Line    *int   `json:"line"`
}

type crumbAnswer struct {
	Type    event.StepType `json:"type"`
	Message string         `json:"message"`
	T       int64          `json:"t"` // unix milliseconds
	Data    map[string]any `json:"data"`
}

const maxCrumbs = 50

// sampleOf takes what the occurrence has, and from its message, while that is here, what happened before.
func (w *Web) sampleOf(ctx context.Context, o issue.Occurrence, isHere bool) (*sampleAnswer, error) {
	e := event.Event{Kind: o.Kind, Name: o.Name, Path: o.Path, User: o.User, App: o.App, Time: o.Time.UnixMilli(), Errors: o.Errors, Queries: o.Queries, Timeline: o.Timeline}
	if isHere {
		message, err := w.message(ctx, o.MessageID)
		if err != nil && !errors.Is(err, errNoPage) {
			return nil, err
		}
		if err == nil {
			e = message
		}
	}
	first := firstError(o.Errors)
	s := &sampleAnswer{FramesTotal: len(first.Frames), User: orNil(o.User), Code: map[string]string{}, Crumbs: crumbsOf(e, first)}
	if isBrowser(&o) {
		s.Hint = whyMinified(o.Errors)
	}
	for _, f := range first.Frames {
		s.Frames = append(s.Frames, frameAnswer{File: cmp.Or(f.File, "(built into PHP)"), Line: orNil(f.Line), Symbol: symbolOf(f.Function), InApp: f.InApp})
		if len(s.Code) == 0 && f.Code != "" {
			for i, line := range strings.Split(f.Code, "\n") {
				s.Code[strconv.Itoa(f.CodeFrom+i)] = line
			}
		}
	}
	for _, cause := range o.Errors[min(1, len(o.Errors)):] {
		c := chainAnswer{Class: cause.Class, Message: cause.Message}
		if len(cause.Frames) > 0 {
			c.File, c.Line = cause.Frames[0].File, orNil(cause.Frames[0].Line)
		}
		s.Chain = append(s.Chain, c)
	}
	facts, err := event.ReadFacts(e.Facts)
	if err != nil {
		return nil, err
	}
	s.Host, s.Commit = orNil(e.App.Host), orNil(e.App.Commit)
	s.Request = map[string]any{"status": orNil(e.Status)}
	for _, f := range facts {
		switch f.Name {
		case "action":
			s.Request["action"] = f.Value
		default:
			if s.Context == nil {
				s.Context = map[string]string{}
			}
			s.Context[f.Name] = f.Value
		}
	}
	return s, nil
}

// symbolOf turns App\Cart->add and App\Cart::add into App\Cart@add, and leaves a function without a class as it is.
func symbolOf(function string) *string {
	for _, mark := range []string{"->", "::"} {
		if class, method, ok := strings.Cut(function, mark); ok {
			return orNil(class + "@" + method)
		}
	}
	return orNil(function)
}

// crumbsOf is the timeline up to the error.
func crumbsOf(e event.Event, until event.Error) (crumbs []crumbAnswer) {
	for _, step := range e.Timeline {
		c := crumbAnswer{Type: step.Type, Message: step.Text, T: e.Time + int64(step.At), Data: map[string]any{}}
		if step.Ms > 0 {
			c.Data["ms"] = math.Round(step.Ms*10) / 10
		}
		if step.Ref != nil {
			switch step.Type {
			case event.StepQuery:
				c.Message = e.Queries[*step.Ref].SQL
			case event.StepError:
				c.Message = shortClass(e.Errors[*step.Ref].Class) + ": " + e.Errors[*step.Ref].Message
			}
		}
		crumbs = append(crumbs, c)
		if step.Type == event.StepError && step.Ref != nil && isSameError(e.Errors[*step.Ref], until) || step.Type == "log" && isLineOf(step.Text, until) {
			break
		}
	}
	return crumbs[max(0, len(crumbs)-maxCrumbs):]
}

// isLineOf: the line of an error that was only logged is a step such as "error: no stock", which is cut sooner.
func isLineOf(text string, e event.Error) bool {
	level, isLogged := strings.CutPrefix(e.Class, "log.")
	return isLogged && text != "" && strings.HasPrefix(level+": "+e.Message, text)
}

// bodyOf reads what the page's script sent.
func bodyOf(r *http.Request, into any) error {
	data, err := io.ReadAll(r.Body) // withHeaders limits it
	if err != nil {
		return wrong("That is too long.")
	}
	if json.Unmarshal(data, into) != nil {
		return wrong("Lens cannot read this request.")
	}
	return nil
}

// changed answers a change with the issue as it is now.
func (w *Web) changed(r *http.Request, change func(id int64) error) (any, error) {
	id, err := issueID(r)
	if err != nil {
		return nil, err
	}
	if err := change(id); err != nil {
		return nil, err
	}
	one, err := w.changes.Get(r.Context(), id)
	return newIssueAnswer(one), err
}

func (w *Web) setStatus(ctx context.Context, id int64, by, status string, inNext bool) error {
	switch statusOf(status) {
	case issue.Open:
		return w.changes.Reopen(ctx, id, by, time.Now())
	case issue.Resolved:
		return w.changes.Resolve(ctx, id, by, inNext, time.Now())
	case issue.Ignored:
		return w.changes.Ignore(ctx, id, by, issue.Snooze{}, time.Now())
	}
	return wrong("The status is unresolved, resolved or ignored.")
}

func (w *Web) changeStatus(r *http.Request, who visitor) (any, error) {
	var sent struct {
		Status string `json:"status"`
		InNext bool   `json:"in_next_release"`
	}
	if err := bodyOf(r, &sent); err != nil {
		return nil, err
	}
	return w.changed(r, func(id int64) error { return w.setStatus(r.Context(), id, who.User, sent.Status, sent.InNext) })
}

func (w *Web) changeIssues(r *http.Request, who visitor) (any, error) {
	var sent struct {
		IDs    []int64 `json:"ids"`
		Action string  `json:"action"`
	}
	if err := bodyOf(r, &sent); err != nil {
		return nil, err
	}
	if len(sent.IDs) > maxBulk {
		return nil, wrong("That is too many issues at once.")
	}
	done := 0
	for _, id := range sent.IDs {
		var err error
		if sent.Action == "delete" {
			err = w.changes.Delete(r.Context(), id)
		} else {
			err = w.setStatus(r.Context(), id, who.User, sent.Action, false)
		}
		if err != nil && !errors.Is(err, issue.ErrNotFound) {
			return nil, err
		}
		if err == nil {
			done++
		}
	}
	return map[string]int{"affected": done}, nil
}

func (w *Web) assignIssue(r *http.Request, who visitor) (any, error) {
	var sent struct {
		Assignee *string `json:"assignee"`
	}
	if err := bodyOf(r, &sent); err != nil {
		return nil, err
	}
	to := ""
	if sent.Assignee != nil {
		to = *sent.Assignee
	}
	return w.changed(r, func(id int64) error { return w.changes.Assign(r.Context(), id, who.User, to, time.Now()) })
}

func (w *Web) snoozeIssue(r *http.Request, who visitor) (any, error) {
	var sent struct {
		Until       *string `json:"until"`
		Occurrences *int64  `json:"occurrences"`
		Users       *int64  `json:"users"`
	}
	if err := bodyOf(r, &sent); err != nil {
		return nil, err
	}
	var s issue.Snooze
	if sent.Until != nil {
		until, err := readTime(*sent.Until)
		if err != nil || !until.After(time.Now()) {
			return nil, wrong("Choose a time in the future.")
		}
		s.Until = until.UnixMilli()
	}
	if sent.Occurrences != nil {
		s.Count = max(0, *sent.Occurrences)
	}
	if sent.Users != nil {
		s.Users = max(0, *sent.Users)
	}
	if s == (issue.Snooze{}) {
		return nil, wrong("Say until when, or how many more occurrences or users.")
	}
	return w.changed(r, func(id int64) error { return w.changes.Ignore(r.Context(), id, who.User, s, time.Now()) })
}

// readTime takes what the page's script sends, and what a field for a date and a time has: that is the time of this server.
func readTime(text string) (t time.Time, err error) {
	for _, layout := range []string{time.RFC3339, "2006-01-02T15:04"} {
		if t, err = time.ParseInLocation(layout, text, time.Local); err == nil {
			return t, nil
		}
	}
	return t, err
}

func (w *Web) commentIssue(r *http.Request, who visitor) (any, error) {
	var sent struct {
		Body string `json:"body"`
	}
	if err := bodyOf(r, &sent); err != nil {
		return nil, err
	}
	if strings.TrimSpace(sent.Body) == "" {
		return nil, wrong("Write something first.")
	}
	id, err := issueID(r)
	if err != nil {
		return nil, err
	}
	if err := w.changes.Comment(r.Context(), id, who.User, sent.Body, time.Now()); err != nil {
		return nil, err
	}
	one, err := w.changes.Get(r.Context(), id)
	if err != nil {
		return nil, err
	}
	return newEntries(one.Activity())[0], nil
}

func (w *Web) deleteIssue(r *http.Request, _ visitor) (any, error) {
	id, err := issueID(r)
	if err != nil {
		return nil, err
	}
	return map[string]bool{"deleted": true}, w.changes.Delete(r.Context(), id)
}
