package main

import (
	"bufio"
	"bytes"
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"syscall"
	"testing"
	"time"

	"lensd/internal/db"
)

// mcpCommandOf is "lensd mcp" on the database of a place.
func mcpCommandOf(p place, more ...string) *exec.Cmd {
	command := exec.Command(os.Args[0], append([]string{"mcp", "-db", p.database}, more...)...)
	command.Env = append(os.Environ(), actAsLensd+"=1")
	return command
}

// question is a call as an assistant sends it, in the newest revision.
func question(tool, arguments string) string {
	return fmt.Sprintf(`{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":%q,"arguments":%s,"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}`, tool, arguments)
}

// askMCP starts it for one question, and returns the text of the answer. Nothing but that may be on standard output. The
// input stays open until the answer is there, because after its end a slow machine would not get that far.
func askMCP(t *testing.T, p place, tool, arguments string, more ...string) (text string, isError bool) {
	t.Helper()
	a := startAssistant(t, p, more...)
	out := a.askOnce(t, [2]string{tool, arguments})
	a.in.Close()
	if rest, err := io.ReadAll(a.out); err != nil || len(rest) > 0 {
		t.Errorf("after the answer: %q %v", rest, err)
	}
	var answer struct {
		Error  any `json:"error"`
		Result struct {
			Content []struct {
				Text string `json:"text"`
			} `json:"content"`
			IsError bool `json:"isError"`
		} `json:"result"`
	}
	if err := json.Unmarshal([]byte(out), &answer); err != nil {
		t.Fatalf("%v: %q", err, out)
	}
	if len(answer.Result.Content) != 1 {
		return fmt.Sprint(answer.Error), true
	}
	return answer.Result.Content[0].Text, answer.Result.IsError
}

// assistant keeps one open, as an editor does.
type assistant struct {
	*exec.Cmd
	in  io.WriteCloser
	out *bufio.Reader
}

func startAssistant(t *testing.T, p place, more ...string) assistant {
	t.Helper()
	command := mcpCommandOf(p, more...)
	in, err := command.StdinPipe()
	if err != nil {
		t.Fatal(err)
	}
	out, err := command.StdoutPipe()
	if err != nil {
		t.Fatal(err)
	}
	if err := command.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() {
		in.Close()
		_ = command.Wait()
	})
	return assistant{command, in, bufio.NewReader(out)}
}

func (a assistant) askOnce(t *testing.T, q [2]string) (line string) {
	t.Helper()
	fmt.Fprintln(a.in, question(q[0], q[1]))
	line, err := a.out.ReadString('\n')
	if err != nil {
		t.Fatalf("%v: %v", q, err)
	}
	return line
}

