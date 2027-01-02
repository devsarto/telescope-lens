package web

import (
	"cmp"
	"context"
	"math"
	"net/http"
	"slices"
	"time"

	"lensd/internal/alert"
	"lensd/internal/deploy"
	"lensd/internal/event"
	"lensd/internal/issue"
	"lensd/internal/metric"
	"lensd/internal/trace"
)

// The answers for the overview, the jobs, the calls to other services, the statements, the releases and the alerts.

const (
	maxGroup    = 5 // rows of each kind of problem on the overview
	slowRoute   = 3000
	maxPatterns = 100
	maxReleases = 50
	maxSent     = 200
	maxAllSent  = 10_000
	maxJobRuns  = 100
)

func (w *Web) addReportAnswers(routes *http.ServeMux) {
	routes.HandleFunc("GET "+apiPath+"/overview", w.answer(w.answerOverview))
	routes.HandleFunc("GET "+apiPath+"/badges", w.answer(w.answerBadges))
	routes.HandleFunc("GET "+apiPath+"/jobs", w.answer(w.answerJobs))
	routes.HandleFunc("GET "+apiPath+"/jobs/runs", w.answer(w.answerJobRuns))
	routes.HandleFunc("GET "+apiPath+"/http", w.answer(w.answerHosts))
	routes.HandleFunc("GET "+apiPath+"/queries", w.answer(w.answerQueries))
	routes.HandleFunc("GET "+apiPath+"/releases", w.answer(w.answerReleases))
	routes.HandleFunc("GET "+apiPath+"/releases/issues", w.answer(w.answerReleaseIssues))
	routes.HandleFunc("GET "+apiPath+"/alerts", w.answer(w.answerAlerts))
}

// summed is what each name of a kind has in a period, and the last hour in which one failed.
type summed struct {
	metric.Numbers
	LastFailed time.Time
}

func (s *summed) add(at metric.At) {
	s.Add(at.Numbers)
	if at.Failed > 0 && at.Began.After(s.LastFailed) {
		s.LastFailed = at.Began
	}
}

func (w *Web) sumUp(ctx context.Context, kind string, now time.Time, hours int) (each map[string]*summed, all summed, err error) {
	each = map[string]*summed{}
	err = w.metrics.Each(ctx, kind, since(now, hours), now.Add(time.Hour), func(at metric.At) {
		if each[at.Name] == nil {
			each[at.Name] = &summed{}
		}
		each[at.Name].add(at)
		all.add(at)
	})
	return each, all, err
}

func share(part, all int64) float64 {
	if all == 0 {
		return 0
	}
	return round(float64(part)/float64(all)*100, 100)
}

type jobNumbers struct {
	Attempts    int64   `json:"attempts"`
	Processed   int64   `json:"processed"`
	Failed      int64   `json:"failed"`
	TimedOut    int64   `json:"timed_out"`
	Retried     int64   `json:"retried"`
	Released    int64   `json:"released"`
	FailureRate float64 `json:"failure_rate"`
	P50         int64   `json:"p50"`
	P95         int64   `json:"p95"`
	Max         int64   `json:"max_ms"`
	Waits       int64   `json:"waits"`
	WaitP50     *int64  `json:"wait_p50"`
	WaitP95     *int64  `json:"wait_p95"`
	LastFailed  *string `json:"last_failed_at"`
}

type jobAnswer struct {
	Name       string `json:"name"`
	Queue      string `json:"queue"`
	Connection string `json:"connection"`
	jobNumbers
}

type jobTotal struct {
	jobNumbers
	Jobs int `json:"jobs"`
}

func newJobNumbers(runs, wait, timedOut summed) jobNumbers {
	n := jobNumbers{Attempts: runs.Count, Failed: runs.Failed, Retried: runs.Extra, Processed: runs.Count - runs.Failed - runs.Extra, TimedOut: timedOut.Count, Released: max(0, runs.Extra-timedOut.Count),
		P50: whole(runs.Percentile(0.5)), P95: whole(runs.Percentile(0.95)), Max: whole(runs.MaxMs), Waits: wait.Count, LastFailed: isoTime(runs.LastFailed)}
	n.FailureRate = share(n.Failed, n.Processed+n.Failed) // an attempt that is tried again is no failure yet
	if wait.Count > 0 {
		p50, p95 := whole(wait.Percentile(0.5)), whole(wait.Percentile(0.95))
		n.WaitP50, n.WaitP95 = &p50, &p95
	}
	return n
}

