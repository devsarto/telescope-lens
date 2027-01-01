package connect

import (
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
