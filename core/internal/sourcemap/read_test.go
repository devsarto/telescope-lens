package sourcemap

import (
	"bytes"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
)

func looked(t testing.TB, text, script string, p place) string {
	t.Helper()
	m, err := readMap(strings.NewReader(text), "/srv/shop/public/build/")
	if err != nil {
		t.Fatal(err)
	}
	data, err := makeForm(m, script)
	if err != nil {
		t.Fatal(err)
	}
	f, err := openForm(bytes.NewReader(data), int64(len(data)))
	if err != nil {
		t.Fatal(err)
	}
	o, found, err := f.look(p)
	if err != nil {
		t.Fatal(err)
	}
	if !found {
		return "nothing"
	}
	kind := ""
	if o.library {
		kind = " library"
	}
	return fmt.Sprintf("%s:%d:%d %s%s", o.file, o.line, o.column, o.function, kind)
}

func TestLookup(t *testing.T) {
	small := smallMap(3, nil)
	for name, c := range map[string]struct {
		text, script string
		at           place
		want         string
	}{
		"exactly there":             {small, smallScript, newPlace(0, 21), "src/pay.js:3:5 pay"},
		"after it":                  {small, smallScript, newPlace(0, 30), "src/pay.js:3:5 pay"},
		"before it":                 {small, smallScript, newPlace(0, 20), "src/pay.js:2:17 pay"},
		"another line":              {small, smallScript, newPlace(1, 0), "nothing"},
		"a first line for security": {")]}'\n" + small, smallScript, newPlace(0, 21), "src/pay.js:3:5 pay"},
		"a folder for all sources":  {smallMap(3, map[string]any{"sourceRoot": "/srv/shop/", "sources": []string{"src/pay.js"}}), smallScript, newPlace(0, 21), "src/pay.js:3:5 pay"},
		"a library by its folder":   {smallMap(3, map[string]any{"sources": []string{"../node_modules/a/pay.js"}}), smallScript, newPlace(0, 21), "node_modules/a/pay.js:3:5 pay library"},
		"a library by its mark":     {smallMap(3, map[string]any{"ignoreList": []int{0}}), smallScript, newPlace(0, 21), "src/pay.js:3:5 pay library"},
		"the mark by its old name":  {smallMap(3, map[string]any{"x_google_ignoreList": []int{0}}), smallScript, newPlace(0, 21), "src/pay.js:3:5 pay library"},
		"a source without a name":   {smallMap(3, map[string]any{"sources": []any{nil}}), smallScript, newPlace(0, 21), "nothing"},
		"no source for the name": {smallMap(3, map[string]any{"sourcesContent": nil, "names": []string{"pay"}}),
			smallScript, newPlace(0, 21), "src/pay.js:3:5 pay"},
		"a place from nowhere": {smallMap(3, map[string]any{"mappings": mappings([][]int{{0, 0, 1, 7}, {13}})}), smallScript, newPlace(0, 21), "nothing"},
		"places in any order": {smallMap(3, map[string]any{"mappings": mappings([][]int{{21, 0, 2, 4}, {9, 0, 1, 16, 0}, {0, 0, 1, 7}})}),
			smallScript, newPlace(0, 21), "src/pay.js:3:5 pay"},
		"the text of a function from elsewhere": {smallMap(3, map[string]any{"sources": []string{"../src/pay.js", "../src/money.js"}, "mappings": mappings([][]int{{9, 0, 1, 16, 0}, {21, 1, 7, 2}})}),
			smallScript, newPlace(0, 21), "src/money.js:8:3 "},
		"sections": {`{"version":3,"sections":[{"offset":{"line":0,"column":0},"map":` + smallMap(3, nil) + `},{"offset":{"line":1,"column":4},"map":` + smallMap(9, nil) + `}]}`,
			smallScript + "\n    " + smallScript, newPlace(1, 25), "src/pay.js:9:5 pay"},
		"the first of two sections": {`{"version":3,"sections":[{"offset":{"line":0,"column":0},"map":` + smallMap(3, nil) + `},{"offset":{"line":1,"column":4},"map":` + smallMap(9, nil) + `}]}`,
			smallScript + "\n    " + smallScript, newPlace(0, 21), "src/pay.js:3:5 pay"},
		"letters that count as two": {smallMap(3, map[string]any{"mappings": mappings([][]int{{12, 0, 1, 16, 0}, {24, 0, 2, 4}})}),
			`"😀";` + smallScript, newPlace(0, 26), "src/pay.js:3:5 "},
	} {
		if got := looked(t, c.text, c.script, c.at); got != c.want {
			t.Errorf("%s: got %q, want %q", name, got, c.want)
		}
	}
	// "😀"; has 5 UTF-16 units and not 4 or 7, so the name of the function is at 14.
	text := smallMap(3, map[string]any{"mappings": mappings([][]int{{14, 0, 1, 16, 0}, {26, 0, 2, 4}})})
	if got := looked(t, text, `"😀";`+smallScript, newPlace(0, 26)); got != "src/pay.js:3:5 pay" {
		t.Errorf("after a letter that counts as two: %q", got)
	}
}

