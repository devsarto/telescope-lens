package web

import (
	"cmp"
	"context"
	"encoding/json/v2"
	"math"
	"net/http"
	"slices"
	"strings"
	"time"

	"lensd/internal/event"
	"lensd/internal/metric"
	"lensd/internal/trace"
)

const (
	maxHours    = 24 * 90
	maxRoutes   = 500
	maxRuns     = 50 // of a cron that are shown
	maxCrons    = 200
	maxRequests = 100
)

func (w *Web) addPerformanceAnswers(routes *http.ServeMux) {
	routes.HandleFunc("GET "+apiPath+"/performance", w.answer(w.answerPerformance))
	routes.HandleFunc("GET "+apiPath+"/performance/series", w.answer(w.answerSeries))
	routes.HandleFunc("GET "+apiPath+"/performance/requests", w.answer(w.answerRequests))
}

// since is where a period begins: with the first of its hours, of which the running one is the last. So the numbers on
// every screen are of the same hours.
func since(now time.Time, hours int) time.Time {
	return now.Truncate(time.Hour).Add(-time.Duration(hours-1) * time.Hour)
}

// timing is what the page shows of a route, or of all together.
type timing struct {
	Count             int64   `json:"count"`
	Errors            int64   `json:"errors"`
	ErrorRate         float64 `json:"error_rate"` // in a hundred
	RPM               float64 `json:"rpm"`
	Avg               int64   `json:"avg_ms"`
	P50               int64   `json:"p50"`
	P95               int64   `json:"p95"`
	P99               int64   `json:"p99"`
	Max               int64   `json:"max_ms"`
	Queries           int64   `json:"queries"`
	QueriesPerRequest float64 `json:"queries_per_request"`
}

func newTiming(n metric.Numbers, hours float64) timing {
	t := timing{Count: n.Count, Errors: n.Failed, Max: whole(n.MaxMs), Queries: n.Extra, P50: whole(n.Percentile(0.5)), P95: whole(n.Percentile(0.95)), P99: whole(n.Percentile(0.99))}
	if n.Count > 0 {
		t.ErrorRate, t.RPM = round(float64(n.Failed)/float64(n.Count)*100, 100), round(float64(n.Count)/(hours*60), 100)
		t.Avg, t.QueriesPerRequest = whole(n.TotalMs/float64(n.Count)), round(float64(n.Extra)/float64(n.Count), 10)
	}
	return t
}

func whole(n float64) int64          { return int64(math.Round(n)) }
func round(n, parts float64) float64 { return math.Round(n*parts) / parts }

func (t timing) by(sort string) float64 {
	switch sort {
	case "p50":
		return float64(t.P50)
	case "p99":
		return float64(t.P99)
	case "count":
		return float64(t.Count)
	case "error_rate":
		return t.ErrorRate
	case "avg_ms":
		return float64(t.Avg)
	case "max_ms":
		return float64(t.Max)
	}
	return float64(t.P95)
}

type routeAnswer struct {
	Method string `json:"method"`
	Route  string `json:"route"`
	timing
}

type totalAnswer struct {
	timing
	Routes int `json:"routes"`
}

// splitRoute takes the name of a request apart, such as GET /orders/{id}.
func splitRoute(name string) (method, route string) {
	if method, route, ok := strings.Cut(name, " "); ok && method == strings.ToUpper(method) {
		return method, route
	}
	return "", name
}

// routesOf returns every route of a period, the busiest first, and all together.
func (w *Web) routesOf(ctx context.Context, now time.Time, hours int) ([]routeAnswer, totalAnswer, error) {
	names, err := w.metrics.Names(ctx, string(event.Request), since(now, hours), now.Add(time.Hour), metric.ByCount, math.MaxInt)
	var all metric.Numbers
	routes := []routeAnswer{}
	for _, n := range names.List {
		all.Add(n.Numbers)
		one := routeAnswer{timing: newTiming(n.Numbers, float64(hours))}
		one.Method, one.Route = splitRoute(n.Name)
		routes = append(routes, one)
	}
	return routes, totalAnswer{newTiming(all, float64(hours)), len(routes)}, err
}

