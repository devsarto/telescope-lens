package sourcemap

import (
	"encoding/json/v2"
	"fmt"
	"log/slog"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"lensd/internal/event"
)

// writeNumber is the other side of readNumber.
func writeNumber(n int) string {
	rest := n << 1
	if n < 0 {
		rest = -n<<1 | 1
	}
	var text strings.Builder
	for {
		digit := rest & 31
		if rest >>= 5; rest > 0 {
			digit |= 32
		}
		text.WriteByte(digits[digit])
		if rest == 0 {
			return text.String()
		}
	}
}

// mappings writes lines of a script, each a list of places of 1, 4 or 5 numbers.
func mappings(lines ...[][]int) string {
	var text strings.Builder
	var was [5]int
	for i, line := range lines {
		if i > 0 {
			text.WriteByte(';')
		}
		was[0] = 0
		for j, numbers := range line {
			if j > 0 {
				text.WriteByte(',')
			}
			for k, n := range numbers {
				text.WriteString(writeNumber(n - was[k]))
				was[k] = n
			}
		}
	}
	return text.String()
}

// The smallest build: a script whose function t throws at column 21, which is line `line` of src/pay.js.
const smallScript = `function t(){if(1){};throw Error("no")}t();`

func smallMap(line int, more map[string]any) string {
	source := strings.Repeat("// more\n", line-2) + "export function pay() {\n    throw Error('no');\n}\n"
	m := map[string]any{"version": 3, "sources": []string{"../src/pay.js"}, "sourcesContent": []string{source}, "names": []string{"pay"},
		"mappings": mappings([][]int{{0, 0, line - 2, 7}, {9, 0, line - 2, 16, 0}, {21, 0, line - 1, 4}})}
	for name, value := range more {
		m[name] = value
	}
	text, err := json.Marshal(m)
	if err != nil {
		panic(err)
	}
	return string(text)
}

// put writes files below a folder.
func put(t testing.TB, folder string, files map[string]string) string {
	t.Helper()
	for name, text := range files {
		path := filepath.Join(folder, name)
		if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(path, []byte(text), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	return folder
}

var usual = Settings{Keep: 24 * time.Hour, MaxSize: 1 << 30}

func take(t testing.TB, maps string, s Settings, builds ...string) Taken {
	t.Helper()
	taken, err := Take(maps, builds, s)
	if err != nil {
		t.Fatal(err)
	}
	return taken
}

// errorAt is what comes from a browser with a page of shop.example.com.
func errorAt(address string, line, column int) event.Event {
	return event.Event{Errors: []event.Error{{Class: "Error", Frames: []event.Frame{{File: address, Line: line, Column: column, Function: "t", InApp: true,
		OwnHost: strings.HasPrefix(address, "https://shop.example.com/")}}}}}
}

// placeOf says what Apply makes of a place: file:line:column function, or why it did nothing.
func placeOf(m *Maps, e event.Event) string {
	m.Apply(&e)
	f := e.Errors[0].Frames[0]
	if f.NoMap != "" {
		return string(f.NoMap)
	}
	return fmt.Sprintf("%s:%d:%d %s", f.File, f.Line, f.Column, f.Function)
}

func newMaps(t testing.TB, folder string) *Maps {
	return New(folder, slog.New(slog.NewTextHandler(t.Output(), nil)))
}