// More rows than a block has, and lines without any.
func TestLookupInALongMap(t *testing.T) {
	var lines [][][]int
	for i := range 3000 {
		if i%7 == 3 {
			lines = append(lines, nil)
			continue
		}
		lines = append(lines, [][]int{{2, 0, i, 1}, {9, 0, i + 5, 3}})
	}
	text := smallMap(3, map[string]any{"mappings": mappings(lines...)})
	m, err := readMap(strings.NewReader(text), "")
	if err != nil {
		t.Fatal(err)
	}
	data, err := makeForm(m, "")
	if err != nil {
		t.Fatal(err)
	}
	f, err := openForm(bytes.NewReader(data), int64(len(data)))
	if err != nil {
		t.Fatal(err)
	}
	for i := range 3000 {
		for column, want := range map[int]int{0: 0, 1: 0, 2: i + 1, 8: i + 1, 9: i + 6, 500: i + 6} {
			if i%7 == 3 {
				want = 0
			}
			o, found, err := f.look(newPlace(i, column))
			if err != nil || found != (want > 0) || o.line != want {
				t.Fatalf("%d:%d: got %+v %v %v, want line %d", i, column, o, found, err, want)
			}
		}
	}
}

func TestBrokenMaps(t *testing.T) {
	for name, text := range map[string]string{
		"nothing":                      "",
		"no JSON":                      "<!doctype html>",
		"cut":                          smallMap(3, nil)[:100],
		"a list":                       "[]",
		"version 2":                    smallMap(3, map[string]any{"version": 2}),
		"no version":                   `{"sources":[],"mappings":""}`,
		"a number for a name":          smallMap(3, map[string]any{"names": []any{7}}),
		"mappings that are a list":     smallMap(3, map[string]any{"mappings": []int{1}}),
		"a letter that is no digit":    smallMap(3, map[string]any{"mappings": "AAAA,A?AA"}),
		"a number that does not end":   smallMap(3, map[string]any{"mappings": "AAAg"}),
		"a number that is too long":    smallMap(3, map[string]any{"mappings": "ggggggggggggA"}),
		"a source that is not there":   smallMap(3, map[string]any{"mappings": "ACAA"}),
		"a name that is not there":     smallMap(3, map[string]any{"mappings": "AAAAC"}),
		"a place before the beginning": smallMap(3, map[string]any{"mappings": "AADA"}),
		"2 numbers":                    smallMap(3, map[string]any{"mappings": "AA"}),
		"6 numbers":                    smallMap(3, map[string]any{"mappings": "AAAAAA"}),
		"it ignores what is not there": smallMap(3, map[string]any{"ignoreList": []int{-1}}),
		"a section without a map":      `{"version":3,"sections":[{"offset":{"line":0,"column":0}}]}`,
		"sections in sections":         `{"version":3,"sections":[{"offset":{"line":0,"column":0},"map":{"version":3,"sections":[]}}]}`,
		"a section before all":         `{"version":3,"sections":[{"offset":{"line":-1,"column":0},"map":` + smallMap(3, nil) + `}]}`,
		"very deep":                    `{"version":3,"x":` + strings.Repeat("[", 20_000),
		"too many names":               `{"version":3,"names":["",` + strings.Repeat(`"",`, maxEntries) + `""]}`,
		"too many names in sections":   `{"version":3,"sections":[` + strings.Repeat(`{"map":{"names":[`+strings.Repeat(`"",`, 999)+`""]}},`, maxEntries/1000) + `{"map":{"names":[""]}}]}`,
		"too many sections":            `{"version":3,"sections":[{}` + strings.Repeat(`,{}`, maxSections) + `]}`,
		"too many places":              smallMap(3, map[string]any{"mappings": strings.Repeat("A,", maxPlaces+1)}),
	} {
		if _, err := readMap(strings.NewReader(text), ""); err == nil {
			t.Errorf("%s: no error", name)
		} else if len(err.Error()) > 300 || strings.Contains(err.Error(), "\n") {
			t.Errorf("%s: %v", name, err)
		}
	}
}

