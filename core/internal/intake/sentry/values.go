package sentry

import (
	"encoding/json/jsontext"
	"encoding/json/v2"
	"time"
)

// The types here read a JSON value of the kind they expect, and are empty for any other. An SDK's users
// can put anything in an event, and one odd value must not cost the error.

type text string

func (t *text) UnmarshalJSONFrom(in *jsontext.Decoder) error {
	*t = ""
	if kind := in.PeekKind(); kind != '"' && kind != '0' { // an id can be a number
		return in.SkipValue()
	}
	token, err := in.ReadToken()
	if err != nil {
		return err
	}
	*t = text(token.String())
	return nil
}

type number float64

func (n *number) UnmarshalJSONFrom(in *jsontext.Decoder) error {
	*n = 0
	if in.PeekKind() != '0' {
		return in.SkipValue()
	}
	token, err := in.ReadToken()
	if err != nil {
		return err
	}
	if value, err := token.Float(); err == nil { // else it is too large
		*n = number(value)
	}
	return nil
}

// moment is in unix milliseconds; 0 when it is not known. Sentry writes seconds, or text.
type moment float64

func (m *moment) UnmarshalJSONFrom(in *jsontext.Decoder) error {
	if in.PeekKind() == '"' {
		var value text
		if err := value.UnmarshalJSONFrom(in); err != nil {
			return err
		}
		*m = 0
		if at, err := time.Parse(time.RFC3339, string(value)); err == nil {
			*m = moment(at.UnixMilli())
		}
		return nil
	}
	var seconds number
	err := seconds.UnmarshalJSONFrom(in)
	*m = moment(seconds * 1000)
	return err
}

// isFalse is true only when the value is false, and not when it is missing.
type isFalse bool

func (f *isFalse) UnmarshalJSONFrom(in *jsontext.Decoder) error {
	*f = in.PeekKind() == 'f'
	return in.SkipValue()
}

// maybe is for an object.
type maybe[T any] struct{ value T }

func (m *maybe[T]) UnmarshalJSONFrom(in *jsontext.Decoder) error {
	if in.PeekKind() != '{' {
		return in.SkipValue()
	}
	return json.UnmarshalDecode(in, &m.value)
}

// maxList is what is kept of a list. It is as many frames as our format has, and breadcrumbs as an SDK
// keeps by itself.
const maxList = 100

// last is the end of a list of objects: in Sentry's order the end is nearest to the error. A list can also
// be inside an object, {"values": [...]}. The rest is not kept in memory, however long the list is.
type last[T any] struct {
	list    []T
	dropped bool
}

func (l *last[T]) UnmarshalJSONFrom(in *jsontext.Decoder) error {
	switch in.PeekKind() {
	case '[':
		return l.read(in)
	case '{':
		var inside struct {
			Values listOnly[T] `json:"values"`
		}
		err := json.UnmarshalDecode(in, &inside)
		*l = last[T](inside.Values)
		return err
	}
	return in.SkipValue()
}

// listOnly stops {"values": {"values": ...}} from going deeper each time.
type listOnly[T any] last[T]

func (l *listOnly[T]) UnmarshalJSONFrom(in *jsontext.Decoder) error {
	if in.PeekKind() != '[' {
		return in.SkipValue()
	}
	return (*last[T])(l).read(in)
}

func (l *last[T]) read(in *jsontext.Decoder) error {
	*l = last[T]{}
	if _, err := in.ReadToken(); err != nil { // [
		return err
	}
	for in.PeekKind() != ']' {
		if in.PeekKind() != '{' {
			if err := in.SkipValue(); err != nil {
				return err
			}
			continue
		}
		var entry T
		if err := json.UnmarshalDecode(in, &entry); err != nil {
			return err
		}
		if len(l.list) == 2*maxList {
			l.trim()
		}
		l.list = append(l.list, entry)
	}
	l.trim()
	_, err := in.ReadToken() // ]
	return err
}

func (l *last[T]) trim() {
	if extra := len(l.list) - maxList; extra > 0 {
		l.list = l.list[:copy(l.list, l.list[extra:])]
		l.dropped = true
	}
}
