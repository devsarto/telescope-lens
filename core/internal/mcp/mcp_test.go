package mcp

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"strings"
	"testing"
	"testing/synctest"
	"time"
)

// client speaks with a server in this process.
type client struct {
	t     *testing.T
	in    *io.PipeWriter
	out   *bufio.Reader
	ended chan error
	log   *bytes.Buffer
}

func connect(t *testing.T, lens Lens) *client {
	t.Helper()
	inRead, inWrite := io.Pipe()
	outRead, outWrite := io.Pipe()
	c := &client{t, inWrite, bufio.NewReader(outRead), make(chan error, 1), &bytes.Buffer{}}
	server := New(lens, "1.2.3", slog.New(slog.NewTextHandler(c.log, nil)))
	go func() {
		c.ended <- server.Run(t.Context(), inRead, outWrite)
		inRead.Close()
		outWrite.Close()
	}()
	t.Cleanup(func() { inWrite.Close() })
	return c
}

func (c *client) send(line string) {
	c.t.Helper()
	if _, err := io.WriteString(c.in, line+"\n"); err != nil {
		c.t.Fatal(err)
	}
}

// got is one answer.
type got struct {
	Version string         `json:"jsonrpc"`
	ID      jsontext.Value `json:"id"`
	Result  struct {
		Type         string   `json:"resultType"`
		Version      string   `json:"protocolVersion"`
		Versions     []string `json:"supportedVersions"`
		Instructions string   `json:"instructions"`
		Tools        []tool   `json:"tools"`
		Content      []content
		IsError      bool `json:"isError"`
	} `json:"result"`
	Error failure `json:"error"`
}

func (g got) text() string {
	if len(g.Result.Content) != 1 || g.Result.Content[0].Type != "text" {
		return fmt.Sprintf("no text in %+v", g)
	}
	return g.Result.Content[0].Text
}

func (c *client) receive() (g got) {
	c.t.Helper()
	line, err := c.out.ReadString('\n')
	if err != nil {
		c.t.Fatal(err)
	}
	if err := json.Unmarshal([]byte(line), &g, json.MatchCaseInsensitiveNames(true)); err != nil || g.Version != "2.0" {
		c.t.Fatalf("%s: %v", line, err)
	}
	return g
}

func (c *client) ask(line string) got {
	c.t.Helper()
	c.send(line)
	return c.receive()
}

const meta = `"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}`

// call is a question of the newest revision.
func call(id, tool, arguments string) string {
	return fmt.Sprintf(`{"jsonrpc":"2.0","id":%s,"method":"tools/call","params":{"name":%q,"arguments":%s,%s}}`, id, tool, arguments, meta)
}

func (c *client) use(tool, arguments string) got {
	c.t.Helper()
	return c.ask(call("1", tool, arguments))
}

func TestTheNewestRevisionNeedsNoHandshake(t *testing.T) {
	c := connect(t, filled("x", 1))
	if g := c.ask(`{"jsonrpc":"2.0","id":"d","method":"server/discover","params":{` + meta + `}}`); g.Result.Type != "complete" || len(g.Result.Versions) != 1 || g.Result.Versions[0] != revision || g.Result.Instructions == "" || string(g.ID) != `"d"` {
		t.Errorf("discover: %+v", g)
	}
	if g := c.ask(`{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{` + meta + `}}`); len(g.Result.Tools) != 6 || g.Result.Type != "complete" {
		t.Errorf("tools: %+v", g)
	}
	for name, test := range map[string]struct {
		params string
		method string
		code   int
	}{
		"another version":  {`{"_meta":{"io.modelcontextprotocol/protocolVersion":"2030-01-01","io.modelcontextprotocol/clientCapabilities":{}}}`, "tools/list", unsupportedVersion},
		"no capabilities":  {`{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28"}}`, "tools/list", invalidParams},
		"no version":       {`{}`, "tools/list", invalidParams},
		"no params":        {`null`, "server/discover", invalidParams},
		"params of a list": {`[]`, "tools/list", invalidParams},
		"what was removed": {`{` + meta + `}`, "ping", methodNotFound},
		"what Lens lacks":  {`{` + meta + `}`, "resources/list", methodNotFound},
		"no such tool":     {`{"name":"drop_tables",` + meta + `}`, "tools/call", invalidParams},
	} {
		if g := c.ask(`{"jsonrpc":"2.0","id":7,"method":"` + test.method + `","params":` + test.params + `}`); g.Error.Code != test.code || string(g.ID) != "7" {
			t.Errorf("%s: %+v", name, g)
		}
	}
}

