package mask

import (
	"regexp"
	"strings"
)

// This file masks a value by the name in front of it: password=x, "pin": "4321", Cookie: a=b. The names are
// those of sdk/php/src/Mask.php, and protocol/masking.json is tested with both.
//
// A name is taken apart into words in small letters: api_key, apiKey and API-KEY are all "api", "key". Two words
// are also tried as one, so the lists have them written together.

// secretWords hold a secret with any words around them: old_api_key, pinCode.
var secretWords = map[string]bool{
	"pwd": true, "passcode": true, "passkey": true, "pin": true, "otp": true, "securitycode": true, "cvv": true, "cvc": true,
	"creditcard": true, "cardnumber": true, "cardnum": true, "cardno": true, "iban": true, "ssn": true,
	"apikey": true, "appkey": true, "accesskey": true, "privatekey": true, "encryptionkey": true, "signingkey": true,
	"jwt": true, "sessionid": true,
}

// secretEnds do so as the end of a word too: dbpassword.
var secretEnds = []string{
	"password", "passwd", "passphrase", "secret", "credential", "authorization", "cookie", "sessid", "tokenhash", "tokenvalue",
}

var (
	// These are no secrets: what a database says about a password, and the name of a column.
	noValue = regexp.MustCompile(`^(?i:yes|no|null|true|false|none)(?:[^\w-]|$)`)
	column  = regexp.MustCompile(`^(?i:[a-z]\w*\.\w{0,40}?(?:token|password|secret|key|hash)(?:[^\w.-]|$))`)
	quoted  = regexp.MustCompile(`^"\w+"\.`)
)

const maxColumn = 150 // bytes of a value that are looked at for the name of a column

// isColumn is false when the name could go on after what is looked at: then the value is masked.
func isColumn(value string) bool {
	head := value[:min(len(value), maxColumn)]
	found := column.FindStringIndex(head)
	return found != nil && (found[1] < len(head) || len(head) == len(value))
}

// What is given to a function, in quotes: setItem('token', 'x'), withToken('x'), withBasicAuth('name', 'x').
var (
	argument  = regexp.MustCompile(`\(\s*["']([\w.-]{1,100})["']\s*,\s*` + inText)
	setSecret = regexp.MustCompile(`(?i)\b(?:with|set)[a-z]{0,20}?(?:token|password|secret|(?:api|access|private)key)\(\s*` + inText)
	basicAuth = regexp.MustCompile(`(?i)\bwith(?:basic|digest)auth\(\s*(?:"[^"]{0,200}"|'[^']{0,200}'|[^\s"',()]{1,200})\s*,\s*` + inText)
)

// inText is a text in quotes, of which the last quote can be cut off.
const inText = `(?:"((?:[^"\\]|\\(?s:.))+)|'((?:[^'\\]|\\(?s:.))+))`

func maskArguments(s string) string {
	if !strings.Contains(s, "(") {
		return s
	}
	for _, pattern := range []*regexp.Regexp{argument, setSecret, basicAuth} {
		var out strings.Builder
		done := 0
		for _, at := range pattern.FindAllStringSubmatchIndex(s, -1) {
			if pattern == argument {
				name := s[at[2]:at[3]]
				name = name[strings.LastIndexByte(name, '.')+1:]
				if !isSecret(name, split(name)) {
					continue
				}
			}
			from, to := at[len(at)-4], at[len(at)-3]
			if from < 0 {
				from, to = at[len(at)-2], at[len(at)-1]
			}
			out.WriteString(s[done:from])
			out.WriteString(masked)
			done = to
		}
		out.WriteString(s[done:])
		s = out.String()
	}
	return s
}

