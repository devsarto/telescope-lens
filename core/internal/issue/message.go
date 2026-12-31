package issue

import (
	"regexp"
	"strings"
)

// maxCompared is how much of a message counts. SDKs cut long messages, so their end can depend on how long the
// values before it were.
const maxCompared = 500

// names stands before text in quotes that is not a value, but the name of a part of the code or the database.
const names = `\b(?i:class|column|table|relation|from|into|update|join|key|property|method|function|field) `

// values finds what differs each time, one sort after the other. What a group in () finds stays.
//
// The sorts are apart so that hostile text is not slow: when a search has several sorts to choose from, one
// that begins earlier and could still match makes it read to the end of the text for each value it finds.
var values = []struct {
	sign string // a text without it has none of these
	find *regexp.Regexp
}{
	{"://", regexp.MustCompile(`\b[A-Za-z][A-Za-z0-9+.-]*://[^\s"'<>)\]` + "`]+")},
	{"@", regexp.MustCompile(`[\w.%+-]+@[\w-]+(?:\.[\w-]+)+`)},
	// Text in quotes, or to the end when the closing quote was cut off. In can't the ' is no quote. What
	// stands in backquotes stays: that is code.
	{`"`, regexp.MustCompile(`(` + names + `"[\w.\\]+")|"[^"]*(?:"|$)`)},
	{`'`, regexp.MustCompile(`(` + names + `'[\w.\\]+')|\B'(?s:.*?)'\B|\B'[^']*$`)},
	{"“", regexp.MustCompile(`“[^“”]*(?:”|$)`)},
	{"„", regexp.MustCompile(`„[^„“”]*(?:[“”]|$)`)},
	{"«", regexp.MustCompile(`«[^«»]*(?:»|$)`)},
	{"/tmp/", regexp.MustCompile(`/tmp/[^\s"'<>)\],:;]+`)},
	// A UUID, or a hash of letters only: one with a digit is found below.
	{"", regexp.MustCompile(`\b[0-9A-Fa-f]{8}(?:-[0-9A-Fa-f]{4}){3}-[0-9A-Fa-f]{12}\b|\b(?:[a-f]{8,}|[A-F]{8,})\b`)},
	{"", regexp.MustCompile(
		// A number straight after one of these words is a kind of error. After returned only an HTTP status is.
		`((?i:(?:\b|_)(?:code|status|http(?:/[\d.]+)?)[ :=]+|\berror )\d{1,5}\b|\b(?i:returned) [1-5]\d\d\b)` +
			// Any word with a digit in it: a number, a hash, an id. Several joined by . , : + or - are one, such as
			// a date. $1 and ? are places for values in a statement.
			`|[-$]?[\pL_]*\d[\pL\d_]*(?:[.,:+-][\pL_]*\d[\pL\d_]*)*|\B\?`)},
}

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
	text := message
	for _, v := range values {
		if strings.Contains(text, v.sign) {
			text = v.find.ReplaceAllString(text, "$1#") // what stays gets a # too, each time: that does no harm
		}
	}
	if strings.Contains(text, "#") {
		text = dates.ReplaceAllString(text, "#")
		text = list.ReplaceAllString(text, "#")
		text = listOfLists.ReplaceAllString(text, "$1")
	}
	return text[:min(len(text), maxCompared)]
}
