package sourcemap

import (
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"testing"
	"time"

	"lensd/internal/event"
)

const (
	hashed  = "https://shop.example.com/build/assets/app-Cz0uq0r6.js"
	plainJS = "https://shop.example.com/build/app.js"
)

// builtAs is a build whose error is in a certain line.
func builtAs(t testing.TB, script string, line int) string {
	t.Helper()
	return put(t, filepath.Join(t.TempDir(), "public", "build"), map[string]string{
		script: smallScript + strings.Repeat(" ", line), script + ".map": smallMap(line, nil)})
}

// withoutSource is the same, and what is kept of it has the same size for every line below 60.
func withoutSource(t testing.TB, line int) string {
	t.Helper()
	return put(t, builtAs(t, "app.js", line), map[string]string{"app.js.map": smallMap(line, map[string]any{"sourcesContent": nil})})
}

func TestTakenMapsAreUsed(t *testing.T) {
	maps, build := t.TempDir(), builtAs(t, "assets/app-Cz0uq0r6.js", 3)
	m := newMaps(t, maps)
	if got := placeOf(m, errorAt(hashed, 1, 22)); got != "none" {
		t.Errorf("before: %s", got)
	}
	if taken := take(t, maps, usual, build); taken.Scripts != 1 || taken.Known != 0 || taken.Size == 0 || taken.Unsure != nil {
		t.Errorf("got %+v", taken)
	}
	if got := placeOf(m, errorAt(hashed, 1, 22)); got != "src/pay.js:3:5 pay" {
		t.Errorf("after: %s", got)
	}
	if taken := take(t, maps, usual, build); taken.Scripts != 1 || taken.Known != 1 {
		t.Errorf("again: %+v", taken)
	}
}