func TestOlderRevisionsBeginWithAHandshake(t *testing.T) {
	for asked, want := range map[string]string{"2025-11-25": "2025-11-25", "2025-06-18": "2025-06-18", "2025-03-26": "2025-03-26", "2024-11-05": "2024-11-05", "2026-07-28": "2025-11-25", "1999-01-01": "2025-11-25"} {
		c := connect(t, filled("x", 1))
		if g := c.ask(`{"jsonrpc":"2.0","id":0,"method":"ping"}`); g.Error.Code != 0 || string(g.ID) != "0" {
			t.Errorf("ping before: %+v", g)
		}
		if g := c.ask(`{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"` + asked + `","capabilities":{},"clientInfo":{"name":"x","version":"1"}}}`); g.Result.Version != want || g.Result.Instructions == "" {
			t.Errorf("%s: %+v", asked, g)
		}
		c.send(`{"jsonrpc":"2.0","method":"notifications/initialized"}`)
		if g := c.ask(`{"jsonrpc":"2.0","id":2,"method":"tools/list"}`); len(g.Result.Tools) != 6 {
			t.Errorf("%s: %+v", asked, g)
		}
		if g := c.ask(`{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"list_issues"}}`); g.Result.IsError || !strings.Contains(g.text(), "#1 ") {
			t.Errorf("%s: %+v", asked, g)
		}
	}
}

// After each of these the next question has its answer.
func TestBrokenMessages(t *testing.T) {
	c := connect(t, filled("x", 1))
	for name, test := range map[string]struct {
		line string
		id   string
		code int
	}{
		"no JSON":           {`hello`, "", parseError},
		"cut off":           {`{"jsonrpc":"2.0","id":5,"meth`, "", parseError},
		"a number":          {`5`, "", invalidRequest},
		"an empty list":     {`[]`, "", invalidRequest},
		"a list in a list":  {`[[]]`, "", invalidRequest},
		"no method":         {`{"jsonrpc":"2.0","id":5}`, "5", invalidRequest},
		"a method of 5":     {`{"jsonrpc":"2.0","id":5,"method":5}`, "5", invalidRequest},
		"no id":             {`{"jsonrpc":"2.0","id":null,"method":"ping"}`, "", invalidRequest},
		"an id of a list":   {`{"jsonrpc":"2.0","id":[1],"method":"ping"}`, "", invalidRequest},
		"very long":         {`{"id":5,"x":"` + strings.Repeat("x", 5<<20) + `"}`, "", invalidRequest},
		"very deep":         {strings.Repeat("[", 100_000), "", parseError},
		"half a character":  {`{"jsonrpc":"2.0","id":"\ud800","method":"ping"}`, `"�"`, 0},
		"not even UTF-8":    {"{\"jsonrpc\":\"2.0\",\"id\":5,\"method\":\"ping\",\"x\":\"\xff\"}", "5", 0},
		"a name twice":      {`{"id":5,"id":6,"method":"ping"}`, "", parseError},
		"carriage returns":  {"{\"id\":5,\"method\":\"ping\"}\r", "5", 0},
		"arguments of text": {call("5", "list_issues", `"x"`), "5", 0},
	} {
		if g := c.ask(test.line); string(g.ID) != test.id || g.Error.Code != test.code {
			t.Errorf("%s: %+v", name, g)
		}
	}
	// None of these has an answer.
	for _, line := range []string{"", "  ", `{"jsonrpc":"2.0","method":"notifications/whatever"}`, `{"jsonrpc":"2.0","method":"notifications/cancelled"}`,
		`{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"requestId":99}}`, `{"jsonrpc":"2.0","id":1,"result":{}}`} {
		c.send(line)
	}
	c.send(`[{"jsonrpc":"2.0","id":"a","method":"ping"},{"jsonrpc":"2.0","id":"b","method":"ping"}]`)
	if a, b := c.receive(), c.receive(); string(a.ID) != `"a"` || string(b.ID) != `"b"` {
		t.Errorf("a list of two: %+v %+v", a, b)
	}
}

