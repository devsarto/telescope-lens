// Package pest writes a test for Pest, in PHP, that fails while an error of a Laravel application is there: it sends the
// request again, or runs the command again. It is the only part of the core that knows Laravel, and nothing but the button
// "Write test" needs it. Everything that came from the application is written as a PHP string or a comment that cannot be
// left.
package pest

import (
	"cmp"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"fmt"
	"regexp"
	"slices"
	"strings"

	"lensd/internal/event"
	"lensd/internal/issue"
	"lensd/internal/mask"
)

const maxShown = 15 // statements

// Write makes the test. in is the message of the newest error that is kept; nil when there is none any more.
func Write(i issue.Issue, in *event.Event) string {
	t := &test{issue: i, in: in}
	switch {
	case i.Source == issue.Performance:
		t.skeleton("This is a performance issue: nothing throws, so there is no exception to wait for. Count the queries or measure the time instead.")
	case i.Source == issue.Logged:
		t.skeleton("This is a line in the log: nothing throws, so there is no exception to wait for. Use Log::spy() and say which line must not be written.")
	case in == nil:
		t.skeleton("Lens does not have the request or command of this error any more, so there is nothing to run again.")
	case in.Kind == event.Request:
		t.request()
	case in.Kind == event.Command:
		t.command()
	default:
		t.skeleton("It happened in neither a request nor a command (in a job, say), so it cannot be run again here.")
	}
	return "<?php\n\nuse Illuminate\\Support\\Facades\\Exceptions;\n\n" + t.header() + "\n" + t.String()
}

type test struct {
	strings.Builder
	issue issue.Issue
	in    *event.Event
}

func (t *test) line(format string, values ...any) {
	fmt.Fprintf(t, format, values...)
	t.WriteByte('\n')
}

func (t *test) header() string {
	i, head := t.issue, &test{}
	head.line("%s", comment(fmt.Sprintf("// Issue #%d: %s: %s", i.ID, i.Class, mask.Text(i.Message))))
	seen := fmt.Sprintf("// Seen %d times by %d users, last at %s", i.Count, i.Users, i.LastSeen.UTC().Format("2006-01-02 15:04 UTC"))
	if i.LastRelease != "" {
		seen += " in release " + i.LastRelease
	}
	head.line("%s", comment(seen+"."))
	if i.Place != "" {
		head.line("%s", comment("// Thrown at "+i.Place))
	}
	head.line("// Written by Lens from what it recorded. It fails while the exception is still reported, or is")
	head.line("// marked incomplete where it needs you first. Needs Laravel 11.4+ (Exceptions::fake).")
	return head.String()
}

func (t *test) begin(name string) { t.line("it(%s, function () {", text(name)) }
func (t *test) end()              { t.line("});") }

func (t *test) request() {
	method, _, ok := strings.Cut(t.in.Name, " ")
	if !ok || method != strings.ToUpper(method) {
		method = "GET"
	}
	t.begin(fmt.Sprintf("does not fail like issue #%d on %s", t.issue.ID, t.in.Name))
	t.line("    Exceptions::fake();\n")
	t.line("    // What was sent, as Lens recorded it. Masked values ([redacted], [email] …) need real ones.")
	t.line("    $payload = %s;\n", literal(t.in.Input, 1))
	if t.in.User != "" {
		t.line("%s", comment("    // It failed for user "+t.in.User+". Sign in as a user like them, then delete the incomplete mark:"))
		t.line("    // $this->actingAs(User::factory()->create());")
		t.line("    $this->markTestIncomplete(%s);\n", text("Sign in as a user like user "+t.in.User+" first."))
	}
	t.statements()
	t.line("    $response = $this->json(%s, %s, $payload);\n", text(method), text(cmp.Or(t.in.Path, "/")))
	t.line("    // When the issue was recorded it answered %d.", t.in.Status)
	// These mean that it stopped before the code that failed. The one it gave then can be what the code answers on purpose.
	var stopped []string
	for _, status := range []int{401, 403, 404, 419} {
		if status != t.in.Status {
			stopped = append(stopped, fmt.Sprint(status))
		}
	}
	t.line("    expect(in_array($response->status(), [%s], true))->toBeFalse(%s);", strings.Join(stopped, ", "),
		text("The request did not reach the code: sign in, seed the rows it reads, or pass the check first."))
	t.line("    Exceptions::assertNotReported(%s);", text(t.issue.Class))
	t.end()
}