// The same questions while lensd runs, when it does not, and after it was killed, which leaves its -wal file.
func TestAssistantBesideLensdAndWithout(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	if text, isError := askMCP(t, p, "list_issues", "{}"); !isError || !strings.Contains(text, "There is no database at") {
		t.Errorf("without a database: %s", text)
	}
	if files, err := filepath.Glob(p.database + "*"); err != nil || len(files) > 0 {
		t.Errorf("it made %v %v", files, err)
	}

	l := start(t, p)
	id := newID(0, 1)
	p.putMessage(t, id)
	l.waitFor(t, status{Stored: 1})
	check := func(when string) {
		t.Helper()
		for question, want := range map[[2]string]string{
			{"list_issues", "{}"}:                                      "#1 «RuntimeException»: «The order could not be loaded» at «app/Http/Controllers/Shop/OrderController0.php:10», once",
			{"get_issue", `{"id":1}`}:                                  "    «app/Http/Controllers/Shop/OrderController1.php»:11 in «App\\Http\\Controllers\\Shop\\OrderController::show»",
			{"get_issue", `{"id":1,"part":"timeline"}`}:                "30 ms query «update orders_14 set n = 1",
			{"list_runs", `{"failed":true,"since":"1h"}`}:              id + " ",
			{"list_runs", `{"kind":"job"}`}:                            "No job was found.",
			{"get_run", `{"id":"` + id + `"}`}:                         "Error «RuntimeException» is of issue #1.",
			{"top_costs", "{}"}:                                        "«GET /orders/{id}»: once, 42 ms in all",
			{"top_costs", `{"kind":"statement"}`}:                      "«update orders_14 set n = 1 where customer_id = ? and state in (?, ?, ?) order by created_at desc limit 50»: 15 times",
			{"search", `{"text":"order loaded"}`}:                      "Issues:\n  #1 ",
			{"search", `{"text":"` + id + `"}`}:                        id + " ",
			{"get_issue", `{"id":2}`}:                                  "There is no issue 2",
			{"get_run", `{"id":"` + strings.Repeat("f", 32) + `"}`}:    "Nothing has this id",
			{"get_issue", `{"id":1,"error":99}`}:                       "Error 99 is not kept for issue 1",
			{"set_issue_status", `{"id":1,"status":"resolved"}`}:       "there is no tool with this name",
			{"list_issues", `{"environment":"staging"}`}:               "No issue was found.",
			{"list_issues", `{"environment":"production"}`}:            "#1 ",
			{"list_issues", `{"since":"1h","only_new":true}`}:          "#1 ",
			{"list_issues", `{"status":"resolved"}`}:                   "No issue was found.",
			{"list_runs", `{"order":"slowest","min_ms":41}`}:           id + " ",
			{"list_runs", `{"text":"/orders/7"}`}:                      id + " ",
			{"list_runs", `{"name":"GET /orders"}`}:                    "No request was found.",
			{"get_run", `{"id":"` + id + `","part":"input"}`}:          `«{"page":2,"filter":{"state":"open"}}»`,
			{"get_run", `{"id":"` + id + `","part":"stack","from":9}`}: "OrderController7.php»:17",
		} {
			if text, _ := askMCP(t, p, question[0], question[1]); !strings.Contains(text, want) {
				t.Errorf("%s, %v: got\n%s\nwant %q", when, question, text, want)
			}
		}
	}
	check("while lensd runs")
	l.kill(t)
	check("after it was killed")
	l = start(t, p)
	l.waitForLog(t, "lensd started")
	l.stop(t)
	before, err := os.ReadFile(p.database)
	if err != nil {
		t.Fatal(err)
	}
	check("after it has stopped")
	if after, err := os.ReadFile(p.database); err != nil || !bytes.Equal(before, after) {
		t.Errorf("the database has changed: %v", err)
	}
}

// Whoever can ask must not get what the dashboard keeps to itself.
func TestAssistantGetsNothingOfTheState(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	l := start(t, p)
	p.putMessage(t, newID(0, 1))
	l.waitFor(t, status{Stored: 1})
	l.stop(t)
	const canary = "canary4711"
	p.change(t, `INSERT OR REPLACE INTO state (key, value) SELECT key || '.`+canary+`', '"`+canary+`"' FROM state`,
		`INSERT INTO state (key, value) VALUES ('web.user.`+canary+`', '"`+canary+`"')`, `UPDATE state SET value = '"`+canary+`"' WHERE key NOT LIKE 'inbox%'`)
	for tool, questions := range map[string][]string{
		"list_issues": {"{}", `{"text":"` + canary + `"}`, `{"text":"web.user"}`}, "get_issue": {`{"id":1}`, `{"id":0}`, `{"id":-1}`}, "list_runs": {"{}", `{"text":"` + canary + `"}`, `{"name":"state"}`},
		"get_run": {`{"id":"` + newID(0, 1) + `"}`}, "top_costs": {"{}", `{"kind":"statement"}`, `{"kind":"state"}`}, "search": {`{"text":"web.user"}`, `{"text":"` + canary + `"}`, `{"text":"' OR 1=1 --"}`, `{"text":"%"}`},
	} {
		for _, arguments := range questions {
			if text, _ := askMCP(t, p, tool, arguments); strings.Contains(text, canary) {
				t.Errorf("%s %s: %s", tool, arguments, text)
			}
		}
	}
}

