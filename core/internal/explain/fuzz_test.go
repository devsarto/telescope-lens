package explain

import (
	"fmt"
	"math/rand/v2"
	"strings"
	"testing"
	"unicode"

	"lensd/internal/event"
)

// The three look for a canary in what is sent. Without -fuzz they run over the first numbers, so each run of the tests has them.
func seeds(f *testing.F, n uint64) {
	for seed := range n {
		f.Add(seed)
	}
}

const canary = "Zanzibar"

func pick(r *rand.Rand, from ...string) string { return from[r.IntN(len(from))] }

// A rule that is not ours: nothing that is sent is of a class that Unicode calls invisible, and no more than a few marks
// are on one letter.
func FuzzNothingHiddenIsSent(f *testing.F) {
	f.Add("pay\U000E0154\U000E0155 \u2800\u3164\u034F\u17B4")
	f.Add("a\xff\u202e\x00b\u0301\u0301\u0301\u0301\u0301\u0301")
	f.Add("\u032e\x00\u0301\u0301\u0301\u0301")
	hidden := []*unicode.RangeTable{unicode.C, unicode.Zl, unicode.Zp, unicode.Variation_Selector, unicode.Other_Default_Ignorable_Code_Point}
	f.Fuzz(func(t *testing.T, said string) {
		a := About{Kind: event.Request, Name: said, User: said, Path: said, Errors: []event.Error{{Class: said, Message: said,
			Frames: []event.Frame{{File: said, Function: said, InApp: true, Code: said}}}}, Queries: []event.Query{{SQL: said, N: 1}}}
		answer, _ := checked(provider{}, Kind{}, reply{Text: said}, nil, nil)
		marks := 0
		for _, r := range NewQuestion(a).Text + "\n" + answer {
			if marks++; !unicode.Is(unicode.M, r) {
				marks = 0
			}
			if r != '\n' && unicode.In(r, hidden...) || strings.ContainsRune(noInk, r) || marks > maxMarks {
				t.Fatalf("%U is sent of %q", r, said)
			}
		}
	})
}

// A path with a canary in every way in which it can come: as the name, as the file of an inline script, cut, and changed.
func FuzzNoPathIsSent(f *testing.F) {
	seeds(f, 2000)
	f.Fuzz(func(t *testing.T, seed uint64) {
		r := rand.New(rand.NewPCG(seed, 1))
		path := ""
		for range 1 + r.IntN(4) {
			path += "/" + pick(r, canary, canary+" x", "%D8%A7"+canary, canary+".js", canary+".html", "orders", "7", ":"+canary, canary+"@example.com", "$x", "ä", strings.Repeat("%D8%A7", 40), "a_b-c")
		}
		change := func(s string) string {
			switch r.IntN(8) {
			case 0:
				return s + "/"
			case 1:
				return strings.ToLower(s)
			case 2:
				return s + pick(r, "?q="+canary, "#"+canary)
			case 3:
				return s[:min(len(s), 1+r.IntN(200))]
			case 4:
				return strings.Replace(s, "/", "/\u200b", 1)
			}
			return s
		}
		a := About{Kind: event.Failure, InBrowser: true, Path: path, Name: change(path)}
		if r.IntN(3) == 0 { // the visitor went on
			a.Path = pick(r, "/", "/cart", "")
			if strings.ContainsAny(a.Name, ":$") || strings.Contains(path, ".js") {
				return // that this is no route, or no script, nobody can know then
			}
		}
		file := "https://shop.example.com" + path
		if r.IntN(2) == 0 {
			file += pick(r, "", "?a="+canary, "#"+canary)
		}
		e := event.Error{Class: "E", Message: "odd", Frames: []event.Frame{{File: file, Line: 3, InApp: true}}}
		if a.Path == path && strings.Contains(path[1:], "/") {
			e.Message = "cannot load " + pick(r, "https://shop.example.com", "") + path + pick(r, "", " now", "?q="+canary)
		}
		a.Errors = []event.Error{e}
		if got := NewQuestion(a).Text; strings.Contains(strings.ToLower(got), strings.ToLower(canary)) {
			t.Fatalf("%d: of %q, %q, %q\n%s", seed, a.Path, a.Name, file, got)
		}
	})
}

// A statement with a canary wherever a value can be, in the quotes of every database.
func FuzzNoValueIsSent(f *testing.F) {
	seeds(f, 1500)
	f.Fuzz(func(t *testing.T, seed uint64) {
		r := rand.New(rand.NewPCG(seed, 2))
		name := func(s string) string { return pick(r, s, `"`+s+`"`, "`"+s+"`", `"u"."`+s+`"`, "u."+s) }
		value := func() string {
			return pick(r, `"`+canary+`"`, `'`+canary+`'`, `"`+canary+` x"`, `'it''s `+canary+`'`, `"a""`+canary+`"`, `'\'`+canary+`'`, "$$"+canary+"$$", "?", "7", `"`+canary+`"`)
		}
		gap := func() string { return pick(r, " ", " ", "  ", "\n", "\t", " /* "+canary+" */ ", " -- "+canary+"\n") }
		test := func() string {
			column := name("email")
			return pick(r, column+pick(r, " = ", "=", " <> ", ">=", gap()+"="+gap())+value(), column+" in ("+value()+", "+value()+")", column+gap()+"not like "+value(), column+" between "+value()+" and "+value(),
				value()+" = email", column+" = lower("+value()+")", column+" is not distinct from "+value(), column+" = "+value()+" || "+value(), column+" = trim(both "+value()+" from "+value()+")",
				"(case when "+column+" = "+value()+" then "+value()+" else "+value()+" end) = ?", column+" ilike"+gap()+value()+" escape '!'", "exists (select 1 from "+name("b")+" where "+column+" = "+value()+")")
		}
		tests := func() string { return test() + gap() + pick(r, "and ", "or ", "and not ") + test() }
		table := pick(r, `"users"`, "users", "`users`", `"shop"."users"`) + pick(r, "", ` as "u"`, " u")
		sql := pick(r,
			"select "+pick(r, "*", `"id", "u"."x"`, value()+" as x, "+value())+gap()+"from "+table+gap()+"where"+gap()+tests()+" order by "+pick(r, name("id"), value())+" limit 5",
			"select * from "+table+" inner join \"items\" on "+tests(),
			"insert into "+table+` ("name", "email") values (`+value()+", "+value()+"), ("+value()+","+value()+")",
			"insert into "+table+" values ("+value()+")"+gap()+"on conflict do update set "+name("a")+" = "+value(),
			"update "+table+" set"+gap()+name("a")+" = "+value()+", "+name("b")+"="+value()+gap()+"where "+tests(),
			"delete from "+table+" where "+tests())
		if r.IntN(10) == 0 {
			sql = sql[:r.IntN(len(sql))]
		}
		a := About{Kind: event.Request, Name: "GET /", Errors: []event.Error{{Class: "E", Message: "SQLSTATE[1]: odd (SQL: " + sql + ")"}}, Queries: []event.Query{{SQL: sql, N: 1}}}
		if got := NewQuestion(a).Text; strings.Contains(got, canary) {
			t.Fatal(fmt.Sprint(seed, ": ", sql, "\n", got))
		}
	})
}
