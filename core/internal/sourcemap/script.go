package sourcemap

import (
	"strings"
	"unicode"
	"unicode/utf8"
)

// function is one of a script. The browser says only its short name, so its place is needed to find the real one.
type function struct {
	from, to place
	name     string // as it is in the script; empty when it has none
	named    place  // where that name is
	assigned bool   // it has the name of what it was assigned to
}

// readFunctions finds the functions of a script by its brackets. It reads only as much of the language as that needs, and
// returns nil when the brackets do not fit in the end: then it has misread something, such as a division for a regular
// expression, and no function is better than a wrong one.
func readFunctions(script string) []function {
	// A bracket costs much more memory than its one letter. No real script comes near these.
	const maxOpen, maxFunctions = 10_000, 1_000_000
	r := scriptReader{text: script, open: []bracket{{kind: '{', function: -1, wrapped: -1}}, closed: bracket{function: -1, wrapped: -1}}
	for r.next() {
		if !r.take() || len(r.open) > maxOpen || len(r.functions) > maxFunctions {
			return nil
		}
	}
	if r.broken || len(r.open) != 1 {
		return nil
	}
	r.endArrows(r.here)
	return r.functions
}

type tokenKind byte

const (
	end      tokenKind = iota
	word_              // a name or a keyword
	value              // a number, a text or a regular expression
	sign               // one sign, or several that belong together
	template           // the part of a template after its `, or after a }
)

type token struct {
	kind    tokenKind
	text    string
	at      place
	newLine bool // before it
}

func (t token) is(text string) bool { return t.kind != value && t.text == text }

// before is how many tokens are remembered: those of "name = async function * (".
const before = 7

// history has the newest token first.
type history [before]token

func (h *history) add(t token) {
	copy(h[1:], h[:before-1])
	h[0] = t
}

// bracket is an open one.
type bracket struct {
	kind     byte // ( [ { or $ for the ${ of a template
	at       place
	before   history
	function int     // whose body it is, or -1
	wrapped  int     // the function that stands in it, as in a = (function() {}), or -1
	arrows   []arrow // functions without brackets, such as x => x + 1, that go on in this bracket
	class    bool    // "class" was read, and its body not yet
}

type arrow struct {
	function int
	choices  int // how many ? wait for their :
}

type scriptReader struct {
	text      string
	i         int
	here      place
	token     token
	before    history // of token
	open      []bracket
	closed    bracket // the one that was closed last
	functions []function
	broken    bool
}

func (r *scriptReader) top() *bracket { return &r.open[len(r.open)-1] }

// take deals with one token. It returns false when a bracket does not fit.
func (r *scriptReader) take() bool {
	t := r.token
	top := r.top()
	if t.newLine && len(top.arrows) > 0 && endsValue(r.before[0]) && (t.kind == word_ && t.text != "in" && t.text != "instanceof" || t.kind == value) {
		r.endArrows(t.at) // the line before had no semicolon
	}
	if top.class && r.before[0].is("class") && (t.is(":") || t.is("(") || t.is("=") || t.is(",") || t.is("}")) {
		top.class = false // a property with that name
	}
	if t.is("(") || t.is(".") || t.is("?.") || t.is("[") {
		// A function that is called at once: the name is that of its result.
		if r.before[0].is("}") {
			r.takeName(r.closed.function)
		} else if r.before[0].is(")") {
			r.takeName(r.closed.wrapped)
		}
	}
	switch {
	case t.kind == template:
		if strings.HasSuffix(t.text, "${") {
			r.push('$', -1)
		}
	case t.is("("), t.is("["):
		r.push(t.text[0], -1)
	case t.is("{"):
		r.push('{', r.bodyOf())
	case t.is(")"), t.is("]"), t.is("}"):
		if !r.pop(t) {
			return false
		}
	case t.is(";"), t.is(","):
		r.takeName(top.wrapped)
		r.endArrows(t.at)
	case t.is("?"):
		if n := len(top.arrows); n > 0 {
			top.arrows[n-1].choices++
		}
	case t.is(":"):
		for n := len(top.arrows); n > 0; n-- {
			if last := &top.arrows[n-1]; last.choices > 0 {
				last.choices--
				break
			}
			r.functions[top.arrows[n-1].function].to = t.at
			top.arrows = top.arrows[:n-1]
		}
	case t.is("=>"):
		r.addArrow()
	case t.is("class") && !r.before[0].is(".") && !r.before[0].is("?."):
		top.class = true
	}
	r.before.add(t)
	return true
}

func (r *scriptReader) push(kind byte, function int) {
	r.open = append(r.open, bracket{kind: kind, at: r.token.at, before: r.before, function: function, wrapped: -1})
}

var closes = map[byte]byte{')': '(', ']': '[', '}': '{'}

func (r *scriptReader) pop(t token) bool {
	if len(r.open) == 1 || r.top().kind != closes[t.text[0]] {
		return false
	}
	r.endArrows(t.at)
	r.closed = *r.top()
	if f := r.closed.function; f >= 0 {
		r.functions[f].to = t.at + 1
	}
	r.open = r.open[:len(r.open)-1]
	return true
}

