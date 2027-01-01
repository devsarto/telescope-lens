package sentry

import (
	"bytes"
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"math"
	"net/http/httptest"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"strings"
	"testing"
	"time"
	"unicode/utf8"

	"lensd/internal/event"
)

const (
	id    = "0123456789abcdef0123456789abcdef"
	trace = "4bf92f3577b34da6a3ce929d0e0e4736"
)

var now = time.UnixMilli(1_798_740_000_000)

func envelope(payload string) string {
	return fmt.Sprintf("{\"event_id\":\"%s\"}\n{\"type\":\"event\",\"length\":%d}\n%s\n", id, len(payload), payload)
}

func read(t *testing.T, text string) event.Event {
	t.Helper()
	e, _, err := Read(strings.NewReader(text), now)
	if err != nil || e == nil {
		t.Fatalf("got %v, %v", e, err)
	}
	return *e
}

// The examples are what a real page sent, see browser_test.go in cmd/lensd. All data in them is made up.
func TestRecordedEnvelopes(t *testing.T) {
	for name, want := range map[string]struct {
		classes  []string
		message  string
		function string
		steps    int
	}{
		"typeerror":      {[]string{"TypeError"}, "Cannot read properties of undefined (reading 'total')", "xh", 4},
		"rangeerror":     {[]string{"RangeError"}, "no stock left for [email]", "", 5},
		"error":          {[]string{"Error", "TypeError"}, "payment failed", "", 6},
		"message":        {[]string{"Message"}, "the visitor left the checkout", "Yn", 7},
		"aggregateerror": {[]string{"AggregateError", "ReferenceError", "SyntaxError", "ReferenceError", "SyntaxError"}, "All promises were rejected", "ng", 8},
	} {
		data, err := os.ReadFile("testdata/browser-" + name + ".envelope")
		if err != nil {
			t.Fatal(err)
		}
		e := read(t, string(data))
		var classes []string
		for _, failure := range e.Errors {
			classes = append(classes, failure.Class)
			if failure.Cause != (len(classes) > 1) {
				t.Errorf("%s: %s has cause %v", name, failure.Class, failure.Cause)
			}
		}
		if !reflect.DeepEqual(classes, want.classes) || e.Errors[0].Message != want.message || len(e.Timeline) != want.steps {
			t.Errorf("%s: %+v", name, e)
		}
		if frame := e.Errors[0].Frames[0]; frame.Function != want.function || frame.Line == 0 || frame.Column == 0 || !frame.InApp {
			t.Errorf("%s: the deepest frame is %+v", name, frame)
		}
		if e.Kind != event.Failure || len(e.Trace) != 32 || e.Name != "/checkout" || e.Path != "/checkout" || e.User != "42" ||
			e.App != (event.App{Release: "1.4.0", Environment: "production", SDK: event.SDK{Name: "sentry.javascript.browser", Version: "11.30.0"}}) {
			t.Errorf("%s: %+v", name, e)
		}
		if text := fmt.Sprintf("%+v", e); strings.Contains(text, "made-up-secret") || strings.Contains(text, "ada") || strings.Contains(text, "203.0.113.7") {
			t.Errorf("%s is not masked: %s", name, text)
		}
	}
}

func TestOtherItemsArePassedOver(t *testing.T) {
	recorded, err := os.ReadFile("testdata/browser-skipped.envelope")
	if err != nil {
		t.Fatal(err)
	}
	mixed := "{}\n{\"type\":\"attachment\",\"length\":5}\na\nb\nc\n{\"type\":\"session\"}\n{}\n" +
		"{\"type\":\"event\"}\n{\"message\":\"x\"}\n{\"type\":\"unheard_of\",\"length\":0}\n\n{\"type\":\"client_report\"}\n{}"
	for _, test := range []struct {
		text    string
		found   bool
		skipped int
	}{
		{string(recorded), false, 1},
		{mixed, true, 4},
		{"{}", false, 0},
		{"{}\n\n\n", false, 0},
		{envelope(`{"message":"x"}`) + strings.TrimPrefix(envelope(`{"message":"second"}`), `{"event_id":"`+id+`"}`+"\n"), true, 1},
		// Wrong after the event: the event is kept.
		{envelope(`{"message":"x"}`) + "not json\n", true, 0},
		{envelope(`{"message":"x"}`) + "{\"type\":\"attachment\",\"length\":50}\nabc", true, 1},
		{"{}\n" + strings.Repeat("{}\n\n", 1000), false, maxItems + 1},
		{"{}\n" + strings.Repeat("{}\n\n", maxItems), false, maxItems},
		{"{}\n" + strings.Repeat("{}\n\n", maxItems-1) + "{\"type\":\"event\"}\n{\"message\":\"x\"}\n", true, maxItems - 1},
		{"{}\n" + strings.Repeat("{}\n\n", maxItems) + "{\"type\":\"event\"}\n{\"message\":\"x\"}\n", false, maxItems + 1},
	} {
		e, skipped, err := Read(strings.NewReader(test.text), now)
		if err != nil || (e != nil) != test.found || skipped != test.skipped {
			t.Errorf("%.60q: got %v, %d, %v", test.text, e, skipped, err)
		}
	}
}

