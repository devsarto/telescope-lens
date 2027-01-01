package sourcemap

import (
	"bufio"
	"bytes"
	"cmp"
	"compress/flate"
	"encoding/binary"
	"fmt"
	"io"
	"slices"
	"strings"
	"unicode"
	"unicode/utf8"
)

// The form of a map that lensd keeps: small, and made so that looking something up reads a few kilobytes of it.
//
//	8 bytes      formName
//	8 bytes      where the script ends, as a place
//	5 x 4 bytes  how long each part is
//	the parts:
//	  segments   a table: source (-1 for none), line and column
//	  functions  a table of where another function begins or goes on: its name, and the source and line of that name
//	  names      a list: those of the functions; the first is empty
//	  sources    a list: a letter, L for a library or - for the application's own, and the name
//	  contents   a list: what is in each source of the application, compressed on its own; empty when it is not known
//
// A change of this needs another formName: it is a part of the names of the files too.
const formName = "lensmap1"

const (
	partSegments = iota
	partFunctions
	partNames
	partSources
	partContents
	parts
)

const formHead = len(formName) + 8 + 4*parts

// makeForm turns a map and its script into what lensd keeps.
func makeForm(m *sourceMap, script string) ([]byte, error) {
	var all [parts][]byte
	var segments tableWriter
	for i, s := range m.segments {
		if i+1 < len(m.segments) && m.segments[i+1].at == s.at {
			continue // only the last one has any text
		}
		segments.add(s.at, s.source, s.line, s.column)
	}
	all[partSegments] = segments.bytes()
	all[partFunctions], all[partNames] = m.packFunctions(readFunctions(script))

	sources, contents := make([][]byte, len(m.sources)), make([][]byte, len(m.sources))
	for i, s := range m.sources {
		mark := "-"
		if s.library {
			mark = "L"
		}
		sources[i] = []byte(mark + s.name)
		if !s.library && s.content != "" {
			packed, err := compress(s.content)
			if err != nil {
				return nil, err
			}
			contents[i] = packed
		}
	}
	all[partSources], all[partContents] = packList(sources), packList(contents)

	form := []byte(formName)
	form = binary.LittleEndian.AppendUint64(form, uint64(endOf(script)))
	for _, part := range all {
		form = binary.LittleEndian.AppendUint32(form, uint32(len(part)))
	}
	return slices.Concat(form, slices.Concat(all[:]...)), nil
}

func endOf(script string) place {
	r := scriptReader{text: script}
	r.skip(len(script))
	return r.here
}

func compress(text string) ([]byte, error) {
	var packed bytes.Buffer
	w, err := flate.NewWriter(&packed, flate.DefaultCompression)
	if err != nil {
		return nil, err
	}
	if _, err := io.WriteString(w, text); err != nil {
		return nil, err
	}
	err = w.Close()
	return packed.Bytes(), err
}

// packFunctions writes down where the innermost function changes.
func (m *sourceMap) packFunctions(functions []function) (table, names []byte) {
	slices.SortStableFunc(functions, func(a, b function) int {
		return cmp.Or(cmp.Compare(a.from, b.from), cmp.Compare(b.to, a.to))
	})
	list, numbers := [][]byte{nil}, map[string]int32{"": 0}
	type known struct{ name, source, line int32 }
	nowhere := known{source: -1}
	var changes tableWriter
	last, lastAt := nowhere, place(0)
	change := func(at place, f known) {
		if f != last && at >= lastAt {
			changes.add(at, f.name, f.source, f.line)
			last, lastAt = f, at
		}
	}
	type running struct {
		known
		to place
	}
	var open []running
	endUntil := func(at place) {
		for n := len(open); n > 0 && open[n-1].to <= at; n-- {
			outer := nowhere
			if n > 1 {
				outer = open[n-2].known
			}
			change(open[n-1].to, outer)
			open = open[:n-1]
		}
	}
	for _, f := range functions {
		endUntil(f.from)
		one := nowhere
		if name, at := m.realName(f); name != "" {
			if _, ok := numbers[name]; !ok {
				numbers[name] = int32(len(list))
				list = append(list, []byte(name))
			}
			one = known{numbers[name], at.source, at.line}
		}
		change(f.from, one)
		open = append(open, running{one, f.to})
	}
	endUntil(^place(0))
	return changes.bytes(), packList(list)
}

// realName finds what a function is called in its source: the map says it when the name was changed. Otherwise the source
// itself has it, or the name in the script is the real one.
func (m *sourceMap) realName(f function) (string, segment) {
	if f.name == "" {
		return "", segment{}
	}
	s, exact := m.at(f.named)
	if !exact || s.source < 0 {
		return "", segment{}
	}
	name := f.name
	if s.name >= 0 {
		name = m.names[s.name]
	} else if content := m.sources[s.source].content; content != "" {
		name = m.wordAt(s)
	}
	name = clean(name, maxFunction)
	if name == "" || endOfWord(name) != len(name) || isKeyword[name] {
		return "", segment{}
	}
	return name, s
}

// isKeyword has what stands where a function without a name begins.
var isKeyword = map[string]bool{"function": true, "async": true, "default": true, "export": true, "const": true, "let": true, "var": true, "return": true, "class": true, "static": true, "new": true}

