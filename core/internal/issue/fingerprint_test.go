package issue

import (
	"testing"

	"lensd/internal/event"
)

type frames = []event.Frame

func TestFingerprint(t *testing.T) {
	pay := event.Frame{File: "src/Checkout.x", Line: 41, Function: "Checkout.pay", InApp: true}
	library := event.Frame{File: "lib/http/client.x", Line: 310, Function: "Client.send"}
	at := func(f event.Frame, line int) event.Frame { f.Line = line; return f }
	in := func(f event.Frame, function string) event.Frame { f.Function = function; return f }
	from := func(f event.Frame, file string) event.Frame { f.File = file; return f }
	fail := func(message string, stack ...event.Frame) event.Error {
		return event.Error{Class: "Failure", Message: message, Frames: stack}
	}
	closure := in(from(pay, "routes/web.x"), "{closure}")

	for name, pair := range map[string]struct{ a, b event.Error }{
		"lines moved":                      {fail("no", library, pay), fail("no", at(library, 9), at(pay, 48))},
		"a column moved":                   {fail("no", pay), fail("no", event.Frame{File: pay.File, Line: 41, Column: 7, Function: pay.Function, InApp: true})},
		"another caller":                   {fail("no", pay, in(pay, "Page.show")), fail("no", pay, in(pay, "Job.run"))},
		"another way through the library":  {fail("no", library, pay), fail("no", in(library, "Client.retry"), library, pay)},
		"an empty frame first":             {fail("no", pay), fail("no", event.Frame{}, pay)},
		"an empty own frame first":         {fail("no", pay), fail("no", event.Frame{InApp: true}, pay)},
		"a name in the message":            {fail("no customer Ann", pay), fail("no customer Bob", pay)},
		"closure: line in its name":        {fail("no", in(closure, "{closure:Shop.show():12}")), fail("no", in(closure, "{closure:Shop.show():19}"))},
		"closure: lines moved":             {fail("no", closure), fail("no", at(closure, 90))},
		"closure: a number":                {fail("order 7 is gone", closure), fail("order 81 is gone", closure)},
		"class without a name":             {event.Error{Class: "Failure@anonymous\x00/r/1/a.x:3$0", Frames: frames{pay}}, event.Error{Class: "Failure@anonymous\x00/r/2/a.x:9$1", Frames: frames{pay}}},
		"no function: lines moved":         {fail("no", in(pay, "")), fail("no", at(in(pay, ""), 48))},
		"library only: lines moved":        {fail("no", library), fail("no", at(library, 9))},
		"library only: a number":           {fail("timed out after 1500 ms", library), fail("timed out after 29.5 ms", library)},
		"library only: below zero":         {fail("offset -5", library), fail("offset 5", library)},
		"library only: a hash":             {fail("no commit 4f2a9c01be", library), fail("no commit be77d120aa", library)},
		"library only: a UUID":             {fail("no order 550e8400-e29b-41d4-a716-446655440000", library), fail("no order aabbccdd-abcd-efab-cdef-abcdefabcdef", library)},
		"library only: an id with letters": {fail("no charge ch_3Pq9xZ", library), fail("no charge ch_9Kd2mB", library)},
		"library only: a date":             {fail("no rate for 2026-12-31", library), fail("no rate for 2027-01-02T10:00:00", library)},
		"no frames: a number":              {fail("out of memory at 1024"), fail("out of memory at 99")},
		"frames that say nothing":          {fail("no"), fail("no", event.Frame{}, event.Frame{Line: 3})},
	} {
		if fingerprint(pair.a) != fingerprint(pair.b) {
			t.Errorf("%s: these must be one issue", name)
		}
	}

	for name, pair := range map[string]struct{ a, b event.Error }{
		"another class":                         {event.Error{Class: "A", Frames: frames{pay}}, event.Error{Class: "B", Frames: frames{pay}}},
		"another function":                      {fail("no", pay), fail("no", in(pay, "Checkout.refund"))},
		"functions that differ by a number":     {fail("no", in(pay, "step1")), fail("no", in(pay, "step2"))},
		"the same function in another file":     {fail("no", in(pay, "run")), fail("no", in(from(pay, "src/Other.x"), "run"))},
		"files that differ by a number":         {fail("no", pay), fail("no", from(pay, "src/Checkout2.x"))},
		"one library, two places that call it":  {fail("no", library, pay), fail("no", library, in(pay, "Checkout.refund"))},
		"own code or not":                       {fail("no", library), fail("no", library, pay)},
		"two closures in a file":                {fail("no stock", closure), fail("no rates", closure)},
		"closures of two functions":             {fail("no", in(closure, "{closure:Shop.show():12}")), fail("no", in(closure, "{closure:Shop.edit():12}"))},
		"no function: another message":          {fail("undefined: total", in(pay, "")), fail("undefined: price", in(pay, ""))},
		"library only: another message":         {fail("no table orders", library), fail("no table users", library)},
		"library only: another function":        {fail("no", library), fail("no", in(library, "Client.open"))},
		"no frames: another message":            {fail("out of memory"), fail("time is up")},
		"no frames: a class name in the text":   {fail(`class "Order" not found`), fail(`class "User" not found`)},
		"text that moved from one part to next": {fail("", in(from(pay, "ab"), "c")), fail("", in(from(pay, "a"), "bc"))},
	} {
		if fingerprint(pair.a) == fingerprint(pair.b) {
			t.Errorf("%s: these must be two issues", name)
		}
	}
}

// Every issue people have would start again as a new one. Change this value only when that is worth it.
func TestFingerprintStaysTheSame(t *testing.T) {
	e := event.Error{Class: "Failure", Message: "order 7", Frames: frames{{File: "routes/web.x", Line: 4, Function: "{closure}", InApp: true}}}
	if got, want := fingerprint(e), "f8cc4039d093a9e6ad4b693956e9b429"; got != want {
		t.Errorf("got %s, want %s", got, want)
	}
}

func TestPlace(t *testing.T) {
	library := event.Frame{File: "lib/a.x", Line: 3}
	for want, stack := range map[string]frames{
		"src/b.x:7": {library, {File: "src/b.x", Line: 7, InApp: true}},
		"lib/a.x:3": {{}, library, {File: "lib/c.x", Line: 1}},
		"src/b.x":   {{File: "src/b.x", InApp: true}},
		"sort":      {{Function: "sort"}},
		"":          nil,
	} {
		if got := place(event.Error{Frames: stack}); got != want {
			t.Errorf("got %q, want %q", got, want)
		}
	}
}