func TestBrokenEnvelopesAreRefused(t *testing.T) {
	for _, text := range []string{
		"", "\n", "not json\n", "[]\n", "{}\nnot json\n",
		"{}\n{\"type\":\"event\"}\n",
		"{}\n{\"type\":\"event\"}\n{\"message\":\"cut of",
		"{}\n{\"type\":\"event\",\"length\":100}\n{\"message\":\"x\"}\n",
		"{}\n{\"type\":\"event\",\"length\":3}\n{\"message\":\"x\"}\n",
		"{}\n{\"type\":\"event\",\"length\":-1}\n{\"message\":\"x\"}\n",
		"{}\n{\"type\":\"session\",\"length\":-1}\n{}\n",
		"{}\n{\"type\":\"session\",\"length\":9223372036854775807}\n{}\n",
		"{}\n{\"type\":\"event\"}\n{}\n",
		"{}\n{\"type\":\"event\"}\n{\"exception\":{\"values\":[]}}\n",
	} {
		if e, _, err := Read(strings.NewReader(text), now); err == nil || e != nil {
			t.Errorf("%q: got %v, %v", text, e, err)
		}
	}
	for _, text := range []string{
		`{"a":"` + strings.Repeat("x", maxHeader) + `"}`,
		envelope(`{"message":"` + strings.Repeat("x", maxEvent) + `"}`),
		"{}\n{\"type\":\"event\"}\n{\"message\":\"" + strings.Repeat("x", maxEvent) + "\"}\n",
	} {
		if _, _, err := Read(strings.NewReader(text), now); !errors.Is(err, ErrTooLong) {
			t.Errorf("%d bytes: got %v", len(text), err)
		}
	}
}

func TestOrderOfErrorsAndFrames(t *testing.T) {
	e := read(t, envelope(`{"exception":{"values":[
		{"type":"Cause","value":"why"},
		{"type":"Thrown","value":"what","stacktrace":{"frames":[
			{"filename":"https://a.example/lib.js","function":"outer","lineno":3,"colno":4,"in_app":false},
			{"abs_path":"https://a.example/app.js","function":"?","lineno":1,"colno":2},
			{"filename":"<anonymous>","function":"Array.map","in_app":true}]}}]}}`))
	want := []event.Error{
		{Class: "Thrown", Message: "what", Frames: []event.Frame{
			{Function: "Array.map", InApp: true},
			{File: "https://a.example/app.js", Line: 1, Column: 2, InApp: true}, // in_app is missing
			{File: "https://a.example/lib.js", Line: 3, Column: 4, Function: "outer"},
		}},
		{Class: "Cause", Message: "why", Cause: true},
	}
	if !reflect.DeepEqual(e.Errors, want) {
		t.Errorf("got %+v", e.Errors)
	}
}

func TestLongListsKeepWhatIsNearest(t *testing.T) {
	var exceptions, frames, crumbs []string
	for n := range 350 {
		exceptions = append(exceptions, fmt.Sprintf(`{"type":"E%d"}`, n))
		frames = append(frames, fmt.Sprintf(`{"function":"f%d"}`, n))
		crumbs = append(crumbs, fmt.Sprintf(`{"message":"m%d"}`, n))
	}
	exceptions[349] = `{"type":"E349","stacktrace":{"frames":[` + strings.Join(frames, ",") + `]}}`
	e := read(t, envelope(`{"exception":[`+strings.Join(exceptions, ",")+`],"breadcrumbs":[`+strings.Join(crumbs, ",")+`]}`))
	deepest := e.Errors[0].Frames
	if len(e.Errors) != 10 || e.Errors[0].Class != "E349" || e.Errors[9].Class != "E340" ||
		len(deepest) != 100 || deepest[0].Function != "f349" || deepest[99].Function != "f250" ||
		len(e.Timeline) != 100 || e.Timeline[0].Text != "m250" || e.Timeline[99].Text != "m349" || !e.DetailsDropped {
		t.Errorf("got %+v", e)
	}
}

