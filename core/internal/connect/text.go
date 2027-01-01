package connect

import (
	"fmt"
	"slices"
	"strings"
	"unicode"

	"lensd/internal/alert"
)

var escape = strings.NewReplacer("&", "&amp;", "<", "&lt;", ">", "&gt;")

// Code makes text from an application harmless for Slack, and for the chats that read messages as it does. Inside “
// it makes no links and pings nobody, as long as the text cannot end that itself: with a ` or a new line. The signs
// Slack uses for links and names are escaped as well. limit is in characters.
func Code(text string, limit int) string {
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

// Title is the class of an issue and what it says.
func Title(i alert.Issue) string {
	if i.Message == "" {
		return i.Class
	}
	return i.Class + ": " + i.Message
}

// Many is the first line for several issues.
func Many(n alert.Notice) string {
	what := "are new or came back"
	if slices.ContainsFunc(n.Issues, func(i alert.Issue) bool { return i.Reached }) {
		what = "are new, came back or reached another environment"
	}
	return fmt.Sprintf("%d issues %s", len(n.Issues)+n.More, what)
}

// Reached says it of an issue that is Reached. environment is already harmless where it is shown.
func Reached(i alert.Issue, environment string) string {
	if i.Environment == "" {
		environment = "an unknown environment"
	}
	if i.CameBack {
		return "An issue that was resolved came back, and has now reached " + environment
	}
	return "A known issue has reached " + environment
}

// Known says since when it is known.
func Known(i alert.Issue) string {
	return "known since " + moment(i.FirstSeen)
}