// What a map makes the program keep must depend on its size only, and not on what somebody wrote into it.
func TestHostileMapTakesLittleMemory(t *testing.T) {
	const size = 20 << 20
	for name, part := range map[string]string{"names": `"",`, "sources": `null,`, "ignoreList": `0,`, "sections": `{},`} {
		text := `{"version":3,"` + name + `":[` + strings.Repeat(part, size/len(part)) + `0]}`
		var before, after runtime.MemStats
		runtime.ReadMemStats(&before)
		if _, err := readMap(strings.NewReader(text), ""); err == nil {
			t.Errorf("%s: no error", name)
		}
		runtime.ReadMemStats(&after)
		// Everything that was ever made, also what was let go again.
		if made := after.TotalAlloc - before.TotalAlloc; made > 200<<20 {
			t.Errorf("%s: %d MB", name, made>>20)
		}
	}
}

// A map of webpack, as it writes it: its names begin with webpack://, and the map has a debug id.
func TestMapOfWebpack(t *testing.T) {
	scripts, err := filepath.Glob("testdata/webpack/main.*.js")
	if err != nil || len(scripts) != 1 {
		t.Fatal(scripts, err)
	}
	script, err := os.ReadFile(scripts[0])
	if err != nil {
		t.Fatal(err)
	}
	text, err := os.ReadFile(scripts[0] + ".map")
	if err != nil {
		t.Fatal(err)
	}
	m, err := readMap(bytes.NewReader(text), "")
	if err != nil {
		t.Fatal(err)
	}
	if m.debugID == "" || m.debugID != debugIDOf(script) {
		t.Errorf("debug ids %q and %q", m.debugID, debugIDOf(script))
	}
	at := strings.Index(string(script), "throw")
	line, column := strings.Count(string(script[:at]), "\n"), at-strings.LastIndex(string(script[:at]), "\n")-1
	if got := looked(t, string(text), string(script), newPlace(line, column)); got != "src/money.js:6:9 readTotal" {
		t.Errorf("got %q", got)
	}
}

func FuzzMap(f *testing.F) {
	f.Add(smallMap(3, nil), smallScript, uint16(0), uint16(21))
	f.Add(`{"version":3,"sections":[{"offset":{"line":1,"column":4},"map":`+smallMap(9, nil)+`}]}`, "\n    "+smallScript, uint16(1), uint16(25))
	f.Add(`{"version":3,"sources":["a\u0000<b>",null],"mappings":";AACA"}`, "class A{b(){`${x=>{}}`}}", uint16(1), uint16(0))
	f.Fuzz(func(t *testing.T, text, script string, line, column uint16) {
		m, err := readMap(strings.NewReader(text), "/srv/shop/public/build/")
		if err != nil {
			return
		}
		data, err := makeForm(m, script)
		if err != nil {
			t.Fatal(err)
		}
		opened, err := openForm(bytes.NewReader(data), int64(len(data)))
		if err != nil {
			t.Fatal(err)
		}
		o, found, err := opened.look(newPlace(int(line), int(column)))
		if err != nil {
			t.Fatal(err)
		}
		if found {
			if _, _, err := opened.code(o); err != nil {
				t.Fatal(err)
			}
			if o.file == "" || len(o.file) > maxFile || len(o.function) > maxFunction || clean(o.file, maxFile) != o.file {
				t.Fatalf("%+v", o)
			}
		}
	})
}

// A file that was damaged on the disk must not stop lensd.
func FuzzForm(f *testing.F) {
	m, err := readMap(strings.NewReader(smallMap(3, nil)), "")
	if err != nil {
		f.Fatal(err)
	}
	data, err := makeForm(m, smallScript)
	if err != nil {
		f.Fatal(err)
	}
	f.Add(data, uint16(21))
	for i := range data {
		changed := bytes.Clone(data)
		changed[i] ^= 0xff
		f.Add(changed, uint16(21))
	}
	f.Fuzz(func(t *testing.T, data []byte, column uint16) {
		opened, err := openForm(bytes.NewReader(data), int64(len(data)))
		if err != nil {
			return
		}
		if o, found, err := opened.look(newPlace(0, int(column))); err == nil && found {
			_, _, _ = opened.code(o)
		}
	})
}
