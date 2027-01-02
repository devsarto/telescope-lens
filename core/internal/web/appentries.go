package web

import (
	"cmp"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"fmt"
	"maps"
	"math"
	"net/http"
	"slices"
	"strconv"
	"strings"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
	"lensd/internal/issue"
	"lensd/internal/metric"
	"lensd/internal/trace"
)

// The answers for Explore. The page calls everything an entry: a message, and each thing that happened during it. A message
// and its entries are a batch, which has the id of the message.

const (
	maxEntries   = 100 // on one page
	maxOfBatch   = 500
	slowQuery    = 100 // milliseconds
	repeatedRuns = 3   // of one statement in a batch: the page calls it N+1
	// browseTime is longer than latestTime: who searches waits for it.
	browseTime = 2 * time.Second
)

func (w *Web) addEntryAnswers(routes *http.ServeMux) {
	routes.HandleFunc("GET "+apiPath+"/entries", w.answer(w.answerEntries))
	routes.HandleFunc("GET "+apiPath+"/entries/{id}", w.answer(w.answerEntry))
	routes.HandleFunc("GET "+apiPath+"/entries/{id}/issues", w.answer(w.answerEntryIssues))
	routes.HandleFunc("GET "+apiPath+"/types", w.answer(w.answerTypes))
	routes.HandleFunc("GET "+apiPath+"/batch-tree", w.answer(w.answerTree))
	routes.HandleFunc("GET "+apiPath+"/sequence", w.answer(w.answerSequence))
}

func hashOf(sql string) string {
	sum := sha256.Sum256([]byte(sql))
	return hex.EncodeToString(sum[:16])
}

type entryRow struct {
	ID        string         `json:"uuid"`
	Sequence  int64          `json:"sequence"`
	Cursor    string         `json:"_batch_cursor,omitempty"` // where the next page begins: on the last one only
	Batch     string         `json:"batch_id"`
	Family    *string        `json:"family_hash"`
	Type      string         `json:"type"`
	Content   map[string]any `json:"content"`
	At        *string        `json:"created_at"`
	Error     string         `json:"error,omitempty"` // the first one of a message
	Stats     map[string]int `json:"batch_stats,omitempty"`
	tags      []string
	start     float64 // milliseconds since the message began
	ms        float64
	isMeasure bool // somebody measured ms
}

// The types as the page knows them, by the kinds of messages and by the types of steps.
var (
	typesOfKinds = map[event.Kind]string{event.Request: "request", event.Job: "job", event.Command: "command", event.Cron: "schedule"}
	typesOfSteps = map[string]string{"error": "exception", "http": "client_request", "cron": "schedule"}
)

func typeOfStep(step string) string { return cmp.Or(typesOfSteps[step], step) }

func rowOf(e event.Event) entryRow {
	facts := factsOf(&e)
	c := map[string]any{"duration": round(e.Ms, 100)}
	row := entryRow{ID: e.ID, Batch: e.ID, Type: typesOfKinds[e.Kind], At: isoTime(time.UnixMilli(e.Time)), Content: c, ms: e.Ms, isMeasure: true}
	set := func(name string, value any, known bool) {
		if known {
			c[name] = value
		}
	}
	if len(e.Input) > 0 {
		c["payload"] = e.Input
	}
	if i := slices.IndexFunc(e.Errors, func(err event.Error) bool { return !issue.IsOwnClass(err.Class) }); i >= 0 {
		row.Error = shorten(shortClass(e.Errors[i].Class) + ": " + e.Errors[i].Message)
	}
	switch e.Kind {
	case event.Request:
		method, route := splitRoute(e.Name)
		c["method"], c["uri"], c["response_status"] = method, cmp.Or(e.Path, route), e.Status
		set("controller_action", facts["action"], facts["action"] != "")
		memory := memoryOf(facts)
		set("memory", memory, memory > 0)
		row.tags = append(row.tags, "route:"+e.Name, "status:"+strconv.Itoa(e.Status))
	case event.Job:
		a := metric.ReadAttempt(&e)
		c["name"], c["status"], c["attempt"] = e.Name, outcomeOfJob(e, a), max(a.Number, 1)
		set("queue", a.Queue, a.Queue != "")
		set("connection", a.Connection, a.Connection != "")
		set("tries", facts["max_tries"], facts["max_tries"] != "")
		set("lens_wait_ms", a.WaitMs, a.Waited)
		for _, err := range e.Errors {
			if !issue.IsOwnClass(err.Class) {
				c["exception"] = map[string]string{"class": err.Class, "message": err.Message}
				break
			}
		}
		row.tags = append(row.tags, "job:"+e.Name)
	case event.Command:
		c["command"] = e.Name
		code := 0
		if e.Outcome == event.Failed {
			code = 1
		}
		if n, err := strconv.Atoi(facts["exit_code"]); err == nil {
			code = n
		}
		c["exit_code"] = code
	case event.Cron:
		c["command"], c["status"] = e.Name, string(e.Outcome)
		set("expression", facts["expression"], facts["expression"] != "")
	}
	for name, value := range facts {
		if !slices.Contains([]string{"action", "queue", "connection", "attempt", "max_tries", "exit_code", "expression", "wait_ms", "released", "timed_out"}, name) {
			c[name] = value
		}
		row.tags = append(row.tags, name+":"+value)
	}
	addMore(c, e.More)
	if user := signedIn(e.User); user != "" {
		c["user"] = map[string]string{"id": user}
		row.tags = append(row.tags, "Auth:"+user)
	}
	set("hostname", e.App.Host, e.App.Host != "")
	set("environment", e.App.Environment, e.App.Environment != "")
	set("release", e.App.Release, e.App.Release != "")
	row.tags = append(row.tags, "environment:"+e.App.Environment, "release:"+e.App.Release)
	return row
}

