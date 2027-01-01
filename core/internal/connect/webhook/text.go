package webhook

import (
	"fmt"
	"strings"

	"lensd/internal/alert"
	"lensd/internal/connect"
)

// How many characters of each are in the text.
const (
	maxTitle = 200
	maxPlace = 100
	maxShort = 40
)

// text has one line for each issue.
func text(n alert.Notice) string {
	var lines []string
	for _, issue := range n.Issues {
		lines = append(lines, line(issue))
	}
	if n.More > 0 {
		lines = append(lines, fmt.Sprintf("and %d more", n.More))
	}
	return strings.Join(lines, "\n")
}

func line(i alert.Issue) string {
	what := "New issue"
	if i.Reached {
		what = connect.Reached(i, connect.Code(i.Environment, maxShort))
	} else if i.CameBack {
		what = "Came back"
	}
	line := what + ": " + connect.Code(connect.Title(i), maxTitle)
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
