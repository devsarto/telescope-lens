package event

import (
	"encoding/json/jsontext"
	"encoding/json/v2"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"strings"
	"testing"
)

const examples = "../../../protocol"

func readExamples(t testing.TB, folder string) map[string][]byte {
	t.Helper()
	paths, err := filepath.Glob(filepath.Join(examples, folder, "*.json"))
	if err != nil {
		t.Fatal(err)
	}
	if len(paths) == 0 {
		t.Fatalf("no examples in %s", folder)
	}
	lines := map[string][]byte{}
	for _, path := range paths {
		line, err := os.ReadFile(path)
		if err != nil {
			t.Fatal(err)
		}
		lines[strings.TrimSuffix(filepath.Base(path), ".json")] = line
	}
	return lines
}

func TestValidExamples(t *testing.T) {
	for name, line := range readExamples(t, "valid") {
		if e, err := Parse(line); err != nil {
			t.Errorf("%s: %v", name, err)
		} else if e.DetailsDropped && name != "details-dropped" {
			t.Errorf("%s: details were dropped: %v", name, firstError(e.validateDetails(), e.validateInput()))
		}
		if strings.Count(string(line), "\n") != 1 {
			t.Errorf("%s: must be one line", name)
		}
	}
}

// Each invalid example must be refused for the reason it was written for, not for another mistake.
func TestInvalidExamples(t *testing.T) {
	checkReasons(t, "invalid", map[string]string{
		"app-missing":                 "app.sdk.name: missing",
		"environment-too-long":        "app.environment: 101 bytes",
		"error-class-missing":         "errors[0].class: missing",
		"error-class-too-long":        "errors[0].class: 301 bytes",
		"error-message-too-long":      "errors[0].message: 2001 bytes",
		"errors-missing":              "errors: an error needs",
		"errors-too-many":             "errors: 11 entries",
		"frame-column-below-zero":     "errors[0].frames[0].column: ",
		"frame-column-too-high":       "errors[0].frames[0].column: ",
		"frame-file-too-long":         "errors[0].frames[0].file: 1001 bytes",
		"frame-function-too-long":     "errors[0].frames[0].function: 301 bytes",
		"frame-line-below-zero":       "errors[0].frames[0].line: ",
		"frame-line-too-high":         "errors[0].frames[0].line: ",
		"frames-too-many":             "errors[0].frames: 101 entries",
		"id-missing":                  "id: ",
		"id-not-hex":                  "id: ",
		"id-null":                     "id: ",
		"id-too-long":                 "id: ",
		"json-cut-off":                "json: ",
		"json-empty-line":             "json: ",
		"json-name-twice":             "json: ",
		"json-not-an-object":          "json: ",
		"json-not-utf8":               "json: ",
		"json-two-messages":           "json: ",
		"kind-missing":                "kind: ",
		"kind-unknown":                `kind: "visit"`,
		"ms-below-zero":               "ms: ",
		"ms-missing":                  "ms: missing",
		"ms-null":                     "ms: missing",
		"ms-too-high":                 "ms: 3.1536000001e+10",
		"name-missing":                "name: missing",
		"name-null":                   "name: missing",
		"name-too-long":               "name: 201 bytes",
		"outcome-missing":             "outcome: ",
		"outcome-skipped-for-request": "outcome: ",
		"outcome-unknown":             "outcome: ",
		"path-too-long":               "path: 1001 bytes",
		"release-too-long":            "app.release: 201 bytes",
		"sdk-name-missing":            "app.sdk.name: missing",
		"sdk-name-too-long":           "app.sdk.name: 101 bytes",
		"sdk-version-missing":         "app.sdk.version: missing",
		"sdk-version-too-long":        "app.sdk.version: 101 bytes",
		"status-missing":              "status: ",
		"status-out-of-range":         "status: 99",
		"status-too-high":             "status: 600",
		"time-in-seconds":             "time: 1798740000",
		"time-is-text":                "json: ",
		"time-missing":                "time: ",
		"time-too-high":               "time: 10000000000000",
		"time-too-low":                "time: 999999999999",
		"trace-all-zeros":             "trace: ",
		"trace-too-long":              "trace: ",
		"trace-too-short":             "trace: ",
		"user-too-long":               "user: 201 bytes",
		"v-missing":                   "v: 0",
		"v-unknown":                   "v: 2",
	}, func(line []byte) error {
		_, err := Parse(line)
		return err
	})
}

