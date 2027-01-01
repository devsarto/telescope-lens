package explain

import (
	"encoding/json/v2"
	"fmt"
	"reflect"
	"strings"
	"testing"

	"lensd/internal/event"
)

// whole is an error with everything that an application can send, and words in it that must stay here.
func whole() About {
	return About{Kind: event.Request, Name: "GET /orders/{id}", Path: "/orders/7?path-secret", User: "user-4711",
		Errors: []event.Error{
			{Class: `App\PaymentDeclined`, Message: "Card of jane@example.com from 203.0.113.9 was declined for user-4711, password=hunter2abc", Frames: []event.Frame{
				{File: "vendor/http/Client.php", Line: 310, Function: "Client::vendorCall"},
				{File: "app/Gateway.php", Line: 88, Function: "Gateway::charge", InApp: true, CodeFrom: 87, Code: "$key = 'sk-abcdefghijklmnopqrstuvwx';\n\treturn $this->charge($order);"},
				{File: "app/Checkout.php", Line: 41, Function: "Checkout::pay", InApp: true}}},
			{Class: "TimeoutError", Message: "no answer", Cause: true}},
		Queries: []event.Query{{SQL: "select * from `orders` where `id` = ?", N: 1}, {SQL: "select * from items where name = 'value-secret' and price > 1234", N: 15}}}
}

func TestWhatIsSent(t *testing.T) {
	const want = `Error: App\PaymentDeclined
Message: Card of [email] from [address] was declined for [user], password=[redacted]
Where: the request GET /orders/{id}
Calls of the application, the newest first:
1. app/Gateway.php:88 in Gateway::charge
   87 | $key = '[key]';
   88 >     return $this->charge($order);
2. app/Checkout.php:41 in Checkout::pay

Caused by:
Error: TimeoutError
Message: no answer

Statements that ran there, without their values:
- select * from ` + "`orders` where `id`" + ` = ?
- select * from items where name = ? and price > ? (ran 15 times)`
	if got := NewQuestion(whole()); got.Text != want || got.Instruction != instruction {
		t.Errorf("got\n%s", got.Text)
	}
}

// Every field of About is filled by name, so that a new one in an event cannot be sent without somebody deciding it here.
func TestNothingElseIsSent(t *testing.T) {
	sent := map[string]bool{"Name": true, "Errors.Class": true, "Errors.Message": true, "Errors.Frames.File": true, "Errors.Frames.Function": true,
		"Errors.Frames.Code": true, "Queries.SQL": true}
	var names []string
	var fill func(v reflect.Value, name string)
	fill = func(v reflect.Value, name string) {
		switch v.Kind() {
		case reflect.String:
			names = append(names, name)
			v.SetString("marker" + strings.ReplaceAll(name, ".", "") + "end")
		case reflect.Bool:
			v.SetBool(true)
		case reflect.Slice:
			v.Set(reflect.MakeSlice(v.Type(), 1, 1))
			fill(v.Index(0), name)
		case reflect.Struct:
			for i := range v.NumField() {
				fill(v.Field(i), strings.TrimPrefix(name+"."+v.Type().Field(i).Name, "."))
			}
		}
	}
	var a About
	fill(reflect.ValueOf(&a).Elem(), "")
	a.Kind, a.InBrowser = event.Request, false
	text := NewQuestion(a).Text
	for _, name := range names {
		if got := strings.Contains(text, "marker"+strings.ReplaceAll(name, ".", "")+"end"); got != sent[name] {
			t.Errorf("%s is sent: %v\n%s", name, got, text)
		}
	}
	if len(names) < 11 {
		t.Errorf("only %q were filled", names)
	}
}

func TestWhereItHappened(t *testing.T) {
	for want, a := range map[string]About{
		"in a browser":                          {Kind: event.Failure, InBrowser: true, Name: "/orders/7", Path: "/orders/7"}, // what somebody had open
		"in a browser, on the page /orders/:id": {Kind: event.Failure, InBrowser: true, Name: "/orders/:id", Path: "/orders/7"},
		"outside a request, a job or a command": {Kind: event.Failure},
		`the job App\Jobs\Ship`:                 {Kind: event.Job, Name: `App\Jobs\Ship`},
	} {
		a.Errors = []event.Error{{Class: "E"}}
		if got := NewQuestion(a).Text; got != "Error: E\nWhere: "+want {
			t.Errorf("got %q, want %q", got, want)
		}
	}
}