func TestWhichMapFits(t *testing.T) {
	const id, otherID = "85314830-023f-4cf1-a267-535f4e37bb17", "85314830-023f-4cf1-a267-535f4e37bb18"
	type one struct {
		script  string
		line    int // of the error, and so what tells the builds apart
		release string
		debugID string
	}
	withHash, without := "assets/app-Cz0uq0r6.js", "app.js"
	for name, c := range map[string]struct {
		taken                     []one
		address, release, debugID string
		want                      string
	}{
		"a hash": {[]one{{withHash, 3, "", ""}}, hashed, "", "", "3"},
		"a hash, in the build of another release": {[]one{{withHash, 3, "1", ""}}, hashed, "2", "", "3"},
		"a hash, on a server for files":           {[]one{{withHash, 3, "", ""}}, "https://cdn.example.com/x/app-Cz0uq0r6.js", "", "", "3"},
		"a hash, the same in two builds":          {[]one{{withHash, 3, "1", ""}, {withHash, 3, "2", ""}}, hashed, "", "", "3"},
		"a hash, but two scripts have it":         {[]one{{withHash, 3, "", ""}, {withHash, 4, "", ""}}, hashed, "", "", "unsure"},
		"two scripts with a hash, and a release":  {[]one{{withHash, 3, "1", ""}, {withHash, 4, "2", ""}}, hashed, "1", "", "3"},
		"another hash":                            {[]one{{withHash, 3, "1", ""}}, "https://shop.example.com/build/assets/app-Xz0uq0r6.js", "1", "", "none"},
		"no hash and no release":                  {[]one{{without, 3, "", ""}}, plainJS, "", "", "unsure"},
		"only the page has a release":             {[]one{{without, 3, "", ""}}, plainJS, "1", "", "unsure"},
		"only the map has a release":              {[]one{{without, 3, "1", ""}}, plainJS, "", "", "unsure"},
		"the same release":                        {[]one{{without, 3, "1", ""}, {without, 4, "2", ""}}, plainJS, "1", "", "3"},
		"another release":                         {[]one{{without, 3, "1", ""}}, plainJS, "2", "", "unsure"},
		"two builds of one release":               {[]one{{without, 3, "1", ""}, {without, 4, "1", ""}}, plainJS, "1", "", "unsure"},
		"the same release, in another folder":     {[]one{{without, 3, "1", ""}}, "https://shop.example.com/legacy/app.js", "1", "", "unsure"},
		"a debug id":                              {[]one{{without, 3, "", id}, {without, 4, "", otherID}}, plainJS, "", id, "3"},
		"another debug id":                        {[]one{{without, 3, "1", id}}, plainJS, "1", otherID, "unsure"},
		"another debug id, and a hash":            {[]one{{withHash, 3, "1", id}}, hashed, "1", otherID, "unsure"},
		"a debug id that only the browser has":    {[]one{{withHash, 3, "", ""}}, hashed, "", id, "3"},
		"an address that is written otherwise":    {[]one{{"my app/app.js", 3, "1", ""}}, "https://shop.example.com/build/my%20app/app.js", "1", "", "3"},
		"the same release, on another host":       {[]one{{without, 3, "1", ""}}, "https://ads.example.net/build/app.js", "1", "", "unsure"},
		"the same release, in an extension":       {[]one{{without, 3, "1", ""}}, "chrome-extension://abcdef/build/app.js", "1", "", "unsure"},
		"the same release, nearer to the root":    {[]one{{"admin/main.js", 3, "1", ""}}, "https://shop.example.com/main.js", "1", "", "unsure"},
		"the same release, below another folder":  {[]one{{without, 3, "1", ""}}, "https://shop.example.com/v1/build/app.js", "1", "", "unsure"},
		"no script":                               {[]one{{without, 3, "1", ""}}, "https://shop.example.com/checkout", "1", "", "https://shop.example.com/checkout:1:22 t"},
		"a path out of the folder":                {[]one{{without, 3, "1", ""}}, "https://shop.example.com/../../etc/passwd.js", "1", "", "none"},
	} {
		maps, top := t.TempDir(), t.TempDir()
		for i, b := range c.taken {
			more := map[string]any{}
			if b.debugID != "" {
				more["debugId"] = b.debugID
			}
			folder := put(t, filepath.Join(top, fmt.Sprint(i), "public", "build"), map[string]string{
				b.script: smallScript + strings.Repeat(" ", b.line), b.script + ".map": smallMap(b.line, more)})
			s := usual
			s.Release = b.release
			take(t, maps, s, folder)
		}
		want := c.want
		if len(want) == 1 {
			want = "src/pay.js:" + want + ":5 pay"
		}
		e := errorAt(c.address, 1, 22)
		e.App.Release, e.Errors[0].Frames[0].DebugID = c.release, debugID(c.debugID)
		if got := placeOf(newMaps(t, maps), e); got != want {
			t.Errorf("%s: got %s, want %s", name, got, want)
		}
	}
}

// The script that the browser ran can be another one than the map is for, whatever its name says.
func TestPlaceThatTheScriptDoesNotHave(t *testing.T) {
	maps := t.TempDir()
	take(t, maps, usual, builtAs(t, "assets/app-Cz0uq0r6.js", 3))
	for _, c := range []struct {
		line, column int
		want         string
	}{{1, 22, "src/pay.js:3:5 pay"}, {1, 1000, "outside"}, {2, 1, "outside"}, {0, 0, "outside"}, {1, 0, "outside"}, {1, 1, "src/pay.js:2:8 "}, {1, 21, "src/pay.js:2:17 pay"}} {
		if got := placeOf(newMaps(t, maps), errorAt(hashed, c.line, c.column)); got != c.want {
			t.Errorf("%d:%d: got %s, want %s", c.line, c.column, got, c.want)
		}
	}
}