func TestMessages(t *testing.T) {
	for payload, want := range map[string]event.Error{
		`{"message":"hello"}`:                                    {Class: "Message", Message: "hello"},
		`{"logentry":{"message":"a %s","formatted":"a b"}}`:      {Class: "Message", Message: "a b"},
		`{"message":{"message":"hello"}}`:                        {Class: "Message", Message: "hello"},
		`{"exception":{"values":[{"value":"x"}]},"message":"x"}`: {Class: "Message", Message: "x"},
		`{"exception":{"values":[{"value":"x"}]}}`:               {Class: "Error", Message: "x"},
		`{"exception":[{"type":"E"}],"message":"x"}`:             {Class: "E"},
	} {
		if e := read(t, envelope(payload)); !reflect.DeepEqual(e.Errors, []event.Error{want}) {
			t.Errorf("%s: got %+v", payload, e.Errors)
		}
	}
}

// Each value is wrong in its own way, and the error is kept.
func TestOddValuesDoNotCostTheError(t *testing.T) {
	for _, odd := range []string{
		`null`, `true`, `17`, `-1`, `1e999`, `-1e300`, `1.5`, `"text"`, `""`, `[]`, `[1,null,[],{}]`, `{}`, `{"values":7}`, `{"values":{"values":[]}}`,
		`{"values":[7,{"stacktrace":7},{"stacktrace":{"frames":[7,{"lineno":"x"}]}}]}`, "\"\xff\xfe\"", `"\ud800"`, `"\u0000"`,
	} {
		for _, field := range []string{
			"event_id", "timestamp", "release", "environment", "transaction", "sdk", "message", "logentry", "breadcrumbs", "request", "user", "contexts", "extra",
		} {
			e := read(t, envelope(fmt.Sprintf(`{"exception":[{"type":"E","value":"kept"}],"%s":%s}`, field, odd)))
			if e.Errors[0].Message != "kept" {
				t.Errorf("%s %s: %+v", field, odd, e)
			}
		}
		read(t, envelope(fmt.Sprintf(`{"message":"kept","exception":%s}`, odd)))
		for _, field := range []string{"filename", "function", "lineno", "colno", "in_app"} {
			read(t, envelope(fmt.Sprintf(`{"exception":[{"type":"E","stacktrace":{"frames":[{"%s":%s}]}}]}`, field, odd)))
		}
		for _, field := range []string{"timestamp", "type", "category", "level", "message", "data"} {
			e := read(t, envelope(fmt.Sprintf(`{"message":"x","timestamp":1798740000,"breadcrumbs":[{"message":"kept","%s":%s}]}`, field, odd)))
			if len(e.Timeline) != 1 || e.DetailsDropped {
				t.Errorf("%s %s: the timeline is lost: %+v", field, odd, e)
			}
		}
	}
	read(t, envelope(`{"message":"twice","message":"twice"}`))
}

func TestLongAndBrokenText(t *testing.T) {
	long := strings.Repeat("é€ ", 2500)
	payload := strings.ReplaceAll(`{"event_id":"L","release":"L","environment":"L","transaction":"L","sdk":{"name":"L","version":"L"},"user":{"id":"L"},
		"request":{"url":"https://a.example/L"},"exception":[{"type":"L","value":"L","stacktrace":{"frames":[{"filename":"L","function":"L"}]}}],
		"breadcrumbs":[{"category":"L","message":"L"}]}`, "L", long)
	e := read(t, envelope(payload))
	if len(e.Errors[0].Message) < 1990 || len(e.Timeline) != 1 {
		t.Errorf("too much was cut: %+v", e)
	}
	e = read(t, envelope("{\"message\":\"a\xffb\\ud83dc\"}"))
	if got := e.Errors[0].Message; got != "a\uFFFDb\uFFFDc" || !utf8.ValidString(got) {
		t.Errorf("got %q", got)
	}
}

