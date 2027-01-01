package webhook

import (
	"context"

	"lensd/internal/alert"
	"lensd/internal/connect"
)

// Kind is what a person sets up.
func Kind() alert.Kind {
	return alert.Kind{
		Name:    "webhook",
		Fields:  []alert.Field{{Name: "address", Label: "Address of the webhook", Secret: true}},
		Check:   func(settings map[string]string) error { return connect.CheckAddress(settings["address"]) },
		Connect: func(settings map[string]string) alert.Channel { return webhook{settings["address"]} },
	}
}

type webhook struct{ address string }

type body struct {
	Text   string        `json:"text"`
	Issues []alert.Issue `json:"issues"`
	More   int           `json:"more"`
}

func (w webhook) Send(ctx context.Context, n alert.Notice) error {
	_, err := connect.Post(ctx, "the webhook", w.address, body{Text: text(n), Issues: n.Issues, More: n.More})
	return err
}