func TestWhatAnErrorGets(t *testing.T) {
	maps := t.TempDir()
	library := smallMap(3, map[string]any{"sources": []string{"../node_modules/table/index.js"}})
	nowhere := smallMap(3, map[string]any{"mappings": "A"})
	take(t, maps, usual, put(t, t.TempDir(), map[string]string{
		"app-Cz0uq0r6.js": smallScript, "app-Cz0uq0r6.js.map": smallMap(3, nil),
		"vendor-Dz0uq0r6.js": smallScript, "vendor-Dz0uq0r6.js.map": library,
		"run-Ez0uq0r6.js": smallScript, "run-Ez0uq0r6.js.map": nowhere}))
	frame := func(name string) event.Frame {
		return event.Frame{File: "https://shop.example.com/" + name, Line: 1, Column: 22, Function: "t", InApp: true}
	}
	e := event.Event{Errors: []event.Error{
		{Frames: []event.Frame{frame("vendor-Dz0uq0r6.js"), frame("run-Ez0uq0r6.js"), frame("app-Cz0uq0r6.js"), frame("app-Cz0uq0r6.js"), frame("other.js")}},
		{Frames: []event.Frame{frame("app-Cz0uq0r6.js")}, Cause: true}}}
	newMaps(t, maps).Apply(&e)
	code := "// more\nexport function pay() {\n    throw Error('no');\n}"
	own := event.Frame{File: "src/pay.js", Line: 3, Column: 5, Function: "pay", InApp: true}
	ownWithCode := own
	ownWithCode.Code, ownWithCode.CodeFrom = code, 1
	made, other := frame("run-Ez0uq0r6.js"), frame("other.js")
	made.NoMap, made.InApp, other.NoMap = event.MapHasNoPlace, false, event.NoMapThere
	want := []event.Frame{{File: "node_modules/table/index.js", Line: 3, Column: 5, Function: "pay"}, made, ownWithCode, own, other}
	if got := e.Errors[0].Frames; !slices.Equal(got, want) {
		t.Errorf("got  %+v\nwant %+v", got, want)
	}
	if got := e.Errors[1].Frames; !slices.Equal(got, []event.Frame{ownWithCode}) {
		t.Errorf("the cause: %+v", got)
	}
}

func TestLinesAroundAPlace(t *testing.T) {
	long := strings.Repeat("a", 300) + "HERE" + strings.Repeat("b", 300)
	for _, c := range []struct {
		name, source string
		line, column int
		want         string
		first        int
	}{
		{"in the middle", "1\n2\n3\n4\n5\n6\n7\n8\n9\n10\n", 5, 0, "2\n3\n4\n5\n6\n7\n8", 2},
		{"at the beginning", "1\n2\n3\n4\n5\n6", 1, 0, "1\n2\n3\n4", 1},
		{"at the end", "1\n2\n3\n4\n5\n6", 6, 0, "3\n4\n5\n6", 3},
		{"past the end", "1\n2\n", 9, 0, "", 0},
		{"a long line", "x\n" + long, 2, 300, "x\n" + long[301-maxWidth/2:301+maxWidth/2], 1},
		{"what cannot be seen", "a\tb\x1b[31m\u202e\r\nc", 1, 0, "a\tb\ufffd[31m\ufffd\nc", 1},
	} {
		m := &sourceMap{sources: []source{{name: "a.js", content: c.source}}}
		data, err := makeForm(m, "")
		if err != nil {
			t.Fatal(err)
		}
		f, err := openForm(strings.NewReader(string(data)), int64(len(data)))
		if err != nil {
			t.Fatal(err)
		}
		got, first, err := f.code(original{line: c.line, column: c.column + 1})
		if err != nil || got != c.want || first != c.first {
			t.Errorf("%s: got %q from %d, %v, want %q from %d", c.name, got, first, err, c.want, c.first)
		}
	}
}