func TestIDsAndTrace(t *testing.T) {
	header := `{"event_id":"` + id + `","trace":{"trace_id":"` + trace + `"}}` + "\n{\"type\":\"event\"}\n"
	other := strings.Repeat("ab", 16)
	for payload, want := range map[string][2]string{
		`{"message":"x"}`: {id, trace},
		`{"message":"x","event_id":"ABABABAB-abab-abab-abab-abababababab","contexts":{"trace":{"trace_id":"` + other + `"}}}`: {other, other},
	} {
		if e := read(t, header+payload); e.ID != want[0] || e.Trace != want[1] {
			t.Errorf("%s: got %s %s", payload, e.ID, e.Trace)
		}
	}
	zeros := strings.Repeat("0", 32)
	e := read(t, "{}\n{\"type\":\"event\"}\n"+`{"message":"x","event_id":"no","contexts":{"trace":{"trace_id":"`+zeros+`"}}}`)
	if len(e.ID) != 32 || e.Trace != "" {
		t.Errorf("got %q %q", e.ID, e.Trace)
	}
}

func TestTime(t *testing.T) {
	const minute = 60_000
	at := now.UnixMilli()
	seconds := func(ms int64) string { return fmt.Sprintf("%.3f", float64(ms)/1000) }
	stamp := func(ms int64) string { return `"` + time.UnixMilli(ms).UTC().Format("2006-01-02T15:04:05.000Z") + `"` }
	for name, test := range map[string]struct {
		timestamp, sentAt string
		want              int64
	}{
		"right clock":        {seconds(at - 500), stamp(at - 100), at - 500},
		"as text":            {stamp(at - 500), stamp(at - 100), at - 500},
		"an hour behind":     {seconds(at - 60*minute - 500), stamp(at - 60*minute), at - 500},
		"a day ahead":        {seconds(at + 1440*minute - 500), stamp(at + 1440*minute), at - 500},
		"kept while offline": {seconds(at - 90*minute), stamp(at), at - 90*minute},
		"no sent_at":         {seconds(at - 500), `null`, at - 500},
		"no time":            {`null`, stamp(at), at},
		"far in the future":  {seconds(at * 2), `null`, at},
		"a little ahead":     {seconds(at + 30_000), stamp(at + 30_000), at},
		"a year ahead":       {seconds(at + 365*1440*minute), `null`, at},
		"made up, both":      {seconds(at + 365*1440*minute), stamp(at - 365*1440*minute), at},
		"six days old":       {seconds(at - 6*1440*minute), stamp(at), at - 6*1440*minute},
		"eight days old":     {seconds(at - 8*1440*minute), stamp(at), at},
		"1970":               {`12`, `null`, at},
	} {
		e := read(t, fmt.Sprintf("{\"sent_at\":%s}\n{\"type\":\"event\"}\n{\"message\":\"x\",\"timestamp\":%s}", test.sentAt, test.timestamp))
		if math.Abs(float64(e.Time-test.want)) > 1 {
			t.Errorf("%s: got %d, want %d", name, e.Time, test.want)
		}
	}
}

func TestBreadcrumbs(t *testing.T) {
	for crumb, want := range map[string]event.Step{
		`{"category":"fetch","type":"http","timestamp":1798739999.5,"data":{"method":"GET","url":"/api/orders?page=2","status_code":500}}`: {Type: "http", At: -500, Text: "GET /api/orders 500"},
		`{"category":"xhr","data":{"method":"POST","url":"https://u:p@a.example/x#y"}}`:                                                    {Type: "http", Text: "POST https://u:[redacted]@a.example/x"},
		`{"category":"navigation","data":{"from":"/a?token=1","to":"/b#c"}}`:                                                               {Type: "navigation", Text: "/a to /b"},
		`{"category":"console","level":"error","message":"no"}`:                                                                            {Type: "log", Text: "error: no"},
		`{"category":"ui.click","message":"button#pay"}`:                                                                                   {Type: "ui.click", Text: "button#pay"},
		// These two refer to a list in our format; as they are they would cost the whole timeline.
		`{"category":"query","message":"q"}`: {Type: "log", Text: "q"},
		`{"type":"error","message":"e"}`:     {Type: "log", Text: "e"},
		`{"timestamp":1}`:                    {Type: "log", At: -maxAt},
	} {
		e := read(t, envelope(`{"message":"x","timestamp":1798740000,"breadcrumbs":{"values":[`+crumb+`]}}`))
		if e.DetailsDropped || len(e.Timeline) != 1 || e.Timeline[0] != want {
			t.Errorf("%s: got %+v", crumb, e.Timeline)
		}
	}
}