// jobs are in the order of what needs somebody: failed for good, timed out, tried again, and then the busiest.
func (w *Web) jobs(ctx context.Context, now time.Time, hours int) ([]jobAnswer, jobTotal, error) {
	runs, all, err := w.sumUp(ctx, metric.Attempt, now, hours)
	if err != nil {
		return nil, jobTotal{}, err
	}
	waits, allWaits, err := w.sumUp(ctx, metric.Wait, now, hours)
	if err != nil {
		return nil, jobTotal{}, err
	}
	timedOut, allTimedOut, err := w.sumUp(ctx, metric.TimedOut, now, hours)
	if err != nil {
		return nil, jobTotal{}, err
	}
	of := func(from map[string]*summed, key string) summed {
		if from[key] == nil {
			return summed{}
		}
		return *from[key]
	}
	jobs := []jobAnswer{}
	for key, n := range runs {
		k := metric.ReadJobKey(key)
		jobs = append(jobs, jobAnswer{k.Name, k.Queue, k.Connection, newJobNumbers(*n, of(waits, key), of(timedOut, key))})
	}
	slices.SortFunc(jobs, func(a, b jobAnswer) int {
		return cmp.Or(cmp.Compare(b.Failed, a.Failed), cmp.Compare(b.TimedOut, a.TimedOut), cmp.Compare(b.Retried, a.Retried), cmp.Compare(b.Attempts, a.Attempts),
			cmp.Compare(a.Name, b.Name), cmp.Compare(a.Queue, b.Queue), cmp.Compare(a.Connection, b.Connection))
	})
	return jobs, jobTotal{newJobNumbers(all, allWaits, allTimedOut), len(jobs)}, nil
}

func (w *Web) answerJobs(r *http.Request, _ visitor) (any, error) {
	hours := wholeOf(r, "hours", 24, 1, maxHours)
	jobs, all, err := w.jobs(r.Context(), time.Now(), hours)
	return map[string]any{"enabled": true, "hours": hours, "jobs": jobs, "summary": all}, err
}

type jobRunAnswer struct {
	Job       string          `json:"job_uuid"`
	Attempt   int             `json:"attempt"`
	Outcome   string          `json:"outcome"` // processed, failed, released or timed_out
	StartedAt *string         `json:"started_at"`
	Ms        float64         `json:"duration_ms"`
	WaitMs    *float64        `json:"wait_ms"`
	Exception *string         `json:"exception"`
	Message   *string         `json:"message"`
	Entry     *entryRow       `json:"entry"`
	Issue     *jobIssueAnswer `json:"issue"`
}

type jobIssueAnswer struct {
	ID          int64   `json:"id"`
	Status      string  `json:"status"`
	FirstSeen   *string `json:"first_seen_at"`
	RegressedAt *string `json:"regressed_at"`
}

func (w *Web) answerJobRuns(r *http.Request, _ visitor) (any, error) {
	ctx, q, hours := r.Context(), r.URL.Query(), wholeOf(r, "hours", 24, 1, maxHours)
	name, failed, limit := q.Get("name"), q.Get("outcome") == "failed", wholeOf(r, "limit", 30, 1, maxJobRuns)
	if name == "" {
		return nil, wrong("Give the job's class, as the Jobs tab lists it.")
	}
	// One class can be on several queues, and a failed attempt can be one that was tried again: so it reads more.
	found, err := w.traces.Newest(ctx, trace.Search{Kind: event.Job, Name: name, Failed: failed, Since: since(time.Now(), hours), Limit: 3 * limit, Within: w.latestTime})
	if err != nil {
		return nil, err
	}
	runs := []jobRunAnswer{}
	for _, one := range found.List {
		if len(runs) == limit {
			break
		}
		e, err := w.message(ctx, one.MessageID)
		if err != nil {
			return nil, err
		}
		a := metric.ReadAttempt(&e)
		if q.Has("queue") && q.Get("queue") != a.Queue || q.Has("connection") && q.Get("connection") != a.Connection || failed && a.Released {
			continue
		}
		run := jobRunAnswer{Job: e.ID, Attempt: max(a.Number, 1), Outcome: outcomeOfJob(e, a), StartedAt: isoTime(one.Time), Ms: round(e.Ms, 10), Entry: entryOf(e)}
		if a.Waited {
			run.WaitMs = &a.WaitMs
		}
		if len(e.Errors) > 0 {
			run.Exception, run.Message = orNil(e.Errors[0].Class), orNil(e.Errors[0].Message)
			if run.Issue, err = w.issueOfJob(ctx, e); err != nil {
				return nil, err
			}
		}
		runs = append(runs, run)
	}
	return map[string]any{"name": name, "hours": hours, "outcome": orNil(q.Get("outcome")), "runs": runs, "jobs": len(runs)}, nil
}