func (t *test) command() {
	t.begin(fmt.Sprintf("does not fail like issue #%d in artisan %s", t.issue.ID, t.in.Name))
	t.line("    Exceptions::fake();\n")
	t.statements()
	t.line("    $this->artisan(%s, %s)->assertSuccessful();", text(t.in.Name), literal(t.in.Input, 1))
	t.line("    Exceptions::assertNotReported(%s);", text(t.issue.Class))
	t.end()
}

func (t *test) skeleton(why string) {
	t.begin(fmt.Sprintf("does not fail like issue #%d", t.issue.ID))
	t.line("    // %s", why)
	t.line("%s", comment("    // It happened in: "+cmp.Or(mask.Text(t.issue.Culprit), "unknown")))
	t.line("    // Write the steps that lead to it, then assert what should happen instead.")
	t.line("    $this->markTestIncomplete(%s);", text("Reproduce "+t.issue.Class+": "+mask.Text(t.issue.Message)))
	t.end()
}

// bookkeeping is what the framework reads and writes for itself: nobody has to put rows there for the test.
var bookkeeping = regexp.MustCompile("(?i)\\b(?:from|into|update|join)\\s+[`\"\\[]?(?:sessions|cache|cache_locks|jobs|job_batches|failed_jobs)[`\"\\]]?(?:\\s|$|\\()")

func (t *test) statements() {
	queries := slices.DeleteFunc(slices.Clone(t.in.Queries), func(q event.Query) bool { return bookkeeping.MatchString(q.SQL) })
	if len(queries) == 0 {
		return
	}
	t.line("    // Statements it ran. Seed the rows they read:")
	for _, q := range queries[:min(maxShown, len(queries))] {
		sql := []rune(mask.Text(q.SQL))
		t.line("%s", comment("    //   "+string(sql[:min(300, len(sql))])))
	}
	if more := len(queries) - maxShown; more > 0 {
		t.line("    //   … and %d more", more)
	}
	t.line("")
}

var lineEnds = regexp.MustCompile(`[\r\n\x{2028}\x{2029}]+`)

// comment is one line of comment: no text can end it, or leave PHP with ?>.
func comment(line string) string {
	return strings.ReplaceAll(lineEnds.ReplaceAllString(line, " "), "?>", "? >")
}

var escaped = strings.NewReplacer(`\`, `\\`, `'`, `\'`)

// text is a PHP string. Between ' nothing else has a meaning.
func text(s string) string { return "'" + escaped.Replace(s) + "'" }

// literal writes JSON as PHP. What is no JSON is an empty array, as is nothing.
func literal(data jsontext.Value, depth int) string {
	kind := data.Kind()
	switch kind {
	case '{', '[':
	case '"':
		var s string
		if json.Unmarshal(data, &s) != nil {
			return "null"
		}
		return text(s)
	case 't', 'f', 'n', '0':
		return strings.TrimSpace(string(data)) // the same word, or number, in both
	default:
		return "[]"
	}

	inside, out := strings.Repeat("    ", depth+1), &strings.Builder{}
	reader := jsontext.NewDecoder(strings.NewReader(string(data)))
	if _, err := reader.ReadToken(); err != nil {
		return "[]"
	}
	for reader.PeekKind() != '}' && reader.PeekKind() != ']' {
		name := ""
		if kind == '{' {
			token, err := reader.ReadToken()
			if err != nil {
				return "[]"
			}
			name = text(token.String()) + " => "
		}
		value, err := reader.ReadValue()
		if err != nil {
			return "[]"
		}
		out.WriteString(inside + name + literal(value, depth+1) + ",\n")
	}
	if out.Len() == 0 {
		return "[]"
	}
	return "[\n" + out.String() + strings.Repeat("    ", depth) + "]"
}