func TestDebugIDsOfScripts(t *testing.T) {
	e := read(t, envelope(`{"exception":{"values":[{"type":"Error","stacktrace":{"frames":[
		{"filename":"https://shop.example.com/b.js?v=2","lineno":1},{"filename":"https://shop.example.com/a.js?v=1","lineno":1}]}}]},
		"debug_meta":{"images":[7,{"type":"sourcemap","code_file":"https://shop.example.com/a.js?v=1","debug_id":"85314830-023F-4cf1-a267-535f4e37bb17"},
			{"type":"sourcemap","code_file":"https://shop.example.com/b.js","debug_id":"no id"}]}}`))
	frames := e.Errors[0].Frames
	if frames[0].DebugID != "85314830023f4cf1a267535f4e37bb17" || frames[1].DebugID != "" {
		t.Errorf("got %+v", frames)
	}
}

func TestScriptsFromTheHostOfThePage(t *testing.T) {
	for _, c := range []struct {
		page, script string
		want         bool
	}{
		{"https://shop.example.com/orders?page=2", "https://shop.example.com/app.js", true},
		{"https://shop.example.com/", "http://SHOP.example.com/app.js?v=1", true},
		{"https://shop.example.com/", "https://cdn.example.com/app.js", false},
		{"https://shop.example.com/", "https://shop.example.com:8443/app.js", false},
		{"https://shop.example.com/", "https://shop.example.com@ads.example.net/app.js", false},
		{"https://shop.example.com/", "chrome-extension://shop.example.com/app.js", false},
		{"chrome-extension://abc/", "chrome-extension://abc/app.js", false},
		{"https://shop.example.com/", "/app.js", false},
		{"", "https://shop.example.com/app.js", false},
		{"", "app.js", false},
	} {
		e := read(t, envelope(fmt.Sprintf(`{"request":{"url":%q},"exception":{"values":[{"type":"Error","stacktrace":{"frames":[{"filename":%q,"lineno":1}]}}]}}`, c.page, c.script)))
		if got := e.Errors[0].Frames[0].OwnHost; got != c.want {
			t.Errorf("%+v: %v", c, got)
		}
	}
}

func TestPage(t *testing.T) {
	for address, want := range map[string]string{
		"https://shop.example.com/orders/7?token=x#y": "/orders/7",
		"https://shop.example.com":                    "/",
		"https://shop.example.com?a=/b":               "/",
		"/orders?x":                                   "/orders",
		"":                                            "",
	} {
		if e := read(t, envelope(`{"message":"x","request":{"url":"`+address+`"}}`)); e.Path != want || e.Name != want {
			t.Errorf("%s: got %q %q", address, e.Path, e.Name)
		}
	}
	e := read(t, envelope(`{"message":"x","transaction":"/orders/:id","request":{"url":"https://a.example/orders/7"}}`))
	if e.Path != "/orders/7" || e.Name != "/orders/:id" {
		t.Errorf("got %q %q", e.Path, e.Name)
	}
}

// The examples are those of the PHP SDK too. An example with core is one where the two differ on purpose.
func TestMaskExamples(t *testing.T) {
	data, err := os.ReadFile("../../../../protocol/masking.json")
	if err != nil {
		t.Fatal(err)
	}
	var examples []struct {
		Text, Masked string
		Core         *string
		Why          string
	}
	if err := json.Unmarshal(data, &examples, json.MatchCaseInsensitiveNames(true)); err != nil || len(examples) < 100 {
		t.Fatalf("%d examples, %v", len(examples), err)
	}
	for _, example := range examples {
		want := example.Masked
		if example.Core != nil {
			want = *example.Core
			if example.Why == "" || want == example.Masked {
				t.Errorf("%q: say why it differs, or leave core out", example.Text)
			}
		}
		if got := mask(example.Text); got != want {
			t.Errorf("%q: got %q, want %q", example.Text, got, want)
		}
		if again := mask(want); again != want {
			t.Errorf("%q: masked twice it becomes %q", example.Text, again)
		}
	}
}

// fillTexts puts value in every text of an event, however deep, so that a new field is not forgotten.
func fillTexts(v reflect.Value, value string) {
	switch v.Kind() {
	case reflect.String:
		v.SetString(value)
	case reflect.Struct:
		for i := range v.NumField() {
			fillTexts(v.Field(i), value)
		}
	case reflect.Slice:
		if v.Type().Elem().Kind() != reflect.Uint8 {
			v.Set(reflect.MakeSlice(v.Type(), 2, 2))
			for i := range v.Len() {
				fillTexts(v.Index(i), value)
			}
		}
	}
}