// Ten builds on one day: the disk has the newest ones, as many as there is room for.
func TestOldBuildsMakeRoom(t *testing.T) {
	maps := t.TempDir()
	size := take(t, t.TempDir(), usual, withoutSource(t, 12)).Size
	s := usual
	s.MaxSize = 3*size + size/2
	for i := 10; i < 20; i++ {
		s.Release = fmt.Sprint(i)
		taken := take(t, maps, s, withoutSource(t, i))
		if want := min(i-9, 3); countForms(t, maps) != want || taken.Older != max(0, min(i-12, 1)) || taken.NoRoom != (i > 12) {
			t.Fatalf("build %d: %d files, %+v", i, countForms(t, maps), taken)
		}
	}
	m := newMaps(t, maps)
	for release, want := range map[string]string{"19": "src/pay.js:19:5 pay", "17": "src/pay.js:17:5 pay", "16": "unsure"} {
		e := errorAt(plainJS, 1, 22)
		e.App.Release = release
		if got := placeOf(m, e); got != want {
			t.Errorf("release %s: %s", release, got)
		}
	}

	// One that needs more than the limit alone is refused, and the one from before stays.
	s.MaxSize = size / 2
	if _, err := Take(maps, []string{withoutSource(t, 30)}, s); err == nil || !strings.Contains(err.Error(), "limit") {
		t.Errorf("too large: %v", err)
	}
	if got := countForms(t, maps); got != 3 {
		t.Errorf("%d files after that", got)
	}
}

func countForms(t *testing.T, folder string) int {
	t.Helper()
	forms, err := filepath.Glob(filepath.Join(folder, "*"+formEnd+"*"))
	if err != nil {
		t.Fatal(err)
	}
	return len(forms)
}

func TestManyScriptsPushOutOldBuilds(t *testing.T) {
	var all index
	for range 5 {
		all.Builds = append(all.Builds, build{Keep: 1 << 40, Scripts: make([]scriptFile, maxFiles/3)})
	}
	if left, noRoom := all.limited(time.Now(), 1<<40, func(string) int64 { return 1 }); len(left.Builds) != 3 || !noRoom {
		t.Errorf("%d builds, %v", len(left.Builds), noRoom)
	}
}

// The age counts from when a newer build came: until then people use it.
func TestAgeOfBuilds(t *testing.T) {
	maps, now := t.TempDir(), time.Now()
	s := usual
	s.Keep = 24 * time.Hour
	for i := 10; i < 13; i++ {
		take(t, maps, s, builtAs(t, "app.js", i))
	}
	setTaken := func(ago ...time.Duration) {
		t.Helper()
		all, err := readIndex(maps)
		if err != nil || len(all.Builds) != len(ago) {
			t.Fatal(len(all.Builds), err)
		}
		for i := range ago {
			all.Builds[i].Taken = now.Add(-ago[i]).Unix()
		}
		if err := all.write(maps); err != nil {
			t.Fatal(err)
		}
	}
	const day = 24 * time.Hour
	for _, c := range []struct {
		ago  []time.Duration
		left int
	}{
		{[]time.Duration{90 * day, 80 * day, time.Hour}, 2}, // the second was in use until an hour ago
		{[]time.Duration{80 * day, 2 * day}, 1},
		{[]time.Duration{900 * day}, 1},
	} {
		setTaken(c.ago...)
		if err := deleteOld(maps, now); err != nil {
			t.Fatal(err)
		}
		if got := countForms(t, maps); got != c.left {
			t.Errorf("%v: %d files, want %d", c.ago, got, c.left)
		}
	}
	if err := deleteOld(filepath.Join(maps, "none"), now); err != nil {
		t.Errorf("without a folder: %v", err)
	}
}

func TestFullDisk(t *testing.T) {
	maps, build := t.TempDir(), builtAs(t, "app.js", 3)
	s := usual
	s.Reserve, s.Delete = 1<<60, true
	if _, err := Take(maps, []string{build}, s); err == nil || !strings.Contains(err.Error(), "almost full") {
		t.Errorf("got %v", err)
	}
	if countForms(t, maps) != 0 {
		t.Error("something was written")
	}
	if _, err := os.Stat(filepath.Join(build, "app.js.map")); err != nil {
		t.Errorf("the map of the build: %v", err)
	}
}

