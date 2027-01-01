package explain

import (
	"regexp"
	"strings"

	"lensd/internal/mask"
)

// The SDK for Laravel takes the values out of statements, and out of what a database says about them. This is for what
// other programs write into the inbox, and for the case that it has missed one: it removes too much rather than too little.

var (
	plainName = regexp.MustCompile(`^"[A-Za-z_][\w$]*"$`)
	// number is not one in a name or a place for a value: users2, $1.
	number = regexp.MustCompile(`(?i)(^|[^\w$."` + "`" + `])(?:0x[0-9a-f]+|\d+(?:\.\d*)?(?:e[+-]?\d+)?|\.\d+|true|false)\b`)
	tag    = regexp.MustCompile(`^\$(?:[A-Za-z_]\w*)?\$`)
)

// statement is without the values that were written into it, and without comments, which can have some too.
func statement(sql string) string {
	sql = cutText(seen(sql, " "), maxRead)
	tables := map[string]bool{} // a column can have its table in front of it before the statement has named that
	withoutLiterals(sql, tables)
	return finish(withoutLiterals(sql, tables))
}

// maxRead is how much of a statement is looked at. Less than that is sent, and each name in quotes takes time.
const maxRead = 3 * maxStatement

// What can be in front of a "x" that is a name. MySQL and SQLite take "x" for a value too, so it is one everywhere else.
var (
	beforeTable = regexp.MustCompile(`(?i)(?:^|[^\w$.@])(?:from|join|into|update|table)\s+(?:"\w+"\s*\.\s*)?(?:"\w+"\s+as\s+)?$`)
	notATable   = regexp.MustCompile(`(?i)\bdistinct\s+from\s+$`) // it compares
	subquery    = regexp.MustCompile(`(?i)^\(\s*(?:\(|(?:select|with|delete|update|insert)\b)`)
	beforeTest  = regexp.MustCompile(`(?i)(?:^|[^\w$.@])(?:where|and|or|on|having|not|set)[\s(]+$`)
	nextInSet   = regexp.MustCompile(`(?i)\bset\s[^()]*,\s*$`)
	// comparison is one with what is surely no name: then the name is on this side.
	comparison = regexp.MustCompile(`(?i)^\s*(?:(?:=|<=?>?|>=?|!=|(?:not\s+)?(?:i?like|in|between)\b)[\s(]*(?:\?|\$\d|:\w|[\d']|null\b|true\b|false\b)|is\s+(?:not\s+)?null\b)`)
	columns    = regexp.MustCompile(`(?i)^\(\s*"\w+"(?:\s*,\s*"\w+")*\s*\)\s*(?:values|select|default|output)\b`)
	into       = regexp.MustCompile(`(?i)\binto\s+"\w+"(?:\s*\.\s*"\w+")?\s*$`)
)

// isName decides about a "x" between what was written before it and what follows.
func isName(before, whole, after string, tables map[string]bool) bool {
	if !plainName.MatchString(whole) {
		return false
	}
	isNext := strings.HasPrefix(strings.TrimSpace(after), ".")
	all, before := before, lastOf(before)
	if beforeTable.MatchString(before) && !notATable.MatchString(before) && !isInFunction(all) {
		tables[whole] = true
		return true
	}
	return isNext && tables[whole] || strings.HasSuffix(strings.TrimSpace(before), `".`) ||
		(beforeTest.MatchString(before) || nextInSet.MatchString(before)) && comparison.MatchString(after)
}

// lastOf is as much as the expressions above need. With all of it, a statement that somebody made for that takes a second.
func lastOf(before string) string { return before[max(0, len(before)-200):] }

// isInFunction is true inside of the brackets of one, such as trim('x' from "y").
func isInFunction(before string) bool {
	closed := 0
	for i := len(before) - 1; i >= 0; i-- {
		switch before[i] {
		case ')':
			closed++
		case '(':
			if closed--; closed < 0 {
				return !subquery.MatchString(before[i:])
			}
		}
	}
	return false
}

