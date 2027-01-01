package event

import (
	"bytes"
	"encoding/json/jsontext"
	"fmt"
)

// Fact is one of an event's Facts, its value as text.
type Fact struct{ Name, Value string }

// ReadFacts returns them in the order they were sent, or what is wrong with them. Nobody here knows the names.
func ReadFacts(facts jsontext.Value) ([]Fact, error) {
	if facts == nil {
		return nil, nil
	}
	if facts.Kind() != '{' {
		return nil, fmt.Errorf("facts: must be an object")
	}
	tokens := jsontext.NewDecoder(bytes.NewReader(facts))
	if _, err := tokens.ReadToken(); err != nil { // the {
		return nil, fmt.Errorf("facts: %w", err)
	}
	var list []Fact
	for tokens.PeekKind() != '}' {
		name, err := tokens.ReadToken()
		if err != nil {
			return nil, fmt.Errorf("facts: %w", err)
		}
		f := Fact{Name: name.String()}
		kind := tokens.PeekKind()
		if kind == '{' || kind == '[' {
			return nil, fmt.Errorf("facts.%.50s: must be text, a number, true or false", f.Name)
		}
		value, err := tokens.ReadToken()
		if err != nil {
			return nil, fmt.Errorf("facts: %w", err)
		}
		if kind == 'n' { // null is the same as left out
			continue
		}
		f.Value = value.String()
		if err := firstError(missingOrTooLong("facts: name", f.Name, maxFactName), tooLong("facts."+f.Name, f.Value, maxFactValue)); err != nil {
			return nil, err
		}
		list = append(list, f)
	}
	if len(list) > maxFacts {
		return nil, fmt.Errorf("facts: %d entries, the limit is %d", len(list), maxFacts)
	}
	return list, nil
}