const processed = "processed" // a job whose outcome is ok

func outcomeOfJob(e event.Event, a metric.Attempted) string {
	switch {
	case e.Outcome == event.Failed && !a.Released:
		return "failed"
	case a.TimedOut:
		return "timed_out"
	case a.Released:
		return "released"
	}
	return processed
}

func (w *Web) issueOfJob(ctx context.Context, e event.Event) (*jobIssueAnswer, error) {
	members, err := w.issues.OfMessage(ctx, e)
	if err != nil || len(members) == 0 || members[0].IssueID == 0 {
		return nil, err
	}
	one, err := w.issues.Get(ctx, members[0].IssueID)
	if err != nil {
		return nil, err
	}
	a := newIssueAnswer(one)
	return &jobIssueAnswer{a.ID, a.Status, a.FirstSeen, a.RegressedAt}, nil
}

type hostNumbers struct {
	Calls        int64   `json:"calls"`
	Failed       int64   `json:"failed"`
	ClientErrors int64   `json:"client_errors"`
	NoAnswer     int64   `json:"connection_errors"`
	FailureRate  float64 `json:"failure_rate"`
	P50          *int64  `json:"p50"`
	P95          *int64  `json:"p95"`
	Max          *int64  `json:"max_ms"`
	LastFailed   *string `json:"last_failed_at"`
}

type hostAnswer struct {
	Host string `json:"host"`
	hostNumbers
}

type hostTotal struct {
	hostNumbers
	Hosts int `json:"hosts"`
}

func newHostNumbers(calls summed, noAnswer int64) hostNumbers {
	n := hostNumbers{Calls: calls.Count, Failed: calls.Failed, ClientErrors: calls.Extra, NoAnswer: noAnswer,
		FailureRate: share(calls.Failed, calls.Count), LastFailed: isoTime(calls.LastFailed)}
	if answered := calls.Count - noAnswer; answered > 0 {
		p50, p95, longest := whole(calls.Percentile(0.5)), whole(calls.Percentile(0.95)), whole(calls.MaxMs)
		n.P50, n.P95, n.Max = &p50, &p95, &longest
	}
	return n
}

// hosts has the failing ones first.
func (w *Web) hosts(ctx context.Context, now time.Time, hours int) ([]hostAnswer, hostTotal, error) {
	calls, all, err := w.sumUp(ctx, metric.Call, now, hours)
	if err != nil {
		return nil, hostTotal{}, err
	}
	noAnswer, allNoAnswer, err := w.sumUp(ctx, metric.NoAnswer, now, hours)
	if err != nil {
		return nil, hostTotal{}, err
	}
	hosts := []hostAnswer{}
	for host, n := range calls {
		var without int64
		if noAnswer[host] != nil {
			without = noAnswer[host].Count
		}
		hosts = append(hosts, hostAnswer{host, newHostNumbers(*n, without)})
	}
	slices.SortFunc(hosts, func(a, b hostAnswer) int {
		return cmp.Or(cmp.Compare(b.Failed, a.Failed), cmp.Compare(b.FailureRate, a.FailureRate), cmp.Compare(b.Calls, a.Calls), cmp.Compare(a.Host, b.Host))
	})
	return hosts, hostTotal{newHostNumbers(all, allNoAnswer.Count), len(hosts)}, nil
}

func (w *Web) answerHosts(r *http.Request, _ visitor) (any, error) {
	hours := wholeOf(r, "hours", 24, 1, maxHours)
	hosts, all, err := w.hosts(r.Context(), time.Now(), hours)
	return map[string]any{"enabled": true, "hours": hours, "hosts": hosts, "summary": all}, err
}

type queryAnswer struct {
	Hash       string  `json:"hash"`
	SQL        string  `json:"sql"`
	Connection *string `json:"connection"`
	Location   *string `json:"location"`
	Family     string  `json:"family_hash"` // what Explore looks for
	Executions int64   `json:"executions"`
	Runs       int64   `json:"runs"`
	PerRun     float64 `json:"per_run"`
	NPlusOne   int64   `json:"n_plus_one"`
	Total      float64 `json:"total_ms"`
	P50        float64 `json:"p50"`
	P95        float64 `json:"p95"`
	Max        float64 `json:"max_ms"`
}

