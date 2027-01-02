package mcp

import (
	"context"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"testing"
	"time"

	"lensd/internal/event"
	"lensd/internal/repo"
)

// repository is a real one of Git, without the settings of whoever runs this.
type repository struct {
	t      *testing.T
	folder string
	day    int
}

func newRepository(t *testing.T) *repository {
	t.Helper()
	r := &repository{t: t, folder: t.TempDir()}
	r.git("init", "--quiet", "-b", "main")
	return r
}

func withoutSettings(c *exec.Cmd, folder string, more ...string) *exec.Cmd {
	c.Dir = folder
	c.Env = append([]string{"PATH=" + os.Getenv("PATH"), "HOME=" + folder, "GIT_CONFIG_GLOBAL=/dev/null", "GIT_CONFIG_SYSTEM=/dev/null", "TZ=UTC"}, more...)
	return c
}

func (r *repository) git(words ...string) string {
	r.t.Helper()
	r.day++ // each commit is a day after the one before
	date := fmt.Sprintf("2027-01-%02dT10:00:00+0000", r.day)
	out, err := withoutSettings(exec.Command("git", words...), r.folder, "GIT_AUTHOR_DATE="+date, "GIT_COMMITTER_DATE="+date).CombinedOutput()
	if err != nil {
		r.t.Fatalf("git %v: %v\n%s", words, err, out)
	}
	return strings.TrimSpace(string(out))
}

func (r *repository) write(file, text string) {
	r.t.Helper()
	path := filepath.Join(r.folder, file)
	if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
		r.t.Fatal(err)
	}
	if err := os.WriteFile(path, []byte(text), 0o600); err != nil {
		r.t.Fatal(err)
	}
}

func (r *repository) commit(author, message string) (hash string) {
	r.t.Helper()
	r.git("add", "--all")
	r.git("-c", "user.name="+author, "-c", "user.email=x@example.com", "commit", "--quiet", "--message", message)
	return r.git("rev-parse", "HEAD")
}

// shop is a file whose line 6 is what the test is about.
func shop(line string) string {
	return "<?php\n\nclass Order\n{\n    public function price(int $total, int $count): int {\n        " + line + "\n    }\n\n    public function name(): string {\n        return 'the name of an order';\n    }\n}\n"
}

const (
	guarded = "return $count === 0 ? 0 : intdiv($total, $count);"
	broken  = "return intdiv($total, $count);"
)

var someTime = time.Date(2027, 2, 1, 12, 0, 0, 0, time.UTC)

// began is a Lens with one issue, whose newest error has these places. good is what ran before.
func began(good, bad event.App, frames ...event.Frame) Lens {
	var lens Lens
	lens.Issue = func(context.Context, int64, int64) (IssueDetail, error) {
		return IssueDetail{Issue: Issue{ID: 1, Class: "DivisionByZeroError", FirstSeen: someTime}, Number: 1, Kept: 1,
			This: Failure{In: event.Event{Kind: event.Request, App: bad, Errors: []event.Error{{Class: "DivisionByZeroError", Frames: frames}}}}}, nil
	}
	lens.Began = func(context.Context, int64) (*Beginning, error) { return &Beginning{App: bad, At: someTime}, nil }
	lens.Around = func(context.Context, event.App, time.Time) (Around, error) {
		around := Around{This: &Stretch{App: bad, From: someTime.Add(-time.Hour), To: someTime}}
		if hasVersion(good) {
			around.Before = []Stretch{{App: good, From: someTime.Add(-50 * time.Hour), To: someTime.Add(-time.Hour)}}
		}
		return around, nil
	}
	return lens
}

func commandsIn(answer string) (list []string) {
	for line := range strings.SplitSeq(answer, "\n") {
		if command, ok := strings.CutPrefix(line, string(commandStart)); ok {
			list = append(list, command)
		}
	}
	return list
}