func (w *Web) answerPerformance(r *http.Request, _ visitor) (any, error) {
	now, hours, sort := time.Now(), wholeOf(r, "hours", 24, 1, maxHours), r.URL.Query().Get("sort")
	routes, all, err := w.routesOf(r.Context(), now, hours)
	if err != nil {
		return nil, err
	}
	slices.SortStableFunc(routes, func(a, b routeAnswer) int { return cmp.Compare(b.by(sort), a.by(sort)) })
	crons, err := w.crons(r, now)
	return map[string]any{"enabled": true, "hours": hours, "routes": routes[:min(maxRoutes, len(routes))], "summary": all, "cron": crons}, err
}

type pointAnswer struct {
	At        *string `json:"at"`
	Count     int64   `json:"count"`
	Errors    int64   `json:"errors"`
	ErrorRate float64 `json:"error_rate"`
	P50       int64   `json:"p50"`
	P95       int64   `json:"p95"`
	P99       int64   `json:"p99"`
}

func (w *Web) answerSeries(r *http.Request, _ visitor) (any, error) {
	now, hours := time.Now().UTC(), wholeOf(r, "hours", 24, 24, 24*30)
	step := time.Hour
	if hours > 24*7 {
		step = 12 * time.Hour
	} else if hours > 48 {
		step = 3 * time.Hour
	}
	from := since(now, hours).Truncate(step)
	sums := make([]metric.Numbers, int(now.Sub(from)/step)+1)
	name := strings.TrimSpace(r.URL.Query().Get("method") + " " + r.URL.Query().Get("route"))
	err := w.metrics.Each(r.Context(), string(event.Request), from, now.Add(time.Hour), func(at metric.At) {
		if i := int(at.Began.Sub(from) / step); (name == "" || at.Name == name) && !at.Began.Before(from) && i < len(sums) {
			sums[i].Add(at.Numbers)
		}
	})
	points := make([]pointAnswer, len(sums))
	for i, n := range sums {
		t := newTiming(n, step.Hours())
		points[i] = pointAnswer{isoTime(from.Add(time.Duration(i) * step)), t.Count, t.Errors, t.ErrorRate, t.P50, t.P95, t.P99}
	}
	return map[string]any{"step_hours": int(step.Hours()), "points": points}, err
}

type requestAnswer struct {
	Entry    string  `json:"uuid"`
	Batch    string  `json:"batch_id"`
	At       *string `json:"created_at"`
	Method   string  `json:"method"`
	Path     string  `json:"uri"`
	Status   *int    `json:"status"`
	Ms       float64 `json:"duration"`
	MemoryMB *int    `json:"memory_mb"` // nobody measures it
	User     *string `json:"user_id"`
	Queries  int64   `json:"queries"`
}

func (w *Web) answerRequests(r *http.Request, _ visitor) (any, error) {
	q, hours := r.URL.Query(), wholeOf(r, "hours", 24, 1, maxHours)
	name := strings.TrimSpace(q.Get("method") + " " + q.Get("route"))
	s := trace.Search{Kind: event.Request, Name: name, Since: since(time.Now(), hours), Limit: wholeOf(r, "limit", 20, 1, maxRequests), Within: w.latestTime}
	order, find := q.Get("order"), w.traces.Slowest
	if order == "recent" || order == "errors" {
		s.Failed = order == "errors"
		find = func(ctx context.Context, s trace.Search) (trace.Found, error) {
			newest, err := w.traces.Newest(ctx, s)
			if err != nil {
				return newest, err
			}
			s.Limit = 1
			all, err := w.traces.Slowest(ctx, s) // looks at all of them, which says how many there are
			newest.Matched, newest.Cut = all.Matched, all.Cut
			return newest, err
		}
	}
	found, err := find(r.Context(), s)
	if err != nil {
		return nil, err
	}
	requests := []requestAnswer{}
	for _, one := range found.List {
		method, route := splitRoute(one.Name)
		requests = append(requests, requestAnswer{Entry: one.MessageID, Batch: one.MessageID, At: isoTime(one.Time), Method: method, Path: cmp.Or(one.Path, route),
			Status: orNil(one.Status), Ms: round(one.Ms, 10), User: orNil(one.User), Queries: one.Queries})
	}
	return map[string]any{"requests": requests, "matched": found.Matched, "scanned_all": !found.Cut}, nil
}