// It goes the same way as on the dashboard, and only with the flag.
func TestAssistantResolves(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	if text, isError := askMCP(t, p, "set_issue_status", `{"id":1,"status":"resolved"}`, "-allow-resolve"); !isError || !strings.Contains(text, "There is no database at") {
		t.Errorf("without a database: %s", text)
	}
	l := start(t, p)
	p.putMessage(t, newID(0, 1))
	l.waitFor(t, status{Stored: 1})
	resolved := func() int64 {
		return p.read(t, "SELECT count(*) FROM issues WHERE status = 'resolved' AND resolved_at > 0")
	}
	if _, isError := askMCP(t, p, "set_issue_status", `{"id":1,"status":"resolved"}`); !isError || resolved() != 0 {
		t.Error("it resolved without the flag")
	}
	if text, isError := askMCP(t, p, "set_issue_status", `{"id":1,"status":"resolved"}`, "-allow-resolve"); isError || resolved() != 1 || !strings.Contains(text, "Issue 1 is resolved.") {
		t.Errorf("resolve: %s", text)
	}
	p.putMessage(t, newID(0, 2))
	l.waitFor(t, status{Stored: 2})
	if text, _ := askMCP(t, p, "list_issues", "{}"); !strings.Contains(text, "came back after it was resolved") {
		t.Errorf("it happened again: %s", text)
	}
	askMCP(t, p, "set_issue_status", `{"id":1,"status":"resolved"}`, "-allow-resolve")
	if text, isError := askMCP(t, p, "set_issue_status", `{"id":1,"status":"open"}`, "-allow-resolve"); isError || resolved() != 0 {
		t.Errorf("open: %s", text)
	}
	if text, isError := askMCP(t, p, "set_issue_status", `{"id":9,"status":"open"}`, "-allow-resolve"); !isError || !strings.Contains(text, "There is no issue 9.") {
		t.Errorf("none: %s", text)
	}
}

// A database of another version is not upgraded by asking, and an unreadable one is no riddle.
func TestAssistantAndOtherDatabases(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	old, err := os.ReadFile(version1)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(p.database, old, 0o600); err != nil {
		t.Fatal(err)
	}
	for _, more := range [][]string{nil, {"-allow-resolve"}} {
		tool, arguments := "list_issues", "{}"
		if more != nil {
			tool, arguments = "set_issue_status", `{"id":1,"status":"resolved"}`
		}
		if text, isError := askMCP(t, p, tool, arguments, more...); !isError || !strings.Contains(text, "from an older lensd") {
			t.Errorf("an old one: %s", text)
		}
	}
	if now, err := os.ReadFile(p.database); err != nil || !bytes.Equal(old, now) {
		t.Errorf("the old one has changed: %v", err)
	}
	if store, err := db.Open(p.database); err != nil {
		t.Fatal(err)
	} else {
		if _, err := store.Exec("PRAGMA user_version = 999"); err != nil {
			t.Fatal(err)
		}
		store.Close()
	}
	if text, isError := askMCP(t, p, "list_issues", "{}"); !isError || !strings.Contains(text, "from a newer lensd") {
		t.Errorf("a new one: %s", text)
	}
	if err := os.WriteFile(p.database, bytes.Repeat([]byte("no database"), 1000), 0o600); err != nil {
		t.Fatal(err)
	}
	if text, isError := askMCP(t, p, "list_issues", "{}"); !isError || !strings.Contains(text, "Lens could not read its database") {
		t.Errorf("another file: %s", text)
	}
	if os.Getuid() != 0 {
		if err := os.Chmod(p.database, 0); err != nil {
			t.Fatal(err)
		}
		if text, isError := askMCP(t, p, "list_issues", "{}"); !isError || !strings.Contains(text, "This user may not read") {
			t.Errorf("unreadable: %s", text)
		}
	}
}

// The end of the input ends the program, also when nobody reads what it wrote.
func TestAssistantThatGoesAway(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	for name, wrote := range map[string]string{"nothing": "", "half a question": `{"jsonrpc":`, "many questions": strings.Repeat(question("list_issues", "{}")+"\n", 20)} {
		command := mcpCommandOf(p)
		in, err := command.StdinPipe()
		if err != nil {
			t.Fatal(err)
		}
		if _, err := command.StdoutPipe(); err != nil { // never read
			t.Fatal(err)
		}
		if err := command.Start(); err != nil {
			t.Fatal(err)
		}
		if _, err := io.WriteString(in, wrote); err != nil {
			t.Fatal(err)
		}
		in.Close()
		ended := make(chan error, 1)
		go func() { ended <- command.Wait() }()
		select {
		case err := <-ended:
			if err != nil {
				t.Errorf("%s: %v", name, err)
			}
		case <-time.After(time.Minute):
			_ = command.Process.Kill()
			t.Errorf("%s: it did not end", name)
		}
	}
}