// known are the names that the page has a place for in what an application chose to send besides.
var known = []string{"headers", "ip_address", "session", "response_headers", "response", "bindings", "request_headers", "payload", "value", "parameters",
	"subject", "from", "to", "cc", "bcc", "html", "data", "changes"}

func addMore(c map[string]any, more jsontext.Value) {
	var all map[string]jsontext.Value
	if len(more) == 0 || json.Unmarshal(more, &all) != nil {
		return
	}
	for _, name := range known {
		if value, ok := all[name]; ok {
			c[name] = value
		}
	}
	if command, ok := c["command"].(string); ok && all["parameters"].Kind() == '[' {
		c["command"], _, _ = strings.Cut(command, " ") // its keys are among the parameters
	}
}

// memoryOf is in MB, and 0 when nobody measured it.
func memoryOf(facts map[string]string) float64 {
	mb, err := strconv.ParseFloat(facts["memory_mb"], 64)
	if err != nil || !(mb > 0 && mb < 1<<30) {
		return 0
	}
	return mb
}

// signedIn is empty for a visitor whom only a hash tells from the others.
func signedIn(user string) string {
	if strings.HasPrefix(user, "guest:") {
		return ""
	}
	return user
}

func factsOf(e *event.Event) map[string]string {
	facts := map[string]string{}
	list, err := event.ReadFacts(e.Facts)
	if err != nil {
		return facts // Check has dropped them then
	}
	for _, f := range list {
		facts[f.Name] = f.Value
	}
	return facts
}

// entriesOf returns a message and what happened during it, in that order.
func entriesOf(at trace.Position, e *event.Event) []entryRow {
	root := rowOf(*e)
	root.Sequence = at.ID
	rows := []entryRow{root}
	for i, step := range e.Timeline {
		row := entryRow{ID: fmt.Sprint(e.ID, ":", i), Sequence: at.ID, Batch: e.ID, Type: typeOfStep(string(step.Type)), Content: map[string]any{},
			At: isoTime(time.UnixMilli(e.Time + int64(step.At))), start: step.At, ms: step.Ms, isMeasure: step.Ms > 0}
		if user := signedIn(e.User); user != "" {
			row.tags = append(row.tags, "Auth:"+user)
		}
		fillStep(&row, e, step)
		addMore(row.Content, step.More)
		rows = append(rows, row)
	}
	return rows
}

