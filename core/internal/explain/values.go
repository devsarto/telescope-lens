package explain

import (
	"regexp"
	"strings"

	"lensd/internal/mask"
)

// The SDK for Laravel takes the values out of statements, and out of what a database says about them. This is for what
// other programs write into the inbox, and for the case that it has missed one: it removes too much rather than too little.

var (
	// namesAreQuoted is for a statement in which "x" is a name. In the others it is a value, as MySQL reads it.
	namesAreQuoted = regexp.MustCompile(`(?i)\b(?:from|into|update|join|table)\s+"`)
	plainName      = regexp.MustCompile(`^"[A-Za-z_][\w$]*"$`)
	// number is not one in a name or a place for a value: users2, $1.
	number = regexp.MustCompile(`(?i)(^|[^\w$."` + "`" + `])(?:0x[0-9a-f]+|\d+(?:\.\d*)?(?:e[+-]?\d+)?|\.\d+|true|false)\b`)
	tag    = regexp.MustCompile(`^\$(?:[A-Za-z_]\w*)?\$`)
)

// statement is without the values that were written into it, and without comments, which can have some too.
func statement(sql string) string {
	quotedNames := namesAreQuoted.MatchString(sql)
	var out strings.Builder
	for i := 0; i < len(sql); {
		rest := sql[i:]
		switch c := sql[i]; {
		case c == '\'', c == '"':
			whole, isClear := quoted(rest)
			switch {
			case !isClear: // where it ends depends on the database, or it was cut
				return finish(out.String() + "? …")
			case c == '"' && quotedNames && plainName.MatchString(whole):
				out.WriteString(whole)
			default:
				out.WriteByte('?')
			}
			i += len(whole)
		case c == '`':
			whole, isClear := quoted(rest)
			if !isClear {
				return finish(out.String() + "…")
			}
			out.WriteString(whole)
			i += len(whole)
		case strings.HasPrefix(rest, "/*"):
			end := strings.Index(rest, "*/")
			if end < 0 {
				return finish(out.String())
			}
			out.WriteByte(' ')
			i += end + 2
		case strings.HasPrefix(rest, "--"), c == '#' && !strings.HasPrefix(rest, "#>") && !strings.HasPrefix(rest, "#-"):
			end := strings.IndexByte(rest, '\n')
			if end < 0 {
				return finish(out.String())
			}
			i += end
		case c == '$' && tag.MatchString(rest):
			open := tag.FindString(rest)
			end := strings.Index(rest[len(open):], open)
			if end < 0 {
				return finish(out.String() + "? …")
			}
			out.WriteByte('?')
			i += 2*len(open) + end
		default:
			out.WriteByte(c)
			i++
		}
	}
	return finish(out.String())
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
	saidValue = regexp.MustCompile(`(?i)((?:column|table|relation|key|constraint|index|field|function|type|view|schema|database|in|for) )?('[^'\n]*'|"[^"\n]*")`)
	keyValue  = regexp.MustCompile(`(?s)\)=\(.*\)`)
	unknown   = regexp.MustCompile(`(?i)(Unknown column )'[^'\n]*'`) // a value without its quotes is taken for one
	rowValue  = regexp.MustCompile(`(?s)(Failing row contains |parameters: ).*`)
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
		said = unknown.ReplaceAllString(said, "${1}'?'")
		said = rowValue.ReplaceAllString(said, "${1}?")
		said = saidValue.ReplaceAllStringFunc(said, func(found string) string {
			if quote := found[0]; quote != '\'' && quote != '"' {
				return found
			}
			return "'?'"
		})
	}
	return said + tail
}