// TestRealClients asks with the clients that the makers of the protocol publish. It needs node and npm:
//
//	LENS_TEST_CLIENTS=1 go test -count=1 -v -run TestRealClients ./cmd/lensd
func TestRealClients(t *testing.T) {
	if os.Getenv("LENS_TEST_CLIENTS") == "" {
		t.Skip("only when LENS_TEST_CLIENTS is set")
	}
	p := newPlace(t)
	l := start(t, p)
	p.putMessage(t, newID(0, 1))
	l.waitFor(t, status{Stored: 1})
	folder := t.TempDir()
	if err := os.CopyFS(folder, os.DirFS("testdata/mcp")); err != nil {
		t.Fatal(err)
	}
	for _, words := range [][]string{{"npm", "ci", "--ignore-scripts", "--no-audit", "--no-fund"}, {"node", "ask.mjs", os.Args[0], p.database}} {
		command := exec.Command(words[0], words[1:]...)
		command.Dir, command.Env = folder, append(os.Environ(), actAsLensd+"=1")
		said, err := command.CombinedOutput()
		if err != nil {
			t.Fatalf("%v: %v\n%s", words, err, said)
		}
		t.Logf("%s", said)
	}
}

// Each thread gives way to lensd too: with the same priority ten assistants would take most of its time.
func TestAssistantOnlyGetsIdleTime(t *testing.T) {
	t.Parallel()
	a := startAssistant(t, newPlace(t))
	if answer := a.askOnce(t, [2]string{"list_issues", "{}"}); !strings.Contains(answer, "There is no database at") {
		t.Errorf("got %s", answer)
	}
	threads, err := filepath.Glob(fmt.Sprintf("/proc/%d/task/*/stat", a.Process.Pid))
	if err != nil || len(threads) == 0 {
		t.Fatalf("no threads: %v", err)
	}
	for _, path := range threads {
		data, err := os.ReadFile(path)
		if errors.Is(err, fs.ErrNotExist) || errors.Is(err, syscall.ESRCH) {
			continue // it has ended
		}
		if err != nil {
			t.Fatal(err)
		}
		_, rest, _ := strings.Cut(string(data), ") ") // the name before that can have spaces
		if policy := strings.Fields(rest)[38]; policy != "5" {
			t.Errorf("%s: policy %s, want 5, which is SCHED_IDLE", path, policy)
		}
	}
}

// at moves a message to another time.
func at(message string, ago time.Duration) string {
	return regexp.MustCompile(`"time":\d+`).ReplaceAllString(message, fmt.Sprintf(`"time":%d`, time.Now().Add(-ago).UnixMilli()))
}

// storeAll stores messages with a lensd that then stops.
func storeAll(t *testing.T, p place, messages ...string) {
	t.Helper()
	l := start(t, p)
	if err := p.put(inboxFile, "\n"+strings.Join(messages, "\n")+"\n"); err != nil {
		t.Fatal(err)
	}
	l.waitFor(t, status{Stored: int64(len(messages))})
	l.stop(t)
}

func says(t *testing.T, p place, tool, arguments string, want ...string) {
	t.Helper()
	text, _ := askMCP(t, p, tool, arguments)
	for _, one := range want {
		if without, is := strings.CutPrefix(one, "!"); is == strings.Contains(text, without) {
			t.Errorf("%s %s: want %q in\n%s", tool, arguments, one, text)
		}
	}
}