func fillStep(row *entryRow, e *event.Event, step event.Step) {
	c := row.Content
	switch row.Type {
	case "query":
		if step.Ref == nil || *step.Ref < 0 || *step.Ref >= len(e.Queries) {
			c["sql"] = step.Text
			break
		}
		query := e.Queries[*step.Ref]
		sql := query.SQL
		if query.Connection != "" {
			c["connection"] = query.Connection
		}
		if query.File != "" {
			c["file"], c["line"] = query.File, query.Line
		}
		c["sql"], c["time"], c["slow"], c["hash"] = sql, round(step.Ms, 100), step.Ms >= slowQuery, hashOf(sql)
		row.Family, row.isMeasure = orNil(hashOf(sql)), true
	case "exception":
		if step.Ref == nil || *step.Ref < 0 || *step.Ref >= len(e.Errors) {
			c["class"] = step.Text
			break
		}
		fillError(c, e.Errors[*step.Ref])
		row.isMeasure = false
	case "log":
		level, text, ok := strings.Cut(step.Text, ": ")
		if !ok {
			level, text = "info", step.Text
		}
		c["level"], c["message"] = level, text
		row.tags = append(row.tags, "level:"+level)
	case "client_request":
		if call, ok := metric.ReadCall(step); ok {
			c["method"], c["uri"], c["duration"] = call.Method, call.Address, round(step.Ms, 100)
			if call.Status > 0 {
				c["response_status"] = call.Status
			}
			row.tags = append(row.tags, "host:"+call.Host)
		} else {
			c["uri"] = step.Text
		}
	case "cache": // such as: hit settings:shop
		c["type"], c["key"], _ = strings.Cut(step.Text, " ")
	case "event": // such as: App\Events\OrderPaid to App\Listeners\Notify@handle (queued), Closure
		name, rest, _ := strings.Cut(step.Text, " to ")
		c["name"] = name
		if rest != "" {
			listeners := []map[string]any{}
			for one := range strings.SplitSeq(rest, ", ") {
				listener, isQueued := strings.CutSuffix(one, " (queued)")
				listeners = append(listeners, map[string]any{"name": listener, "queued": isQueued})
			}
			c["listeners"] = listeners
		}
	case "notification": // such as: App\Notifications\Paid via mail to 3 receivers (1 failed)
		name, rest, _ := strings.Cut(step.Text, " via ")
		c["notification"] = name
		if channel, receivers, ok := strings.Cut(rest, " to "); ok {
			c["channel"], c["notifiable"] = channel, receivers
		}
		if step.Ms > 0 {
			c["duration"] = round(step.Ms, 100)
		}
	case "mail":
		c["mailable"], c["receivers"], _ = strings.Cut(step.Text, " to ")
		c["duration"] = round(step.Ms, 100)
	case "model": // such as: updated App\Models\Order 7 (status, total)
		action, model, _ := strings.Cut(step.Text, " ")
		model, columns, hasColumns := strings.Cut(strings.TrimSuffix(model, ")"), " (")
		c["action"], c["model"] = action, strings.Replace(model, " ", ":", 1)
		if hasColumns {
			c["changes"] = strings.Split(columns, ", ")
		}
	case "gate": // such as: denied update on App\Models\Order 7
		result, ability, _ := strings.Cut(step.Text, " ")
		ability, about, hasArguments := strings.Cut(ability, " on ")
		c["result"], c["ability"] = result, ability
		if hasArguments {
			c["arguments"] = strings.Split(about, ", ")
		}
	case "redis": // such as: get stock:7
		c["command"], c["time"] = step.Text, round(step.Ms, 100)
		row.isMeasure = true
	case "job", "command", "schedule":
		name, queue, isQueued := strings.Cut(step.Text, ", queued")
		c["name"], c["command"] = name, name
		if isQueued { // such as: App\Jobs\SendInvoice, queued on mails
			c["status"] = "queued"
			if queue = strings.TrimPrefix(queue, " on "); queue != "" {
				c["queue"] = queue
			}
		}
		if step.Ms > 0 {
			c["duration"] = round(step.Ms, 100)
		}
	default:
		c["name"], c["text"] = step.Text, step.Text
	}
}

func fillError(c map[string]any, one event.Error) {
	c["class"], c["message"] = one.Class, one.Message
	frames := []map[string]any{}
	for i, f := range one.Frames {
		class, function := splitFunction(f.Function)
		frames = append(frames, map[string]any{"file": f.File, "line": f.Line, "class": class, "function": function, "is_app_code": f.InApp})
		if i == 0 || f.InApp && c["in_app"] == nil {
			c["file"], c["line"] = f.File, f.Line
		}
		if f.InApp {
			c["in_app"] = true
		}
		if f.Code != "" && c["line_preview"] == nil {
			preview := map[string]string{}
			for n, line := range strings.Split(f.Code, "\n") {
				preview[strconv.Itoa(max(f.CodeFrom, 1)+n)] = line
			}
			c["line_preview"] = preview
		}
	}
	delete(c, "in_app")
	c["trace"] = frames
}

// splitFunction takes App\Orders->place or App\Orders::place apart.
func splitFunction(name string) (class, function string) {
	for _, sign := range []string{"->", "::"} {
		if class, function, ok := cutLast(name, sign); ok {
			return class, function
		}
	}
	return "", name
}

// wantedEntries is what somebody filters by.
type wantedEntries struct {
	words                                                 db.Words
	kind, tag, user, status, method, level, batch, family string
	sql                                                   string // that family stands for, when it is known
	since, until                                          time.Time
}

