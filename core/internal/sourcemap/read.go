package sourcemap

import (
	"bufio"
	"bytes"
	"cmp"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"math"
	"slices"
	"strings"
)

// What a map may have at most. One of 20 MB has about 1.5 million places and 40,000 names.
const (
	maxMap      = 100 << 20 // bytes
	maxEntries  = 2_000_000 // names, sources and the like together
	maxSections = 10_000
	maxPlaces   = 6_000_000
)

var errTooMany = errors.New("it has too many entries")

// place is a line and a column, both from 0, the line in the upper half: so places compare as numbers. Columns count
// UTF-16 units, as browsers and maps do.
type place uint64

func newPlace(line, column int) place { return place(line)<<32 | place(column) }
func (p place) line() int             { return int(p >> 32) }

// segment says that what begins at a place of the script came from a place in a source.
type segment struct {
	at           place
	source       int32 // -1: from none, such as what the build tool added itself
	line, column int32
	name         int32 // what it is called there, or -1
}

type source struct {
	name    string
	library bool // not the application's own
	content string

	// Once they were needed:
	lines []int // where each line of content begins
	wide  bool  // it has letters of several bytes
}

// sourceMap is a map as it was read, its sections put together.
type sourceMap struct {
	debugID  string
	segments []segment // sorted
	sources  []source
	names    []string
}

// The JSON of a map. Each entry of a list has a type of its own, so that readMap can count them.
type (
	word   string // null is the empty one
	number int

	mapJSON struct {
		Version    int        `json:"version"`
		SourceRoot word       `json:"sourceRoot"`
		Sources    []word     `json:"sources"`
		Contents   []word     `json:"sourcesContent"`
		Names      []word     `json:"names"`
		Mappings   string     `json:"mappings"`
		Ignore     []number   `json:"ignoreList"`
		IgnoreToo  []number   `json:"x_google_ignoreList"` // its name before it was in the standard
		DebugID    word       `json:"debugId"`
		DebugIDToo word       `json:"debug_id"`
		Sections   []sections `json:"sections"`
	}
	sections struct {
		Offset struct {
			Line   int `json:"line"`
			Column int `json:"column"`
		} `json:"offset"`
		Map *mapJSON `json:"map"`
	}
)

// readMap reads a map of ECMA-426, with sections or without. base is the folder it was in.
func readMap(in io.Reader, base string) (*sourceMap, error) {
	left, sectionsLeft := maxEntries, maxSections
	take := func(left *int) error {
		if *left--; *left < 0 {
			return errTooMany
		}
		return nil
	}
	counting := json.WithUnmarshalers(json.JoinUnmarshalers(
		json.UnmarshalFromFunc(func(in *jsontext.Decoder, w *word) error {
			if err := take(&left); err != nil {
				return err
			}
			token, err := in.ReadToken()
			if err != nil {
				return err
			}
			switch token.Kind() {
			case '"':
				*w = word(token.String())
			case 'n':
				*w = ""
			default:
				return errors.New("something that is no text is where text belongs")
			}
			return nil
		}),
		json.UnmarshalFromFunc(func(_ *jsontext.Decoder, _ *number) error { return cmp.Or(take(&left), errors.ErrUnsupported) }),
		json.UnmarshalFromFunc(func(_ *jsontext.Decoder, _ *sections) error {
			return cmp.Or(take(&sectionsLeft), errors.ErrUnsupported)
		}),
	))
	var raw mapJSON
	if err := json.UnmarshalRead(withoutGuard(in), &raw, counting, jsontext.AllowInvalidUTF8(true)); err != nil {
		return nil, fmt.Errorf("read its JSON: %w", err)
	}
	if raw.Version != 3 {
		return nil, fmt.Errorf("its version is %d and not 3", raw.Version)
	}
	m := &sourceMap{debugID: debugID(string(cmp.Or(raw.DebugID, raw.DebugIDToo)))}
	if raw.Sections == nil {
		if err := m.add(&raw, 0, 0, base); err != nil {
			return nil, err
		}
	}
	for _, s := range raw.Sections {
		if s.Map == nil || s.Map.Sections != nil {
			return nil, errors.New("one of its sections has no map")
		}
		if err := m.add(s.Map, s.Offset.Line, s.Offset.Column, base); err != nil {
			return nil, err
		}
	}
	byPlace := func(a, b segment) int { return cmp.Compare(a.at, b.at) }
	if !slices.IsSortedFunc(m.segments, byPlace) {
		slices.SortStableFunc(m.segments, byPlace)
	}
	return m, nil
}

