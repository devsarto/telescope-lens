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

// What a browser sends was not masked by anybody. The rules are those of sdk/php/src/Mask.php, which runs on
// the application's server; protocol/masking.json holds examples for both, and says where they differ and why.
// They are a safety net, not a guarantee. An application masks what only it knows in the SDK's beforeSend.
//
// TO ADD THE SHAPE of a token: shapes. TO ADD A NAME that holds a secret: named.go. And to both an example.

// shape is a secret that can be known by how it looks. Each begins with fixed letters, which Go's regexp
// finds fast: with a class in front it reads every letter slowly, and a page can send a lot of text. One that has to
// begin with a class says in only what must be there before the slow search is worth it.
type shape struct {
	find    *regexp.Regexp
	replace string
	inside  bool // it counts in the middle of a word too
	only    *regexp.Regexp
}

// shapes are masked in this order.
var shapes = []shape{
	{find: regexp.MustCompile(`(?s)-----BEGIN [A-Z ]{0,40}PRIVATE KEY-----.*?(?:-----END [A-Z ]{0,40}-----|$)`), replace: "[key]", inside: true},
	// Stripe, OpenAI, Anthropic
	{find: regexp.MustCompile(`sk[_-][\w-]{16,}`), replace: "[key]"},
	{find: regexp.MustCompile(`pk[_-][\w-]{16,}`), replace: "[key]"},
	{find: regexp.MustCompile(`rk[_-][\w-]{16,}`), replace: "[key]"},
	{find: regexp.MustCompile(`whsec[_-][\w-]{16,}`), replace: "[key]"},
	// AWS
	{find: regexp.MustCompile(`AKIA[0-9A-Z]{16}`), replace: "[key]"},
	{find: regexp.MustCompile(`ASIA[0-9A-Z]{16}`), replace: "[key]"},
	// Slack
	{find: regexp.MustCompile(`xox[a-z]-[\w-]{10,}`), replace: "[key]"},
	{find: regexp.MustCompile(`xapp-[\w-]{10,}`), replace: "[key]"},
	{find: regexp.MustCompile(`(discord(?:app)?\.com/api/(?:v\d{1,3}/)?webhooks/)[\w/-]+`), replace: "$1" + masked, inside: true},
	{find: regexp.MustCompile(`(hooks\.slack\.com/)[\w/-]+`), replace: "$1" + masked, inside: true},
	// GitHub, GitLab
	{find: regexp.MustCompile(`gh[pousr]_\w{20,}`), replace: "[key]"},
	{find: regexp.MustCompile(`github_pat_\w{20,}`), replace: "[key]"},
	{find: regexp.MustCompile(`glpat-[\w-]{16,}`), replace: "[key]"},
	// Google, SendGrid, npm
	{find: regexp.MustCompile(`AIza[\w-]{30,}`), replace: "[key]"},
	{find: regexp.MustCompile(`SG\.[\w.-]{20,}`), replace: "[key]"},
	{find: regexp.MustCompile(`npm_\w{20,}`), replace: "[key]"},
	// Telegram
	{find: regexp.MustCompile(`(?:bot)?\d{6,16}:[\w-]{30,}`), only: regexp.MustCompile(`:[\w-]{30}`), replace: "[key]"},
	{find: regexp.MustCompile(`eyJ[\w-]{8,}(?:\.[\w-]*){0,4}`), replace: "[jwt]"},
	// https://user:password@host
	{find: regexp.MustCompile(`(://[^\s/:@]*:)[^\s/@]+@`), replace: "$1" + masked + "@", inside: true},
}

var schemes = []shape{
	{find: regexp.MustCompile(`(Bearer)\s+[\w.~+/=-]{8,}`), replace: "$1 " + masked},
	{find: regexp.MustCompile(`(bearer)\s+[\w.~+/=-]{8,}`), replace: "$1 " + masked},
	{find: regexp.MustCompile(`(BEARER)\s+[\w.~+/=-]{8,}`), replace: "$1 " + masked},
	{find: regexp.MustCompile(`(Basic)\s+[\w.~+/=-]{8,}`), replace: "$1 " + masked},
	{find: regexp.MustCompile(`(basic)\s+[\w.~+/=-]{8,}`), replace: "$1 " + masked},
	{find: regexp.MustCompile(`(BASIC)\s+[\w.~+/=-]{8,}`), replace: "$1 " + masked},
}

func (x shape) mask(s string) string {
	if x.only != nil && !x.only.MatchString(s) {
		return s
	}
	found := x.find.FindAllStringSubmatchIndex(s, -1)
	if found == nil {
		return s
	}
	var out []byte
	done := 0
	for _, at := range found {
		if !x.inside && at[0] > 0 && isLetterOrDigit(s[at[0]-1]) {
			continue
		}
		out = append(out, s[done:at[0]]...)
		out = x.find.ExpandString(out, x.replace, s, at)
		done = at[1]
	}
	return string(append(out, s[done:]...))
}

func mask(s string) string {
	if len(s) > maxLook {
		s = strings.ToValidUTF8(s[:maxLook], "")
		// The last word can be half a secret, which nothing here would recognise.
		if end := strings.LastIndexAny(s, " \t\n\"'&,"); end > 0 {
			s = s[:end]
		}
	}
	s = maskQueries(s)
	for _, shape := range shapes {
		s = shape.mask(s)
	}
	// Before the names: of "token: Bearer x" they would only take "Bearer".
	for _, scheme := range schemes {
		s = scheme.mask(s)
	}
	s = maskNamed(s)
	return maskCards(maskLongWords(maskEmails(s)))
}