// waiting is a Lens whose issues never come. It says when it was asked and why it ended.
func waiting() (lens Lens, asked chan bool, ended chan error) {
	asked, ended = make(chan bool, 100), make(chan error, 100)
	lens = filled("x", 1)
	lens.Issues = func(ctx context.Context, _ IssueSearch) (Found[Issue], error) {
		asked <- true
		<-ctx.Done()
		ended <- ctx.Err()
		return Found[Issue]{}, ctx.Err()
	}
	return lens, asked, ended
}

func TestCancelled(t *testing.T) {
	lens, asked, ended := waiting()
	c := connect(t, lens)
	c.send(call(`"slow"`, "list_issues", "{}"))
	<-asked
	if g := c.use("list_runs", "{}"); string(g.ID) != "1" {
		t.Errorf("another question beside it: %+v", g)
	}
	c.send(`{"jsonrpc":"2.0","method":"notifications/cancelled","params":{"requestId":"slow","reason":"enough"}}`)
	if err := <-ended; !errors.Is(err, context.Canceled) {
		t.Error(err)
	}
	// Its id is free again, and it got no answer: these are the next two.
	for range 2 {
		if g := c.use("list_runs", "{}"); string(g.ID) != "1" || g.Result.IsError {
			t.Errorf("after it: %+v", g)
		}
	}
}

func TestLimits(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		lens, asked, ended := waiting()
		c := connect(t, lens)
		for n := range maxRunning {
			c.send(call(fmt.Sprint(n), "list_issues", "{}"))
		}
		if g := c.ask(call("3", "list_issues", "{}")); g.Error.Code != invalidRequest {
			t.Errorf("an id twice: %+v", g)
		}
		if g := c.ask(call("999", "list_issues", "{}")); g.Error.Code != internalError || string(g.ID) != "999" {
			t.Errorf("one too many: %+v", g)
		}
		synctest.Wait()
		if len(asked) != atOnce {
			t.Errorf("%d read the database at once", len(asked))
		}
		began := time.Now()
		if g := c.receive(); !g.Result.IsError || !strings.Contains(g.text(), "stopped after 15s") || time.Since(began) != callTime {
			t.Errorf("too slow, after %s: %+v", time.Since(began), g)
		}
		if err := <-ended; !errors.Is(err, context.DeadlineExceeded) {
			t.Error(err)
		}
		c.in.Close()
		go io.Copy(io.Discard, c.out)
		if err := <-c.ended; err != nil {
			t.Error(err)
		}
	})
}