// run does what an assistant would: each command as it is, in the folder of the application. It returns what each of them
// printed, by what it begins with.
func run(t *testing.T, folder, answer string) map[string]string {
	t.Helper()
	printed := map[string]string{}
	for _, command := range commandsIn(answer) {
		out, err := withoutSettings(exec.Command("sh", "-c", command), folder).CombinedOutput()
		if err != nil {
			t.Errorf("%s: %v\n%s", command, err, out)
		}
		kind := regexp.MustCompile(`^(git log -n|git [\w-]+|printf)`).FindString(command)
		if strings.Contains(command, "lock.json") {
			kind = "locks"
		}
		printed[kind] += string(out)
	}
	return printed
}

func TestCommandsFindTheCulprit(t *testing.T) {
	type found struct {
		good, bad, folder string
		file              string
		line              int
		want              map[string][]string // by command; with ! in front it must not be there
	}
	const file = "app/Order.php"
	edit := func(r *repository, folder string) found {
		r.write(folder+file, shop(guarded))
		r.write(folder+"composer.lock", "{\n    \"name\": \"acme/money\",\n    \"version\": \"1.0.0\",\n    \"x\": 1\n}\n")
		r.write("elsewhere.txt", "1")
		r.commit("Ann", "the shop")
		good := r.commit2("Dan", "before the error")
		r.write(folder+file, shop(broken))
		r.write(folder+"composer.lock", "{\n    \"name\": \"acme/money\",\n    \"version\": \"2.0.0\",\n    \"x\": 1\n}\n")
		culprit := r.commit("Bob", "a shorter price")
		date := r.git("show", "--no-patch", "--format=%ad", "--date=iso", culprit)
		bad := r.commit2("Carl", "something else")
		r.write(folder+file, "<?php\n// all of it is new\n")
		r.commit("Eve", "after the deploy")
		return found{good, bad, folder, file, 6, map[string][]string{
			"printf":        {good + " commit", bad + " commit"},
			"git blame":     {culprit[:7], "Bob", date, "6) ", broken, "!Eve"},
			"git log -n":    {culprit[:7] + " Bob, " + date + ": a shorter price", "-        " + guarded, "+        " + broken, "!Eve"},
			"git diff":      {"-        " + guarded, "+        " + broken, "a/app/Order.php"}, // from the folder of the application
			"git log":       {"> " + culprit[:7] + " Bob", "something else", "!before the error", "!after the deploy"},
			"locks":         {"composer.lock | 2 +-", "!package-lock"},
			"git rev-parse": {"false"},
		}}
	}
	for name, build := range map[string]func(r *repository) found{
		"an edit":                       func(r *repository) found { return edit(r, "") },
		"an application in a subfolder": func(r *repository) found { return edit(r, "backend/shop/") },
		"a moved line": func(r *repository) found {
			// Git takes the long part for the one that stayed, so the short one has moved.
			long := ""
			for n := range 20 {
				long += fmt.Sprintf("    public const NUMBER_%d = 'number %d of the shop';\n", n, n)
			}
			above := func(line string) string {
				return strings.Replace(shop(line), "    public function name", long+"    public function name", 1)
			}
			r.write(file, above(guarded))
			r.commit("Ann", "the shop")
			r.write(file, above(broken))
			culprit := r.commit("Bob", "a shorter price")
			good := r.commit2("Dan", "a pause")
			r.write(file, strings.Replace(shop(broken), "class Order\n{\n", "class Order\n{\n"+long, 1))
			bad := r.commit("Carl", "another order")
			return found{good, bad, "", file, 26, map[string][]string{
				"git blame":  {culprit[:7], "Bob", "26) ", broken},
				"git log -n": {bad[:7] + " Carl", "+        " + broken},
				"git log":    {"> " + bad[:7] + " Carl", "!Bob"},
			}}
		},
		"a renamed file": func(r *repository) found {
			r.write("app/Old.php", shop(guarded))
			r.commit("Ann", "the shop")
			good := r.commit2("Dan", "a pause")
			r.write("app/Old.php", shop(broken))
			culprit := r.commit("Bob", "a shorter price")
			r.git("mv", "app/Old.php", file)
			bad := r.commit("Carl", "another name")
			return found{good, bad, "", file, 6, map[string][]string{
				"git blame":  {culprit[:7], "Bob"},
				"git log -n": {culprit[:7] + " Bob", "-        " + guarded, "+        " + broken},
				"git diff":   {"new file"},
				"git log":    {"> " + culprit[:7] + " Bob", "> " + bad[:7] + " Carl"},
			}}
		},
		"a merge": func(r *repository) found {
			r.write(file, shop(guarded))
			r.commit("Ann", "the shop")
			r.git("switch", "--quiet", "--create", "feature")
			r.write(file, shop(broken))
			culprit := r.commit("Bob", "a shorter price")
			r.git("switch", "--quiet", "main")
			good := r.commit2("Dan", "a pause")
			r.git("-c", "user.name=Carl", "-c", "user.email=x@example.com", "merge", "--quiet", "--no-ff", "--message", "the merge", "feature")
			bad := r.git("rev-parse", "HEAD")
			return found{good, bad, "", file, 6, map[string][]string{
				"git blame":  {culprit[:7], "Bob"},
				"git log -n": {culprit[:7] + " Bob", "-        " + guarded, "+        " + broken},
				"git diff":   {"-        " + guarded, "+        " + broken},
				"git log":    {"> " + culprit[:7] + " Bob", "the merge", "!Dan"},
			}}
		},
		"a rollback": func(r *repository) found {
			r.write(file, shop(broken))
			bad := r.commit("Ann", "the shop")
			r.write(file, shop(guarded))
			good := r.commit("Bob", "no more division by zero")
			return found{good, bad, "", file, 6, map[string][]string{
				"git blame": {"Ann"},
				"git diff":  {"-        " + guarded, "+        " + broken},
				"git log":   {"< " + good[:7] + " Bob", "!>"},
				"locks":     {"!lock"},
			}}
		},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			r := newRepository(t)
			f := build(r)
			lens := began(event.App{Commit: f.good}, event.App{Commit: f.bad, Release: "1.4"}, event.Frame{File: f.file, Line: f.line, InApp: true})
			answer := connect(t, lens).use("find_commit", `{"issue":1}`).text()
			printed := run(t, filepath.Join(r.folder, f.folder), answer)
			for command, want := range f.want {
				for _, text := range want {
					not, isNot := strings.CutPrefix(text, "!")
					if strings.Contains(printed[command], strings.TrimPrefix(text, "!")) == isNot {
						t.Errorf("%s: %q is there: %t. It printed\n%s", command, not, isNot, printed[command])
					}
				}
			}
			if t.Failed() {
				t.Log(answer)
			}
		})
	}
}