// maskQueries takes away what follows ? or # in an address or a path, up to a space or a quote.
func maskQueries(s string) string {
	var out strings.Builder
	done := 0
	for i := 0; ; {
		at := strings.IndexAny(s[i:], "?#")
		if at < 0 {
			break
		}
		at += i
		word := s[i:at]
		word = word[strings.LastIndexAny(word, " \t\r\n\"'<>`")+1:]
		i = at + 1
		if !strings.Contains(word, "/") { // before run, which would read the rest again for each ?
			continue
		}
		length := run(s[i:], " \t\r\n\"'<>`")
		if length == 0 {
			continue
		}
		out.WriteString(s[done:at])
		i += length
		done = i
	}
	return out.String() + s[done:]
}

var domain = regexp.MustCompile(`^(?:@|%40)(?:[\pL\pN-]+\.)+\pL{2,}`)

func maskEmails(s string) string {
	var out strings.Builder
	done := 0
	for i := 0; i < len(s); i++ {
		if s[i] != '@' && !strings.HasPrefix(s[i:], "%40") {
			continue
		}
		start := i
		for start > done && (isWordByte(s[start-1]) || s[start-1] == '.' || s[start-1] == '+' || s[start-1] >= 0x80) {
			start--
		}
		if start == i {
			continue
		}
		if length := len(domain.FindString(s[i:])); length > 0 {
			out.WriteString(s[done:start] + "[email]")
			done = i + length
			i = done - 1
		}
	}
	return out.String() + s[done:]
}

func maskLongWords(s string) string {
	var out strings.Builder
	done := 0
	for i := 0; i < len(s); i++ {
		start := i
		for i < len(s) && isLetterOrDigit(s[i]) {
			i++
		}
		if i-start >= 32 {
			out.WriteString(s[done:start] + maskRandom(s[start:i]))
			done = i
		}
	}
	return out.String() + s[done:]
}

// maskRandom masks what looks like a token, such as the one in /reset-password/3f9a... An id of 32
// letters a-f and digits stays, and so does a long name.
func maskRandom(word string) string {
	digits := count(word, '0', '9')
	hex := digits + count(word, 'a', 'f') + count(word, 'A', 'F')
	if hex == len(word) && len(word) >= 40 {
		return "[hex]"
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

func maskCards(s string) string {
	var out strings.Builder
	done := 0
	for i := 0; i+13 <= len(s); i++ {
		if s[i] < '2' || s[i] > '6' || i > 0 && (isLetterOrDigit(s[i-1]) || s[i-1] == '_' || s[i-1] == '.') {
			continue
		}
		length := cardLength(s[i:])
		if length == 0 || !hasCheckDigit(s[i:i+length]) {
			continue
		}
		out.WriteString(s[done:i] + "[card]")
		done = i + length
		i = done - 1
	}
	return out.String() + s[done:]
}

// cardLength is how much of the beginning of s is written like a card number: 13 to 19 digits together, or the
// groups printed on a card, 4-4-4 and 1 to 7 more, or 4-6-5. It is 0 when it is not.
func cardLength(s string) int {
	length := digitsAt(s, 0)
	if length == 4 && len(s) > 4 && (s[4] == ' ' || s[4] == '-') {
		separator := s[4]
		group := func(at int) int {
			if at >= len(s) || s[at] != separator {
				return 0
			}
			return digitsAt(s, at+1)
		}
		if last := group(14); group(4) == 4 && group(9) == 4 && last >= 1 && last <= 7 {
			length = 15 + last
		} else if s[0] == '3' && group(4) == 6 && group(11) == 5 {
			length = 17
		}
	}
	if length < 13 || length > 22 || length < len(s) && (isLetterOrDigit(s[length]) || s[length] == '_') {
		return 0
	}
	return length
}

func digitsAt(s string, at int) (n int) {
	for at+n < len(s) && n < 20 && isDigit(s[at+n]) {
		n++
	}
	return n
}

// hasCheckDigit: every card number has one, and it leaves most other long numbers alone.
func hasCheckDigit(number string) bool {
	digits, sum := 0, 0
	for i := len(number) - 1; i >= 0; i-- {
		if !isDigit(number[i]) {
			continue
		}
		digit := int(number[i]-'0') * (digits%2 + 1)
		if digit > 9 {
			digit -= 9
		}
		sum += digit
		digits++
	}
	return digits >= 13 && digits <= 19 && sum%10 == 0
}

// maskEvent goes over every text a page can fill, except the ids, which are checked elsewhere.
func maskEvent(e *event.Event) {
	// An id of a user can look like a token. Masked, different users would become one.
	e.User = maskEmails(e.User)

	texts := []*string{&e.Name, &e.Path, &e.App.Environment, &e.App.SDK.Name, &e.App.SDK.Version}
	for _, s := range []*string{&e.App.Release, &e.App.Commit} {
		if !event.IsCommit(*s) { // which looks like a secret, and is how an error finds its commit
			texts = append(texts, s)
		}
	}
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
	known := map[string]string{} // most frames are in the same file
	for _, s := range texts {
		done, found := known[*s]
		if !found {
			done = mask(*s)
			known[*s] = done
		}
		*s = done
	}
}