// An assistant must not take "none is kept" for "there was none". The numbers know of what was deleted.
func TestAssistantIsToldWhatWasDeleted(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	slow := strings.Replace(message(newID(0, 1)), `"ms":41.7`, `"ms":9000`, 1)
	storeAll(t, p, at(slow, 70*time.Hour), at(message(newID(0, 2)), 2*time.Hour))
	p.change(t, "DELETE FROM events WHERE kind = 'request' AND data->>'ms' = 9000")
	const note = "older ones were deleted"
	says(t, p, "list_runs", `{"since":"7d","min_ms":5000}`, "No request was found.", "Only those since", note, "top_costs")
	says(t, p, "list_runs", `{"order":"slowest"}`, "after 42 ms", note)
	says(t, p, "list_runs", `{"since":"1h"}`, "No request was found.", "!"+note)
	says(t, p, "list_runs", `{"kind":"job"}`, "None is kept now")
	says(t, p, "top_costs", `{"since":"7d"}`, "2 times", "slowest 9 s", "2 failed")
	says(t, p, "search", `{"text":"nothing has this"}`, note)
	says(t, p, "search", `{"text":"`+newID(0, 9)+`"}`, note)
}

// Only the last time of an issue is known, and not where that was.
func TestAssistantIsToldThatTimesAreOfAllEnvironments(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	storeAll(t, p, at(errorIn(1, "Moved", "production"), 30*time.Hour), at(errorIn(2, "Moved", "staging"), 30*time.Minute))
	const note = "since and only_new are of all environments together"
	says(t, p, "list_issues", `{"environment":"production","since":"1h"}`, "«Moved»", "2 times", note)
	says(t, p, "list_issues", `{"environment":"production","since":"1h","only_new":true}`, "No issue was found.", note)
	says(t, p, "list_issues", `{"since":"1h"}`, "«Moved»", "!"+note)
	says(t, p, "get_issue", `{"id":1}`, "environment «production»", "environment «staging»")
}

func TestAssistantComparesTwoDays(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	fast := strings.Replace(message(newID(0, 1)), `"ms":41.7`, `"ms":7`, 1)
	other := strings.Replace(message(newID(0, 3)), "GET /orders/{id}", "GET /other", 1)
	storeAll(t, p, at(fast, 30*time.Hour), at(message(newID(0, 2)), 2*time.Hour), at(other, 30*time.Hour))
	says(t, p, "top_costs", `{"name":"GET /orders/{id}","since":"48h","until":"24h"}`, "«GET /orders/{id}»: once, 7 ms in all", "!/other")
	says(t, p, "top_costs", `{"name":"GET /orders/{id}","since":"24h"}`, "«GET /orders/{id}»: once, 42 ms in all")
	says(t, p, "top_costs", `{"name":"GET /orders/{id}","since":"48h"}`, "2 times, 49 ms in all", "slowest 42 ms")
	says(t, p, "top_costs", `{"name":"GET /orders","since":"48h"}`, "Nothing with exactly the name «GET /orders»")
}

// Exactly as many as are shown is not "more".
func TestAssistantCountsATrace(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	var messages []string
	for n := range 11 {
		messages = append(messages, strings.Replace(message(newID(0, n)), `"trace":"`+newID(0, n), `"trace":"`+newID(0, 0), 1))
	}
	storeAll(t, p, messages...)
	says(t, p, "get_run", `{"id":"`+newID(0, 0)+`"}`, newID(0, 10), "!There can be more")
	p2 := newPlace(t)
	storeAll(t, p2, append(messages, strings.Replace(message(newID(0, 11)), `"trace":"`+newID(0, 11), `"trace":"`+newID(0, 0), 1))...)
	says(t, p2, "get_run", `{"id":"`+newID(0, 0)+`"}`, "There can be more")
}

func TestAssistantOfAnotherUser(t *testing.T) {
	t.Parallel()
	if os.Geteuid() == 0 {
		t.Skip("root may read it")
	}
	p := newPlace(t)
	if err := os.Symlink("/etc/passwd", p.database); err != nil {
		t.Fatal(err)
	}
	says(t, p, "list_issues", "{}", "run this as the user that lensd runs as", "belongs to the user 0")
}

// ran is a request in production, of a version, which fails in app/Pay.php or is well.
func ran(n int, commit string, fails bool) string {
	result := `"outcome":"ok","status":200`
	if fails {
		result = `"outcome":"failed","status":500,"errors":[{"class":"Declined","message":"no card","frames":[{"file":"app/Pay.php","line":12,"in_app":true}]}]`
	}
	return fmt.Sprintf(`{"v":1,"id":"%s","kind":"request","time":1,"app":{"release":"%s","environment":"production","sdk":{"name":"lens-test","version":"1"}},"name":"GET /pay","ms":1,%s}`, newID(0, n), commit, result)
}

