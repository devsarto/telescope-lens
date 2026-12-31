package sentry

import (
	"strings"

	"lensd/internal/event"
)

// breadcrumb is something that happened on the page before the error.
type breadcrumb struct {
	Timestamp moment `json:"timestamp"`
	Type      text   `json:"type"`
	Category  text   `json:"category"`
	Level     text   `json:"level"`
	Message   text   `json:"message"`
	Data      maybe[struct {
		Method text `json:"method"`
		URL    text `json:"url"`
		Status text `json:"status_code"`
		From   text `json:"from"`
		To     text `json:"to"`
	}] `json:"data"`
}

// maxAt is the furthest a step can be from its error: a year.
const maxAt = 365 * 24 * 60 * 60 * 1000

func (p *payload) timeline() []event.Step {
	var steps []event.Step
	for _, b := range p.Breadcrumbs.list {
		step := event.Step{Type: b.stepType(), Text: b.text()}
		// Both times come from the browser's clock, so it does not matter whether that is right.
		if b.Timestamp != 0 && p.Timestamp != 0 {
			step.At = min(maxAt, max(-maxAt, float64(b.Timestamp-p.Timestamp)))
		}
		steps = append(steps, step)
	}
	return steps
}

func (b breadcrumb) stepType() event.StepType {
	switch kind := firstOf(b.Category, b.Type); kind {
	case "fetch", "xhr", "http":
		return "http"
	case "", "console", "default", "query", "error": // in our format query and error refer to a list
		return "log"
	default:
		return event.StepType(kind) // ui.click, navigation
	}
}

func (b breadcrumb) text() string {
	data := b.Data.value
	switch {
	case data.URL != "":
		return strings.TrimSpace(string(data.Method + " " + withoutQuery(data.URL) + " " + data.Status))
	case data.From != "" || data.To != "":
		return string(withoutQuery(data.From) + " to " + withoutQuery(data.To))
	case b.Category == "console" && b.Level != "":
		return string(b.Level + ": " + b.Message)
	}
	return string(b.Message)
}
