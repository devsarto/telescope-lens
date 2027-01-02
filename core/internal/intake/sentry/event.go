package sentry

import (
	"crypto/rand"
	"encoding/hex"
	"encoding/json/jsontext"
	"encoding/json/v2"
	"errors"
	"math"
	"net/url"
	"slices"
	"strings"
	"time"

	"lensd/internal/event"
)

// classMessage is for what an application says itself, with captureMessage.
const classMessage = "Message"

// payload is the part of Sentry's event that Lens uses.
type payload struct {
	EventID     text             `json:"event_id"`
	Timestamp   moment           `json:"timestamp"`
	Release     text             `json:"release"`
	Environment text             `json:"environment"`
	Server      text             `json:"server_name"`
	Transaction text             `json:"transaction"` // the route, or the path when the SDK does not know it
	SDK         maybe[sdk]       `json:"sdk"`
	Message     message          `json:"message"`
	LogEntry    message          `json:"logentry"`
	Exception   last[exception]  `json:"exception"`
	Breadcrumbs last[breadcrumb] `json:"breadcrumbs"`
	Request     maybe[struct {
		URL text `json:"url"`
	}] `json:"request"`
	User maybe[struct {
		ID text `json:"id"`
	}] `json:"user"`
	Contexts maybe[struct {
		Trace maybe[link] `json:"trace"`
	}] `json:"contexts"`
	DebugMeta maybe[struct {
		Images last[image] `json:"images"`
	}] `json:"debug_meta"`
}

// image says which build a script is of, when the build tool put an id into it.
type image struct {
	CodeFile text `json:"code_file"`
	DebugID  text `json:"debug_id"`
}

type sdk struct {
	Name    text `json:"name"`
	Version text `json:"version"`
}

type link struct {
	TraceID text `json:"trace_id"`
}

type exception struct {
	Type       text `json:"type"`
	Value      text `json:"value"`
	Stacktrace maybe[struct {
		Frames last[frame] `json:"frames"`
	}] `json:"stacktrace"`
}

type frame struct {
	Filename text    `json:"filename"`
	AbsPath  text    `json:"abs_path"`
	Function text    `json:"function"`
	Line     number  `json:"lineno"`
	Column   number  `json:"colno"`
	Library  isFalse `json:"in_app"`
}

// message is text, or an object with the finished text in formatted.
type message string

func (m *message) UnmarshalJSONFrom(in *jsontext.Decoder) error {
	if in.PeekKind() != '{' {
		return (*text)(m).UnmarshalJSONFrom(in)
	}
	var parts struct {
		Formatted text `json:"formatted"`
		Message   text `json:"message"`
	}
	err := json.UnmarshalDecode(in, &parts)
	*m = message(firstOf(parts.Formatted, parts.Message))
	return err
}

func (p *payload) translate(head envelopeHeader, now time.Time) (event.Event, error) {
	maker, headMaker := p.SDK.value, head.SDK.value
	path := pathOf(p.Request.value.URL)
	e := event.Event{
		V:     event.Version,
		ID:    hexID(firstOf(p.EventID, head.EventID)),
		Kind:  event.Failure,
		Time:  p.time(head.SentAt, now),
		Trace: hexID(firstOf(p.Contexts.value.Trace.value.TraceID, head.Trace.value.TraceID)),
		App: event.App{
			Release:     string(p.Release),
			Environment: string(p.Environment),
			Host:        string(p.Server),
			SDK: event.SDK{
				Name:    string(firstOf(maker.Name, headMaker.Name, "unknown")),
				Version: string(firstOf(maker.Version, headMaker.Version, "unknown")),
			},
		},
		Name:           string(firstOf(withoutQuery(p.Transaction), text(path))),
		Path:           path,
		User:           string(p.User.value.ID),
		Errors:         p.errors(),
		Timeline:       p.timeline(),
		DetailsDropped: p.Breadcrumbs.dropped || p.Exception.dropped,
	}
	if len(e.Errors) == 0 {
		return event.Event{}, errors.New("neither an exception nor a message")
	}
	if e.ID == "" {
		e.ID = newID()
	}
	p.addOrigins(&e)
	maskEvent(&e)
	e.Cut()
	return e, e.Check()
}

// A browser's clock can be wrong, or its time made up. A time in the future would stay until that day comes,
// and each hour far back adds rows to the hourly numbers.
const (
	maxWrong = time.Minute        // not corrected: it can be the way here
	maxAge   = 7 * 24 * time.Hour // an SDK can keep an error while the browser is offline
)