func TestMapsOfTheBuildAreDeleted(t *testing.T) {
	maps := t.TempDir()
	build := put(t, builtAs(t, "app-Cz0uq0r6.js", 3), map[string]string{
		"app-Az0uq0r6.css": "a{}", "app-Az0uq0r6.css.map": `{"version":3,"sources":[],"mappings":""}`, "broken-Bz0uq0r6.js": "x", "broken-Bz0uq0r6.js.map": "{",
		"plain.js": "x", "node_modules/a/a.js.map": "{}", ".git/a.js.map": "{}"})
	s := usual
	s.Delete = true
	taken := take(t, maps, s, build)
	if taken.Scripts != 1 || taken.Deleted != 2 || taken.Left != 1 || len(taken.Skipped) != 1 || !slices.Equal(taken.Without, []string{"plain.js"}) {
		t.Errorf("got %+v", taken)
	}
	left, err := filepath.Glob(filepath.Join(build, "*.map"))
	if err != nil || len(left) != 1 {
		t.Errorf("left: %v %v", left, err)
	}
	for _, name := range []string{"node_modules/a/a.js.map", ".git/a.js.map"} {
		if _, err := os.Stat(filepath.Join(build, name)); err != nil {
			t.Error(err)
		}
	}
	// The same build once more, such as in a deploy that is repeated: its maps are known, and it is the newest again.
	taken = take(t, maps, s, builtAs(t, "app-Dz0uq0r6.js", 4))
	if taken = take(t, maps, s, build); taken.Scripts != 1 || taken.Known != 1 {
		t.Errorf("again: %+v", taken)
	}
	if got := placeOf(newMaps(t, maps), errorAt("https://shop.example.com/app-Cz0uq0r6.js", 1, 22)); got != "src/pay.js:3:5 pay" {
		t.Error(got)
	}
}

// The folder is the whole project by mistake. It has maps of other kinds, and what lensd keeps.
func TestOnlySourceMapsAreDeleted(t *testing.T) {
	const aMap = `{"version":3,"sections":[]}`
	project := put(t, t.TempDir(), map[string]string{"public/build/app-Cz0uq0r6.js": smallScript, "public/build/app-Cz0uq0r6.js.map": smallMap(3, nil),
		"a.mjs.map": ")]}'\n" + aMap, "a.cjs.map": aMap, "a.css.map": aMap,
		"world.map": aMap, "level.js.map": `{"version":3,"tiles":[]}`, "text.js.map": "north", "list.js.map": "[" + aMap + "]", "two.js.map": aMap + aMap,
		"storage/lens.sqlite.maps/old.js.map": aMap})
	s := usual
	s.Delete = true
	maps := filepath.Join(project, "storage/lens.sqlite.maps")
	if taken := take(t, maps, s, project); taken.Deleted != 4 || taken.Left != 5 {
		t.Errorf("got %+v", taken)
	}
	for name, want := range map[string]bool{"public/build/app-Cz0uq0r6.js.map": false, "a.mjs.map": false, "a.cjs.map": false, "a.css.map": false,
		"world.map": true, "level.js.map": true, "text.js.map": true, "list.js.map": true, "two.js.map": true} {
		if _, err := os.Stat(filepath.Join(project, name)); (err == nil) != want {
			t.Errorf("%s: %v", name, err)
		}
	}
	if got := placeOf(newMaps(t, maps), errorAt("https://shop.example.com/build/app-Cz0uq0r6.js", 1, 22)); got != "src/pay.js:3:5 pay" {
		t.Error(got)
	}
	if _, err := Take(maps, []string{maps}, s); !errors.Is(err, ErrNone) {
		t.Errorf("the folder of the maps itself: %v", err)
	}
}

