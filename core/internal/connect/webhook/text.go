package webhook

import (
	"fmt"
	"strings"
	"unicode"

	"lensd/internal/alert"
)

// How many characters of each are in the text. Slack cuts a text at 40,000.
const (
	maxTitle = 200
	maxPlace = 100
	maxShort = 40
)

// text has one line for each issue.
func text(n alert.Notice) string {
	var lines []string
	for _, issue := range n.Issues {
		lines = append(lines, line(issue))
	}
	if n.More > 0 {
		lines = append(lines, fmt.Sprintf("and %d more", n.More))
	}
	return strings.Join(lines, "\n")
}

func line(i alert.Issue) string {
	what, title := "New issue", i.Class
	if i.CameBack {
		what = "Came back"
	}
	if i.Message != "" {
		title += ": " + i.Message
	}
	line := what + ": " + code(title, maxTitle)
	if i.Place != "" {
		line += " in " + code(i.Place, maxPlace)
	}
	if i.Environment != "" {
		line += ", " + code(i.Environment, maxShort)
	}
	if i.Release != "" {
		line += ", release " + code(i.Release, maxShort)
	}
	return line
}

var escape = strings.NewReplacer("&", "&amp;", "<", "&lt;", ">", "&gt;")

// code makes text from an application harmless. Inside “ Slack makes no links and pings nobody, as long as the text
// cannot end that itself: with a ` or a new line. The signs Slack uses for links and names are escaped as well.
func code(text string, limit int) string {
	var plain []rune
	for _, r := range strings.Join(strings.Fields(text), " ") {
		switch {
		case len(plain) == limit:
			return "`" + escape.Replace(string(plain)) + "…`"
		case r == '`':
			r = '\''
		case !unicode.IsPrint(r):
			continue // such as one that turns the direction of the text
		}
		plain = append(plain, r)
	}
	if strings.TrimSpace(string(plain)) == "" { // an empty `` would not be code, and break the rest of the line
		return "`?`"
	}
	return "`" + escape.Replace(string(plain)) + "`"
}
