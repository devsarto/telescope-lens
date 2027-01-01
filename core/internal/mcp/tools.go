package mcp

import (
	"context"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"fmt"
	"regexp"
	"strconv"
	"strings"
	"time"
)

const (
	usualLimit = 20
	maxLimit   = 50
)

// tool is what a client lists, and how it is answered.
type tool struct {
	Name        string         `json:"name"`
	Title       string         `json:"title"`
	Description string         `json:"description"`
	Arguments   jsontext.Value `json:"inputSchema"`
	Hints       hints          `json:"annotations"`

	answer func(context.Context, *answer, jsontext.Value) error
}

// hints tell a client when to ask the person first. "openWorldHint" is left out, which means yes: the answers have text
// from strangers.
type hints struct {
	ReadOnly    bool  `json:"readOnlyHint"`
	Destructive *bool `json:"destructiveHint,omitzero"`
	Idempotent  bool  `json:"idempotentHint,omitzero"`
}

// The parts of a schema that several tools have.
const (
	sinceField = `"since":{"type":"string","description":"Such as 30m, 24h or 7d ago, or a time: 2026-12-31T18:00:00Z"}`
	partField  = `"part":{"type":"string","enum":["overview","stack","timeline","statements","input"],"description":"Default overview, which has the beginning of each of the others. stack also has the calls in libraries"}`
	fromField  = `"from":{"type":"integer","minimum":1,"description":"Where to go on in a part, as an answer said"}`
	limitField = `"limit":{"type":"integer","minimum":1,"maximum":50,"description":"Default 20"}`
)