func readWanted(r *http.Request) (f wantedEntries, err error) {
	q := r.URL.Query()
	f = wantedEntries{words: db.NewWords(q.Get("q")), kind: q.Get("type"), tag: q.Get("tag"), user: q.Get("user_id"), status: q.Get("status"),
		method: strings.ToUpper(q.Get("method")), level: q.Get("log_level"), batch: q.Get("batch_id"), family: q.Get("family_hash")}
	if length, ok := map[string]time.Duration{"15m": 15 * time.Minute, "1h": time.Hour, "6h": 6 * time.Hour, "24h": 24 * time.Hour, "7d": 7 * 24 * time.Hour, "30d": 30 * 24 * time.Hour}[q.Get("time_range")]; ok {
		f.since = time.Now().Add(-length)
		return f, nil
	}
	if from := q.Get("date_from"); from != "" {
		if f.since, err = time.ParseInLocation(time.DateOnly, from, time.Local); err != nil {
			return f, wrong("The first day is no date.")
		}
	}
	if to := q.Get("date_to"); to != "" {
		if f.until, err = time.ParseInLocation(time.DateOnly, to, time.Local); err != nil {
			return f, wrong("The last day is no date.")
		}
		f.until = f.until.AddDate(0, 0, 1).Add(-time.Millisecond)
	}
	return f, nil
}

func (f wantedEntries) matches(row *entryRow) bool {
	c := row.Content
	text := func(name string) string {
		if c[name] == nil {
			return ""
		}
		return fmt.Sprint(c[name])
	}
	switch {
	case f.kind != "" && row.Type != f.kind, f.family != "" && (row.Family == nil || *row.Family != f.family), f.batch != "" && row.Batch != f.batch,
		f.tag != "" && !slices.Contains(row.tags, f.tag), f.user != "" && !slices.Contains(row.tags, "Auth:"+f.user),
		f.status != "" && text("response_status") != f.status && text("status") != f.status,
		f.method != "" && text("method") != f.method, f.level != "" && text("level") != f.level:
		return false
	}
	if len(f.words) == 0 {
		return true
	}
	return f.words.In(row.ID, row.Type, text("method"), text("uri"), text("name"), text("command"), text("sql"), text("class"), text("message"), text("file"), text("mailable"),
		text("text"), text("key"), text("controller_action"), text("queue"), text("response_status"), strings.Join(row.tags, "\n"))
}

// kinds are the messages in which there can be one.
func (f wantedEntries) kinds() []event.Kind {
	for kind, name := range typesOfKinds {
		if name == f.kind {
			return []event.Kind{kind}
		}
	}
	return nil
}

// containing is what the JSON of a message must have when one of its entries matches: SQLite looks for that faster. What
// JSON writes differently is left out, which only makes it slower.
func (f wantedEntries) containing() (texts []string) {
	add := func(text string) {
		if text != "" && !strings.ContainsFunc(text, func(r rune) bool { return r < ' ' || r > '~' || strings.ContainsRune("\"\\<>&", r) }) {
			texts = append(texts, text)
		}
	}
	add(f.user)
	if f.status != processed { // the page's word for the outcome ok
		add(f.status)
	}
	add(f.level)
	add(f.sql)
	if _, value, ok := strings.Cut(f.tag, ":"); ok {
		add(value)
	}
	for _, word := range f.words {
		// These are in no message as they are shown: types and the names of tags.
		if !strings.Contains(word, ":") && !slices.Contains(slices.Collect(maps.Values(typesOfKinds)), word) && !slices.Contains(slices.Collect(maps.Values(typesOfSteps)), word) {
			add(word)
		}
	}
	return texts
}

func (f wantedEntries) browse(after trace.Position) trace.Browse {
	return trace.Browse{Containing: f.containing(), Kinds: f.kinds(), After: after, Since: f.since, Until: f.until, Within: browseTime}
}

// found are the entries of one message that somebody wants to see in a list. Without a type and words that is the message
// itself; a kind of work is always a message, also when it is a step of another one.
func (f wantedEntries) found(at trace.Position, e *event.Event) (found []entryRow) {
	rows := entriesOf(at, e)
	if f.kind == "" && len(f.words) == 0 {
		if !slices.ContainsFunc(rows, func(row entryRow) bool { return f.matches(&row) }) {
			return nil
		}
		rows[0].Stats = map[string]int{}
		for _, row := range rows {
			rows[0].Stats[row.Type]++
		}
		return rows[:1]
	}
	if f.kinds() != nil {
		rows = rows[:1]
	}
	for i := range rows {
		if f.matches(&rows[i]) {
			found = append(found, rows[i])
		}
	}
	slices.Reverse(found) // the newest first, as the messages
	return found
}