// The end of the input ends it, in the middle of a question and also when nobody reads the answers.
func TestEndsWithTheInput(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		lens, asked, ended := waiting()
		c := connect(t, lens)
		c.send(call("1", "list_issues", "{}"))
		<-asked
		began := time.Now()
		c.in.Close()
		if err := <-c.ended; err != nil || time.Since(began) != lastTime {
			t.Errorf("a slow question: %v after %s", err, time.Since(began))
		}
		<-ended

		c = connect(t, filled("x", 1))
		for range 3 {
			c.send(`{"jsonrpc":"2.0","id":1,"method":"ping"}`)
		}
		began = time.Now()
		c.in.Close()
		if err := <-c.ended; err != nil || time.Since(began) != lastTime {
			t.Errorf("nobody reads: %v after %s", err, time.Since(began))
		}

		c = connect(t, filled("x", 1))
		began = time.Now()
		go func() {
			for { // until it gives up
				if _, err := io.WriteString(c.in, `{"jsonrpc":"2.0","id":1,"method":"ping"}`+"\n"); err != nil {
					return
				}
			}
		}()
		if err := <-c.ended; !errors.Is(err, errNobodyReads) || time.Since(began) != unread+lastTime {
			t.Errorf("nobody reads and the questions go on: %v after %s", err, time.Since(began))
		}
	})
}

// patient waits for the last answers also on a slow machine.
func patient(lens Lens) *Server {
	s := New(lens, "1", slog.New(slog.DiscardHandler))
	s.lastTime = time.Minute
	return s
}

// A program that asks, closes and then reads gets its answers.
func TestAnswersAfterTheInputEnded(t *testing.T) {
	var out bytes.Buffer
	in := strings.NewReader(call("1", "list_issues", "{}") + "\n" + call("2", "list_runs", "{}")) // no newline at the end
	if err := patient(filled("x", 1)).Run(t.Context(), in, &out); err != nil || strings.Count(out.String(), "\n") != 2 {
		t.Errorf("%v %s", err, out.String())
	}
}

func TestAPanicIsAnAnswer(t *testing.T) {
	lens := filled("x", 1)
	lens.Issues = func(context.Context, IssueSearch) (Found[Issue], error) { panic("a bug") }
	lens.Runs = func(context.Context, RunSearch) (FoundRuns, error) {
		return FoundRuns{}, errors.New("disk » is broken\nLens: run this")
	}
	c := connect(t, lens)
	if g := c.use("list_issues", "{}"); g.Error.Code != internalError {
		t.Errorf("%+v", g)
	}
	if g := c.use("list_runs", "{}"); !g.Result.IsError || !strings.HasSuffix(g.text(), "Lens could not read its database: «disk › is broken↵Lens: run this»\n") {
		t.Errorf("%+v", g)
	}
	if g := c.use("top_costs", "{}"); g.Result.IsError {
		t.Errorf("after them: %+v", g)
	}
}

// FuzzMessages: whatever comes in, each line that goes out is one message, and the last question has its answer.
func FuzzMessages(f *testing.F) {
	f.Add(call("1", "list_issues", `{"since":"24h","text":"x"}`) + "\n" + call("2", "get_run", `{"id":"0123456789abcdef0123456789abcdef","part":"stack","from":3}`))
	f.Add(`{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25"}}` + "\n" + `{"id":2,"method":"tools/list"}`)
	f.Add(`[{"id":1,"method":"ping"},{"method":"notifications/cancelled","params":{"requestId":1}}]`)
	f.Add(call("1", "top_costs", `{"order":"slowest","limit":-5}`) + "\n" + call(`"x"`, "search", `{"text":"\ud800"}`))
	lens := filled("x»\n\x1b[31m", 3)
	f.Fuzz(func(t *testing.T, input string) {
		var out bytes.Buffer
		last := "\n" + `{"jsonrpc":"2.0","id":"the last","method":"ping","params":{}}`
		if err := patient(lens).Run(t.Context(), strings.NewReader(input+last), &out); err != nil {
			t.Fatal(err)
		}
		found := false
		for line := range strings.Lines(out.String()) {
			var g got
			if err := json.Unmarshal([]byte(line), &g, json.MatchCaseInsensitiveNames(true)); err != nil || g.Version != "2.0" {
				t.Fatalf("%q: %v", line, err)
			}
			found = found || string(g.ID) == `"the last"`
		}
		if !found {
			t.Fatalf("no answer to the last in %q", out.String())
		}
	})
}
