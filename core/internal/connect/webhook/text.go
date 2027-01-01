package webhook

import (
	"fmt"
	"strings"

	"lensd/internal/alert"
	"lensd/internal/connect"
)

// How many characters of each are in the text.
const (
	maxTitle  = 200
	maxPlace  = 100
	maxShort  = 40
	maxReason = 500
)

// text has one line for each issue.
func text(n alert.Notice) string {
	var lines []string
	if m := n.Message; m != nil {
		lines = append(lines, m.Title+". "+m.Text)
		if m.Reason != "" {
			lines = append(lines, "Reason: "+connect.Code(m.Reason, maxReason))
		}
		if m.Link != "" {
			lines = append(lines, m.Link)
		}
	}
	if n.Summary != nil {
		lines = append(lines, connect.Numbers(*n.Summary), connect.Since(n))
	}
	for _, issue := range n.Issues {
		what := "New issue: "
		switch {
		case n.Summary != nil:
			what = connect.Times(issue) + ": "
		case issue.Reached:
			what = connect.Reached(issue, connect.Code(issue.Environment, maxShort)) + ": "
		case issue.CameBack:
			what = "Came back: "
		}
		lines = append(lines, what+line(issue))
	}
	if n.More > 0 {
		lines = append(lines, fmt.Sprintf("and %d more", n.More))
	}
	return strings.Join(lines, "\n")
}

func line(i alert.Issue) string {
	line := connect.Code(connect.Title(i), maxTitle)
	if i.Place != "" {
		line += " in " + connect.Code(i.Place, maxPlace)
	}
	if i.Environment != "" {
		line += ", " + connect.Code(i.Environment, maxShort)
	}
	if i.Release != "" {
		line += ", release " + connect.Code(i.Release, maxShort)
	}
	if i.Reached {
		line += ", " + connect.Known(i)
	}
	if i.Link != "" {
		line += " " + i.Link
	}
	return line
}