// commit2 changes a file that has nothing to do with the error.
func (r *repository) commit2(author, message string) string {
	r.t.Helper()
	r.write("elsewhere.txt", message)
	return r.commit(author, message)
}

// A commit that is not there is named by the first command, and the answer says what to do.
func TestCommitThatIsMissing(t *testing.T) {
	r := newRepository(t)
	r.write("a.php", "1\n")
	there, missing := r.commit("Ann", "one"), strings.Repeat("ab", 20)
	answer := connect(t, began(event.App{Commit: there}, event.App{Commit: missing})).use("find_commit", `{"issue":1}`).text()
	out, err := withoutSettings(exec.Command("sh", "-c", commandsIn(answer)[1]), r.folder).CombinedOutput()
	if err != nil || !strings.Contains(string(out), missing+" missing") || !strings.Contains(string(out), there+" commit") || !strings.Contains(answer, "git fetch --all --tags") || !strings.Contains(answer, "git fetch origin with its hash") {
		t.Errorf("%v %s\n%s", err, out, answer)
	}
}

// A clone with a part of the history can have both commits. Blame then names whoever made the oldest one: the first command
// shows that it is so, and after what the answer says to do the right author comes out.
func TestShallowClone(t *testing.T) {
	r := newRepository(t)
	r.write("app/Order.php", shop(guarded))
	r.commit("Ann", "the shop")
	r.write("app/Order.php", shop(broken))
	culprit := r.commit("Bob", "a shorter price")
	good := r.commit2("Innocent", "a pause")
	bad := r.commit2("Carl", "something else")
	clone := &repository{t: t, folder: filepath.Join(t.TempDir(), "clone")}
	r.git("clone", "--quiet", "--depth", "2", "file://"+r.folder, clone.folder)
	answer := connect(t, began(event.App{Commit: good}, event.App{Commit: bad}, event.Frame{File: "app/Order.php", Line: 6, InApp: true})).use("find_commit", `{"issue":1}`).text()

	cut := run(t, clone.folder, answer)
	if !strings.Contains(cut["printf"], good+" commit") || !strings.Contains(cut["git blame"], "^"+good[:7]) || !strings.Contains(cut["git blame"], "Innocent") {
		t.Fatalf("this is no clone with that trap: %v", cut)
	}
	if cut["git rev-parse"] != "true\n" || commandsIn(answer)[0] != "git rev-parse --is-shallow-repository" || !strings.Contains(answer, `prints "true", run git fetch --unshallow before`) || !strings.Contains(answer, "begins with ^") {
		t.Errorf("nobody is told: %q\n%s", cut["git rev-parse"], answer)
	}
	clone.git("fetch", "--quiet", "--unshallow")
	if all := run(t, clone.folder, answer); all["git rev-parse"] != "false\n" || !strings.Contains(all["git blame"], culprit[:8]+" (Bob") || strings.Contains(all["git blame"], "Innocent") {
		t.Errorf("with all of the history: %v", all)
	}
}

