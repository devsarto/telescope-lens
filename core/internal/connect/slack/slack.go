package slack

import (
	"context"
	"errors"
	"fmt"

	"lensd/internal/alert"
	"lensd/internal/connect"
)

// Kind is what a person sets up.
func Kind() alert.Kind {
	return alert.Kind{
		Name:  "slack",
		Title: "Slack",
		Help: "Slack gives you an address for one channel, called an incoming webhook: make an app on Slack's site, " +
			"turn on Incoming Webhooks in it, add one for your channel, and copy its address, which begins with https://hooks.slack.com/.",
		Link:    "https://docs.slack.dev/messaging/sending-messages-using-incoming-webhooks",
		Fields:  []alert.Field{{Name: "address", Label: "Address of the incoming webhook, from Slack", Secret: true, Target: true}},
		Check:   func(settings map[string]string) error { return connect.CheckAddress(settings["address"]) },
		Connect: func(settings map[string]string, near bool) alert.Channel { return slack{settings["address"], near} },
	}
}

type slack struct {
	address string
	near    bool
}

// body: Slack must not open the links to show what is behind them. The dashboard is not for Slack.
type body struct {
	Text        string `json:"text"`
	UnfurlLinks bool   `json:"unfurl_links"`
	UnfurlMedia bool   `json:"unfurl_media"`
}

const makeNew = "the address does not work any more, make a new one in Slack"

// reasons are Slack's own words for why it took nothing.
var reasons = map[string]string{
	"invalid_payload":                   "it cannot read the message",
	"no_text":                           "it cannot read the message",
	"no_service":                        makeNew,
	"no_service_id":                     makeNew,
	"no_team":                           makeNew,
	"invalid_token":                     makeNew,
	"team_disabled":                     "the workspace is turned off",
	"user_not_found":                    "the person it goes to is not there any more",
	"channel_not_found":                 "the channel is not there any more",
	"channel_is_archived":               "the channel is archived",
	"action_prohibited":                 "an administrator of the workspace does not allow it",
	"posting_to_general_channel_denied": "only administrators may write in this channel",
}

func (s slack) Send(ctx context.Context, n alert.Notice) error {
	answer, err := connect.Post(ctx, "Slack", s.address, s.near, body{Text: text(n)})
	switch {
	case err != nil && reasons[answer] != "":
		return fmt.Errorf("%w (%s): %s", err, answer, reasons[answer])
	case err == nil && answer == "":
		return errors.New("the answer of Slack is empty or was cut off")
	case err == nil && answer != "ok": // such as the page of a channel, which takes anything and shows nothing
		return fmt.Errorf("%w: this is not how Slack answers, is it the address of an incoming webhook?", alert.ErrRefused)
	case errors.Is(err, alert.ErrRefused):
		return fmt.Errorf("%w: is it the whole address of an incoming webhook?", err)
	}
	return err
}