func (q queryAnswer) by(sort string) float64 {
	switch sort {
	case "executions":
		return float64(q.Executions)
	case "per_run":
		return q.PerRun
	case "p95":
		return q.P95
	case "max_ms":
		return q.Max
	case "n_plus_one":
		return float64(q.NPlusOne)
	}
	return q.Total
}

func (w *Web) answerQueries(r *http.Request, _ visitor) (any, error) {
	now, hours, sort, dir := time.Now(), wholeOf(r, "hours", 24, 1, maxHours), r.URL.Query().Get("sort"), r.URL.Query().Get("dir")
	names, err := w.metrics.Names(r.Context(), metric.Query, since(now, hours), now.Add(time.Hour), metric.ByTotal, math.MaxInt)
	if err != nil {
		return nil, err
	}
	var all metric.Numbers
	queries := []queryAnswer{}
	for _, n := range names.List {
		all.Add(n.Numbers)
		q := queryAnswer{Hash: hashOf(n.Name), SQL: n.Name, Connection: orNil(n.Connection), Location: orNil(n.Place), Family: hashOf(n.Name), Executions: n.Count, Runs: n.Extra, NPlusOne: n.Failed, Total: round(n.TotalMs, 10),
			P50: round(n.Percentile(0.5), 10), P95: round(n.Percentile(0.95), 10), Max: round(n.MaxMs, 10)}
		if n.Extra > 0 {
			q.PerRun = round(float64(n.Count)/float64(n.Extra), 10)
		}
		queries = append(queries, q)
	}
	slices.SortStableFunc(queries, func(a, b queryAnswer) int {
		if dir == "asc" {
			a, b = b, a
		}
		return cmp.Compare(b.by(sort), a.by(sort))
	})
	return map[string]any{"enabled": true, "hours": hours, "sort": cmp.Or(sort, "total_ms"), "direction": cmp.Or(dir, "desc"), "queries": queries[:min(maxPatterns, len(queries))],
		"summary": map[string]any{"executions": all.Count, "runs": all.Extra, "n_plus_one": all.Failed, "total_ms": round(all.TotalMs, 10), "patterns": len(names.List)}}, nil
}

type releaseAnswer struct {
	App         string  `json:"app"`
	Environment string  `json:"environment"`
	Version     string  `json:"version"`
	FirstSeen   *string `json:"first_seen_at"`
	LastSeen    *string `json:"last_seen_at"`
	URL         *string `json:"url"`         // of its commit, where the code is hosted
	CompareURL  *string `json:"compare_url"` // with the version that ran before it there
	New         int     `json:"new_issues"`
	Open        int     `json:"open_issues"`
}

func (w *Web) releases(ctx context.Context, limit int) ([]releaseAnswer, error) {
	noted, err := w.deploys.Releases(ctx)
	if err != nil {
		return nil, err
	}
	releases := []releaseAnswer{}
	for _, one := range noted[:min(limit, len(noted))] {
		this := w.versionOf(one.Version)
		a := releaseAnswer{Environment: one.Environment, Version: cmp.Or(one.Release, one.Commit), URL: this.URL, FirstSeen: isoTime(time.UnixMilli(one.First)), LastSeen: isoTime(time.UnixMilli(one.Last))}
		if before := w.versionOf(before(noted, one)); before.Commit != nil && this.Commit != nil {
			a.CompareURL = orNil(w.settings.Repository.Compare(*before.Commit, *this.Commit))
		}
		if _, a.New, err = w.issues.Page(ctx, issue.Filter{Environment: a.Environment, FirstIn: a.Version}, issue.ByCount, 0, 1); err != nil {
			return nil, err
		}
		if _, a.Open, err = w.issues.Page(ctx, issue.Filter{Environment: a.Environment, LastIn: a.Version, Status: issue.Open}, issue.ByCount, 0, 1); err != nil {
			return nil, err
		}
		releases = append(releases, a)
	}
	return releases, nil
}

// before is the version that came to an environment last before another.
func before(all []deploy.Release, this deploy.Release) (v deploy.Version) {
	var newest int64
	for _, r := range all {
		if r.Environment == this.Environment && r.First < this.First && r.First > newest {
			v, newest = r.Version, r.First
		}
	}
	return v
}