type cronAnswer struct {
	Label        string      `json:"label"`
	Expression   string      `json:"expression"`
	State        string      `json:"state"` // ok, failing or missed
	StateAt      *string     `json:"state_changed_at"`
	LastStarted  *string     `json:"last_started_at"`
	LastFinished *string     `json:"last_finished_at"`
	LastMs       int64       `json:"last_duration_ms"`
	LastStatus   string      `json:"last_status"`
	LastError    *string     `json:"last_error"`
	Runs         int64       `json:"runs"`
	FailedInARow int         `json:"failures_in_row"`
	History      []runAnswer `json:"runs_history"`
}

type runAnswer struct {
	At     *string `json:"at"`
	Ms     int64   `json:"duration_ms"`
	Status string  `json:"status"` // ok or failed
	Error  *string `json:"error"`
}

// crons are the scheduled tasks that ran in the last month, the failing ones first.
func (w *Web) crons(r *http.Request, now time.Time) ([]cronAnswer, error) {
	ctx, kind := r.Context(), string(event.Cron)
	names, err := w.metrics.Names(ctx, kind, now.AddDate(0, 0, -30), now.Add(time.Hour), metric.ByCount, maxCrons)
	if err != nil {
		return nil, err
	}
	crons := []cronAnswer{}
	for _, n := range names.List {
		if n.Name == metric.Rest {
			continue
		}
		c := cronAnswer{Label: n.Name, State: "ok", LastStatus: "ok", Runs: n.Count}
		found, err := w.traces.Newest(ctx, trace.Search{Kind: event.Cron, Name: n.Name, Limit: maxRuns, Within: w.latestTime})
		if err != nil {
			return nil, err
		}
		inARow := true
		for i, run := range found.List {
			one := runAnswer{At: isoTime(run.Time), Ms: whole(run.Ms), Status: "ok"}
			if run.Outcome == event.Failed {
				one.Status = "failed"
			}
			if inARow = inARow && run.Outcome == event.Failed; inARow {
				c.FailedInARow++
				c.StateAt = one.At
			}
			if i == 0 {
				if err := w.lastRun(r, run, &c, &one); err != nil {
					return nil, err
				}
			}
			c.History = append(c.History, one)
		}
		slices.Reverse(c.History)
		crons = append(crons, c)
	}
	slices.SortStableFunc(crons, func(a, b cronAnswer) int {
		return cmp.Or(cmp.Compare(b.FailedInARow, a.FailedInARow), cmp.Compare(a.Label, b.Label))
	})
	return crons, nil
}

// lastRun adds what only the whole message says.
func (w *Web) lastRun(r *http.Request, run trace.Summary, c *cronAnswer, one *runAnswer) error {
	data, err := w.traces.Get(r.Context(), run.MessageID)
	if err != nil {
		return err
	}
	var e event.Event
	if err := json.Unmarshal(data, &e); err != nil {
		return err
	}
	facts, err := event.ReadFacts(e.Facts)
	if err != nil {
		return err
	}
	for _, f := range facts {
		if f.Name == "expression" {
			c.Expression = f.Value
		}
	}
	c.LastStarted, c.LastFinished, c.LastMs = one.At, isoTime(run.Time.Add(time.Duration(run.Ms*float64(time.Millisecond)))), one.Ms
	if run.Outcome == event.Failed {
		c.State, c.LastStatus = "failing", "failed"
		if len(e.Errors) > 0 {
			one.Error = orNil(e.Errors[0].Message)
			c.LastError = one.Error
		}
	}
	return nil
}
