package main

import (
	"fmt"
	"log/slog"
	"math/rand/v2"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
	"lensd/internal/issue"
	"lensd/internal/sourcemap"
)

// mapsCommandOf is "lensd maps" for the lensd of a place.
func mapsCommandOf(p place, words ...string) *exec.Cmd {
	command := exec.Command(os.Args[0], append([]string{"maps", "-db", p.database, "-reserve-mb", "0"}, words...)...)
	command.Env = append(os.Environ(), actAsLensd+"=1")
	return command
}

func lensdMaps(t *testing.T, p place, words ...string) string {
	t.Helper()
	out, err := mapsCommandOf(p, words...).CombinedOutput()
	if err != nil {
		t.Fatalf("%v\n%s", err, out)
	}
	return string(out)
}

// smallBuild is a script that throws in column 21, and its map: that is line 2 of src/pay.js, in pay, or a later line
// when the source begins with more.
func smallBuild(t *testing.T, folder, script, more string) {
	t.Helper()
	line := 1 + strings.Count(more, "\n")
	for name, text := range map[string]string{
		script: `function t(){if(1){};throw Error("no")}t();//` + strings.ReplaceAll(more, "\n", "-"),
		// 9:0 is pay in line 1, 21:0 is throw in line 2.
		script + ".map": fmt.Sprintf(`{"version":3,"sources":["../../src/pay.js"],"sourcesContent":[%q],"names":["pay"],"mappings":"SA%sAA,YACI"}`,
			more+"function pay() {\n    throw Error('no');\n}\n", vlqDigit(line-1)),
	} {
		path := filepath.Join(folder, script)
		if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(filepath.Join(filepath.Dir(path), filepath.Base(name)), []byte(text), 0o600); err != nil {
			t.Fatal(err)
		}
	}
}

// vlqDigit writes a number from 0 to 15 as a map does.
func vlqDigit(n int) string { return string("ACEGIKMOQSUWYace"[n]) }

// thrownAt is what Sentry's SDK sends for an error at the place of smallBuild.
func thrownAt(id, script, release string) string {
	return fmt.Sprintf(`{"event_id":"%s","sdk":{"name":"sentry.javascript.browser","version":"11"}}
{"type":"event"}
{"event_id":"%s","release":%q,"exception":{"values":[{"type":"Error","value":"no","stacktrace":{"frames":[{"filename":"https://shop.example.com/build/%s","function":"t","lineno":1,"colno":22,"in_app":true}]}}]}}
`, id, id, release, script)
}

// The same error in two builds is one issue, with the place of the newest. Before there were maps it was another one.
func TestMapsWhileLensdRuns(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	folder := filepath.Join(t.TempDir(), "public", "build")
	smallBuild(t, folder, "assets/app-Czouq0r6.js", "")
	if out, err := mapsCommandOf(p, folder).CombinedOutput(); err == nil || !strings.Contains(string(out), "start lensd once") {
		t.Errorf("without a database: %v %s", err, out)
	}
	b := startForBrowsers(t, p)
	send := func(n int, script string) {
		t.Helper()
		if got := b.post(t, thrownAt(newID(0, n), script, "")); got != 200 {
			t.Fatalf("status %d\n%s", got, b.log)
		}
	}
	send(1, "assets/app-Czouq0r6.js")
	if out := lensdMaps(t, p, "-delete", folder); !strings.Contains(out, "Took the maps of 1 script") || !strings.Contains(out, "Deleted 1 .map files") {
		t.Errorf("it said: %s", out)
	}
	send(2, "assets/app-Czouq0r6.js")
	smallBuild(t, folder, "assets/app-Dzouq0r6.js", "// more\n")
	if out := lensdMaps(t, p, "-delete", folder); !strings.Contains(out, "Took the maps of 2 scripts") || !strings.Contains(out, "1 of them were there already") {
		t.Errorf("it said: %s", out)
	}
	send(3, "assets/app-Dzouq0r6.js")
	b.waitFor(t, status{Stored: 3})
	if strings.Contains(b.log.String(), "level=ERROR") {
		t.Error(b.log)
	}
	b.stop(t)

	store, err := db.Open(p.database)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	list, err := issue.New(store, nil).List(t.Context(), issue.Open, issue.Position{}, 10)
	if err != nil {
		t.Fatal(err)
	}
	got := map[string]int64{}
	for _, one := range list {
		got[one.Place] = one.Count
	}
	if len(got) != 2 || got["src/pay.js:3"] != 2 || got["https://shop.example.com/build/assets/app-Czouq0r6.js:1"] != 1 {
		t.Errorf("the issues: %v", got)
	}
}