func (w *Web) answerReleases(r *http.Request, _ visitor) (any, error) {
	releases, err := w.releases(r.Context(), maxReleases)
	return map[string]any{"releases": releases}, err
}

// releasedIssue has the users once more, by the name that this list knows them by.
type releasedIssue struct {
	issueAnswer
	People int64 `json:"users"`
}

func (w *Web) answerReleaseIssues(r *http.Request, _ visitor) (any, error) {
	q := r.URL.Query()
	f := issue.Filter{Environment: q.Get("environment")}
	if q.Get("version") == "" {
		return nil, wrong("Say which version.")
	}
	rows := func(f issue.Filter, sort issue.Sort) ([]releasedIssue, error) {
		list, _, err := w.issues.Page(r.Context(), f, sort, 0, 50)
		answers := make([]releasedIssue, len(list))
		for i, one := range list {
			answers[i] = releasedIssue{newIssueAnswer(one), one.Users}
		}
		return answers, err
	}
	f.FirstIn = q.Get("version")
	fresh, err := rows(f, issue.ByCount)
	if err != nil {
		return nil, err
	}
	f.FirstIn, f.BackIn = "", q.Get("version")
	back, err := rows(f, issue.ByLastSeen)
	return map[string]any{"new": fresh, "regressed": back}, err
}

type sentAnswer struct {
	ID        int64   `json:"id"`
	Issue     *int64  `json:"issue_id"`
	Reason    string  `json:"reason"`
	Headline  string  `json:"headline"`
	Channel   string  `json:"channel"`
	Type      string  `json:"type"`
	Delivered bool    `json:"delivered"`
	Error     *string `json:"error"`
	At        *string `json:"sent_at"`
}

type channelAnswer struct {
	Channel string  `json:"channel"`
	Type    string  `json:"type"`
	Sent    int     `json:"sent"`
	Failed  int     `json:"failed"`
	LastAt  *string `json:"last_sent_at"`
}

func newSentAnswer(s alert.Sent) sentAnswer {
	return sentAnswer{s.ID, orNil(s.Issue), s.Reason, s.Headline, s.Connection, s.Kind, s.Error == "", orNil(s.Error), isoTime(s.At)}
}

func (w *Web) answerAlerts(r *http.Request, _ visitor) (any, error) {
	hours, only := wholeOf(r, "hours", 168, 1, maxHours), r.URL.Query().Get("delivered")
	history, err := w.alerts.History(r.Context(), time.Now().Add(-time.Duration(hours)*time.Hour), maxAllSent)
	if err != nil {
		return nil, err
	}
	sent, channels, failed := []sentAnswer{}, []channelAnswer{}, 0
	for _, one := range history {
		a := newSentAnswer(one)
		i := slices.IndexFunc(channels, func(c channelAnswer) bool { return c.Channel == a.Channel && c.Type == a.Type })
		if i < 0 {
			channels = append(channels, channelAnswer{Channel: a.Channel, Type: a.Type, LastAt: a.At})
			i = len(channels) - 1
		}
		channels[i].Sent++
		if !a.Delivered {
			channels[i].Failed++
			failed++
		}
		if len(sent) < maxSent && (only == "" || (only == "1" || only == "true") == a.Delivered) && cmp.Or(r.URL.Query().Get("channel"), a.Channel) == a.Channel {
			sent = append(sent, a)
		}
	}
	slices.SortFunc(channels, func(a, b channelAnswer) int {
		return cmp.Or(cmp.Compare(a.Channel, b.Channel), cmp.Compare(a.Type, b.Type))
	})
	return map[string]any{"hours": hours, "enabled": true, "sent": sent, "channels": channels, "summary": map[string]int{"sent": len(history), "failed": failed}}, nil
}

func (w *Web) failedAlerts(ctx context.Context, now time.Time, hours int) ([]sentAnswer, error) {
	history, err := w.alerts.History(ctx, now.Add(-time.Duration(hours)*time.Hour), maxAllSent)
	failed := []sentAnswer{}
	for _, one := range history {
		if one.Error != "" {
			failed = append(failed, newSentAnswer(one))
		}
	}
	return failed, err
}

func (w *Web) answerBadges(r *http.Request, _ visitor) (any, error) {
	now := time.Now()
	runs, _, err := w.sumUp(r.Context(), metric.Attempt, now, 24)
	if err != nil {
		return nil, err
	}
	failing := 0
	for _, n := range runs {
		if n.Failed > 0 {
			failing++
		}
	}
	failed, err := w.failedAlerts(r.Context(), now, 24)
	return map[string]int{"jobs": failing, "alerts": len(failed)}, err
}