// A folder of the build becomes a link while the command runs.
func TestDeletingFollowsNoLinkOutOfTheBuild(t *testing.T) {
	outside := put(t, t.TempDir(), map[string]string{"a.js.map": smallMap(3, nil)})
	build := put(t, t.TempDir(), map[string]string{"js/a.js.map": smallMap(3, nil)})
	root, err := os.OpenRoot(build)
	if err != nil {
		t.Fatal(err)
	}
	defer root.Close()
	found := mapFile{root, "js/a.js.map"}
	if !isMap(found) {
		t.Fatal("it is a map")
	}
	if err := errors.Join(os.RemoveAll(filepath.Join(build, "js")), os.Symlink(outside, filepath.Join(build, "js"))); err != nil {
		t.Fatal(err)
	}
	if isMap(found) {
		t.Error("it was read through the link")
	}
	if err := found.remove(); err == nil {
		t.Error("it was deleted through the link")
	}
}

// Only a comment was changed between two releases: the script is the same, and the lines of its source are not.
func TestSameScriptWithTwoMaps(t *testing.T) {
	for _, script := range []string{"assets/app-Cz0uq0r6.js", "app.js"} {
		maps, folders := t.TempDir(), map[string]string{}
		s := usual
		s.Delete = true
		for release, line := range map[string]int{"1": 23, "2": 26} {
			folders[release] = put(t, filepath.Join(t.TempDir(), "public", "build"), map[string]string{script: smallScript, script + ".map": smallMap(line, nil)})
		}
		lineIn := func(release string) string {
			e := errorAt("https://shop.example.com/build/"+script, 1, 22)
			e.App.Release = release
			return placeOf(newMaps(t, maps), e)
		}
		for _, release := range []string{"1", "2", "1"} { // the last is deployed once more, without its .map files
			s.Release = release
			take(t, maps, s, folders[release])
			if got := lineIn("1"); got != "src/pay.js:23:5 pay" {
				t.Errorf("%s, release 1 after %s was taken: got %s", script, release, got)
			}
		}
		if got := lineIn("2"); got != "src/pay.js:26:5 pay" {
			t.Errorf("%s, release 2: got %s", script, got)
		}
	}
}

// What is in a folder of a build must not lead out of it.
func TestLinksAreNotFollowed(t *testing.T) {
	outside := put(t, t.TempDir(), map[string]string{"app-Cz0uq0r6.js": smallScript, "app-Cz0uq0r6.js.map": smallMap(3, nil)})
	build := put(t, t.TempDir(), map[string]string{"app-Dz0uq0r6.js": smallScript})
	for from, to := range map[string]string{"app-Dz0uq0r6.js.map": "app-Cz0uq0r6.js.map", "folder": ".", "b.js": "app-Cz0uq0r6.js"} {
		if err := os.Symlink(filepath.Join(outside, to), filepath.Join(build, from)); err != nil {
			t.Fatal(err)
		}
	}
	if err := syscall.Mkfifo(filepath.Join(build, "c.js"), 0o600); err != nil { // reading it would never end
		t.Fatal(err)
	}
	if taken, err := Take(t.TempDir(), []string{build}, usual); !errors.Is(err, ErrNone) || !slices.Equal(taken.Without, []string{"app-Dz0uq0r6.js"}) {
		t.Errorf("got %+v %v", taken, err)
	}
}

func TestTooLargeMapsAreLeftOut(t *testing.T) {
	build := builtAs(t, "app-Cz0uq0r6.js", 3)
	put(t, build, map[string]string{"large-Dz0uq0r6.js": "x", "large-Dz0uq0r6.js.map": "x"})
	if err := os.Truncate(filepath.Join(build, "large-Dz0uq0r6.js.map"), maxMap+1); err != nil {
		t.Fatal(err)
	}
	if taken := take(t, t.TempDir(), usual, build); taken.Scripts != 1 || len(taken.Skipped) != 1 || !strings.Contains(taken.Skipped[0], "too large") {
		t.Errorf("got %+v", taken)
	}
}

