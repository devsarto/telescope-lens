package mcp

import (
	"bufio"
	"context"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"io"
	"log/slog"
	"runtime/debug"
	"sync"
	"time"
)

const (
	maxLine = 256 << 10 // bytes of one message: a question has a few hundred
	// maxRunning is how many questions can be there at once. atOnce of them read the database.
	maxRunning = 32
	atOnce     = 2
	// callTime is for the numbers of a month on a slow disk. For as long as a query runs, lensd cannot make its -wal file
	// smaller.
	callTime = 15 * time.Second
	// unread is how long an answer waits for a client that does not read.
	unread = 10 * time.Second
	// lastTime is what questions get when the input has ended: some programs ask, close and then read.
	lastTime = time.Second
)

var errNobodyReads = errors.New("nobody reads the answers")

// Server answers one client.
type Server struct {
	tools    []tool
	version  string
	log      *slog.Logger
	now      func() time.Time
	callTime time.Duration
	unread   time.Duration
	lastTime time.Duration
}

// New takes the version of the program, which clients show.
func New(lens Lens, version string, log *slog.Logger) *Server {
	s := &Server{version: version, log: log, now: time.Now, callTime: callTime, unread: unread, lastTime: lastTime}
	s.tools = s.makeTools(lens)
	return s
}

// session is what one input and output have together.
type session struct {
	*Server
	out         chan []byte
	turn        chan struct{} // holds atOnce
	initialized bool          // the client began as in the older revisions. Only the reader looks at it

	mutex   sync.Mutex
	running map[string]context.CancelFunc // by the id as it was written
	calls   sync.WaitGroup
}

// Run reads one message from each line and answers on lines of out, until in ends. What a client does wrong is an answer,
// never an error.
func (s *Server) Run(ctx context.Context, in io.Reader, out io.Writer) error {
	ctx, stop := context.WithCancel(ctx)
	defer stop()
	c := &session{Server: s, out: make(chan []byte, maxRunning), turn: make(chan struct{}, atOnce), running: map[string]context.CancelFunc{}}
	written := make(chan error, 1)
	go func() { written <- c.write(out) }()

	err := c.read(ctx, in)
	finished := make(chan error, 1)
	go func() {
		c.calls.Wait()
		close(c.out)
		finished <- <-written
	}()
	select {
	case problem := <-finished:
		return errors.Join(err, problem)
	case <-time.After(s.lastTime):
		return err // a question or the client is too slow, and is not waited for
	}
}

func (c *session) read(ctx context.Context, in io.Reader) error {
	lines := bufio.NewReaderSize(in, 16<<10)
	for {
		line, tooLong, err := readLine(lines)
		var sent bool
		switch {
		case tooLong:
			sent = c.send(failed(nil, invalidRequest, "the message is too long"))
		default:
			sent = c.take(ctx, line)
		}
		if !sent {
			return errNobodyReads
		}
		if err == io.EOF {
			return nil
		}
		if err != nil {
			return err
		}
	}
}

// readLine returns the last line also when nothing ends it. Of one that is too long it keeps nothing.
func readLine(from *bufio.Reader) (line []byte, tooLong bool, err error) {
	for {
		part, err := from.ReadSlice('\n')
		if tooLong = tooLong || len(line)+len(part) > maxLine; tooLong {
			line = nil
		} else {
			line = append(line, part...)
		}
		if err != bufio.ErrBufferFull {
			return line, tooLong, err
		}
	}
}

func (c *session) write(out io.Writer) error {
	var failed error
	for message := range c.out {
		if failed == nil { // what comes after that is only taken, so that nobody waits
			_, failed = out.Write(append(message, '\n'))
		}
	}
	return failed
}

// send returns false when the client has not read for long. Waiting for it forever would hide that the input has ended.
func (c *session) send(r response) bool {
	message, err := json.Marshal(r, json.Deterministic(true), lenient)
	if err != nil { // no value of ours can do this
		c.log.Error("cannot write an answer", "error", err)
		return true
	}
	select {
	case c.out <- message:
		return true
	case <-time.After(c.unread):
		return false
	}
}

// call runs a question beside the others, so that one can be cancelled and a slow one holds up nothing else.
func (c *session) call(ctx context.Context, id jsontext.Value, do func(context.Context) (any, *failure)) bool {
	ctx, cancel := context.WithCancel(ctx)
	key := string(id)
	c.mutex.Lock()
	_, known := c.running[key]
	full := len(c.running) >= maxRunning
	if !known && !full {
		c.running[key] = cancel
	}
	c.mutex.Unlock()
	if known || full {
		cancel()
		if known {
			return c.send(failed(id, invalidRequest, "another request with this id is not answered yet"))
		}
		return c.send(failed(id, internalError, "too many questions at once: ask again when some are answered"))
	}

	c.calls.Go(func() {
		defer cancel()
		result, problem := c.takeTurn(ctx, do)
		c.mutex.Lock()
		delete(c.running, key)
		c.mutex.Unlock()
		if ctx.Err() == nil { // a cancelled one gets no answer
			c.send(response{ID: id, Result: result, Error: problem})
		}
	})
	return true
}

func (c *session) takeTurn(ctx context.Context, do func(context.Context) (any, *failure)) (result any, problem *failure) {
	defer func() {
		if r := recover(); r != nil {
			c.log.Error("a question failed", "panic", r, "stack", string(debug.Stack()))
			result, problem = nil, &failure{Code: internalError, Message: "Lens failed on this question: its log has more"}
		}
	}()
	select {
	case c.turn <- struct{}{}:
		defer func() { <-c.turn }()
	case <-ctx.Done():
		return nil, nil
	}
	ctx, cancel := context.WithTimeout(ctx, c.callTime)
	defer cancel()
	return do(ctx)
}

func (c *session) cancel(id jsontext.Value) {
	c.mutex.Lock()
	defer c.mutex.Unlock()
	if stop := c.running[string(id)]; stop != nil {
		stop()
	}
}
