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
)

func text(n alert.Notice) string {
	if len(n.Issues) == 1 && n.More == 0 {
		return single(n.Issues[0])
	}
	lines := []string{fmt.Sprintf("*%d issues are new or came back*", len(n.Issues)+n.More)}
	for _, issue := range n.Issues {
		what := "New"
		if issue.CameBack {
			what = "Came back"
		}
		lines = append(lines, "• "+what+": "+connect.Code(connect.Title(issue), maxListed)+", "+facts(issue)+link(", ", issue.Link, "open"))
	}
	if n.More > 0 {
		lines = append(lines, fmt.Sprintf("and %d more", n.More)+link(": ", n.Link, "open all"))
	}
	return strings.Join(lines, "\n")
}

func single(issue alert.Issue) string {
	what := "New issue"
	if issue.CameBack {
		what = "Came back after it was resolved"
	}
	return "*" + what + "*\n" + connect.Code(connect.Title(issue), maxTitle) + "\n" + facts(issue) + link("\n", issue.Link, "Open it in Lens")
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
	if issue.Count == 1 {
		return strings.Join(append(all, "once"), ", ")
	}
	return strings.Join(append(all, fmt.Sprintf("%d times", issue.Count)), ", ")
}

// link is nothing when it is not known where the dashboard is.
func link(before, address, words string) string {
	if address == "" {
		return ""
	}
	return before + "<" + address + "|" + words + ">"
}
