package issue

import (
	"regexp"
	"strings"
)

// maxCompared is how much of a message counts. SDKs cut long messages, so their end can depend on how long the
// values before it were.
const maxCompared = 500

// values is what differs each time. What the first group finds stays: it looks like a value, but says what
// went wrong.
var values = regexp.MustCompile(
	// An HTTP status, and the name of a table, which some databases write in quotes.
	`(\b(?i:status code|status|code|http(?:/[\d.]+)?)[ :=]+[1-5]\d\d\b` +
		`|\b(?i:from|into|update|join|table|relation) ["'][\w.]+["'])` +
		// A URL, an e-mail address.
		`|\b[A-Za-z][A-Za-z0-9+.-]*://[^\s"'<>)\]` + "`]+" +
		`|[\w.%+-]+@[\w-]+(?:\.[\w-]+)+` +
		// Text in quotes, or to the end when the closing quote was cut off. In can't the ' is no quote. What
		// stands in backquotes stays: that is code, such as the name of a table.
		`|(?s:".*?"|"[^"]*$|\B'.*?'\B|\B'[^']*$|“.*?”|„.*?[“”]|«.*?»)` +
		// A UUID, or a hash of letters only.
		`|\b[0-9A-Fa-f]{8}(?:-[0-9A-Fa-f]{4}){3}-[0-9A-Fa-f]{12}\b|\b(?:[0-9a-f]{8,}|[0-9A-F]{8,})\b` +
		// Any word with a digit in it: a number, a hash, an id. Several joined by . , : + or - are one, such as a date.
		`|-?[\pL_]*\d[\pL\d_]*(?:[.,:+-][\pL_]*\d[\pL\d_]*)*` +
		// The placeholder of a statement.
		`|\B\?`)

const (
	day   = `(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)(?:[a-z]*day)?`
	month = `(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|June?|July?|Aug(?:ust)?|Sep(?:tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)`
)

// dates are those with the names of days and months, after their numbers became #.
var dates = regexp.MustCompile(`(?:\b` + day + `,? )?(?:# ` + month + `\b|\b` + month + ` #),?|\b` + day + `,? #`)

// Lists of values, and lists of those lists: (1, 2), (3, 4).
var (
	list        = regexp.MustCompile(`#+(?:(?:\s*(?:[,;:|]|=>|\band\b|\bor\b)\s*|\s+)#+)+`)
	listOfLists = regexp.MustCompile(`([(\[{]#[)\]}])(?:\s*,\s*[(\[{]#[)\]}])+`)
)

// withoutValues puts a # for what differs each time in a message, and one for a whole list of that.
func withoutValues(message string) string {
	text := values.ReplaceAllString(message, "$1#")
	if !strings.Contains(text, "#") {
		return text[:min(len(text), maxCompared)]
	}
	text = dates.ReplaceAllString(text, "#")
	text = list.ReplaceAllString(text, "#")
	text = listOfLists.ReplaceAllString(text, "$1")
	return text[:min(len(text), maxCompared)]
}