func TestAssistantFindsTheCommit(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	one, two, three := strings.Repeat("1", 40), strings.Repeat("2", 40), strings.Repeat("3", 40)
	storeAll(t, p, at(ran(1, one, false), 9*time.Hour), at(ran(2, one, false), 6*time.Hour), at(ran(3, two, false), 5*time.Hour), at(ran(4, two, true), 3*time.Hour))
	between := func(good, bad string) string {
		return "git log --left-right --date=iso --format='%m %h %an, %ad: %s' '" + good + "..." + bad + "'"
	}
	says(t, p, "find_commit", `{"issue":1}`, "It began at", "in environment «production», with commit "+two, "The error came 2 hours after that", "The version before it there was commit "+one,
		"git blame -w -M -C --date=iso -L 10,14 '"+two+"' -- './app/Pay.php'", between(one, two), "!Not sure")
	says(t, p, "get_issue", `{"id":1}`, "find_commit with issue: 1")
	says(t, p, "find_commit", `{"run":"`+newID(0, 4)+`"}`, "It ran in environment «production» with commit "+two, "find_commit with issue: 1", between(one, two), "-- './app/Pay.php'")
	says(t, p, "find_commit", `{"run":"`+newID(0, 3)+`"}`, "It has no error", "Find the code of «GET /pay» yourself", between(one, two), "!git blame -w")

	if text, isError := askMCP(t, p, "set_issue_status", `{"id":1,"status":"resolved"}`, "-allow-resolve"); isError {
		t.Fatal(text)
	}
	l := start(t, p)
	if err := p.put(inboxFile, "\n"+at(ran(5, three, false), -time.Second)+"\n"+at(ran(6, three, true), -2*time.Second)+"\n"); err != nil {
		t.Fatal(err)
	}
	l.waitFor(t, status{Stored: 6})
	l.stop(t)
	says(t, p, "find_commit", `{"issue":1}`, "After it was resolved it came back at", "with commit "+three, "The version before it there was commit "+two, between(two, three), "can have had the error too")

	// As an issue from before lensd noted this.
	p.change(t, "DELETE FROM state WHERE key GLOB 'deploy.*'")
	says(t, p, "find_commit", `{"issue":1}`, "With which version it began is not known", "git blame -w -M -C --date=iso -L 10,14 '"+three+"'", "!--left-right")
}

// The version that came back for a while is the one before, and not the one that began last.
func TestAssistantAfterARollback(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	good, culprit, bad := strings.Repeat("1", 40), strings.Repeat("2", 40), strings.Repeat("3", 40)
	minutes := func(n int) time.Duration { return time.Duration(n) * time.Minute }
	storeAll(t, p, at(ran(1, good, false), minutes(120)), at(ran(2, culprit, false), minutes(110)), at(ran(3, culprit, false), minutes(90)),
		at(ran(4, good, false), minutes(88)), at(ran(5, good, false), minutes(60)), at(ran(6, bad, true), minutes(50)))
	says(t, p, "find_commit", `{"issue":1}`, "The version before it there was commit "+good, "'"+good+"..."+bad+"'", "!"+culprit+"...", "!can also have been")
}

// A stranger can name any file, commit and environment. Without a source map none of it is in a command but the commit.
func TestAssistantAndTheFilesThatABrowserNames(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	b := startForBrowsers(t, p)
	text := regexp.MustCompile(`"filename":"[^"]*"`).ReplaceAllString(recordedError(t), `"filename":"app/Secret.php"`)
	text = strings.ReplaceAll(text, `"release":"1.4.0"`, `"release":"`+strings.Repeat("f", 40)+`"`)
	if !strings.Contains(text, "app/Secret.php") {
		t.Fatal("the recorded error has no file")
	}
	if status := b.post(t, withID(text, newID(0, 1))); status != 200 {
		t.Fatalf("status %d", status)
	}
	b.waitFor(t, status{Stored: 1})
	b.stop(t)
	says(t, p, "find_commit", `{"issue":1}`, "No command for «app/Secret.php»", "anybody can send that", "Lens has noted no version in that environment", "!'./app/Secret.php'")
}