func withoutLiterals(sql string, tables map[string]bool) string {
	var out strings.Builder
	for i := 0; i < len(sql); {
		rest := sql[i:]
		switch c := sql[i]; {
		case c == '\'', c == '"':
			whole, isClear := quoted(rest)
			switch {
			case !isClear: // where it ends depends on the database, or it was cut
				return out.String() + "? …"
			case c == '"' && isName(out.String(), whole, rest[len(whole):], tables):
				out.WriteString(whole)
			default:
				out.WriteByte('?')
			}
			i += len(whole)
		case c == '`':
			whole, isClear := quoted(rest)
			if !isClear {
				return out.String() + "…"
			}
			out.WriteString(whole)
			i += len(whole)
		case strings.HasPrefix(rest, "/*"):
			end := strings.Index(rest, "*/")
			if end < 0 {
				return out.String()
			}
			out.WriteByte(' ')
			i += end + 2
		case strings.HasPrefix(rest, "--"), c == '#' && !strings.HasPrefix(rest, "#>") && !strings.HasPrefix(rest, "#-"):
			end := strings.IndexByte(rest, '\n')
			if end < 0 {
				return out.String()
			}
			i += end
		case c == '$' && tag.MatchString(rest):
			open := tag.FindString(rest)
			end := strings.Index(rest[len(open):], open)
			if end < 0 {
				return out.String() + "? …"
			}
			out.WriteByte('?')
			i += 2*len(open) + end
		case c == '(' && into.MatchString(lastOf(out.String())) && columns.MatchString(rest):
			end := strings.IndexByte(rest, ')')
			out.WriteString(rest[:end+1])
			i += end + 1
		default:
			out.WriteByte(c)
			i++
		}
	}
	return out.String()
}

func finish(sql string) string {
	// Twice: of 1,2 the first search takes the comma that the second number needs before it.
	sql = number.ReplaceAllString(number.ReplaceAllString(sql, "${1}?"), "${1}?")
	return strings.Join(strings.Fields(mask.Text(sql)), " ")
}

// quoted is the text at the beginning of s with its quotes. It is not clear when it has a backslash, which is an ordinary
// sign in one database and hides the next quote in another, or no end.
func quoted(s string) (whole string, isClear bool) {
	for i := 1; i < len(s); i++ {
		switch {
		case s[i] == '\\':
			return "", false
		case s[i] != s[0]:
		case i+1 < len(s) && s[i+1] == s[0]: // two are one in the text
			i++
		default:
			return s[:i+1], true
		}
	}
	return "", false
}

var (
	// saidValue is a text in quotes in what a database says, but for the names of its parts.
	saidValue = regexp.MustCompile(`(?i)((?:column|table|relation|key|constraint|index|function|type|view|schema|database) )?('(?:[^'\n]|'\w)*'|"(?:[^"\n]|"\w)*")`)
	keyValue  = regexp.MustCompile(`(?s)\)=\(.*\)`)
	// unknown is a column that is not there. A value without its quotes, or with the wrong ones, is taken for one.
	unknown = []*regexp.Regexp{regexp.MustCompile(`(?i)(\bno such column: )[^\n]*?(\s*(?:\(|\n|$))`),
		regexp.MustCompile(`(?i)(\bunknown column )'[^\n]*?'( in '|\n|$)`), regexp.MustCompile(`(?i)(\bcolumn )"[^\n]*?"( does not exist)`)}
	// part is how MySQL says where: in 'where clause'.
	part = regexp.MustCompile(`(?i)^'[a-z]+ (?:clause|list|statement)'$`)
	// excerpt is the part of the statement that PostgreSQL shows.
	excerpt  = regexp.MustCompile(`(?m)^\s*LINE \d+: .*$`)
	rowValue = regexp.MustCompile(`(?s)(Failing row contains |parameters: ).*`)
	// laravel is the statement at the end of Laravel's own message. With the connection in front it is as Laravel made it,
	// and has the values without quotes, where nobody can find them.
	laravel = regexp.MustCompile(`(?s)\((Connection: [^\r\n]{0,1000}?, )?SQL: (.*)$`)
)

// withoutValues is for a message that came from a database. Others stay as they are.
func withoutValues(said string) string {
	tail := ""
	if at := laravel.FindStringSubmatchIndex(said); at != nil {
		tail = "(the statement was left out)"
		if at[2] < 0 {
			tail = "(SQL: " + statement(strings.TrimSuffix(strings.TrimSpace(said[at[4]:at[5]]), ")")) + ")"
		}
		said = said[:at[0]]
	}
	if strings.Contains(said, "SQLSTATE") || tail != "" {
		said = keyValue.ReplaceAllString(said, ")=(?)")
		for _, one := range unknown {
			said = one.ReplaceAllString(said, "${1}?${2}")
		}
		said = excerpt.ReplaceAllString(said, "LINE ?")
		said = rowValue.ReplaceAllString(said, "${1}?")
		said = saidValue.ReplaceAllStringFunc(said, func(found string) string {
			if quote := found[0]; quote != '\'' && quote != '"' || part.MatchString(found) {
				return found
			}
			return "'?'"
		})
	}
	return said + tail
}