func TestRepairedExamples(t *testing.T) {
	checkReasons(t, "repaired", map[string]string{
		"error-first-is-a-cause":   "errors[0].cause: ",
		"input-not-an-object":      "input: must",
		"input-too-deep":           "input: more than 20 levels",
		"input-too-long":           "input: 16385 bytes",
		"queries-too-many":         "queries: 201 entries",
		"query-ms-below-zero":      "queries[0].ms: ",
		"query-ms-too-high":        "queries[0].ms: ",
		"query-n-missing":          "queries[0].n: ",
		"query-n-too-high":         "queries[0].n: ",
		"query-sql-missing":        "queries[0].sql: missing",
		"query-sql-too-long":       "queries[0].sql: 2001 bytes",
		"timeline-at-too-high":     "timeline[0].at: ",
		"timeline-at-too-low":      "timeline[0].at: ",
		"timeline-ms-below-zero":   "timeline[0].ms: ",
		"timeline-ms-too-high":     "timeline[0].ms: ",
		"timeline-ref-below-zero":  "timeline[0].ref: ",
		"timeline-ref-missing":     "timeline[0].ref: ",
		"timeline-ref-to-no-error": "timeline[0].ref: ",
		"timeline-ref-to-no-query": "timeline[0].ref: ",
		"timeline-text-too-long":   "timeline[0].text: 1001 bytes",
		"timeline-too-many":        "timeline: 501 entries",
		"timeline-type-missing":    "timeline[0].type: missing",
		"timeline-type-too-long":   "timeline[0].type: 51 bytes",
	}, func(line []byte) error {
		e, err := decode(line)
		if err != nil {
			return err
		}
		return firstError(e.validateDetails(), e.validateInput(), e.validateCause())
	})

	for name, line := range readExamples(t, "repaired") {
		e, err := Parse(line)
		if err != nil {
			t.Errorf("%s: refused: %v", name, err)
			continue
		}
		if !e.DetailsDropped || e.Queries != nil || e.Timeline != nil || e.Input != nil || e.validateCause() != nil {
			t.Errorf("%s: details were not dropped: %+v", name, e)
		}
	}
}

func checkReasons(t *testing.T, folder string, reasons map[string]string, refuse func([]byte) error) {
	t.Helper()
	lines := readExamples(t, folder)
	for name, line := range lines {
		reason, listed := reasons[name]
		if !listed {
			t.Errorf("%s: add the reason it breaks the rules", name)
			continue
		}
		if err := refuse(line); err == nil {
			t.Errorf("%s: no error", name)
		} else if !strings.HasPrefix(err.Error(), reason) {
			t.Errorf("%s: got %q, want %q", name, err, reason)
		}
	}
	for name := range reasons {
		if lines[name] == nil {
			t.Errorf("%s: the example is gone", name)
		}
	}
}

// A bad detail costs only the details it belongs with: never the error, nor the other kind of detail.
func TestBadDetailsKeepTheRest(t *testing.T) {
	good := `{"v":1,"id":"000000000000000000000000000000a1","kind":"job","time":1798740000123,
		"app":{"sdk":{"name":"example","version":"2"}},"name":"Pay","outcome":"failed","ms":1,
		"errors":[{"class":"Declined"}],"queries":[{"sql":"select 1","n":1}],"timeline":[{"type":"query","ref":0}],"input":{"a":1}}`
	for name, test := range map[string]struct {
		from, to       string
		queries, input bool
	}{
		"nothing wrong": {"", "", true, true},
		"bad query":     {`"n":1`, `"n":9223372036854775807`, false, true},
		"bad step":      {`"ref":0`, `"ref":5`, false, true},
		"bad input":     {`{"a":1}`, `[]`, true, false},
	} {
		e, err := Parse([]byte(strings.Replace(good, test.from, test.to, 1)))
		if err != nil {
			t.Errorf("%s: %v", name, err)
			continue
		}
		if len(e.Errors) != 1 || e.Errors[0].Class != "Declined" {
			t.Errorf("%s: the error is lost", name)
		}
		if (e.Queries != nil) != test.queries || (e.Timeline != nil) != test.queries || (e.Input != nil) != test.input {
			t.Errorf("%s: kept queries %v, timeline %v, input %s", name, e.Queries, e.Timeline, e.Input)
		}
		if dropped := !test.queries || !test.input; e.DetailsDropped != dropped {
			t.Errorf("%s: DetailsDropped is %v", name, e.DetailsDropped)
		}
	}
}