// time corrects a wrong clock: how wrong it is shows from when it says it sent the envelope. What is then
// still in the future or too old gets the time it arrived.
func (p *payload) time(sentAt moment, now time.Time) int64 {
	received := float64(now.UnixMilli())
	at := float64(p.Timestamp)
	if wrong := received - float64(sentAt); sentAt != 0 && math.Abs(wrong) > float64(maxWrong.Milliseconds()) {
		at += wrong
	}
	if at > received || at < received-float64(maxAge.Milliseconds()) {
		at = received
	}
	return int64(at)
}

func (p *payload) errors() []event.Error {
	said := string(firstOf(p.LogEntry, p.Message))
	var list []event.Error
	for _, x := range slices.Backward(p.Exception.list) {
		failure := x.translate()
		if failure.Class == "" && said != "" { // the SDK sends a message as an exception without a type
			failure.Class = classMessage
		}
		failure.Class = firstOf(failure.Class, "Error")
		failure.Cause = len(list) > 0
		list = append(list, failure)
	}
	// Chromium gives the error of Promise.any no frames. Without a place all of them, from anywhere in the
	// application, would be one issue.
	if len(list) > 1 && len(list[0].Frames) == 0 {
		list[0].Frames = slices.Clone(list[1].Frames)
	}
	if list == nil && said != "" {
		list = []event.Error{{Class: classMessage, Message: said}}
	}
	return list
}

// addOrigins says what decides which source map fits. It is called while the names of the files are still those that the
// SDK sent.
func (p *payload) addOrigins(e *event.Event) {
	page := hostOf(string(p.Request.value.URL))
	ids := map[string]string{}
	for _, one := range p.DebugMeta.value.Images.list {
		ids[string(withoutQuery(one.CodeFile))] = hexID(one.DebugID)
	}
	for _, failure := range e.Errors {
		for i := range failure.Frames {
			f := &failure.Frames[i]
			f.DebugID = ids[f.File]
			f.OwnHost = page != "" && hostOf(f.File) == page
		}
	}
}

// hostOf returns the host and port of an address, or nothing when it is not one of a web server.
func hostOf(address string) string {
	parsed, err := url.Parse(address)
	if err != nil || parsed.Scheme != "http" && parsed.Scheme != "https" {
		return ""
	}
	return strings.ToLower(parsed.Host)
}

func (x exception) translate() event.Error {
	failure := event.Error{Class: string(x.Type), Message: string(x.Value)}
	for _, f := range slices.Backward(x.Stacktrace.value.Frames.list) {
		failure.Frames = append(failure.Frames, f.translate())
	}
	return failure
}

func (f frame) translate() event.Frame {
	file, function := withoutQuery(firstOf(f.Filename, f.AbsPath)), f.Function
	if file == "<anonymous>" { // built into the language
		file = ""
	}
	if function == "?" { // Sentry's word for not known
		function = ""
	}
	return event.Frame{
		File: string(file), Line: position(f.Line), Column: position(f.Column),
		Function: string(function), InApp: !bool(f.Library),
	}
}

func position(n number) int {
	if n < 0 || n > 1_000_000_000 {
		return 0
	}
	return int(n)
}

// withoutQuery cuts an address at its first ? or #. What follows can be anything a visitor typed, spaces
// included, so this is done before the address becomes a part of a longer text.
func withoutQuery(address text) text {
	if end := strings.IndexAny(string(address), "?#"); end >= 0 {
		return address[:end]
	}
	return address
}

// pathOf takes the path out of an address: https://shop.example.com/orders/7?page=2 has /orders/7.
func pathOf(address text) string {
	address = withoutQuery(address)
	_, rest, hasHost := strings.Cut(string(address), "://")
	if !hasHost {
		return string(address)
	}
	_, path, _ := strings.Cut(rest, "/")
	return "/" + path
}

// hexID returns 32 small letters and digits, or nothing. An id can be written with dashes.
func hexID(s text) string {
	id := strings.ToLower(strings.ReplaceAll(string(s), "-", ""))
	if len(id) != 32 || strings.Trim(id, "0") == "" || strings.Trim(id, "0123456789abcdef") != "" {
		return ""
	}
	return id
}

func newID() string {
	id := make([]byte, 16)
	rand.Read(id) // never fails
	return hex.EncodeToString(id)
}

func firstOf[T ~string](values ...T) T {
	for _, value := range values {
		if value != "" {
			return value
		}
	}
	return ""
}
