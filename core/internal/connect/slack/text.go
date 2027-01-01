package slack

import (
	"fmt"
	"strings"

	"lensd/internal/alert"
	"lensd/internal/connect"
)

// How many characters of each are shown. Slack cuts a message at 40,000, escaped signs included.
const (
	maxTitle  = 300
	maxListed = 120 // the title, when there are several issues
	maxPlace  = 100
	maxShort  = 40
	maxReason = 500
)

func text(n alert.Notice) string {
	if n.Summary != nil {
		return summary(n)
	}
	if n.Message != nil {
		return message(*n.Message)
	}
	if len(n.Issues) == 1 && n.More == 0 {
		return single(n.Issues[0])
	}
	lines := []string{"*" + connect.Many(n) + "*"}
	for _, issue := range n.Issues {
		what := "New"
		if issue.Reached {
			what = reached(issue)
		} else if issue.CameBack {
			what = "Came back"
		}
		lines = append(lines, "• "+what+": "+connect.Code(connect.Title(issue), maxListed)+", "+facts(issue)+link(", ", issue.Link, "open"))
	}
	if n.More > 0 {
		lines = append(lines, fmt.Sprintf("and %d more", n.More)+link(": ", n.Link, "open all"))
	}
	return strings.Join(lines, "\n")
}

func message(m alert.Message) string {
	text := "*" + m.Title + "*\n" + m.Text
	if m.Reason != "" {
		text += "\nReason: " + connect.Code(m.Reason, maxReason)
	}
	return text + link("\n", m.Link, "Open it in Lens")
}

func summary(n alert.Notice) string {
	lines := []string{"*" + connect.Numbers(*n.Summary) + "*", connect.Since(n)}
	for _, issue := range n.Issues {
		lines = append(lines, "• "+connect.Code(connect.Title(issue), maxListed)+", "+facts(issue)+link(", ", issue.Link, "open"))
	}
	return strings.Join(lines, "\n") + link("\n", n.Link, "Open all issues")
}

func single(issue alert.Issue) string {
	what := "New issue"
	if issue.Reached {
		what = reached(issue)
	} else if issue.CameBack {
		what = "Came back after it was resolved"
	}
	return "*" + what + "*\n" + connect.Code(connect.Title(issue), maxTitle) + "\n" + facts(issue) + link("\n", issue.Link, "Open it in Lens")
}

func reached(issue alert.Issue) string {
	return connect.Reached(issue, connect.Code(issue.Environment, maxShort))
}

// facts is where it happened and how often.
func facts(issue alert.Issue) string {
	var all []string
	if issue.Place != "" {
		all = append(all, "in "+connect.Code(issue.Place, maxPlace))
	}
	if issue.Environment != "" {
		all = append(all, "on "+connect.Code(issue.Environment, maxShort))
	}
	if issue.Release != "" {
		all = append(all, "release "+connect.Code(issue.Release, maxShort))
	}
	if issue.Reached {
		all = append(all, connect.Known(issue))
	}
	return strings.Join(append(all, connect.Times(issue)), ", ")
}

// link is nothing when it is not known where the dashboard is.
func link(before, address, words string) string {
	if address == "" {
		return ""
	}
	return before + "<" + address + "|" + words + ">"
}
