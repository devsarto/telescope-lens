package mail

import (
	"fmt"
	"strings"
	"unicode"

	"lensd/internal/alert"
	"lensd/internal/connect"
)

// How many characters of each are shown.
const (
	maxTitle   = 300
	maxPlace   = 100
	maxShort   = 40
	maxSubject = 100 // the class in the subject
	maxReason  = 500
)

// subject has no message: that is often long, and can contain what should not be read on a locked telephone.
func subject(n alert.Notice) string {
	if n.Summary != nil {
		return connect.Numbers(*n.Summary)
	}
	if n.Message != nil {
		return n.Message.Title
	}
	if len(n.Issues) != 1 || n.More > 0 {
		return connect.Many(n)
	}
	issue := n.Issues[0]
	line := what(issue) + ": " + clean(issue.Class, maxSubject)
	if issue.Place != "" {
		line += " in " + clean(issue.Place, maxPlace)
	}
	return line
}

func text(n alert.Notice, missing []string) string {
	var parts []string
	if n.Summary != nil {
		parts = summary(n)
	} else if n.Message != nil {
		parts = message(*n.Message)
	} else if len(n.Issues) == 1 && n.More == 0 {
		parts = single(n.Issues[0])
	} else {
		parts = list(n)
	}
	if len(missing) > 0 {
		parts = append(parts, "The mail server did not take this mail for: "+strings.Join(missing, ", "))
	}
	return strings.Join(parts, "\n\n") + "\n"
}

// What an application wrote is never at the beginning of a line, where the words of Lens are.

func summary(n alert.Notice) []string {
	parts := []string{connect.Numbers(*n.Summary), connect.Since(n)}
	for _, issue := range n.Issues {
		parts = append(parts, item("", issue))
	}
	if n.Link != "" {
		parts = append(parts, "All issues: "+n.Link)
	}
	return parts
}

func message(m alert.Message) []string {
	parts := []string{m.Title, m.Text}
	if m.Reason != "" {
		parts = append(parts, "Reason: "+clean(m.Reason, maxReason))
	}
	if m.Link != "" {
		parts = append(parts, "Open it in Lens: "+m.Link)
	}
	return parts
}

// item is one issue of several.
func item(what string, issue alert.Issue) string {
	text := "- " + what + clean(connect.Title(issue), maxTitle) + "\n  " + facts(issue)
	if issue.Link != "" {
		text += "\n  " + issue.Link
	}
	return text
}

func single(issue alert.Issue) []string {
	title := "New issue"
	if issue.Reached {
		title = what(issue)
	} else if issue.CameBack {
		title = "Came back after it was resolved"
	}
	parts := []string{title, "  " + clean(connect.Title(issue), maxTitle) + "\n  " + facts(issue)}
	if issue.Link != "" {
		parts = append(parts, "Open it in Lens: "+issue.Link)
	}
	return parts
}

func list(n alert.Notice) []string {
	parts := []string{connect.Many(n)}
	for _, issue := range n.Issues {
		parts = append(parts, item(what(issue)+": ", issue))
	}
	if n.More > 0 {
		more := fmt.Sprintf("and %d more", n.More)
		if n.Link != "" {
			more += ": " + n.Link
		}
		parts = append(parts, more)
	}
	return parts
}

func what(issue alert.Issue) string {
	if issue.Reached {
		return connect.Reached(issue, clean(issue.Environment, maxShort))
	}
	if issue.CameBack {
		return "Came back"
	}
	return "New"
}

// facts is where it happened and how often.
func facts(issue alert.Issue) string {
	var all []string
	if issue.Place != "" {
		all = append(all, "in "+clean(issue.Place, maxPlace))
	}
	if issue.Environment != "" {
		all = append(all, "on "+clean(issue.Environment, maxShort))
	}
	if issue.Release != "" {
		all = append(all, "release "+clean(issue.Release, maxShort))
	}
	if issue.Reached {
		all = append(all, connect.Known(issue))
	}
	return strings.Join(append(all, connect.Times(issue)), ", ")
}

// clean makes one line of text from an application, without signs that cannot be seen, such as one that turns the
// direction of the text. limit is in characters.
func clean(text string, limit int) string {
	var plain []rune
	for _, r := range strings.Join(strings.Fields(text), " ") {
		if !unicode.IsPrint(r) {
			continue
		}
		if len(plain) == limit {
			return string(plain) + "…"
		}
		plain = append(plain, r)
	}
	if len(plain) == 0 {
		return "?"
	}
	return string(plain)
}