// What is not known is said, and never guessed.
func TestHowSureItIs(t *testing.T) {
	one, two := event.App{Commit: strings.Repeat("1", 40), Environment: "production"}, event.App{Commit: strings.Repeat("2", 40), Environment: "production"}
	frame := event.Frame{File: "app/Order.php", Line: 6, InApp: true}
	for name, c := range map[string]struct {
		change func(*Lens)
		want   []string // with ! in front it must not be there
	}{
		"all is known": {func(*Lens) {}, []string{"It began at 2027-02-01 12:00:00 UTC in environment «production», with commit " + two.Commit, "The error came 1 hour after that.",
			"The version before it there was commit " + one.Commit, "Lens had no such error before.", "git diff", "'" + one.Commit + "..." + two.Commit + "'", "!Not sure"}},
		"from before it was noted": {func(l *Lens) {
			l.Began = func(context.Context, int64) (*Beginning, error) { return nil, nil }
		}, []string{"With which version it began is not known", "git blame", "!...", "!git diff", "no command for what changed when it began"}},
		"it came back": {func(l *Lens) {
			l.Began = func(context.Context, int64) (*Beginning, error) {
				return &Beginning{App: two, At: someTime, Back: true}, nil
			}
		}, []string{"After it was resolved it came back at", "can have had the error too"}},
		"nothing ran before": {func(l *Lens) {
			l.Around = func(context.Context, event.App, time.Time) (a Around, err error) {
				return Around{This: &Stretch{App: two, From: someTime}}, nil
			}
		}, []string{"The error came within a minute", "What ran there before is not known", "git blame", "!git diff"}},
		"a version that never ran": {func(l *Lens) {
			l.Around = func(context.Context, event.App, time.Time) (a Around, err error) { return a, nil }
		}, []string{"Lens has noted no version in that environment", "!git diff"}},
		"two servers": {func(l *Lens) {
			l.Around = func(context.Context, event.App, time.Time) (a Around, err error) {
				return Around{This: &Stretch{two, someTime.Add(-72 * time.Hour), someTime}, Before: []Stretch{{one, someTime.Add(-90 * time.Hour), someTime}}}, nil
			}
		}, []string{"for a time both ran", "3 days after that, so data"}},
		"a rollback": {func(l *Lens) {
			l.Around = func(context.Context, event.App, time.Time) (a Around, err error) {
				old, before, this := Stretch{two, someTime.Add(-9 * time.Hour), someTime.Add(-8 * time.Hour)}, Stretch{one, someTime.Add(-8 * time.Hour), someTime.Add(-7 * time.Hour)}, Stretch{two, someTime.Add(-time.Hour), someTime}
				return Around{This: &this, Before: []Stretch{before}, Near: []Stretch{old, before, this}}, nil
			}
		}, []string{"had run there earlier too, as after a rollback", "by the first message of each"}},
		"another version had begun": {func(l *Lens) {
			l.Around = func(context.Context, event.App, time.Time) (a Around, err error) {
				before, this, later := Stretch{one, someTime.Add(-90 * time.Hour), someTime.Add(-72 * time.Hour)}, Stretch{two, someTime.Add(-72 * time.Hour), someTime}, Stretch{event.App{Release: "1.5"}, someTime.Add(-time.Hour), someTime}
				return Around{This: &this, Before: []Stretch{before}, Near: []Stretch{before, this, later}}, nil
			}
		}, []string{"another version had begun there after it", "about 2027-02-01 12:00:00 UTC: release «1.5»"}},
		"a wrong clock": {func(l *Lens) {
			l.Around = func(context.Context, event.App, time.Time) (a Around, err error) {
				return Around{This: &Stretch{two, someTime.Add(time.Hour), someTime}}, nil
			}
		}, []string{"the clocks of two servers differ"}},
		"an older error arrived later": {func(l *Lens) {
			l.Began = func(context.Context, int64) (*Beginning, error) {
				return &Beginning{App: two, At: someTime.Add(time.Hour)}, nil
			}
		}, []string{"an older error, from 2027-02-01 12:00:00 UTC, arrived later"}},
		"only a release": {func(l *Lens) { *l = began(event.App{Release: "1.3"}, event.App{Release: "1.4"}, frame) },
			[]string{"with release «1.4», whose commit is not known", "was release «1.3»", "Without a commit there are no commands", "!$ "}},
		"a release that is a short commit": {func(l *Lens) { *l = began(event.App{Release: "abcdef1"}, event.App{Release: "abcdef2"}, frame) },
			[]string{"release «abcdef2», which reads like a short commit", "'abcdef1...abcdef2'"}},
		"no version": {func(l *Lens) { *l = began(event.App{}, event.App{}, frame) }, []string{"with no version", "LENS_RELEASE", "!$ "}},
		"the newest error is of another version": {func(l *Lens) {
			d, _ := l.Issue(t.Context(), 1, 0)
			d.This.In.App.Commit = strings.Repeat("3", 40)
			l.Issue = func(context.Context, int64, int64) (IssueDetail, error) { return d, nil }
		}, []string{"'" + strings.Repeat("3", 40) + "' -- './app/Order.php'", "These lines are from the newest error, when commit " + strings.Repeat("3", 40)}},
		"none of its errors is kept": {func(l *Lens) {
			l.Issue = func(context.Context, int64, int64) (d IssueDetail, err error) { return d, nil }
		}, []string{"None of its errors is kept", "!$ git blame", "...", "!git diff --relative '" + one.Commit + "' '" + two.Commit + "' -- './app"}},
		"on its own": {func(l *Lens) {
			l.Began = func(context.Context, int64) (*Beginning, error) {
				return &Beginning{App: two, At: someTime, Alone: true}, nil
			}
		}, []string{"anybody can send that"}},
		"two can have been the last": {func(l *Lens) {
			l.Around = func(context.Context, event.App, time.Time) (a Around, err error) {
				return Around{This: &Stretch{two, someTime, someTime}, Before: []Stretch{{one, someTime.Add(-9 * time.Hour), someTime.Add(-time.Minute)}, {event.App{Commit: strings.Repeat("4", 40)}, someTime.Add(-8 * time.Hour), someTime.Add(-time.Hour)}}}, nil
			}
		}, []string{"Not sure: that can also have been commit " + strings.Repeat("4", 40), "'" + one.Commit + "..." + two.Commit + "'", "'" + strings.Repeat("4", 40) + "..." + two.Commit + "'",
			"git diff --relative '" + strings.Repeat("4", 40) + "' '" + two.Commit + "' -- './app/Order.php'", "One command for each version"}},
		"no longer noted": {func(l *Lens) {
			l.Around = func(context.Context, event.App, time.Time) (a Around, err error) {
				return Around{Oldest: someTime.Add(time.Hour)}, nil
			}
		}, []string{"has not noted that version there around that time", "the newest 50 changes of each environment: here those since 2027-02-01 13:00:00 UTC", "!Lens has no request"}},
		"since it is noted at all": {func(l *Lens) {
			l.Around = func(context.Context, event.App, time.Time) (a Around, err error) {
				return Around{Oldest: someTime.Add(-time.Hour), This: &Stretch{two, someTime.Add(-time.Hour), someTime}}, nil
			}
		}, []string{"That version is noted there since 2027-02-01 11:00:00 UTC. Nothing older is noted", "!The first message of that version"}},
		"the version before is the first that is noted": {func(l *Lens) {
			around, _ := l.Around(t.Context(), two, someTime)
			around.Oldest = around.Before[0].From
			l.Around = func(context.Context, event.App, time.Time) (Around, error) { return around, nil }
		}, []string{"commit " + one.Commit + ", noted from 2027-01-30 10:00:00 UTC"}},
		"a file with a space": {func(l *Lens) { *l = began(one, two, event.Frame{File: "app/Café x.php", Line: 3, InApp: true}) },
			[]string{"No command for «app/Café x.php»:3", "because of the places above", "!no line of the application's own code", "!git blame -w"}},
		"the newest is from a browser": {func(l *Lens) {
			d, _ := l.Issue(t.Context(), 1, 0)
			older := d.This
			older.In.Time, older.In.App.Commit = someTime.UnixMilli(), strings.Repeat("5", 40)
			d.This.In.Errors = []event.Error{{Frames: []event.Frame{{File: "https://x/app.js", Line: 1, InApp: true, NoMap: event.NoMapThere}}}}
			d.Newest = []Failure{d.This, older}
			l.Issue = func(context.Context, int64, int64) (IssueDetail, error) { return d, nil }
		}, []string{"'" + strings.Repeat("5", 40) + "' -- './app/Order.php'", "These lines are from an error of 2027-02-01 12:00:00 UTC", "!No command for"}},
	} {
		lens := began(one, two, frame)
		c.change(&lens)
		answer := connect(t, lens).use("find_commit", `{"issue":1}`).text()
		for _, text := range c.want {
			not, isNot := strings.CutPrefix(text, "!")
			if strings.Contains(answer, strings.TrimPrefix(text, "!")) == isNot {
				t.Errorf("%s: %q is there: %t, in\n%s", name, not, isNot, answer)
			}
		}
	}
}