// group is one kind of problem on the overview.
type group struct {
	Count int `json:"count"`
	Rows  any `json:"rows"`
}

// groupOf shows the first of a list, and says how many there are.
func groupOf[T any](list []T) group {
	return group{Count: len(list), Rows: list[:min(maxGroup, len(list))]}
}

func filtered[T any](list []T, keep func(T) bool) (kept []T) {
	for _, one := range list {
		if keep(one) {
			kept = append(kept, one)
		}
	}
	return kept
}

func (w *Web) answerOverview(r *http.Request, _ visitor) (any, error) {
	ctx, now, hours := r.Context(), time.Now(), wholeOf(r, "hours", 24, 1, maxHours)
	attention := map[string]group{}
	add := func(name string, g group) {
		if g.Count > 0 {
			attention[name] = g
		}
	}
	from := now.Add(-time.Duration(hours) * time.Hour)
	for name, f := range map[string]issue.Filter{"new_issues": {Status: issue.Open, New: from}, "regressed_issues": {Status: issue.Open, Back: from}} {
		list, all, err := w.issues.Page(ctx, f, issue.ByCount, 0, maxGroup)
		if err != nil {
			return nil, err
		}
		rows := []map[string]any{}
		for _, one := range list {
			at := one.FirstSeen
			if name == "regressed_issues" {
				at = one.RegressedAt
			}
			rows = append(rows, map[string]any{"id": one.ID, "short_class": shortClass(one.Class), "message": shorten(messageOf(one)), "level": one.Level, "culprit": one.Culprit,
				"occurrences": one.Count, "users": one.Users, "at": isoTime(at)})
		}
		add(name, group{Count: all, Rows: rows})
	}
	jobs, allJobs, err := w.jobs(ctx, now, hours)
	if err != nil {
		return nil, err
	}
	add("failing_jobs", groupOf(filtered(jobs, func(j jobAnswer) bool { return j.Failed > 0 || j.TimedOut > 0 })))
	crons, err := w.crons(r, now)
	if err != nil {
		return nil, err
	}
	add("scheduled_tasks", groupOf(filtered(crons, func(c cronAnswer) bool { return c.State != "ok" })))
	routes, allRoutes, err := w.routesOf(ctx, now, hours)
	if err != nil {
		return nil, err
	}
	failing := filtered(routes, func(a routeAnswer) bool { return a.Errors > 0 })
	slices.SortStableFunc(failing, func(a, b routeAnswer) int {
		return cmp.Or(cmp.Compare(b.ErrorRate, a.ErrorRate), cmp.Compare(b.Count, a.Count))
	})
	add("failing_routes", groupOf(failing))
	slow := filtered(routes, func(a routeAnswer) bool { return a.P95 >= slowRoute })
	slices.SortStableFunc(slow, func(a, b routeAnswer) int { return cmp.Compare(b.P95, a.P95) })
	add("slow_routes", groupOf(slow))
	hosts, _, err := w.hosts(ctx, now, hours)
	if err != nil {
		return nil, err
	}
	add("failing_hosts", groupOf(filtered(hosts, func(h hostAnswer) bool { return h.Failed > 0 })))
	failed, err := w.failedAlerts(ctx, now, hours)
	if err != nil {
		return nil, err
	}
	add("failed_alerts", groupOf(failed))

	releases, err := w.releases(ctx, 1)
	if err != nil {
		return nil, err
	}
	var release *releaseAnswer
	if len(releases) > 0 {
		release = &releases[0]
	}
	_, happened, err := w.sumUp(ctx, metric.Issue, now, hours)
	if err != nil {
		return nil, err
	}
	byStatus, err := w.issues.CountBy(ctx, issue.Filter{}, "status")
	return map[string]any{"hours": hours, "performance": true, "attention": attention, "release": release, "health": map[string]any{
		"requests": allRoutes.Count, "request_errors": allRoutes.ErrorRate, "request_p95": allRoutes.P95, "job_attempts": allJobs.Attempts, "job_failures": allJobs.FailureRate,
		"issue_events": happened.Count, "open_issues": byStatus[string(issue.Open)]}}, err
}

func entryOf(e event.Event) *entryRow {
	row := rowOf(e)
	return &row
}