func (s *Server) makeTools(lens Lens) []tool {
	q := questions{lens, s}
	reads := hints{ReadOnly: true}
	list := []tool{
		{"list_issues", "List issues", "Errors of the application and of browsers, grouped by cause: what is broken, how often, since when, and where in the code. " +
			"The one that happened last comes first. Use it for \"what is broken\", \"what is new since the deploy\" and \"which errors are on production\".",
			object("", `"status":{"type":"string","enum":["open","resolved","all"],"description":"Default open"}`, sinceField,
				`"only_new":{"type":"boolean","description":"With since: only those that never happened before it"}`,
				`"environment":{"type":"string","description":"Such as production: issues that happened there since they were new or last came back. Times, counts, since and only_new are of all environments together, so this with since does not mean that it happened there since then. Issues whose environment is not known are left out"}`,
				`"text":{"type":"string","description":"Words in the class, message or file"}`,
				`"before":{"type":"string","description":"Where to go on, as an answer said"}`, limitField),
			reads, with(q.listIssues)},
		{"get_issue", "Show an issue", "One issue: the message, the stack with file and line of the application's own code, the release and Git commit that ran, its newest errors, " +
			"and the request, job or command it happened in with the timeline, database statements and input. Use it to find the cause of an error.",
			object("id", `"id":{"type":"integer","description":"From list_issues or search"}`,
				`"error":{"type":"integer","description":"An older error of this issue, as an answer said. Default the newest"}`, partField, fromField),
			reads, with(q.getIssue)},
		{"list_runs", "List requests, jobs, commands or cron runs", "Single requests, queued jobs, commands or cron runs, the latest or the slowest first, each with its id, time, result and duration. " +
			"Use it for \"which requests failed\", \"the slowest jobs today\" or \"what did this user do\". For which route or job is slow in general use top_costs.",
			object("", `"kind":{"type":"string","enum":["request","job","command","cron"],"description":"Default request"}`,
				`"order":{"type":"string","enum":["latest","slowest"],"description":"Default latest"}`,
				`"failed":{"type":"boolean","description":"Only failed ones. A request fails with status 500 or more"}`,
				`"name":{"type":"string","description":"The exact name, such as GET /orders/{id} or App\\Jobs\\SendInvoice"}`,
				`"text":{"type":"string","description":"Words in the name, path or user id"}`,
				`"min_ms":{"type":"number","description":"Only those that took this long or longer"}`, sinceField,
				`"before":{"type":"string","description":"Only older ones: a time, or where to go on as an answer said"}`, limitField),
			reads, with(q.listRuns)},
		{"get_run", "Show a request, job, command or cron run", "One request, job, command or cron run: result, duration, facts, errors with their stack, timeline of queries, log lines and HTTP calls, " +
			"database statements, input, and what else the same action caused. Use it to find out why one was slow or failed.",
			object("id", `"id":{"type":"string","description":"32 characters, from list_runs, get_issue or search"}`, partField, fromField),
			reads, with(q.getRun)},
		{"top_costs", "What costs most", "Routes, jobs, commands, cron runs or database statements with how often they ran, failed and how long they took, the most expensive first. " +
			"Use it for \"what is slow\", \"which queries take the most time\" and \"what fails most\". It counts every run, also those whose details are deleted. " +
			"For \"is it slower since yesterday\" ask twice, with since 48h and until 24h, and with since 24h.",
			object("", `"kind":{"type":"string","enum":["request","job","command","cron","statement"],"description":"Default request, which is by route. statement is SQL"}`,
				`"name":{"type":"string","description":"Only this one, by its exact name, such as GET /orders/{id}"}`,
				`"order":{"type":"string","enum":["total","count","failed","slowest"],"description":"Total time (default), how often, how often failed, or the slowest single run"}`,
				`"since":{"type":"string","description":"Such as 1h, 24h (default) or 30d ago, or a time. Counted in whole hours"}`,
				`"until":{"type":"string","description":"The end, written like since, which it needs. Default now"}`, limitField),
			reads, with(q.topCosts)},
		{"find_commit", "Find the commit that broke it", "Which commit likely caused an issue, who made it and when: the version that it began or came back with, the version before it, how sure that is, " +
			"and the exact git commands to run in the repository to see who last changed these lines, what was there before, and what changed in between. " +
			"Use it for \"who broke this\", \"which commit\", \"since when\" and \"what changed\". It takes an issue, or a run that failed or is slow.",
			object("", `"issue":{"type":"integer","description":"From list_issues or search"}`, `"run":{"type":"string","description":"Instead of issue: 32 characters, from list_runs or get_issue"}`),
			reads, with(q.findCommit)},
		{"search", "Search", "Finds a text in issues, routes, jobs, commands, database statements, paths and user ids, or what has an id of 32 characters: a request, or all with one trace id. " +
			"Use it when a person gives a word or an id and not a kind.",
			object("text", `"text":{"type":"string","description":"All words must be there, in any order"}`),
			reads, with(q.search)},
	}
	if lens.SetStatus != nil {
		no := false
		list = append(list, tool{"set_issue_status", "Resolve or open an issue", "Marks an issue as resolved, or opens it again, for everybody who uses this Lens. " +
			"Only when the person asks for it. A resolved issue opens again by itself when it happens once more.",
			object("id status", `"id":{"type":"integer"}`, `"status":{"type":"string","enum":["resolved","open"]}`),
			hints{Destructive: &no, Idempotent: true}, with(q.setStatus)})
	}
	return list
}

// object is a JSON Schema. needed are the names of fields, with a space between them.
func object(needed string, fields ...string) jsontext.Value {
	required := ""
	if needed != "" {
		required = `,"required":["` + strings.ReplaceAll(needed, " ", `","`) + `"]`
	}
	return jsontext.Value(`{"type":"object","additionalProperties":false,"properties":{` + strings.Join(fields, ",") + `}` + required + `}`)
}

// with reads the arguments of a tool.
func with[A any](do func(context.Context, *answer, A) error) func(context.Context, *answer, jsontext.Value) error {
	return func(ctx context.Context, a *answer, arguments jsontext.Value) error {
		var args A
		if len(arguments) > 0 {
			if err := json.Unmarshal(arguments, &args, lenient, json.RejectUnknownMembers(true)); err != nil {
				return explain(err)
			}
		}
		return do(ctx, a, args)
	}
}

