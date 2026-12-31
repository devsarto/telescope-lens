package sentry

import (
	"regexp"
	"strings"

	"lensd/internal/event"
)

const (
	masked = "[redacted]"

	// maxLook is how much of one text is looked at. Our longest text has 2,000 bytes; the more is looked at, the
	// longer an event takes that was made to be slow.
	maxLook = 2500
)

// What a browser sends was not masked by anybody. These find what is dangerous most often; they are a
// safety net, not a guarantee. An application masks what only it knows in the SDK's beforeSend.
var masks = []struct {
	find    *regexp.Regexp
	replace string
}{
	// https://user:password@host
	{regexp.MustCompile(`://[^\s/?#@"'<>]+@`), "://"},
	// The query string and what is after #, of an address or a path.
	{regexp.MustCompile("(/[^\\s?#\"'<>`]*)[?#][^\\s\"'<>`]+"), "$1"},
	{regexp.MustCompile(`[\pL\pN._+-]+(?:@|%40)(?:[\pL\pN-]+\.)+\pL{2,}`), "[email]"},
	{regexp.MustCompile(`\beyJ[\w-]{8,}(?:\.[\w-]*)*`), "[jwt]"},
	{regexp.MustCompile(`\b(?:(?:sk|pk|rk|whsec)[_-][\w-]{16,}|gh[pousr]_\w{20,}|github_pat_\w{20,}|glpat-[\w-]{16,}|xox[a-z]-[\w-]{10,}|AKIA[0-9A-Z]{16}|AIza[\w-]{30,})`), "[key]"},
	{regexp.MustCompile(`(?i)\b(bearer|basic) +[\w.~+/=-]{16,}`), "$1 " + masked},
	// token=abc and "token":"abc". Not "Unexpected token: x", which is what a browser says about JavaScript.
	{regexp.MustCompile(`(?i)((?:password|passwd|secret|token|api[_-]?key|authorization|session[_-]?id)(?:=|["']\s*:\s*)["']?)[^\s"'&,;]+`), "${1}" + masked},
}

var longWord = regexp.MustCompile(`[A-Za-z0-9]{32,}`)

func mask(s string) string {
	if len(s) > maxLook {
		s = strings.ToValidUTF8(s[:maxLook], "")
		// The last word can be half a secret, which nothing here would recognise.
		if end := strings.LastIndexAny(s, " \t\n\"'&,"); end > 0 {
			s = s[:end]
		}
	}
	for _, m := range masks {
		s = m.find.ReplaceAllString(s, m.replace)
	}
	return longWord.ReplaceAllStringFunc(s, maskRandom)
}

// maskRandom masks what looks like a token, such as the one in /reset-password/3f9a... An id of 32
// letters a-f and digits stays, and so does a long name.
func maskRandom(word string) string {
	digits := count(word, '0', '9')
	hex := digits + count(word, 'a', 'f') + count(word, 'A', 'F')
	if hex == len(word) && len(word) >= 40 {
		return masked
	}
	if digits >= 3 && count(word, 'a', 'z') > 0 && count(word, 'A', 'Z') > 0 {
		return masked
	}
	return word
}

func count(word string, from, to byte) (n int) {
	for i := range len(word) {
		if word[i] >= from && word[i] <= to {
			n++
		}
	}
	return n
}

// maskEvent goes over every text a page can fill.
func maskEvent(e *event.Event) {
	texts := []*string{&e.Name, &e.Path, &e.User, &e.App.Release, &e.App.Environment}
	for i := range e.Errors {
		failure := &e.Errors[i]
		texts = append(texts, &failure.Class, &failure.Message)
		for j := range failure.Frames {
			texts = append(texts, &failure.Frames[j].File, &failure.Frames[j].Function)
		}
	}
	for i := range e.Timeline {
		texts = append(texts, (*string)(&e.Timeline[i].Type), &e.Timeline[i].Text)
	}
	for _, s := range texts {
		*s = mask(*s)
	}
}