func (r *scriptReader) endArrows(at place) {
	top := r.top()
	for _, a := range top.arrows {
		r.functions[a.function].to = at
	}
	top.arrows = nil
}

// addUnnamed is for a function that gets the name of what it is assigned to. h is what stands before it.
func (r *scriptReader) addUnnamed(from place, h []token) int {
	top := r.top()
	isWrapped := h[0].is("(")
	if isWrapped {
		h = top.before[:]
	}
	f := r.add(from, assignedTo(h))
	r.functions[f].assigned = true
	if isWrapped {
		top.wrapped = f
	}
	return f
}

// takeName is for a name that turned out to be that of something else.
func (r *scriptReader) takeName(f int) {
	if f >= 0 && r.functions[f].assigned {
		r.functions[f].name = ""
	}
}

func (r *scriptReader) add(from place, name token) int {
	f := function{from: from}
	if name.kind == word_ {
		f.name, f.named = name.text, name.at
	}
	r.functions = append(r.functions, f)
	return len(r.functions) - 1
}

// addArrow is called at a =>. Whether its body has brackets shows at the next token.
func (r *scriptReader) addArrow() {
	from, h := r.before[0].at, r.before[1:]
	if r.before[0].is(")") {
		from, h = r.closed.at, r.closed.before[:]
	}
	if h[0].is("async") {
		h = h[1:]
	}
	f := r.addUnnamed(from, h)
	top := r.top()
	top.arrows = append(top.arrows, arrow{function: f})
}

// assignedTo finds the name that a function without one gets, in name = function or {name: function}. h is what stands
// before the function.
func assignedTo(h []token) token {
	switch {
	case h[0].is("="):
		return h[1]
	case h[0].is(":") && (h[2].is("{") || h[2].is(",")): // else it is a choice: a ? b : c
		return h[1]
	}
	return token{}
}

// bodyOf returns the function whose body begins with this {, or -1.
func (r *scriptReader) bodyOf() int {
	top := r.top()
	if top.class {
		top.class = false
		// What a class gives its fields runs in no function that has a name.
		return r.add(r.token.at, token{})
	}
	if n := len(top.arrows); n > 0 && r.before[0].is("=>") {
		f := top.arrows[n-1].function
		top.arrows = top.arrows[:n-1] // it ends with its bracket
		return f
	}
	if !r.before[0].is(")") {
		return -1
	}
	// What stands before the brackets with the parameters.
	h := r.closed.before[:]
	from := r.closed.at
	if h[0].is("*") {
		h = h[1:]
	}
	switch name := h[0]; {
	case name.is("function"):
		h = h[1:]
		if h[0].is("async") {
			h = h[1:]
		}
		return r.addUnnamed(from, h)
	case name.is("]"), name.kind == value: // ["a" + b]() {} and "a"() {}
		return r.add(from, token{})
	case name.kind != word_, isBlock[name.text], h[1].is("."), h[1].is("?."), h[1].is("extends"), h[1].is("new"):
		return -1
	default: // function name() {} or a method
		return r.add(name.at, name)
	}
}

// isBlock has the words before brackets that no function follows. With "await" it is for await (...) {}.
var isBlock = map[string]bool{"if": true, "for": true, "while": true, "switch": true, "catch": true, "with": true, "await": true}

// beforeValue has the words after which a / begins a regular expression.
var beforeValue = map[string]bool{"return": true, "typeof": true, "case": true, "in": true, "of": true, "delete": true, "void": true,
	"throw": true, "new": true, "else": true, "do": true, "instanceof": true, "yield": true, "await": true, "extends": true, "default": true}

// endsValue says that a division can follow, and no regular expression.
func endsValue(t token) bool {
	switch t.kind {
	case word_:
		return !beforeValue[t.text]
	case value:
		return true
	case template:
		return !strings.HasSuffix(t.text, "${")
	case sign:
		return t.text == ")" || t.text == "]" || t.text == "}" || t.text == "++" || t.text == "--"
	}
	return false
}

func (r *scriptReader) slashDivides() bool {
	last := r.before[0]
	if last.is(")") || last.is("}") {
		word := r.closed.before[0]
		if last.is(")") {
			return !(word.is("if") || word.is("while") || word.is("for") || word.is("with"))
		}
		// After a block comes a statement, after an object a division.
		return r.closed.function >= 0 || !(word.is(")") || word.is(";") || word.is("{") || word.is("}") || word.is("else") || word.is("try") || word.is("finally") || word.is("do"))
	}
	return endsValue(last)
}