// cursor is a place in the list: a message, and how many of its entries were shown.
type cursor struct {
	trace.Position
	shown int
}

func (c cursor) String() string { return fmt.Sprintf("%d.%d.%d", c.Time.UnixMilli(), c.ID, c.shown) }

func readCursor(text string) (c cursor, err error) {
	if text == "" {
		return c, nil
	}
	var at int64
	if _, err := fmt.Sscanf(text, "%d.%d.%d", &at, &c.ID, &c.shown); err != nil || at < 0 || c.shown < 0 {
		return cursor{}, wrong("The next page cannot be found. Search again.")
	}
	c.Time = time.UnixMilli(at)
	return c, nil
}

func (w *Web) answerEntries(r *http.Request, _ visitor) (any, error) {
	f, err := readWanted(r)
	if err != nil {
		return nil, err
	}
	from, err := readCursor(r.URL.Query().Get("before_sequence"))
	if err != nil {
		return nil, err
	}
	if f.sql, err = w.statementOf(r.Context(), f.family); err != nil {
		return nil, err
	}
	limit, entries, hasMore := wholeOf(r, "limit", 50, 1, maxEntries), []entryRow{}, false
	last := from
	take := func(at trace.Position, e *event.Event) bool {
		found := f.found(at, e)
		shown := 0
		if at.ID == from.ID { // some of these were on the page before
			shown = min(from.shown, len(found))
		}
		for _, row := range found[shown:] {
			if len(entries) == limit {
				hasMore = true
				return false
			}
			entries = append(entries, row)
			shown++
			last = cursor{at, shown}
		}
		return true
	}
	if f.batch != "" {
		e, err := w.message(r.Context(), f.batch)
		if err != nil {
			return nil, err
		}
		take(trace.Position{Time: time.UnixMilli(e.Time)}, &e)
	} else {
		after := from.Position
		if from.ID > 0 {
			after.ID++ // that message once more
		}
		done, err := w.traces.Each(r.Context(), f.browse(after), take)
		if err != nil {
			return nil, err
		}
		if done.Cut {
			hasMore, last = true, cursor{done.Last, maxOfBatch * 10}
		}
	}
	var next, until *string // what the page cannot know when nothing was found so far
	if hasMore {
		next = orNil(last.String())
		if len(entries) > 0 {
			entries[len(entries)-1].Cursor = *next
		} else {
			until = isoTime(last.Time)
		}
	}
	return map[string]any{"entries": entries, "total": len(entries), "has_more": hasMore, "cursor": next, "looked_until": until}, nil
}

func (w *Web) answerEntry(r *http.Request, _ visitor) (any, error) {
	batch, _, _ := strings.Cut(r.PathValue("id"), ":")
	e, err := w.message(r.Context(), batch)
	if err != nil {
		return nil, err
	}
	for _, row := range entriesOf(trace.Position{}, &e) {
		if row.ID == r.PathValue("id") {
			return map[string]any{"entry": row}, nil
		}
	}
	return nil, errNoPage
}

type entryIssueAnswer struct {
	ID      int64  `json:"id"`
	Class   string `json:"short_class"`
	Message string `json:"message"`
}

// answerEntryIssues says which issues the whole message is a part of, whichever of its entries is asked for.
func (w *Web) answerEntryIssues(r *http.Request, _ visitor) (any, error) {
	batch, _, _ := strings.Cut(r.PathValue("id"), ":")
	e, err := w.message(r.Context(), batch)
	if err != nil {
		return nil, err
	}
	members, err := w.issues.OfMessage(r.Context(), e)
	if err != nil {
		return nil, err
	}
	issues := []entryIssueAnswer{}
	for _, m := range members {
		if m.IssueID == 0 || slices.ContainsFunc(issues, func(a entryIssueAnswer) bool { return a.ID == m.IssueID }) {
			continue
		}
		first := issue.Issue{Class: m.Errors[0].Class, Message: m.Errors[0].Message}
		issues = append(issues, entryIssueAnswer{m.IssueID, shortClass(first.Class), shorten(messageOf(first))})
	}
	return map[string]any{"issues": issues}, nil
}

// statementOf finds the statement that a hash stands for. It is empty when nobody knows it any more.
func (w *Web) statementOf(ctx context.Context, hash string) (sql string, err error) {
	if hash == "" {
		return "", nil
	}
	err = w.metrics.Each(ctx, metric.Query, time.Time{}, time.Now().Add(time.Hour), func(at metric.At) {
		if sql == "" && hashOf(at.Name) == hash {
			sql = at.Name
		}
	})
	return sql, err
}

