package connect

import (
	"fmt"

	"lensd/internal/alert"
)

// Numbers is the first line of a daily summary. It has no text from an application.
func Numbers(s alert.Summary) string {
	return fmt.Sprintf("Daily summary: %d new, %d came back, %d open", s.New, s.CameBack, s.Open)
}

// Since is its second line, before the issues of the notice.
func Since(n alert.Notice) string {
	text := "Since " + n.Summary.Since.Format("2 January, 15:04")
	if len(n.Issues) == 0 {
		return text + " no error happened."
	}
	return text + " these happened most:"
}

// Times says how often an issue happened.
func Times(i alert.Issue) string {
	switch {
	case i.AtLeast:
		return fmt.Sprintf("at least %d times", i.Count)
	case i.Count == 1:
		return "once"
	}
	return fmt.Sprintf("%d times", i.Count)
}