func TestEveryTextIsMasked(t *testing.T) {
	const secret = "ada@example.com"
	var e event.Event
	fillTexts(reflect.ValueOf(&e).Elem(), secret)
	maskEvent(&e)
	// These are never what a page wrote: made here, or checked to be an id. Queries are never filled.
	e.ID, e.Kind, e.Trace, e.Outcome, e.Queries = "", "", "", "", nil
	for _, failure := range e.Errors {
		for i := range failure.Frames { // an id, and what comes from a source map later
			failure.Frames[i].DebugID, failure.Frames[i].Code, failure.Frames[i].NoMap = "", "", ""
		}
	}
	if text := fmt.Sprintf("%+v", e); strings.Contains(text, secret) || strings.Count(text, "[email]") < 15 {
		t.Errorf("got %s", text)
	}
}

// Build tools give the commit as the release. An error without it can never be led to its code.
func TestACommitAsReleaseIsKept(t *testing.T) {
	for release, want := range map[string]string{
		"3f2a91c0b7de4856a1c09e7f5b3d2468ace01357":          "3f2a91c0b7de4856a1c09e7f5b3d2468ace01357",
		"password=3f2a91c0b7de4856a1c09e7f5b3d2468ace01357": "password=[redacted]",
	} {
		e := event.Event{App: event.App{Release: release}}
		if maskEvent(&e); e.App.Release != want {
			t.Errorf("%s: got %s", release, e.App.Release)
		}
	}
}

// A user's id that looks like a token stays, or different users would become one.
func TestUserIDs(t *testing.T) {
	hex := strings.Repeat("3f9a", 16)
	for id, want := range map[string]string{hex: hex, "42": "42", "ada@example.com": "[email]", "auth0|" + hex: "auth0|" + hex} {
		if e := read(t, envelope(`{"message":"x","user":{"id":"`+id+`"}}`)); e.User != want {
			t.Errorf("%s: got %s", id, e.User)
		}
	}
}

// What a visitor typed can have spaces, so nothing after the first ? or # may stay.
func TestTypedTextInAddresses(t *testing.T) {
	for _, address := range []string{"/search?q=john smith diabetes", "/search#john smith diabetes", "/search?q=\"john\" <smith> diabetes?#", "https://a.example/search?john diabetes"} {
		quoted, err := json.Marshal(address)
		if err != nil {
			t.Fatal(err)
		}
		e := read(t, envelope(strings.ReplaceAll(`{"message":"x","transaction":A,"request":{"url":A},
			"exception":[{"type":"E","stacktrace":{"frames":[{"filename":A},{"abs_path":A}]}}],
			"breadcrumbs":[{"category":"fetch","data":{"method":"GET","url":A,"status_code":200}},{"category":"navigation","data":{"from":A,"to":A}}]}`, "A", string(quoted))))
		text := fmt.Sprintf("%+v", e)
		if strings.Contains(text, "john") || strings.Contains(text, "smith") || strings.Contains(text, "diabetes") || strings.Count(text, "/search") != 7 {
			t.Errorf("%s: got %s", address, text)
		}
	}
}

func TestSecretAcrossTheCutIsNotShown(t *testing.T) {
	for n := maxLook - 60; n < maxLook; n++ {
		if got := mask(strings.Repeat("x", n-1) + " " + strings.Repeat("3f9a", 20)); strings.Contains(got, "3f9a") {
			t.Fatalf("at %d: %s", n, got[n:])
		}
	}
}

func TestKey(t *testing.T) {
	for header, want := range map[string]string{
		"Sentry sentry_version=7, sentry_key=abc, sentry_client=x/1": "abc",
		"Sentry sentry_key=abc":   "abc",
		"Sentry sentry_version=7": "",
		"":                        "",
	} {
		r := httptest.NewRequest("POST", "/api/1/envelope/", nil)
		r.Header.Set(KeyHeader, header)
		if got := Key(r); got != want {
			t.Errorf("%q: got %q", header, got)
		}
		r.URL.RawQuery = "sentry_version=7&sentry_key=query"
		if got := Key(r); got != "query" {
			t.Errorf("%q and a query: got %q", header, got)
		}
	}
}