func maskNamed(s string) string {
	var out strings.Builder
	done := 0
	for i := 0; i < len(s); {
		at := strings.IndexAny(s[i:], "=:>")
		if at < 0 {
			break
		}
		at += i
		i = at + 1
		if strings.HasPrefix(s[at:], "::") {
			i++
			continue
		}
		if strings.HasPrefix(s[at:], "=>") {
			i++
		}
		name := nameBefore(s[done:at], s[at])
		if name == nil {
			continue
		}
		from, to := valueAt(s, i, name)
		if from == to {
			continue
		}
		out.WriteString(s[done:from])
		out.WriteString(masked)
		done, i = to, to
	}
	if done == 0 {
		return s
	}
	out.WriteString(s[done:])
	return out.String()
}

const maxNameLook = 120

// nameBefore returns the words of the name that ends s when it is that of a secret, and nil otherwise.
func nameBefore(s string, separator byte) []string {
	s = s[max(0, len(s)-maxNameLook):]
	trimmed := strings.TrimRight(s, " \t\r\n")
	if separator == '>' && len(trimmed) < len(s) {
		return nil // <password>x, not the page's "input#password > b"
	}
	before, name := lastWord(strings.TrimRight(trimmed, "\\\"'`[]"))
	if name == "" {
		return nil
	}
	if strings.EqualFold(name, "value") {
		return nameInPair(before)
	}
	words := split(name)
	if isSecret(name, words) {
		return words
	}
	// password[0]=x
	if outer := strings.TrimRight(before, `"'`); strings.HasSuffix(outer, "[") {
		_, name = lastWord(outer[:len(outer)-1])
		if words = split(name); isSecret(name, words) {
			return words
		}
		return nil
	}
	// In free text there can be a space: security code: 123
	if shorter, found := strings.CutSuffix(before, " "); found && len(words) == 1 {
		_, first := lastWord(shorter)
		if secretWords[strings.ToLower(first)+words[0]] {
			return words
		}
	}
	return nil
}

// nameInPair is for {"name": "password", "value": "x"}. s ends just before the word value.
func nameInPair(s string) []string {
	const quotes = "\\\"'"
	const spaces = " \t\r\n"
	s, found := strings.CutSuffix(strings.TrimRight(strings.TrimRight(s, quotes), spaces), ",")
	if !found {
		return nil
	}
	s, name := lastWord(strings.TrimRight(strings.TrimRight(s, spaces), quotes))
	s = strings.TrimRight(strings.TrimRight(s, quotes), spaces)
	s = strings.TrimRight(strings.TrimRight(s, "=:>"), spaces)
	_, field := lastWord(strings.TrimRight(s, quotes))
	fields, words := split(field), split(name)
	if len(fields) == 0 || !isSecret(name, words) {
		return nil
	}
	if last := fields[len(fields)-1]; last != "name" && last != "key" {
		return nil
	}
	return words
}

func isSecret(name string, words []string) bool {
	if len(words) == 0 || strings.HasSuffix(name, "Exception") || strings.HasSuffix(name, "Error") {
		return false
	}
	for i, word := range words {
		if isSecretWord(word) || i > 0 && isSecretWord(words[i-1]+word) {
			return true
		}
	}
	// Secret only as the last word: access_token, not token_type. A number can follow.
	last := len(words) - 1
	if last > 0 && words[last][0] <= '9' {
		last--
	}
	word := strings.TrimSuffix(words[last], "s")
	return strings.HasSuffix(word, "token") || strings.HasSuffix(word, "signature") ||
		words[last] == "pass" || word == "card" || words[last] == "session" && last > 0
}

func isSecretWord(word string) bool {
	word = strings.TrimSuffix(word, "s")
	if secretWords[word] {
		return true
	}
	for _, end := range secretEnds {
		if strings.HasSuffix(word, end) {
			return true
		}
	}
	return false
}

func lastWord(s string) (before, word string) {
	start := len(s)
	for start > 0 && isWordByte(s[start-1]) {
		start--
	}
	return s[:start], s[start:]
}

func isWordByte(b byte) bool {
	return b == '_' || b == '-' || isLetterOrDigit(b)
}

