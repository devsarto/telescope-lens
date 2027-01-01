package connect

import (
	"cmp"
	"fmt"
	"strings"
	"time"
	"unicode"
	"unicode/utf16"

	"lensd/internal/alert"
)

// How many characters of each are in a task. Jira takes 255 in its title.
const (
	maxTaskTitle = 200
	maxTaskText  = 1000
)

// Line makes one line of a text, without what cannot be seen, such as a sign that turns the direction of the text. It
// is for where text stays text: nothing in it is escaped. limit is in characters, and one outside of the 65,536 first of
// Unicode, such as an emoji, counts as two: Jira does not say how it counts, and this is right in both ways.
func Line(text string, limit int) string {
	var line []rune
	size := 0
	for _, r := range strings.Join(strings.Fields(text), " ") {
		if !unicode.IsPrint(r) {
			continue
		}
		if size += utf16.RuneLen(r); size > limit {
			return string(line) + "…"
		}
		line = append(line, r)
	}
	return strings.TrimSpace(string(line))
}

// TaskTitle is never empty.
func TaskTitle(t alert.Task) string {
	return cmp.Or(Line(Title(t.Issue), maxTaskTitle), "An error without a name")
}

// TaskFacts are the lines of a task, without the link to the issue: what is a link differs by service.
func TaskFacts(t alert.Task) []string {
	facts := []string{cmp.Or(Line(Title(t.Issue), maxTaskText), "An error without a name")}
	for _, fact := range []struct{ name, value string }{
		{"Place", t.Issue.Place}, {"Environment", t.Issue.Environment}, {"Release", t.Issue.Release},
	} {
		if value := Line(fact.value, maxTaskText); value != "" {
			facts = append(facts, fact.name+": "+value)
		}
	}
	times := fmt.Sprintf("%d times", t.Issue.Count)
	if t.Issue.Count == 1 {
		times = "once"
	}
	return append(facts, fmt.Sprintf("Happened: %s, first %s, last %s", times, moment(t.Issue.FirstSeen), moment(t.LastSeen)))
}

// TaskMark is the last line of a task.
func TaskMark(t alert.Task) string {
	return "Reference: " + t.Mark + " (Lens can find this task by it, so please leave it here)"
}

func moment(t time.Time) string { return t.UTC().Format("2 Jan 2006, 15:04 MST") }