// The SDK reads seconds:categories:scope. Errors must not be among them, or it would send nothing.
func TestStopSending(t *testing.T) {
	parts := strings.Split(StopSending[1], ":")
	if StopSending[0] != "X-Sentry-Rate-Limits" || len(parts) != 3 || parts[0] != "3600" {
		t.Fatalf("got %q", StopSending)
	}
	kinds := strings.Split(parts[1], ";")
	if !slices.Contains(kinds, "session") || !slices.Contains(kinds, "transaction") || slices.Contains(kinds, "error") || slices.Contains(kinds, "") {
		t.Errorf("got %q", kinds)
	}
}

// counting says how much of a body was read.
type counting struct {
	from io.Reader
	read int
}

func (c *counting) Read(p []byte) (int, error) {
	n, err := c.from.Read(p)
	c.read += n
	return n, err
}

// Millions of blank lines take a few KB when packed, so reading must stop early.
func TestBlankLines(t *testing.T) {
	blank := strings.Repeat("\n", 4<<20)
	for name, text := range map[string]string{
		"before all": blank, "before an item": "{}\n" + blank, "after an item": "{}\n{\"type\":\"session\"}\n{}\n" + blank,
	} {
		body := &counting{from: strings.NewReader(text)}
		if _, _, err := Read(body, now); err == nil || body.read > 10_000 {
			t.Errorf("%s: %d bytes were read, %v", name, body.read, err)
		}
	}
	// The same for long headers.
	long := &counting{from: strings.NewReader("{}\n" + strings.Repeat("{\"a\":\""+strings.Repeat("x", maxHeader-100)+"\"}\n{}\n", 200))}
	if _, _, err := Read(long, now); err != nil || long.read > 400_000 {
		t.Errorf("long headers: %d bytes were read, %v", long.read, err)
	}
	body := &counting{from: strings.NewReader(envelope(`{"message":"x"}`) + blank)}
	if e, _, err := Read(body, now); err != nil || e == nil || body.read > 10_000 {
		t.Errorf("after the event: %d bytes were read, %v %v", body.read, e, err)
	}
	read(t, "\n\n{}\n\n\n{\"type\":\"event\"}\n{\"message\":\"x\"}\n\n\n")
}

// With 8 times the text, time that grows in proportion is 8 times as long, and with the square 64 times. So this
// does not depend on how fast the machine is. mask looks only at the beginning of a text; the parts of it that
// are our own loops are tested alone here. The shapes are not: Go's regexp takes time in proportion, but
// changes to a slower way of its own for long texts, which looks like more.
func TestMaskingTakesTimeInProportion(t *testing.T) {
	parts := []string{
		"?", "#", "/?", "/ ?", "a?", "/a?b ", "a", "1", "aB3", "a.", "a@", "a@a.", "a%40", "@", "%40", "4242 ", "4242-", "4", " ", "\n", "\\", "\"", "'", ":", "=", ">", "=>", "::", "[", "{", "]", "}",
		"pin=", "pin=a", "pin=a ", "pin=no ", "pin:", "pin=\"", "pin=\"\"", "pin='", "pin=\\\"", "pin={", "pin[", "pin[0]", "pin\"'`]", "token=a.token", "token=a.", "token=a.token=", "cookie: ", "cookie:",
		"value\":", "\"name\":\"pin\",\"value\":", "name:pin,value:", "tokens=1", "Unexpected token: ", "sk_", "sk-a ", "xoxb-", "ghp_", "eyJ", "eyJaaaaaaaa.", "SG.", "://", "://a:", "://a:b", "hooks.slack.com/", "discord.com/api/", "bot123456:", "1234567:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa ",
		"Bearer ", "basic ", "-----BEGIN ", "-----BEGIN PRIVATE KEY-----", "-----BEGIN PRIVATE KEY----- -----END ", "\u00e9", "\xff",
	}
	telegram := shapes[slices.IndexFunc(shapes, func(x shape) bool { return x.only != nil })]
	telegram.only = nil // the slow part, at its slowest
	ways := map[string]func(string){
		"telegram": func(s string) { telegram.mask(s) },
		"queries":  func(s string) { maskQueries(s) }, "named": func(s string) { maskNamed(s) }, "emails": func(s string) { maskEmails(s) },
		"words": func(s string) { maskLongWords(s) }, "cards": func(s string) { maskCards(s) },
	}
	for name, way := range ways {
		for _, part := range parts {
			best := func(length int) time.Duration {
				text := "x " + strings.Repeat(part, length/len(part)) + "!"
				least := time.Duration(math.MaxInt64) // other work on the machine only makes it longer
				for range 3 {
					began := time.Now()
					way(text)
					least = min(least, time.Since(began))
				}
				return least
			}
			for try := 1; ; try++ { // a busy machine can spoil one try, and the square of the time spoils all
				short, long := best(20_000), best(160_000)
				if long <= 30*short+5*time.Millisecond {
					break
				}
				if try == 5 {
					t.Errorf("%s of %q: %v, and %v for 8 times as much", name, part, short, long)
					break
				}
			}
		}
	}
}