// looksLikeMap says that a file is one JSON object with a version, and with mappings or sections. It keeps nothing of it.
func looksLikeMap(data []byte) bool {
	in := jsontext.NewDecoder(withoutGuard(bytes.NewBuffer(data)), jsontext.AllowInvalidUTF8(true))
	if start, err := in.ReadToken(); err != nil || start.Kind() != '{' {
		return false
	}
	hasVersion, hasPlaces := false, false
	for in.PeekKind() == '"' {
		name, err := in.ReadToken()
		if err != nil {
			return false
		}
		key, kind := name.String(), in.PeekKind()
		hasVersion = hasVersion || key == "version" && kind == '0'
		hasPlaces = hasPlaces || key == "mappings" && kind == '"' || key == "sections" && kind == '['
		if in.SkipValue() != nil {
			return false
		}
	}
	_, err := in.ReadToken() // the }
	_, after := in.ReadToken()
	return err == nil && after == io.EOF && hasVersion && hasPlaces
}

// withoutGuard leaves out a first line that begins with )]}' which a server can send so that a map is no script.
func withoutGuard(in io.Reader) io.Reader {
	lines := bufio.NewReader(in)
	if first, err := lines.Peek(3); err == nil && bytes.Equal(first, []byte(")]}")) {
		_, _ = lines.ReadSlice('\n') // too long or the end: then it is no JSON either
	}
	return lines
}

// add takes a map, or a section that begins at a line and column of the script.
func (m *sourceMap) add(raw *mapJSON, line, column int, base string) error {
	firstSource, firstName := len(m.sources), len(m.names)
	for i, name := range raw.Sources {
		s := newSource(string(raw.SourceRoot), string(name), base)
		if i < len(raw.Contents) {
			s.content = string(raw.Contents[i])
		}
		m.sources = append(m.sources, s)
	}
	for _, ignored := range [][]number{raw.Ignore, raw.IgnoreToo} {
		for _, i := range ignored {
			if i < 0 || int(i) >= len(raw.Sources) {
				return errors.New("it ignores a source that it does not have")
			}
			m.sources[firstSource+int(i)].library = true
		}
	}
	for _, name := range raw.Names {
		m.names = append(m.names, string(name))
	}
	if line < 0 || column < 0 || line > math.MaxInt32 || column > math.MaxInt32 {
		return errors.New("one of its sections begins nowhere")
	}
	return m.addMappings(raw.Mappings, line, column, firstSource, firstName)
}

// addMappings reads the list of places: groups of 1, 4 or 5 numbers, each the difference to the one before it.
// A comma ends a group, a semicolon a line of the script.
func (m *sourceMap) addMappings(text string, line, column, firstSource, firstName int) error {
	sources, names := len(m.sources)-firstSource, len(m.names)-firstName
	var was [5]int // column in the script, source, line, column, name
	was[0] = column
	for len(text) > 0 {
		switch text[0] {
		case ';':
			line++
			was[0] = 0
			text = text[1:]
			continue
		case ',':
			text = text[1:]
			continue
		}
		n := 0
		for ; len(text) > 0 && text[0] != ',' && text[0] != ';'; n++ {
			if n == len(was) {
				return errors.New("a place in it has too many numbers")
			}
			difference, rest, err := readNumber(text)
			if err != nil {
				return err
			}
			if was[n] += difference; was[n] < 0 || was[n] > math.MaxInt32 {
				return errors.New("a place in it is out of range")
			}
			text = rest
		}
		s := segment{at: newPlace(line, was[0]), source: -1, name: -1}
		switch {
		case n == 1:
		case n < 4:
			return errors.New("a place in it has too few numbers")
		case was[1] >= sources, n == 5 && was[4] >= names, line > math.MaxInt32:
			return errors.New("a place in it is out of range")
		default:
			s.source, s.line, s.column = int32(firstSource+was[1]), int32(was[2]), int32(was[3])
			if n == 5 {
				s.name = int32(firstName + was[4])
			}
		}
		if len(m.segments) == maxPlaces {
			return errTooMany
		}
		m.segments = append(m.segments, s)
	}
	return nil
}

const digits = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/"

var digitValues = func() (values [256]int8) {
	for i := range values {
		values[i] = int8(strings.IndexByte(digits, byte(i)))
	}
	return values
}()

// readNumber reads one number: 5 bits in each letter, the lowest first, the sixth says that more follow. The lowest bit
// of all is the sign.
func readNumber(text string) (n int, rest string, err error) {
	for i, shift := 0, 0; i < len(text) && shift <= 30; i, shift = i+1, shift+5 {
		value := int(digitValues[text[i]])
		if value < 0 {
			return 0, "", fmt.Errorf("a place in it has %q", text[i])
		}
		n |= value & 31 << shift
		if value&32 == 0 {
			if n&1 != 0 {
				return -(n >> 1), text[i+1:], nil
			}
			return n >> 1, text[i+1:], nil
		}
	}
	return 0, "", errors.New("a number in it does not end")
}

// at returns the segment a place of the script belongs to: the last one that begins there or before it on its line.
func (m *sourceMap) at(p place) (s segment, exact bool) {
	i, _ := slices.BinarySearchFunc(m.segments, p+1, func(s segment, p place) int { return cmp.Compare(s.at, p) })
	if i == 0 || m.segments[i-1].at.line() != p.line() {
		return segment{source: -1, name: -1}, false
	}
	return m.segments[i-1], m.segments[i-1].at == p
}