// maxColumn is how far into a line names are looked for when the source has letters of several bytes: the line is read
// from its beginning for each name.
const maxColumn = 5000

// wordAt reads the name that a source has at a place, or nothing.
func (m *sourceMap) wordAt(s segment) string {
	from := &m.sources[s.source]
	if from.lines == nil {
		from.lines = []int{0}
		for i := range len(from.content) {
			if from.content[i] == '\n' {
				from.lines = append(from.lines, i+1)
			}
			from.wide = from.wide || from.content[i] >= utf8.RuneSelf
		}
	}
	if int(s.line) >= len(from.lines) || from.wide && s.column > maxColumn {
		return ""
	}
	rest := from.content[from.lines[s.line]:]
	if from.wide {
		rest = rest[bytesOf(rest, int(s.column)):]
	} else {
		rest = rest[min(int(s.column), len(rest)):]
	}
	return rest[:endOfWord(rest)]
}

// bytesOf is how many bytes some columns take, but not past the end of the line.
func bytesOf(text string, columns int) int {
	for i, letter := range text {
		if columns <= 0 || letter == '\n' {
			return i
		}
		if columns--; letter >= 0x10000 {
			columns--
		}
	}
	return len(text)
}

// form is one of these files, opened.
type form struct {
	end   place
	parts [parts]*io.SectionReader
}

func openForm(file io.ReaderAt, size int64) (*form, error) {
	head := make([]byte, formHead)
	if _, err := file.ReadAt(head, 0); err != nil {
		return nil, fmt.Errorf("read its beginning: %w", err)
	}
	if !bytes.HasPrefix(head, []byte(formName)) {
		return nil, errDamaged
	}
	head = head[len(formName):]
	f := &form{end: place(binary.LittleEndian.Uint64(head))}
	at := int64(formHead)
	for i := range f.parts {
		length := int64(binary.LittleEndian.Uint32(head[8+4*i:]))
		f.parts[i] = io.NewSectionReader(file, at, length)
		at += length
	}
	if at != size {
		return nil, errDamaged
	}
	return f, nil
}

// original is where a place of a script came from.
type original struct {
	file, function string
	library        bool
	line, column   int // from 1
	source         int32
}

// look finds a place. found is false when the map says nothing about it.
func (f *form) look(p place) (o original, found bool, err error) {
	at, numbers, ok, err := find(f.parts[partSegments], p, 3)
	if err != nil || !ok || at.line() != p.line() || numbers[0] < 0 {
		return o, false, err
	}
	o.source, o.line, o.column = numbers[0], int(numbers[1])+1, int(numbers[2])+1
	name, err := shortEntry(f.parts[partSources], o.source, maxFile+1)
	if err != nil {
		return o, false, err
	}
	if len(name) < 2 { // the map does not name it
		return o, false, nil
	}
	o.library, o.file = name[0] == 'L', name[1:]

	_, in, ok, err := find(f.parts[partFunctions], p, 3)
	if err != nil {
		return o, false, err
	}
	// A build tool can put the text of a small function into another one. The browser runs the other one then, and its
	// name does not belong to this place.
	if ok && in[1] == o.source && int(in[2]) < o.line {
		o.function, err = shortEntry(f.parts[partNames], in[0], maxFunction)
	}
	return o, err == nil, err
}

const (
	linesAround = 3
	maxWidth    = 160 // letters of a line
)

// code returns the lines around a place, and the number of the first. It is empty when the map did not have the source.
func (f *form) code(o original) (lines string, first int, err error) {
	packed, err := entry(f.parts[partContents], o.source)
	if err != nil || packed.Size() == 0 {
		return "", 0, err
	}
	from := bufio.NewReader(flate.NewReader(packed))
	first = max(1, o.line-linesAround)
	var list []string
	for number := 1; number <= o.line+linesAround; number++ {
		skip := 0
		if number == o.line {
			skip = o.column - maxWidth/2
		}
		line, err := readLine(from, number >= first, skip)
		if err != nil && err != io.EOF {
			return "", 0, fmt.Errorf("unpack a source: %w", err)
		}
		if number >= first && (err == nil || line != "") {
			list = append(list, line)
		}
		if err == io.EOF {
			break
		}
	}
	if len(list) <= o.line-first { // the place itself is not there
		return "", 0, nil
	}
	return strings.Join(list, "\n"), first, nil
}

// readLine reads to the end of a line, and returns what of it can be shown. A line that is too long begins at skip.
func readLine(from *bufio.Reader, keep bool, skip int) (string, error) {
	var start, later []rune
	for at := 0; ; at++ {
		r, _, err := from.ReadRune()
		if err != nil || r == '\n' {
			if at > maxWidth && skip > 0 {
				start = later
			}
			return strings.TrimRightFunc(string(start), unicode.IsSpace), err
		}
		if !keep {
			continue
		}
		switch {
		case r == '\r': // at the end of a line, and cut there
			r = ' '
		case !unicode.IsPrint(r) && r != '\t':
			r = utf8.RuneError
		}
		if at < maxWidth {
			start = append(start, r)
		}
		if at >= skip && len(later) < maxWidth {
			later = append(later, r)
		}
	}
}