// next reads the next token, or returns false at the end.
func (r *scriptReader) next() bool {
	r.token = token{}
	for r.i < len(r.text) {
		c := r.text[r.i]
		rest := r.text[r.i:]
		switch {
		case c == '\n':
			r.token.newLine = true
			r.skip(1)
		case c <= ' ':
			r.skip(1)
		case strings.HasPrefix(rest, "//"), r.i == 0 && strings.HasPrefix(rest, "#!"):
			length := strings.IndexAny(rest, "\r\n")
			if length < 0 {
				length = len(rest)
			}
			r.skip(length)
		case strings.HasPrefix(rest, "/*"):
			length := strings.Index(rest[2:], "*/")
			if length < 0 {
				r.broken = true
				return false
			}
			r.token.newLine = r.token.newLine || strings.IndexByte(rest[:length], '\n') >= 0
			r.skip(length + 4)
		default:
			kind, length := r.measure(rest)
			if length == 0 {
				r.broken = true
				return false
			}
			r.token.kind, r.token.at, r.token.text = kind, r.here, rest[:length]
			r.skip(length)
			return true
		}
	}
	return false
}

// skip goes on by some bytes, and counts lines and columns on the way.
func (r *scriptReader) skip(length int) {
	for to := r.i + length; r.i < to; {
		c := r.text[r.i]
		switch {
		case c == '\n', c == '\r' && (r.i+1 == len(r.text) || r.text[r.i+1] != '\n'):
			r.here = newPlace(r.here.line()+1, 0)
			r.i++
		case c < utf8.RuneSelf:
			r.here++
			r.i++
		default:
			letter, size := utf8.DecodeRuneInString(r.text[r.i:])
			if r.here++; letter >= 0x10000 {
				r.here++
			}
			r.i += size
		}
	}
}

// measure says what begins here and how many bytes it has: 0 when it does not end.
func (r *scriptReader) measure(rest string) (tokenKind, int) {
	c := rest[0]
	switch {
	case c == '"', c == '\'':
		return value, endOfText(rest)
	case c == '`':
		return template, endOfTemplate(rest)
	case c == '}' && r.top().kind == '$':
		r.endArrows(r.here)
		r.open = r.open[:len(r.open)-1]
		return template, endOfTemplate(rest)
	case c >= '0' && c <= '9', c == '.' && len(rest) > 1 && rest[1] >= '0' && rest[1] <= '9':
		return value, endOfNumber(rest)
	case c == '/' && !r.slashDivides():
		return value, endOfPattern(rest)
	}
	if length := endOfWord(rest); length > 0 {
		return word_, length
	}
	return sign, endOfSign(rest)
}

func endOfText(rest string) int {
	for i := 1; i < len(rest); i++ {
		switch rest[i] {
		case '\\':
			i++
		case rest[0]:
			return i + 1
		case '\n':
			return 0
		}
	}
	return 0
}

func endOfTemplate(rest string) int {
	for i := 1; i < len(rest); i++ {
		switch {
		case rest[i] == '\\':
			i++
		case rest[i] == '`':
			return i + 1
		case rest[i] == '$' && i+1 < len(rest) && rest[i+1] == '{':
			return i + 2
		}
	}
	return 0
}

func endOfPattern(rest string) int {
	inClass := false
	for i := 1; i < len(rest); i++ {
		switch c := rest[i]; {
		case c == '\\':
			i++
		case c == '\n':
			return 0
		case c == '[':
			inClass = true
		case c == ']':
			inClass = false
		case c == '/' && !inClass:
			return i + 1 + endOfWord(rest[i+1:])
		}
	}
	return 0
}

// endOfNumber takes 1e-5, 0xff, 1_000n and .5 too.
func endOfNumber(rest string) int {
	isHex := len(rest) > 1 && (rest[1] == 'x' || rest[1] == 'X')
	for i, c := range rest {
		isLetter := c >= '0' && c <= '9' || c >= 'a' && c <= 'z' || c >= 'A' && c <= 'Z' || c == '_'
		isExponent := (c == '-' || c == '+') && !isHex && i > 0 && (rest[i-1] == 'e' || rest[i-1] == 'E')
		if !isLetter && !isExponent && (c != '.' || isHex) {
			return i
		}
	}
	return len(rest)
}

func endOfWord(rest string) int {
	for i := 0; i < len(rest); {
		c := rest[i]
		switch {
		case c >= 'a' && c <= 'z', c >= 'A' && c <= 'Z', c >= '0' && c <= '9', c == '_', c == '$', c == '#', c == '\\':
			i++
		case c < utf8.RuneSelf:
			return i
		default:
			letter, size := utf8.DecodeRuneInString(rest[i:])
			if !unicode.IsLetter(letter) && !unicode.IsDigit(letter) && !unicode.IsMark(letter) && letter != '\u200c' && letter != '\u200d' {
				return i
			}
			i += size
		}
	}
	return len(rest)
}

// endOfSign keeps together what would be misread in pieces.
func endOfSign(rest string) int {
	for _, signs := range []string{"=>", "===", "==", "!==", "!=", "<=", ">=", "...", "++", "--", "??=", "??", "&&=", "||=", "+=", "-=", "**=", "*=", "/=", "%=", "&=", "|=", "^="} {
		if strings.HasPrefix(rest, signs) {
			return len(signs)
		}
	}
	if len(rest) > 2 && rest[0] == '?' && rest[1] == '.' && (rest[2] < '0' || rest[2] > '9') {
		return 2
	}
	_, size := utf8.DecodeRuneInString(rest)
	return size
}
