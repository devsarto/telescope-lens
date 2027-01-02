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

const shortText = 240 // bytes

// shorten never cuts inside a character.
func shorten(text string) string {
	if len(text) <= shortText {
		return text
	}
	return strings.ToValidUTF8(text[:shortText], "") + "…"
}
