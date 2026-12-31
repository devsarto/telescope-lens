package event

import (
	"os"
	"path/filepath"
	"reflect"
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
		if _, err := Parse(line); err != nil {
			t.Errorf("%s: %v", name, err)
		}
		if strings.Count(string(line), "\n") != 1 {
			t.Errorf("%s: must be one line", name)
		}
	}
}

// Each invalid example must be refused for the reason it was written for, not for another mistake.
func TestInvalidExamples(t *testing.T) {
	reasons := map[string]string{
		"app-missing":              "app.sdk.name: missing",
		"environment-too-long":     "app.environment: 101 bytes",
		"error-class-missing":      "errors[0].class: missing",
		"error-message-too-long":   "errors[0].message: 2001 bytes",
		"errors-missing":           "errors: an error needs",
		"errors-too-many":          "errors: 11 entries",
		"frame-file-missing":       "errors[0].frames[0].file: missing",
		"frame-line-below-zero":    "errors[0].frames[0].line: ",
		"frames-too-many":          "errors[0].frames: 101 entries",
		"id-missing":               "id: ",
		"id-not-hex":               "id: ",
		"json-cut-off":             "json: ",
		"json-empty-line":          "json: ",
		"json-name-twice":          "json: ",
		"json-not-an-object":       "json: ",
		"json-not-utf8":            "json: ",
		"json-two-messages":        "json: ",
		"kind-missing":             "kind: ",
		"kind-unknown":             `kind: "visit"`,
		"ms-below-zero":            "ms: ",
		"ms-missing":               "ms: ",
		"name-missing":             "name: missing",
		"name-too-long":            "name: 201 bytes",
		"outcome-missing":          "outcome: ",
		"outcome-unknown":          "outcome: ",
		"queries-too-many":         "queries: 201 entries",
		"query-ms-below-zero":      "queries[0].ms: ",
		"query-n-missing":          "queries[0].n: ",
		"query-sql-missing":        "queries[0].sql: missing",
		"query-sql-too-long":       "queries[0].sql: 2001 bytes",
		"release-too-long":         "app.release: 201 bytes",
		"sdk-version-missing":      "app.sdk.version: missing",
		"status-missing":           "status: ",
		"status-out-of-range":      "status: 99",
		"time-in-seconds":          "time: 1798740000",
		"time-is-text":             "json: ",
		"time-missing":             "time: ",
		"timeline-ms-below-zero":   "timeline[0].ms: ",
		"timeline-ref-below-zero":  "timeline[0].ref: ",
		"timeline-ref-missing":     "timeline[0].ref: ",
		"timeline-ref-to-no-error": "timeline[0].ref: ",
		"timeline-ref-to-no-query": "timeline[0].ref: ",
		"timeline-text-too-long":   "timeline[0].text: 1001 bytes",
		"timeline-too-many":        "timeline: 501 entries",
		"timeline-type-missing":    "timeline[0].type: missing",
		"trace-all-zeros":          "trace: ",
		"trace-too-short":          "trace: ",
		"user-too-long":            "user: 201 bytes",
		"v-missing":                "v: 0",
		"v-unknown":                "v: 2",
	}
	lines := readExamples(t, "invalid")
	for name, line := range lines {
		reason, listed := reasons[name]
		if !listed {
			t.Errorf("%s: add the reason it must be refused for", name)
			continue
		}
		if _, err := Parse(line); err == nil {
			t.Errorf("%s: accepted", name)
		} else if !strings.HasPrefix(err.Error(), reason) {
			t.Errorf("%s: refused with %q, want %q", name, err, reason)
		}
	}
	for name := range reasons {
		if lines[name] == nil {
			t.Errorf("%s: the example is gone", name)
		}
	}
}

func TestParseReadsEveryField(t *testing.T) {
	line := `{"v":1,"id":"000000000000000000000000000000a1","kind":"request","time":1798740000123,
		"trace":"4bf92f3577b34da6a3ce929d0e0e4736",
		"app":{"release":"1.4.0","environment":"production","sdk":{"name":"example","version":"2.0.0"}},
		"name":"GET /orders/{id}","outcome":"failed","status":500,"ms":84.5,"user":"42",
		"errors":[{"class":"Declined","message":"No","frames":[{"file":"a.x","line":8,"column":3,"function":"pay","in_app":true}]}],
		"queries":[{"sql":"select ?","n":3,"ms":1.5}],
		"timeline":[{"type":"query","at":3.5,"ms":0.5,"ref":0,"text":"t"}]}`
	first := 0
	want := Event{
		V: 1, ID: "000000000000000000000000000000a1", Kind: Request, Time: 1798740000123,
		Trace: "4bf92f3577b34da6a3ce929d0e0e4736",
		App:   App{Release: "1.4.0", Environment: "production", SDK: SDK{Name: "example", Version: "2.0.0"}},
		Name:  "GET /orders/{id}", Outcome: Failed, Status: 500, Ms: 84.5, User: "42",
		Errors: []Error{{Class: "Declined", Message: "No", Frames: []Frame{
			{File: "a.x", Line: 8, Column: 3, Function: "pay", InApp: true}}}},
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
	fits += strings.Repeat(" ", MaxLine-len(fits))

	if _, err := Parse([]byte(fits + "\n")); err != nil {
		t.Errorf("a line of exactly the limit: %v", err)
	}
	if _, err := Parse([]byte(fits + " \n")); err == nil || !strings.HasPrefix(err.Error(), "line: ") {
		t.Errorf("one byte over the limit: got %v", err)
	}
}

func FuzzParse(f *testing.F) {
	for _, folder := range []string{"valid", "invalid"} {
		for _, line := range readExamples(f, folder) {
			f.Add(line)
		}
	}
	f.Fuzz(func(t *testing.T, line []byte) {
		e, err := Parse(line)
		if err == nil && e.Validate() != nil {
			t.Errorf("Parse returned an event that is not valid: %v", e.Validate())
		}
	})
}