func TestStatementsHaveNoValues(t *testing.T) {
	for sql, want := range map[string]string{
		`select * from "users" where "email" = ? and "id" in (1, 2,3)`:     `select * from "users" where "email" = ? and "id" in (?, ?,?)`,
		`select * from users where name = "secret" and a = "it""s secret"`: `select * from users where name = ? and a = ?`,
		`select * from "users" where x = "two secret words"`:               `select * from "users" where x = ?`,
		"insert into `users` values ('it''s secret', -5.5, 0xabc)":         "insert into `users` values (?, -?, ?)",
		`select 'a\'; secret'`:                                                   `select ? …`,
		`select * from a where b = 'secret that was cut`:                         `select * from a where b = ? …`,
		`select 1 /* secret */ from a -- secret` + "\n" + `where b = 2 # secret`: `select ? from a where b = ?`,
		`select $$secret$$, $x$secret $$ $x$, $1 from users2 where a1.b2 = true`: `select ?, ?, $1 from users2 where a1.b2 = ?`,
		`select data#>>'{secret}' from a limit 10 offset 1e5`:                    `select data#>>? from a limit ? offset ?`,
		"select `a 'b` from `c` where d = .5":                                    "select `a 'b` from `c` where d = ?",
		"select * from a where b = /* secret":                                    "select * from a where b =",
	} {
		if got := statement(sql); got != want || strings.Contains(got, "secret") {
			t.Errorf("%s\n got %s\nwant %s", sql, got, want)
		}
	}
}

func TestMessagesOfDatabasesHaveNoValues(t *testing.T) {
	for said, want := range map[string]string{
		`SQLSTATE[23000]: 1062 Duplicate entry 'secret' for key 'users_email_unique'`:                                `SQLSTATE[23000]: 1062 Duplicate entry '?' for key 'users_email_unique'`,
		`SQLSTATE[23505]: Key (email)=(secret (x)) already exists.`:                                                  `SQLSTATE[23505]: Key (email)=(?) already exists.`,
		"SQLSTATE[23502]: null value in column \"name\"\nDETAIL: Failing row contains (1, secret).":                  "SQLSTATE[23502]: null value in column \"name\"\n  DETAIL: Failing row contains ?",
		`SQLSTATE[42S22]: Unknown column 'secret' in 'where clause'`:                                                 `SQLSTATE[42S22]: Unknown column '?' in 'where clause'`,
		`SQLSTATE[22P02]: invalid input syntax for type integer: "secret" (SQL: select * from a where b = 'secret')`: `SQLSTATE[22P02]: invalid input syntax for type integer: '?' (SQL: select * from a where b = ?)`,
		`SQLSTATE[HY000]: odd (Connection: mysql, SQL: insert into users values (secret, 5))`:                        `SQLSTATE[HY000]: odd (the statement was left out)`,
		`Attempt to read property "name" on null`:                                                                    `Attempt to read property "name" on null`,
	} {
		if got := message(said, ""); got != want {
			t.Errorf("%s\n got %s\nwant %s", said, got, want)
		}
	}
}

func TestVisitorsAreTakenOut(t *testing.T) {
	for said, want := range map[string]string{
		"from 203.0.113.9:443, and 2001:db8::1.": "from [address], and [address].",
		"App::find 12:30:45 1.2.3 Foo::bar()":    "App::find 12:30:45 1.2.3 Foo::bar()",
		"user 4711, 47110 and id4711 x-4711":     "user [user], 47110 and id4711 x-[user]",
		"a\u202eb\u200b\U000e0041c\r\nError: x":  "abc\n  Error: x", // what only a model would read, and a line that looks like ours
	} {
		if got := message(said, "4711"); got != want {
			t.Errorf("%q: got %q, want %q", said, got, want)
		}
	}
	if got := message("1 of 11", "1"); got != "1 of 11" {
		t.Errorf("a short id: %s", got)
	}
}

func TestAQuestionHasALimit(t *testing.T) {
	a := whole()
	long := strings.Repeat("äb ", 5000)
	for range 50 {
		e := event.Error{Class: long, Message: long}
		for range 50 {
			e.Frames = append(e.Frames, event.Frame{File: long, Function: long, InApp: true, Line: 1, CodeFrom: 1, Code: strings.Repeat("a b\n", 400)})
		}
		a.Errors = append([]event.Error{e}, a.Errors...)
		a.Queries = append(a.Queries, event.Query{SQL: long, N: 1})
	}
	got := NewQuestion(a).Text
	if len(got) > maxQuestion || !strings.HasSuffix(got, leftOut) || !strings.HasPrefix(got, "Error: äb") {
		t.Errorf("%d bytes, the end is %q", len(got), got[len(got)-50:])
	}
	a = whole()
	for n := range 30 {
		a.Queries = append(a.Queries, event.Query{SQL: fmt.Sprintf("select * from t%d", n), N: 1})
	}
	if got := NewQuestion(a).Text; strings.Count(got, "\n- ") != maxStatements || !strings.HasSuffix(got, "t29") {
		t.Errorf("got %s", got)
	}
}

// Only these fields leave, in either way of speaking.
func TestTheBodyHasOnlyTheQuestion(t *testing.T) {
	q := Question{"Help.", "It broke."}
	for name, want := range map[string]string{
		"anthropic": `{"model":"m-1","max_tokens":8000,"system":"Help.","messages":[{"role":"user","content":"It broke."}]}`,
		"openai":    `{"model":"m-1","messages":[{"role":"system","content":"Help."},{"role":"user","content":"It broke."}],"max_completion_tokens":8000}`,
	} {
		kind, _ := kindOf(name)
		if got, err := json.Marshal(kind.body("m-1", q, false)); err != nil || string(got) != want {
			t.Errorf("%s: %v %s", name, err, got)
		}
	}
}