func isLetterOrDigit(b byte) bool {
	return isDigit(b) || b >= 'a' && b <= 'z' || isCapital(b)
}

// split makes "db", "password", "2" of dbPassword2.
func split(name string) []string {
	var words []string
	start := 0
	for i := 1; i <= len(name); i++ {
		if i < len(name) && !startsWord(name, i) {
			continue
		}
		if word := strings.Trim(name[start:i], "_-"); word != "" {
			words = append(words, strings.ToLower(word))
		}
		start = i
	}
	return words
}

// startsWord: at a capital after a small letter, at the last capital of APIKey, at a digit, and after _ or -.
func startsWord(name string, i int) bool {
	before, c := name[i-1], name[i]
	switch {
	case before == '_' || before == '-':
		return true
	case isDigit(c) != isDigit(before):
		return true
	case isCapital(c):
		return !isCapital(before) || i+1 < len(name) && name[i+1] >= 'a'
	}
	return false
}

func isDigit(b byte) bool { return b >= '0' && b <= '9' }

func isCapital(b byte) bool { return b >= 'A' && b <= 'Z' }

// valueAt returns where the value begins and ends; both are the same when there is none to mask.
func valueAt(s string, start int, name []string) (from, to int) {
	for start < len(s) && strings.IndexByte(" \t\r\n", s[start]) >= 0 {
		start++
	}
	rest := s[start:]
	if rest == "" {
		return 0, 0
	}
	first, last := rest[0], name[len(name)-1]
	switch {
	case first == '[' || first == '{':
		return start, start + nested(rest)
	case (last == "authorization" || last == "cookie") && first != '"' && first != '\'' && first != '\\':
		return start, start + run(rest, "\r\n\"'\\") // the whole line: it can be a scheme and its value, or several cookies
	case first == '"' && quoted.MatchString(rest[:min(len(rest), maxColumn)]):
		return 0, 0 // "users"."token"
	case first == '"' || first == '\'':
		return start + 1, start + 1 + inQuotes(rest[1:], first)
	case first == '\\':
		if slashes := len(rest) - len(strings.TrimLeft(rest, `\`)); slashes < len(rest) && (rest[slashes] == '"' || rest[slashes] == '\'') {
			from = start + slashes + 1
			return from, from + inEscapedQuotes(s[from:])
		}
	}
	if noValue.MatchString(rest[:min(len(rest), maxColumn)]) || isColumn(rest) { // before run, which would read the rest again for each
		return 0, 0
	}
	end := run(rest, " \t\r\n\"'`,;&<>()[]{}")
	if end < 3 {
		return 0, 0
	}
	isCount := last == "tokens" && strings.Trim(rest[:end], "0123456789") == ""
	if isCount || strings.HasSuffix(s[:start], "nexpected token: ") { // what a browser says about JavaScript
		return 0, 0
	}
	return start, start + end
}

func run(s, until string) int {
	if end := strings.IndexAny(s, until); end >= 0 {
		return end
	}
	return len(s)
}

func inQuotes(s string, quote byte) int {
	for i := 0; i < len(s); i++ {
		switch s[i] {
		case '\\':
			i++
		case quote:
			return i
		}
	}
	return len(s)
}

func inEscapedQuotes(s string) int {
	for i := 0; i < len(s); i++ {
		if s[i] != '\\' {
			continue
		}
		start := i
		for i < len(s) && s[i] == '\\' {
			i++
		}
		if i < len(s) && (s[i] == '"' || s[i] == '\'') {
			return start
		}
	}
	return len(s)
}

// nested is the length of a list or an object with all that is inside it. A bracket in quotes does not end it.
func nested(s string) int {
	depth := 0
	for i := 0; i < len(s); i++ {
		switch s[i] {
		case '\\':
			i++
		case '"':
			i += 1 + inQuotes(s[i+1:], '"')
		case '[', '{':
			depth++
		case ']', '}':
			if depth--; depth == 0 {
				return i + 1
			}
		}
	}
	return len(s)
}
