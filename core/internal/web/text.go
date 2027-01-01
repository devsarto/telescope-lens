package web

import (
	"fmt"
	"math"
	"strconv"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"
)

// ago says how long before now something was. After 30 days, and for a clock that is ahead, the date says more.
func ago(now, t time.Time) string {
	passed := now.Sub(t)
	switch {
	case passed < -time.Minute, passed >= 30*24*time.Hour:
		return t.Format("2 Jan 2006")
	case passed < time.Minute:
		return "just now"
	case passed < time.Hour:
		return fmt.Sprintf("%d min ago", passed/time.Minute)
	case passed < 2*time.Hour:
		return "1 hour ago"
	case passed < 24*time.Hour:
		return fmt.Sprintf("%d hours ago", passed/time.Hour)
	case passed < 48*time.Hour:
		return "1 day ago"
	}
	return fmt.Sprintf("%d days ago", passed/(24*time.Hour))
}

// sentence makes one of an error, which begins small and has no dot.
func sentence(text string) string {
	first, size := utf8.DecodeRuneInString(text)
	if size == 0 {
		return ""
	}
	text = string(unicode.ToUpper(first)) + text[size:]
	if strings.HasSuffix(text, ".") || strings.HasSuffix(text, "?") {
		return text
	}
	return text + "."
}

// exact is in the time zone of the server, and says which one that is.
func exact(t time.Time) string { return t.Format("2 Jan 2006, 15:04:05 MST") }

func clock(t time.Time) string { return t.Format("15:04:05") }

func iso(t time.Time) string { return t.UTC().Format(time.RFC3339) }

// took is a length of time in milliseconds, with no more digits than somebody reads.
func took(ms float64) string {
	switch {
	case ms < 10:
		return strconv.FormatFloat(math.Round(ms*100)/100, 'f', -1, 64) + " ms"
	case ms < 1000:
		return strconv.FormatFloat(math.Round(ms), 'f', -1, 64) + " ms"
	case ms < 60_000:
		return strconv.FormatFloat(math.Round(ms/10)/100, 'f', -1, 64) + " s"
	}
	return (time.Duration(ms/1000) * time.Second).String() // 1h2m3s
}

// number writes 1234567 as 1,234,567.
func number(n int64) string {
	digits := strconv.FormatInt(n, 10)
	for i := len(digits) - 3; i > 0 && digits[i-1] != '-'; i -= 3 {
		digits = digits[:i] + "," + digits[i:]
	}
	return digits
}

// size is that of a file.
func size(bytes int64) string {
	if bytes < 1<<20 {
		return fmt.Sprintf("%d KB", (bytes+1023)>>10)
	}
	return fmt.Sprintf("%.1f MB", float64(bytes)/(1<<20))
}

// count is such as "1 request" and "2 requests".
func count(n int64, one string) string {
	if n != 1 {
		one += "s"
	}
	return number(n) + " " + one
}

// parts is a long name in two: the page shortens Start first, because End says more.
type parts struct{ Start, End string }

// splitClass cuts before the class's own name: App\Models\User, java.io.IOException.
func splitClass(name string) parts { return split(name, `\/.`) }

// splitPlace cuts before the file's name, and leaves that whole: src/Cart.php:12.
func splitPlace(place string) parts { return split(place, `\/`) }

func split(name, separators string) parts {
	at := strings.LastIndexAny(name, separators) + 1
	if at == len(name) {
		return parts{End: name}
	}
	return parts{name[:at], name[at:]}
}

// writePosition is a place in a list that is sorted by time, for an address.
func writePosition(at time.Time, id int64) string { return fmt.Sprintf("%d-%d", at.UnixMilli(), id) }

// readPosition returns the zero time for nothing, the place before the first.
func readPosition(text string) (at time.Time, id int64, err error) {
	if text == "" {
		return at, 0, nil
	}
	ms, number, _ := strings.Cut(text, "-")
	milliseconds, err := strconv.ParseInt(ms, 10, 64)
	if err != nil {
		return at, 0, err
	}
	id, err = strconv.ParseInt(number, 10, 64)
	return time.UnixMilli(milliseconds), id, err
}