// What the README promises the SDK: with the details and the other errors left out, the line fits.
func TestOneErrorAtEveryLimitFits(t *testing.T) {
	long := func(limit int) string { return strings.Repeat("\x01", limit) } // 1 byte, 6 when escaped
	frame := Frame{File: long(maxFile), Line: maxPosition, Column: maxPosition, Function: long(maxFunction), InApp: true}
	e := Event{
		V: Version, ID: strings.Repeat("f", 32), Kind: Request, Time: maxTime, Trace: strings.Repeat("f", 32),
		App:  App{Release: long(maxRelease), Environment: long(maxEnvironment), SDK: SDK{Name: long(maxSDK), Version: long(maxSDK)}},
		Name: long(maxName), Path: long(maxPath), Outcome: Failed, Status: 599, Ms: maxMs, User: long(maxUser),
		Errors:         []Error{{Class: long(maxClass), Message: long(maxMessage), Frames: slices.Repeat([]Frame{frame}, maxFrames)}},
		DetailsDropped: true,
	}
	line, err := json.Marshal(e)
	if err != nil {
		t.Fatal(err)
	}
	if escaped := strings.Count(string(line), `\u0001`); escaped < maxFrames*(maxFile+maxFunction) {
		t.Fatalf("only %d characters are escaped", escaped)
	}
	t.Logf("%d of %d bytes", len(line), MaxLine)
	if _, err := Parse(line); err != nil {
		t.Error(err)
	}
}

func TestSkippedTookNoTime(t *testing.T) {
	line := strings.Replace(string(readExamples(t, "valid")["cron-skipped"]), `"ms":0`, `"ms":5`, 1)
	e, err := Parse([]byte(line))
	if err != nil {
		t.Fatal(err)
	}
	if e.Ms != 0 {
		t.Errorf("ms is %v", e.Ms)
	}
}

func TestNullIsLeftOut(t *testing.T) {
	e, err := Parse(readExamples(t, "valid")["null-is-left-out"])
	if err != nil {
		t.Fatal(err)
	}
	if e.Trace != "" || e.Input != nil || e.DetailsDropped {
		t.Errorf("got %+v", e)
	}
}

func TestParseReadsEveryField(t *testing.T) {
	line := `{"v":1,"id":"000000000000000000000000000000a1","kind":"request","time":1798740000123,
		"trace":"4bf92f3577b34da6a3ce929d0e0e4736",
		"app":{"release":"1.4.0","environment":"production","sdk":{"name":"example","version":"2.0.0"}},
		"name":"GET /orders/{id}","outcome":"failed","status":500,"ms":84.5,"user":"42",
		"path":"/orders/7","input":{"a":[1]},"details_dropped":true,
		"errors":[{"class":"Declined","message":"No","frames":[{"file":"a.x","line":8,"column":3,"function":"pay","in_app":true}]},{"class":"Timeout","cause":true}],
		"queries":[{"sql":"select ?","n":3,"ms":1.5}],
		"timeline":[{"type":"query","at":3.5,"ms":0.5,"ref":0,"text":"t"}]}`
	first := 0
	want := Event{
		V: 1, ID: "000000000000000000000000000000a1", Kind: Request, Time: 1798740000123,
		Trace: "4bf92f3577b34da6a3ce929d0e0e4736",
		App:   App{Release: "1.4.0", Environment: "production", SDK: SDK{Name: "example", Version: "2.0.0"}},
		Name:  "GET /orders/{id}", Outcome: Failed, Status: 500, Ms: 84.5, User: "42",
		Path: "/orders/7", Input: jsontext.Value(`{"a":[1]}`), DetailsDropped: true,
		Errors: []Error{{Class: "Declined", Message: "No", Frames: []Frame{
			{File: "a.x", Line: 8, Column: 3, Function: "pay", InApp: true}}}, {Class: "Timeout", Cause: true}},
		Queries:  []Query{{SQL: "select ?", N: 3, Ms: 1.5}},
		Timeline: []Step{{Type: StepQuery, At: 3.5, Ms: 0.5, Ref: &first, Text: "t"}},
	}
	got, err := Parse([]byte(line))
	if err != nil {
		t.Fatal(err)
	}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("got  %+v\nwant %+v", got, want)
	}
}

func TestLongestLine(t *testing.T) {
	message := string(readExamples(t, "valid")["request-smallest"])
	fits := strings.TrimSuffix(message, "\n")
	fits += strings.Repeat(" ", 1_048_576-len(fits)) // the README's number, not MaxLine, so that a change is noticed

	if _, err := Parse([]byte(fits + "\n")); err != nil {
		t.Errorf("a line of exactly the limit: %v", err)
	}
	if _, err := Parse([]byte(fits + " \n")); err == nil || !strings.HasPrefix(err.Error(), "line: ") {
		t.Errorf("one byte over the limit: got %v", err)
	}
}

func FuzzParse(f *testing.F) {
	for _, folder := range []string{"valid", "invalid", "repaired"} {
		for _, line := range readExamples(f, folder) {
			f.Add(line)
		}
	}
	f.Fuzz(func(t *testing.T, line []byte) {
		e, err := Parse(line)
		if err != nil {
			return
		}
		if err := firstError(e.validate(), e.validateDetails(), e.validateInput(), e.validateCause()); err != nil {
			t.Errorf("Parse returned an event that is not valid: %v", err)
		}
	})
}