// explain says which argument is wrong, without the types of Go.
func explain(err error) error {
	var wrong *json.SemanticError
	if !errors.As(err, &wrong) {
		return Problem("The arguments must be an object as the tool describes it, without a name twice.")
	}
	name := own("")
	if pointer := string(wrong.JSONPointer); pointer != "" {
		name = " " + recorded(strings.TrimPrefix(pointer, "/"), 50)
	}
	if errors.Is(err, json.ErrUnknownName) {
		return Problem("This tool has no argument" + name + ".")
	}
	return Problem("The argument" + name + " has the wrong type: the tool describes which one it needs.")
}

// use runs a tool. What goes wrong is an answer too, so that the assistant can ask in another way.
func (s *Server) use(ctx context.Context, t tool, arguments jsontext.Value) callResult {
	a := newAnswer(s.now())
	err := t.answer(ctx, a, arguments)
	var problem Problem
	switch {
	case err == nil:
	case errors.As(err, &problem):
		a = &answer{}
		a.say("%s", own(problem))
	case errors.Is(err, context.DeadlineExceeded) || ctx.Err() != nil:
		a = &answer{}
		a.say("Lens stopped after %s: ask for a shorter time, or for less.", own(s.callTime.String()))
	default:
		s.log.Error("a question failed", "tool", t.Name, "error", err)
		a = newAnswer(s.now())
		a.say("Lens could not read its database: %s", err)
	}
	if a.left > 0 {
		a.note("%s did not fit: ask for one part, or for less.", count(a.left, "more line"))
	}
	return callResult{result: complete(s.version), Content: []content{{"text", a.text.String()}}, IsError: err != nil}
}

var ago = regexp.MustCompile(`^(\d{1,5})\s*([mhdw])$`)

var units = map[string]time.Duration{"m": time.Minute, "h": time.Hour, "d": 24 * time.Hour, "w": 7 * 24 * time.Hour}

// readTime takes 30m, 24h, 7d or 2w before now, a day, or a time with its zone. Nothing is the zero time.
func readTime(name own, text string, now time.Time) (time.Time, error) {
	text = strings.TrimSpace(text)
	if text == "" {
		return time.Time{}, nil
	}
	if parts := ago.FindStringSubmatch(text); parts != nil {
		n, _ := strconv.Atoi(parts[1]) // digits only, and few
		return now.Add(-time.Duration(n) * units[parts[2]]), nil
	}
	for _, layout := range []string{time.RFC3339, "2006-01-02 15:04:05 MST", time.DateOnly} {
		if t, err := time.Parse(layout, text); err == nil && t.Year() >= 1970 && (layout != "2006-01-02 15:04:05 MST" || strings.HasSuffix(text, " UTC")) {
			return t, nil
		}
	}
	return time.Time{}, Problem(fmt.Sprintf("%s must be such as 30m, 24h or 7d, or a time with its zone, such as 2026-12-31T18:00:00Z.", name))
}

var place = regexp.MustCompile(`^(\d{1,15})-(\d{1,18})$`)

// readPosition takes what Position.write wrote, or a time.
func readPosition(text string, now time.Time) (Position, error) {
	if parts := place.FindStringSubmatch(text); parts != nil {
		ms, _ := strconv.ParseInt(parts[1], 10, 64)
		id, _ := strconv.ParseInt(parts[2], 10, 64)
		return Position{time.UnixMilli(ms), id}, nil
	}
	t, err := readTime("before", text, now)
	if err != nil || t.IsZero() {
		return Position{}, err
	}
	return Position{Time: t}, nil
}

func limitOf(asked int) int {
	if asked <= 0 {
		return usualLimit
	}
	return min(asked, maxLimit)
}

// oneOf returns the first choice for nothing.
func oneOf(name own, asked string, choices ...string) (string, error) {
	if asked == "" {
		return choices[0], nil
	}
	for _, one := range choices {
		if asked == one {
			return one, nil
		}
	}
	return "", Problem(fmt.Sprintf("%s must be one of: %s.", name, strings.Join(choices, ", ")))
}