type typeAnswer struct {
	Type  string `json:"type"`
	Count int64  `json:"count"`
}

// answerTypes says how many entries of each type there are. For whole days the sums of the hours know it. Filtered, or for
// a short time, it counts them, as far as the list would look.
func (w *Web) answerTypes(r *http.Request, _ visitor) (any, error) {
	f, err := readWanted(r)
	if err != nil {
		return nil, err
	}
	f.kind, f.words = "", nil
	counts, cut := map[string]int64{}, trace.Browsed{}
	if f.tag != "" || f.user != "" || !f.since.IsZero() && time.Since(f.since) <= 6*time.Hour {
		cut, err = w.traces.Each(r.Context(), f.browse(trace.Position{}), func(at trace.Position, e *event.Event) bool {
			for _, row := range entriesOf(at, e) {
				if f.matches(&row) {
					counts[row.Type]++
				}
			}
			return true
		})
	} else {
		err = w.countTypes(r.Context(), f, counts)
	}
	types := []typeAnswer{}
	for _, name := range slices.Sorted(maps.Keys(counts)) {
		types = append(types, typeAnswer{name, counts[name]})
	}
	slices.SortStableFunc(types, func(a, b typeAnswer) int { return cmp.Compare(b.Count, a.Count) })
	return map[string]any{"types": types, "cut": cut.Cut}, err
}

func (w *Web) countTypes(ctx context.Context, f wantedEntries, counts map[string]int64) error {
	until := f.until
	if until.IsZero() {
		until = time.Now().Add(time.Hour)
	}
	for kind, name := range typesOfKinds {
		from := f.since
		oldest, ok, err := w.traces.Oldest(ctx, kind) // the sums go back further than the messages
		if err != nil {
			return err
		}
		if !ok {
			continue
		}
		if oldest.After(from) {
			from = oldest
		}
		if err := w.metrics.Each(ctx, string(kind), from.Truncate(time.Hour), until, func(at metric.At) { counts[name] += at.Count }); err != nil {
			return err
		}
	}
	oldest := time.Time{}
	for kind := range typesOfKinds {
		at, ok, err := w.traces.Oldest(ctx, kind)
		if err != nil {
			return err
		}
		if ok && (oldest.IsZero() || at.Before(oldest)) {
			oldest = at
		}
	}
	if f.since.After(oldest) {
		oldest = f.since
	}
	return w.metrics.Each(ctx, metric.Step, oldest.Truncate(time.Hour), until, func(at metric.At) {
		if name := typeOfStep(at.Name); !slices.Contains(slices.Collect(maps.Values(typesOfKinds)), name) {
			counts[name] += at.Count
		}
	})
}

// placeAnswer is where in the code something happened.
type placeAnswer struct {
	File     string `json:"file"`
	Line     int    `json:"line"`
	Class    string `json:"class"`
	Function string `json:"function"`
}

// stepRow is an entry as the timeline and the tree show it.
type stepRow struct {
	entryRow
	Start      float64          `json:"start_ms"` // since the message began
	Own        *float64         `json:"duration_own_ms"`
	Origin     *placeAnswer     `json:"origin"`
	IsSlow     bool             `json:"is_slow"`
	MemoryKB   *int             `json:"memory_kb"`
	Trace      *string          `json:"traceparent"`
	WaitMs     *float64         `json:"queue_wait_ms,omitempty"`
	Duplicates int              `json:"duplicate_count,omitzero"`
	IsNPlusOne bool             `json:"is_n_plus_one"`
	Stack      []map[string]any `json:"stack"`
	File       *string          `json:"file"`
	Line       *int             `json:"line"`
}

type batchSummary struct {
	Queries    int     `json:"total_queries"`
	Ms         float64 `json:"total_db_ms"`
	Slow       int     `json:"slow_count"`
	Duplicates int     `json:"duplicate_groups"`
	NPlusOne   int     `json:"n_plus_one"`
	PeakMemory *int    `json:"peak_memory_kb"`
}

// batch is a message with all that happened, and what started it.
type batch struct {
	message event.Event
	trigger *event.Event // of a job: what put it on its queue
	rows    []stepRow
	total   int
	summary batchSummary
}