// Only the beginning of a value is compared with the name of a column. A secret that is longer must not pass
// for one, wherever that beginning ends.
func TestLongSecretsAreMaskedWhole(t *testing.T) {
	for length := 1; length < 2*maxColumn; length++ {
		for _, middle := range []string{".token", ".key", ".x_password"} {
			secret := strings.Repeat("a", length) + middle + strings.Repeat("b", 200)
			if got := maskNamed("password=" + secret + " end"); got != "password=[redacted] end" {
				t.Fatalf("%d letters and %s: %s", length, middle, got)
			}
		}
	}
	if column := "password=users.token end"; maskNamed(column) != column {
		t.Error("the name of a column was masked")
	}
}

// FuzzRead: no input makes it panic, and every event it returns is valid, fits the inbox's rules for text
// and can be written as JSON.
func FuzzRead(f *testing.F) {
	examples, err := filepath.Glob("testdata/*.envelope")
	if err != nil || len(examples) == 0 {
		f.Fatalf("no examples: %v", err)
	}
	for _, name := range examples {
		data, err := os.ReadFile(name)
		if err != nil {
			f.Fatal(err)
		}
		f.Add(data)
	}
	f.Add([]byte("{}\n{\"type\":\"attachment\",\"length\":3}\nabc\n{\"type\":\"event\"}\n{\"message\":{\"formatted\":\"\xff\"},\"breadcrumbs\":[{\"category\":\"error\"}]}"))
	f.Fuzz(func(t *testing.T, data []byte) {
		e, skipped, err := Read(bytes.NewReader(data), now)
		if skipped < 0 || err != nil && e != nil {
			t.Fatalf("%v, %d, %v", e, skipped, err)
		}
		if e == nil {
			return
		}
		before := fmt.Sprintf("%+v", e.Timeline)
		if err := e.Check(); err != nil || before != fmt.Sprintf("%+v", e.Timeline) {
			t.Fatalf("not valid: %v %+v", err, e)
		}
		if _, err := json.Marshal(e); err != nil {
			t.Fatal(err)
		}
	})
}

func BenchmarkRead(b *testing.B) {
	data, err := os.ReadFile("testdata/browser-error.envelope")
	if err != nil {
		b.Fatal(err)
	}
	b.SetBytes(int64(len(data)))
	for b.Loop() {
		if _, _, err := Read(bytes.NewReader(data), now); err != nil {
			b.Fatal(err)
		}
	}
}

// The slowest events that were found, of the largest size.
func BenchmarkReadSlowest(b *testing.B) {
	const room = maxEvent - 20_000
	for name, part := range map[string]string{
		"at": "a@", "questions": "?", "columns": "token=a.", "slashes": "/a", "dots": "a.a@a.", "digits": "aB3aB3aB3", "names": "pin=a ", "separators": "a:", "query": "/a?b ", "letters": "aaaa bbbb ", "keys": "sk_", "cards": "4242 ", "schemes": "basic ", "values": "pin=abcd ", "addresses": "://a:",
	} {
		text := func(length, n int) string { return fmt.Sprint(n) + strings.Repeat(part, length/len(part)) }
		var crumbs, frames, failures []string
		for n := range 100 {
			crumbs = append(crumbs, `{"message":"`+text(room/100, n)+`"}`)
		}
		for n := range 1000 {
			frames = append(frames, `{"filename":"`+text(room/1000-16, n)+`"}`)
		}
		for n := range 10 {
			failures = append(failures, `{"stacktrace":{"frames":[`+strings.Join(frames[n*100:n*100+100], ",")+`]}}`)
		}
		for shape, data := range map[string]string{
			"steps":  envelope(`{"message":"x","breadcrumbs":[` + strings.Join(crumbs, ",") + `]}`),
			"frames": envelope(`{"exception":[` + strings.Join(failures, ",") + `]}`),
		} {
			b.Run(shape+"/"+name, func(b *testing.B) {
				for b.Loop() {
					if _, _, err := Read(strings.NewReader(data), now); err != nil {
						b.Fatal(err)
					}
				}
			})
		}
	}
}
