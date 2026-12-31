package issue

import (
	"runtime"
	"strings"
	"syscall"
	"testing"
	"time"
	"unsafe"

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
	print := func(e event.Error) string {
		fingerprint, _ := fingerprint(e, withoutValues(e.Message))
		return fingerprint
	}

	for name, pair := range map[string]struct{ a, b event.Error }{
		"lines moved":                     {fail("no", library, pay), fail("no", at(library, 9), at(pay, 48))},
		"a column moved":                  {fail("no", pay), fail("no", event.Frame{File: pay.File, Line: 41, Column: 7, Function: pay.Function, InApp: true})},
		"another caller":                  {fail("no", pay, in(pay, "Page.show")), fail("no", pay, in(pay, "Job.run"))},
		"another way through the library": {fail("no", library, pay), fail("no", in(library, "Client.retry"), library, pay)},
		"an empty frame first":            {fail("no", pay), fail("no", event.Frame{}, pay)},
		"an empty own frame first":        {fail("no", pay), fail("no", event.Frame{InApp: true}, pay)},
		"library only: lines moved":       {fail("no", library), fail("no", at(library, 9))},
		"frames that say nothing":         {fail("no"), fail("no", event.Frame{}, event.Frame{Line: 3})},
	} {
		if print(pair.a) != print(pair.b) {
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
		"library only: another function":        {fail("no", library), fail("no", in(library, "Client.open"))},
		"another message":                       {fail("no stock", pay), fail("no rates", pay)},
		"no frames: another message":            {fail("out of memory"), fail("time is up")},
		"text that moved from one part to next": {fail("", in(from(pay, "ab"), "c")), fail("", in(from(pay, "a"), "bc"))},
	} {
		if print(pair.a) == print(pair.b) {
			t.Errorf("%s: these must be two issues", name)
		}
	}
}

// All of these come from one function and have one class.
func TestMessages(t *testing.T) {
	for _, same := range [][]string{
		{"order 7 is gone", "order 81 is gone", "order -3 is gone", "order 1,024.50 is gone"},
		{"timed out after 1500 ms", "timed out after 29.5 ms"},
		{"no commit 4f2a9c01be", "no commit be77d120aa", "no commit deadbeefcafe"},
		{"no order 550e8400-e29b-41d4-a716-446655440000", "no order aabbccdd-abcd-efab-cdef-abcdefabcdef", "no order AABBCCDD-ABCD-EFAB-CDEF-ABCDEFABCDEF"},
		{"no charge ch_3Pq9xZ", "no charge ch_9Kd2mB"},
		{"no rate for 2026-12-31", "no rate for 2027-01-02T10:00:00+02:00", "no rate for 2026-12-31 10:00:00", "no rate for 31 Dec 2026",
			"no rate for Thu, 31 Dec 2026 10:00:00", "no rate for Thursday, December 31, 2026", "no rate for Fri Jan 1 10:00:00 2027"},
		{"no answer to ann@example.com", "no answer to bob.b+x@mail.example.org"},
		{"cannot open https://a.example.com/x?y=z", "cannot open http://b.example.org"},
		{"cannot open 'https://a.example.com/x'", "cannot open 'file with spaces'"},
		{`no user "Ann"`, `no user "Bob Brown"`, `no user ""`, "no user 'O'Brien'", "no user “Ann”", "no user «Ann»", "no user „Ann“"},
		{"Duplicate entry 'ann' for key 'users.email'", "Duplicate entry 'bob' for key 'users.email'", "Duplicate entry '7-x y' for key 'users.email'"},
		{"Undefined array key 7", "Undefined array key 81"},
		{`no field "a b"`, `no field "c d"`}, // a name has no spaces
		{`unexpected "a long value that was cut o`, `unexpected "another`},
		{"no items 1", "no items 1, 2", "no items 1, 2, 3 and 4", "no items 'a', 'b'", "no items a1|b2|c3", "no items #5, #6"},
		{"no items [1]", "no items [1, 2, 3]", `no items ["a","b"]`},
		{"values (1, 2)", "values (1, 2), (3, 4), (5, 6)", "values (?, ?), (?, ?)", "values (?)"},
		{`refused {"id":5}`, `refused {"id":7,"name":"Ann"}`},
		{"it can't open 'a'", "it can't open 'b'"},
		{"relation 5 broken", "relation 6 broken"},
		{"returned 37 rows", "returned 38 rows", "returned 1200 rows"},
		{"12345678.5 is too much", "1234.5 is too much"},
		{"in ($1, $2)", "in ($1, $2, $3)"},
		{"open(/tmp/phpAbCdEf)", "open(/tmp/phpXyZwQr)"},
		{"it's no user 'Ann', it's 'Bob'", "it's no user 'Eve', it's 'Tom'"},
		{"no answer: status 404 for 7 pages", "no answer: status 404 for 81 pages"},
	} {
		for _, message := range same[1:] {
			if a, b := withoutValues(same[0]), withoutValues(message); a != b {
				t.Errorf("these must be one issue:\n%s -> %s\n%s -> %s", same[0], a, message, b)
			}
		}
	}

	for _, different := range [][]string{
		{"Undefined variable $a", "Undefined variable $b", `Undefined array key "a"`, `Undefined property: Order::$a`},
		{`Undefined array key "a"`, `Undefined array key "b"`},
		{`Undefined property "a"`, `Undefined property "b"`, `Undefined method "a"`, `Undefined function "a"`, `Undefined function "b"`},
		{"Call to undefined method 'Order::pay'", "Call to undefined method 'pay'", "Call to undefined method 'send'"},
		{"Field 'name' doesn't have a default value", "Field 'price' doesn't have a default value"},
		{"Duplicate entry 'x' for key 'users.email'", "Duplicate entry 'x' for key 'users.name'"},
		{"Table 'shop.orders' doesn't exist", "Table 'shop.users' doesn't exist"},
		{`relation "orders" does not exist`, `relation "users" does not exist`},
		{"no such table: orders", "no such table: users"},
		{"Duplicate entry '?' for key '?' (SQL: insert into `orders` (`a`) values (?))", "Duplicate entry '?' for key '?' (SQL: insert into `users` (`a`) values (?))"},
		{`duplicate key (SQL: insert into "orders" ("a") values (?))`, `duplicate key (SQL: insert into "users" ("a") values (?))`},
		{`deadlock (SQL: select * from "orders" where "id" = ?)`, `deadlock (SQL: update "orders" set "a" = ?)`},
		{"HTTP request returned status code 404", "HTTP request returned status code 500"},
		{"HTTP 404", "HTTP 500"},
		{"HTTP/1.1 404 for https://a.example.com", "HTTP/1.1 500 for https://a.example.com"},
		{"status: 404", "status: 500"},
		{`Class "App\A" not found`, `Class "App\B" not found`},
		{"Unknown column 'total' in 'field list'", "Unknown column 'price' in 'field list'"},
		{"HTTP error 404", "HTTP error 500"},
		{"status_code: 404", "status_code: 500"},
		{"Server returned 404", "Server returned 500"},
		{"cURL error 28: x", "cURL error 6: x"},
		{"it can't open the door", "it can't close the door"},
		{"connection refused", "connection reset by peer", "connection timed out"},
		{"", "no"},
	} {
		seen := map[string]string{}
		for _, message := range different {
			text := withoutValues(message)
			if other, found := seen[text]; found {
				t.Errorf("these must be two issues, both are %q:\n%s\n%s", text, other, message)
			}
			seen[text] = message
		}
	}
}

// An SDK cuts long messages. Where it cut must not matter.
func TestCutMessages(t *testing.T) {
	words := strings.Repeat("and then it went on with something else ", 20)
	for _, quotes := range [][2]string{{`"`, `"`}, {"'", "'"}, {"“", "”"}, {"„", "“"}, {"«", "»"}, {"https://a.example/", ""}} {
		value := func(length int) string { return quotes[0] + strings.Repeat("x", length) + quotes[1] }
		// The value ends before the first 500 bytes, after them, and after twice as many.
		want := withoutValues("no page " + value(5) + " " + words)
		for _, length := range []int{490, 990, 1200} {
			if got := withoutValues("no page " + value(length) + " " + words); got != want {
				t.Errorf("%s of %d bytes: got\n%s\nwant\n%s", quotes[0], length, got, want)
			}
		}
		if a, b := withoutValues(("no page " + value(3000))[:2000]), withoutValues("no page "+value(5)); a != b {
			t.Errorf("%s cut off: got\n%s\nwant\n%s", quotes[0], a, b)
		}
	}

	const text = "select a from orders where b = 5 and c = 'x' "
	long := func(id string) string {
		message := "no " + id
		for len(message) < 2000 {
			message += " " + text
		}
		return message[:2000]
	}
	if a, b := withoutValues(long("5")), withoutValues(long("5555555555555")); a != b {
		t.Errorf("got\n%s\n%s", a, b)
	}
}

// Every issue people have would start again as a new one: see doc.go. Change this value only when that is worth it.
func TestFingerprintStaysTheSame(t *testing.T) {
	e := event.Error{Class: "Failure", Message: "order 7", Frames: frames{{File: "routes/web.x", Line: 4, Function: "{closure}", InApp: true}}}
	got, spot := fingerprint(e, withoutValues(e.Message))
	if want := "6d38f8a7776332b1021d37573a903862"; got != want {
		t.Errorf("got %s, want %s", got, want)
	}
	if got, want := restOf(spot), "fee19fbf11f3fa7cb84cee698fcd219a"; got != want {
		t.Errorf("the rest: got %s, want %s", got, want)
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

// What people can put in a message must not slow Lens down. The work may grow with the text, not with its square:
// one text that is 8 times as long is then as much work as 8 short ones, and not 8 times as much.
func TestWorkGrowsWithTheText(t *testing.T) {
	runtime.LockOSThread() // cpuTime is of a thread
	defer runtime.UnlockOSThread()
	for _, part := range []string{"%1", "%D8%A7", "a1 ", "a.", "a+1@", "a@b.c ", "a://b ", "' ", "'x'y 1 ", `"a`, `'x'y "a" `, `key "`, `key "a`, `method "a" `, "field 'a' ", "“a„b«c",
		"# ", "(1), ", `from "a`, "status ", "deadbeef-", "deadbeefé", "1-a", "/tmp/a ", "Mon ", " ?", "ا1", "\xff"} {
		short, long := strings.Repeat(part, 2_000/len(part)), strings.Repeat(part, 16_000/len(part))
		eight, one := time.Hour, time.Hour // the least disturbed of several tries
		for try := 0; try < 3 || try < 20 && one > 3*eight; try++ {
			eight = min(eight, cpuTime(t, func() {
				for range 8 {
					withoutValues(short)
				}
			}))
			one = min(one, cpuTime(t, func() { withoutValues(long) }))
		}
		if one > 3*eight {
			t.Errorf("%q: %v for 8 short texts, %v for one as long as all of them", part, eight, one)
		}
	}
}

// cpuTime does not count what other programs do meanwhile.
func cpuTime(t *testing.T, work func()) time.Duration {
	t.Helper()
	used := func() time.Duration {
		const ofThisThread = 3 // CLOCK_THREAD_CPUTIME_ID
		var at syscall.Timespec
		if _, _, err := syscall.Syscall(syscall.SYS_CLOCK_GETTIME, ofThisThread, uintptr(unsafe.Pointer(&at)), 0); err != 0 {
			t.Fatal(err)
		}
		return time.Duration(at.Nano())
	}
	began := used()
	work()
	return used() - began
}

func BenchmarkWithoutValues(b *testing.B) {
	for name, message := range map[string]string{
		"short":   "The order could not be loaded",
		"hostile": strings.Repeat("%1", 1000),
		"arabic":  strings.Repeat("%D8%A7", 333),
		"sql": "SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry '?' for key 'users.email' (SQL: insert into `users` " +
			"(`name`, `email`, `password`, `updated_at`, `created_at`) values (?, ?, ?, ?, ?))",
	} {
		b.Run(name, func(b *testing.B) {
			for b.Loop() {
				withoutValues(message)
			}
		})
	}
}