func (w *Web) batch(r *http.Request, id string) (b batch, err error) {
	if id == "" {
		return b, wrong("Say which batch.")
	}
	if b.message, err = w.message(r.Context(), id); err != nil {
		return b, err
	}
	if b.message.Kind == event.Job && b.message.Trace != "" {
		earlier, err := readMessages(w.traces.Before(r.Context(), b.message.Trace, time.UnixMilli(b.message.Time), linkedAtMost))
		if err != nil {
			return b, err
		}
		for _, one := range earlier {
			if one.ID != b.message.ID && one.Kind != event.Job {
				b.trigger = &one
				break
			}
		}
	}
	rows := entriesOf(trace.Position{}, &b.message)
	// What took long is noted when it ends. Shown is when it began.
	slices.SortStableFunc(rows[1:], func(a, b entryRow) int { return cmp.Compare(a.start, b.start) })
	runs := map[string]int{}
	for _, q := range b.message.Queries { // not from the steps: of many only the last are kept
		runs[hashOf(q.SQL)] += int(q.N)
		b.summary.Queries += int(q.N)
		b.summary.Ms += q.Ms
	}
	if mb, ok := rows[0].Content["memory"].(float64); ok {
		kb := int(math.Round(mb * 1024))
		b.summary.PeakMemory = &kb
	}
	for _, row := range rows {
		b.rows = append(b.rows, newStepRow(row, &b.message, runs))
		if row.ID == b.message.ID {
			b.rows[len(b.rows)-1].MemoryKB = b.summary.PeakMemory
		}
		if last := b.rows[len(b.rows)-1]; row.Type == "query" && last.IsSlow {
			b.summary.Slow++
		}
	}
	for _, n := range runs {
		if n >= 2 {
			b.summary.Duplicates++
		}
		if n >= repeatedRuns {
			b.summary.NPlusOne++
		}
	}
	b.summary.Ms = round(b.summary.Ms, 100)
	b.total = len(b.rows)
	b.rows = b.rows[:min(maxOfBatch, len(b.rows))]
	return b, nil
}

func newStepRow(row entryRow, e *event.Event, runs map[string]int) stepRow {
	s := stepRow{entryRow: row, Start: round(row.start, 100), Stack: []map[string]any{}}
	if row.isMeasure {
		s.Own = new(float64)
		*s.Own = round(row.ms, 100)
	}
	if row.ID == e.ID {
		s.Trace = orNil(e.Trace)
		if wait, ok := row.Content["lens_wait_ms"].(float64); ok {
			s.WaitMs = &wait
		}
	}
	if row.Family != nil {
		s.Duplicates = max(runs[*row.Family], 1)
		s.IsNPlusOne = s.Duplicates >= repeatedRuns
	}
	s.IsSlow, _ = row.Content["slow"].(bool)
	if file, ok := row.Content["file"].(string); ok {
		line, _ := row.Content["line"].(int)
		s.File, s.Line, s.Origin = &file, orNil(line), &placeAnswer{File: file, Line: line}
		if frames, ok := row.Content["trace"].([]map[string]any); ok {
			s.Stack = frames[:min(20, len(frames))]
			for _, f := range frames {
				if f["file"] == file && f["line"] == line {
					s.Origin.Class, _ = f["class"].(string)
					s.Origin.Function, _ = f["function"].(string)
					break
				}
			}
		}
	}
	return s
}

// primary is what the page shows on top: what started a job, or else the message itself.
func (b batch) primary() stepRow {
	if b.trigger == nil {
		return b.rows[0]
	}
	return newStepRow(rowOf(*b.trigger), b.trigger, nil)
}

func (w *Web) answerTree(r *http.Request, _ visitor) (any, error) {
	b, err := w.batch(r, r.URL.Query().Get("batch_id"))
	if err != nil {
		return nil, err
	}
	first, grouped := b.primary(), map[string][]stepRow{}
	for _, row := range b.rows {
		if row.ID != first.ID {
			grouped[row.Type] = append(grouped[row.Type], row)
		}
	}
	return map[string]any{"batch_id": b.message.ID, "dispatch_batch_id": b.startedBy(), "total": b.total, "truncated": b.total > len(b.rows), "limit": maxOfBatch,
		"primary": first, "grouped": grouped, "query_summary": b.summary}, nil
}

func (b batch) startedBy() *string {
	if b.trigger == nil {
		return nil
	}
	return &b.trigger.ID
}