func TestPlacesOfTheApplication(t *testing.T) {
	in := func(file string, line int) event.Frame { return event.Frame{File: file, Line: line, InApp: true} }
	places := repo.Own([]event.Error{
		{Frames: []event.Frame{{File: "vendor/x.php", Line: 1}, in("app/Outer.php", 1), in("app/Route.php", 2)}},
		{Cause: true, Frames: []event.Frame{in("app/Cause.php", 3), in("app/Outer.php", 1)}}})
	var got []string
	for _, p := range places {
		got = append(got, fmt.Sprintf("%s:%d", p.File, p.Line))
	}
	if want := []string{"app/Outer.php:1", "app/Cause.php:3", "app/Route.php:2"}; !slices.Equal(got, want) {
		t.Errorf("got %v, want %v", got, want)
	}

	one := event.App{Commit: strings.Repeat("1", 40)}
	browser := in("app/Secret.php", 4)
	browser.NoMap = event.NotInAScript
	answer := connect(t, began(one, one, browser, in("resources/js/a.js", 1), in("b.php", 9), in("c.php", 9), in("d.php", 9))).use("find_commit", `{"issue":1}`).text()
	for text, want := range map[string]int{"app/Secret.php": 1, "no source map gave a file": 1, "-L 1,3 ": 1, "$ git blame": 3, "'./c.php'": 1, ":./c.php'": 1, "d.php": 0} {
		if n := strings.Count(answer, text); n != want {
			t.Errorf("%q is there %d times, want %d:\n%s", text, n, want, answer)
		}
	}
}