func TestMapsCommandSaysWhatIsWrong(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	start(t, p).waitForLog(t, "lensd started")
	empty, build := t.TempDir(), t.TempDir()
	smallBuild(t, build, "app-Czouq0r6.js", "")
	for name, c := range map[string]struct {
		words []string
		want  string
	}{
		"no folder":       {nil, "say where the build is"},
		"a wrong folder":  {[]string{filepath.Join(empty, "none")}, "no such file"},
		"no maps":         {[]string{empty}, "sourcemap: 'hidden'"},
		"a wrong limit":   {[]string{"-max-mb", "0", empty}, "must be more than 0"},
		"an old build":    {[]string{"-keep", "-1h", empty}, "must be more than 0"},
		"a full disk":     {[]string{"-reserve-mb", "1000000000", build}, "almost full"},
		"a flag too late": {[]string{empty, "-delete"}, "-delete"},
	} {
		out, err := mapsCommandOf(p, c.words...).CombinedOutput()
		if err == nil || !strings.Contains(string(out), c.want) {
			t.Errorf("%s: %v %s", name, err, out)
		}
	}
}

// The command is killed while it writes. After that the builds from before are there as a whole, the new one is there as
// a whole or not at all, and the next run takes everything, also when it was killed while it deleted .map files.
func TestMapsKilledAtAnyMoment(t *testing.T) {
	t.Parallel()
	const scripts, wantHalfWay, mostRounds = 30, 10, 200
	p := newPlace(t)
	start(t, p).waitForLog(t, "lensd started")
	first := t.TempDir()
	smallBuild(t, first, "app-Czouq0r6.js", "")
	lensdMaps(t, p, first)
	maps := sourcemap.New(sourcemap.Beside(p.database), slog.New(slog.NewTextHandler(t.Output(), nil)))
	mapped := func(script string) bool {
		e := event.Event{Errors: []event.Error{{Frames: []event.Frame{{File: "https://shop.example.com/" + script, Line: 1, Column: 22}}}}}
		maps.Apply(&e)
		f := e.Errors[0].Frames[0]
		if f.NoMap == "" && (f.File != "src/pay.js" || f.Function != "pay") || f.NoMap == event.MapNotReadable {
			t.Errorf("%s: got %+v", script, f)
		}
		return f.NoMap == ""
	}

	halfWay, rounds := 0, 0
	for ; halfWay < wantHalfWay && rounds < mostRounds; rounds++ {
		build := t.TempDir()
		name := func(i int) string { return fmt.Sprintf("app-Dz%dq%dr6.js", 10+rounds%90, 10+i) }
		for i := range scripts {
			smallBuild(t, build, name(i), strings.Repeat("//\n", 1+rounds/90)+"// "+fmt.Sprint(rounds)+"\n")
		}
		before := filesIn(t, sourcemap.Beside(p.database))
		command := mapsCommandOf(p, "-delete", build)
		if err := command.Start(); err != nil {
			t.Fatal(err)
		}
		ended := make(chan struct{})
		go func() { _ = command.Wait(); close(ended) }()
		// Half of the kills come just after the first file, the others when .map files are being deleted.
		for waiting := true; waiting; {
			select {
			case <-ended:
				waiting = false
			default:
				waiting = filesIn(t, sourcemap.Beside(p.database)) == before
				if rounds%2 == 1 {
					waiting = filesIn(t, build) == 2*scripts
				}
			}
		}
		time.Sleep(time.Duration(rand.IntN(2000)) * time.Microsecond)
		_ = command.Process.Kill()
		<-ended
		if left := filesIn(t, build); command.ProcessState.Success() {
			if left != scripts {
				t.Fatalf("%d files are left of the build", left)
			}
		} else {
			halfWay++
		}

		there := 0
		for i := range scripts {
			if mapped(name(i)) {
				there++
			}
		}
		if there != 0 && there != scripts {
			t.Fatalf("round %d: %d of %d scripts have a map", rounds, there, scripts)
		}
		if !mapped("app-Czouq0r6.js") {
			t.Fatalf("round %d: the build from before is lost", rounds)
		}
		if out := lensdMaps(t, p, "-delete", build); !strings.Contains(out, fmt.Sprintf("Took the maps of %d scripts", scripts)) {
			t.Fatalf("round %d: then it said %s", rounds, out)
		}
		if left := filesIn(t, build); left != scripts {
			t.Fatalf("round %d: %d files are left of the build", rounds, left)
		}
	}
	t.Logf("%d kills, %d of them half-way", rounds, halfWay)
	if halfWay < wantHalfWay {
		t.Error("too few kills came while maps were taken, so this proves little")
	}
	if unfinished, err := filepath.Glob(filepath.Join(sourcemap.Beside(p.database), "*.part")); err != nil || len(unfinished) != 0 {
		t.Errorf("left: %v %v", unfinished, err)
	}
}

func filesIn(t *testing.T, folder string) int {
	t.Helper()
	entries, err := os.ReadDir(folder)
	if err != nil {
		t.Fatal(err)
	}
	return len(entries)
}