func (w *Web) answerSequence(r *http.Request, _ visitor) (any, error) {
	b, err := w.batch(r, r.URL.Query().Get("batch_id"))
	if err != nil {
		return nil, err
	}
	first, rows := b.primary(), b.rows
	if b.trigger != nil {
		rows = append([]stepRow{first}, rows...)
	}
	answer := map[string]any{"batch_id": b.message.ID, "dispatch_batch_id": b.startedBy(), "total": b.total, "truncated": b.total > len(b.rows), "limit": maxOfBatch,
		"primary_uuid": first.ID, "route": nil, "duration_ms": round(b.message.Ms, 100), "duration_measured": true, "job": nil, "entries": rows, "summary": b.summary, "findings": b.findings()}
	of := &b.message
	if b.trigger != nil {
		of = b.trigger
	}
	if of.Kind == event.Request {
		method, route := splitRoute(of.Name)
		answer["route"] = map[string]string{"method": method, "route": route}
	}
	if b.message.Kind == event.Job {
		answer["job"], err = w.jobOf(r.Context(), b.message)
	}
	return answer, err
}

type attemptAnswer struct {
	Attempt   int      `json:"attempt"`
	Outcome   string   `json:"outcome"`
	StartedAt *string  `json:"started_at"`
	Ms        float64  `json:"duration_ms"`
	WaitMs    *float64 `json:"wait_ms"`
	Exception *string  `json:"exception"`
	Batch     string   `json:"batch_id"`
}

func newAttempt(e event.Event) attemptAnswer {
	a := metric.ReadAttempt(&e)
	one := attemptAnswer{Attempt: max(a.Number, 1), Outcome: outcomeOfJob(e, a), StartedAt: isoTime(time.UnixMilli(e.Time)), Ms: round(e.Ms, 100), Batch: e.ID}
	if a.Waited {
		one.WaitMs = &a.WaitMs
	}
	if len(e.Errors) > 0 {
		one.Exception = orNil(e.Errors[0].Class)
	}
	return one
}

// jobOf has all attempts of a job that are still here. They share the trace of what started it, and its name.
func (w *Web) jobOf(ctx context.Context, e event.Event) (any, error) {
	all, err := readMessages(w.traces.ByTrace(ctx, e.Trace, time.UnixMilli(e.Time), linkedAtMost))
	if err != nil {
		return nil, err
	}
	this, a := newAttempt(e), metric.ReadAttempt(&e)
	attempts := []attemptAnswer{}
	for _, one := range all {
		if other := metric.ReadAttempt(&one); one.Kind == event.Job && other.JobKey == a.JobKey &&
			(one.ID == e.ID || other.Number != a.Number && !slices.ContainsFunc(attempts, func(x attemptAnswer) bool { return x.Attempt == other.Number })) {
			attempts = append(attempts, newAttempt(one))
		}
	}
	if len(attempts) == 0 {
		attempts = append(attempts, this)
	}
	slices.SortStableFunc(attempts, func(a, b attemptAnswer) int { return cmp.Compare(a.Attempt, b.Attempt) })
	return map[string]any{"run_attempt": this.Attempt, "uuid": e.ID, "name": e.Name, "status": this.Outcome,
		"connection": orNil(a.Connection), "queue": orNil(a.Queue), "attempt": this.Attempt, "duration_ms": this.Ms, "queue_wait_ms": this.WaitMs, "attempts": attempts}, nil
}

type findingAnswer struct {
	Severity string `json:"severity"`
	Type     string `json:"type"`
	Message  string `json:"message"`
}

func plural(n int, one, more string) string {
	if n == 1 {
		return one
	}
	return more
}

func (b batch) findings() (list []findingAnswer) {
	s, ms := b.summary, b.message.Ms
	if s.NPlusOne > 0 {
		list = append(list, findingAnswer{"high", "n_plus_one", fmt.Sprintf("%d quer%s ran again and again (N+1). Loading the relation at once saves them.", s.NPlusOne, plural(s.NPlusOne, "y", "ies"))})
	} else if s.Duplicates > 0 {
		list = append(list, findingAnswer{"medium", "duplicate_queries", fmt.Sprintf("%d quer%s ran more than once.", s.Duplicates, plural(s.Duplicates, "y", "ies"))})
	}
	if s.Slow > 0 {
		list = append(list, findingAnswer{"high", "slow_queries", fmt.Sprintf("%d slow quer%s, of %d ms or more.", s.Slow, plural(s.Slow, "y", "ies"), slowQuery)})
	} else if s.Ms > 500 {
		list = append(list, findingAnswer{"medium", "high_db_time", fmt.Sprintf("%v ms in the database, in %d quer%s.", round(s.Ms, 10), s.Queries, plural(s.Queries, "y", "ies"))})
	}
	if ms > 2000 {
		list = append(list, findingAnswer{"medium", "slow_request", fmt.Sprintf("It took %v s, more than 2 s.", round(ms/1000, 10))})
	}
	if len(list) == 0 {
		list = append(list, findingAnswer{"info", "ok", "No performance issues detected."})
	}
	return list
}