// Whatever a message has as a commit, release, environment or file: a real shell finds only the words that Lens wrote.
func FuzzCommandsInAShell(f *testing.F) {
	hash := strings.Repeat("a1", 20)
	for _, text := range []string{"app/Order.php", "'; touch hacked; '", "$(touch hacked)", "`touch hacked`", "a\ntouch hacked", "a.php\n", "--output=hacked", "-x.php", "../../etc/passwd", "a/../b", ":(exclude)a",
		"a b.php", "a*.php", "~/x", "/etc/passwd", "a\\", "a\x00b", "!!", "abcdef1", "abcdef1\n", "ABCDEF1", "app/@me/x-y_z.js", "{a,b}", "a;b", "a&b", "a|b", "a>b", "é.php", "%s%d", hash + "'", "   $ touch hacked"} {
		f.Add(text, text, 7)
		f.Add(text, hash, 7)
		f.Add("app/Order.php", text, -7)
	}
	folder := f.TempDir()
	// Each program only writes its words, and nothing else can be found.
	for _, name := range []string{"git"} {
		if err := os.WriteFile(filepath.Join(folder, name), []byte("#!/bin/sh\nfor word; do printf '%s\\n' \"<$word>\"; done >&2\n"), 0o700); err != nil {
			f.Fatal(err)
		}
	}
	sh, err := exec.LookPath("sh")
	if err != nil {
		f.Fatal(err)
	}
	hex, file := regexp.MustCompile(`'[0-9a-f]{7,64}(\.\.\.[0-9a-f]{7,64})?'`), regexp.MustCompile(`'(\d+,\d+:)?\./[\w@.][\w@./-]*'`)
	f.Fuzz(func(t *testing.T, path, version string, line int) {
		app := event.App{Commit: version, Release: version, Environment: version}
		other := event.App{Commit: strings.Repeat("b2", 20), Release: path}
		answer := connect(t, began(other, app, event.Frame{File: path, Line: line, InApp: true}, event.Frame{File: "app/Good.php", Line: 3, InApp: true})).use("find_commit", `{"issue":1}`).text()
		for _, command := range commandsIn(answer) {
			c := exec.Command(sh, "-c", command)
			c.Dir, c.Env = t.TempDir(), []string{"PATH=" + folder}
			out, err := c.CombinedOutput()
			if err != nil {
				t.Errorf("%q: %v %s", command, err, out)
			}
			if left, _ := os.ReadDir(c.Dir); len(left) > 0 {
				t.Errorf("%q made %v", command, left)
			}
			// Without what fits, only these are left: the words of Lens.
			bare := regexp.MustCompile(`-L \d+,\d+ `).ReplaceAllString(file.ReplaceAllString(hex.ReplaceAllString(command, "HEX"), "FILE"), "-L N ")
			bare = regexp.MustCompile(`((HEX|FILE) ?)+`).ReplaceAllString(bare, "X ")
			if !slices.Contains(known, strings.TrimSpace(bare)) {
				t.Errorf("%q has something else: %q", command, bare)
			}
			if strings.Contains(command, "..") && !strings.Contains(command, "--left-right") {
				t.Errorf("%q leaves the folder", command)
			}
		}
	})
}

var known = []string{
	`printf '%s\n' X | git cat-file --batch-check`,
	`git blame -w -M -C --date=iso -L N X -- X`,
	`git log -n 3 --date=iso --format='%h %an, %ad: %s' -L X`,
	`git diff --relative X -- X`,
	`git log --left-right --date=iso --format='%m %h %an, %ad: %s' X`,
	`git diff --relative --stat X -- X`,
	`git rev-parse --is-shallow-repository`,
}