func TestManifestKnowsAHashThatIsAWord(t *testing.T) {
	files := map[string]string{"assets/app-SaveItem.js": smallScript, "assets/app-SaveItem.js.map": smallMap(3, nil)}
	maps := t.TempDir()
	if taken := take(t, maps, usual, put(t, t.TempDir(), files)); len(taken.Unsure) != 1 {
		t.Errorf("without: %+v", taken)
	}
	files["manifest.json"] = `{"resources/js/app.js":{"file":"assets/app-SaveItem.js","name":"app"}}`
	if taken := take(t, maps, usual, put(t, t.TempDir(), files)); len(taken.Unsure) != 0 {
		t.Errorf("with: %+v", taken)
	}
	if got := placeOf(newMaps(t, maps), errorAt("https://shop.example.com/build/assets/app-SaveItem.js", 1, 22)); got != "src/pay.js:3:5 pay" {
		t.Error(got)
	}
}

// A damaged index costs the old maps, and a damaged map its errors. Neither stops anything.
func TestDamagedFiles(t *testing.T) {
	maps, build := t.TempDir(), builtAs(t, "app-Cz0uq0r6.js", 3)
	take(t, maps, usual, build)
	forms, err := filepath.Glob(filepath.Join(maps, "*"+formEnd))
	if err != nil || len(forms) != 1 {
		t.Fatal(forms, err)
	}
	put(t, maps, map[string]string{filepath.Base(forms[0]): "lensmap1"})
	if got := placeOf(newMaps(t, maps), errorAt(hashed, 1, 22)); got != "unreadable" {
		t.Error(got)
	}
	put(t, maps, map[string]string{indexName: "{"})
	if got := placeOf(newMaps(t, maps), errorAt(hashed, 1, 22)); got != "none" {
		t.Error(got)
	}
	take(t, maps, usual, build)
	if got := placeOf(newMaps(t, maps), errorAt(hashed, 1, 22)); got != "src/pay.js:3:5 pay" {
		t.Error(got)
	}
}

// Errors come while builds are taken and old ones are deleted. Each shows its own line or the place in the script, and
// never another line. A build that was taken is there without a pause, until there is no more room for it.
func TestErrorsWhileBuildsAreTaken(t *testing.T) {
	const builds = 30
	for name, room := range map[string]int64{"with room for all": 1000, "with room for three": 3} {
		t.Run(name, func(t *testing.T) {
			maps := t.TempDir()
			m := newMaps(t, maps)
			s := usual
			s.MaxSize = room * take(t, t.TempDir(), usual, withoutSource(t, builds)).Size
			ask := func(build int) string {
				e := errorAt(plainJS, 1, 22)
				e.App.Release = fmt.Sprint(build)
				return placeOf(m, e)
			}
			var newest atomic.Int64
			done := make(chan struct{})
			var asking sync.WaitGroup
			for range 4 {
				asking.Go(func() {
					for i := 1; ; i++ {
						select {
						case <-done:
							return
						default:
						}
						build := i%builds + 1
						taken := int(newest.Load()) >= build
						switch got := ask(build); got {
						case fmt.Sprintf("src/pay.js:%d:5 pay", build+1):
						case "none", "unsure", "unreadable":
							if taken && room > builds {
								t.Errorf("build %d was taken: got %s", build, got)
							}
						default:
							t.Errorf("build %d: got %s", build, got)
						}
					}
				})
			}
			for i := 1; i <= builds; i++ {
				s.Release = fmt.Sprint(i)
				take(t, maps, s, withoutSource(t, i+1))
				newest.Store(int64(i))
			}
			close(done)
			asking.Wait()
			if got := ask(builds); got != fmt.Sprintf("src/pay.js:%d:5 pay", builds+1) {
				t.Errorf("after all: %s", got)
			}
		})
	}
}
