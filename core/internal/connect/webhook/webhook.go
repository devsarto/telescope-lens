package webhook

import (
	"context"

	"lensd/internal/alert"
	"lensd/internal/connect"
)

// Kind is what a person sets up.
func Kind() alert.Kind {
	return alert.Kind{
		Name:  "webhook",
		Title: "Webhook",
		Help: "This is for a program of your own, or a chat that reads messages as Slack does: " +
			"enter the address where it takes them, and it gets each alert as JSON.",
		Link:    "https://github.com/devsarto/telescope-lens/blob/main/core/internal/connect/webhook/doc.go",
		Fields:  []alert.Field{{Name: "address", Label: "Address of the webhook", Secret: true, Target: true}},
		Check:   func(settings map[string]string) error { return connect.CheckAddress(settings["address"]) },
		Connect: func(settings map[string]string, near bool) alert.Channel { return webhook{settings["address"], near} },
	}
}

type webhook struct {
	address string
	near    bool
}

type body struct {
	Text    string         `json:"text"`
	Issues  []alert.Issue  `json:"issues"`
	More    int            `json:"more"`
	Summary *alert.Summary `json:"summary,omitzero"`
	Message *alert.Message `json:"message,omitzero"`
}

func (w webhook) Send(ctx context.Context, n alert.Notice) error {
	_, err := connect.Post(ctx, "the webhook", w.address, w.near, body{Text: text(n), Issues: n.Issues, More: n.More, Summary: n.Summary, Message: n.Message})
	return err
}
