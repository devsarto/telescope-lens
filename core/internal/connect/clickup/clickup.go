package clickup

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"net/http"
	"net/url"
	"regexp"
	"strings"
	"time"
	"unicode"

	"lensd/internal/alert"
	"lensd/internal/connect"
)

const (
	api      = "https://api.clickup.com/api/v2"
	maxPages = 5 // of 100 tasks each
	// clocks is how far the clock of this server can be ahead of ClickUp's.
	clocks = time.Hour
)

// Kind is what a person sets up.
func Kind() alert.Kind {
	return alert.Kind{
		Name:  "clickup",
		Title: "ClickUp",
		Help: "The API token begins with pk_. It is in ClickUp under your picture, Settings, and there under Apps, or under ClickUp API, API tokens. " +
			"For the list, click it with the right mouse button in the sidebar and choose Copy link: its number is the last one in that link, after /li/.",
		Link: "https://developer.clickup.com/docs/authentication#personal-token",
		Fields: []alert.Field{
			{Name: "token", Label: "API token", Secret: true},
			{Name: "list", Label: "Number of the list"},
		},
		Check: check,
		Place: "the list",
		Tasks: func(settings map[string]string, near bool) alert.Tasks { return newClickUp(api, settings, near) },
	}
}

var listNumber = regexp.MustCompile(`^[0-9]+$`)

func check(settings map[string]string) error {
	switch {
	case settings["token"] == "" || strings.ContainsFunc(settings["token"], func(r rune) bool { return r > unicode.MaxASCII || !unicode.IsGraphic(r) || r == ' ' }):
		return errors.New("the API token is missing, or has a character that cannot be in one")
	case !listNumber.MatchString(settings["list"]):
		return errors.New("the list must be a number: the last one in the link that ClickUp copies")
	}
	return nil
}

type clickUp struct {
	connect.API
	list string
}

func newClickUp(address string, settings map[string]string, near bool) clickUp {
	return clickUp{list: settings["list"], API: connect.API{
		Who: "ClickUp", Address: address, Login: settings["token"], Near: near, Words: words,
	}}
}

func words(answer []byte) string {
	var why struct {
		Text string `json:"err"`
		Code string `json:"ECODE"`
	}
	if connect.ReadJSON(bytes.NewReader(answer), &why) != nil {
		return ""
	}
	return strings.TrimSpace(why.Text + " " + why.Code)
}

// ask explains a 401, which ClickUp also gives for a list that is not for the owner of the token.
func (c clickUp) ask(ctx context.Context, method, path string, what, into any) error {
	err := c.Ask(ctx, method, path, what, into)
	if connect.Status(err) == http.StatusUnauthorized {
		return &alert.NotDoneError{Err: errors.New("ClickUp does not accept the API token, or not for this list (401). Press “Check it” on the page of this connection to see which it is")}
	}
	return err
}

// Check asks for the account first: ClickUp can answer 401 for a list too.
func (c clickUp) Check(ctx context.Context) error {
	err := c.Ask(ctx, http.MethodGet, "/user", nil, new(struct{}))
	if connect.Status(err) == http.StatusUnauthorized {
		return errors.New("ClickUp does not accept the API token (401). Make a new one in ClickUp, and enter it on the page of this connection")
	}
	if err != nil {
		return err
	}
	var list struct {
		Archived bool `json:"archived"`
	}
	err = c.Ask(ctx, http.MethodGet, "/list/"+c.list, nil, &list)
	switch connect.Status(err) {
	case http.StatusUnauthorized, http.StatusForbidden, http.StatusNotFound:
		return fmt.Errorf("ClickUp has no list %s that the owner of the token can see", c.list)
	}
	if err == nil && list.Archived {
		return errors.New("the list is archived")
	}
	return err
}

// task is what is read of one. Its text can be in either of the two.
type task struct {
	ID          string `json:"id"`
	URL         string `json:"url"`
	Description string `json:"description"`
	Text        string `json:"text_content"`
}

func (c clickUp) Make(ctx context.Context, t alert.Task) (string, error) {
	lines := connect.TaskFacts(t)
	if t.Issue.Link != "" {
		lines = append(lines, "Open the issue in Lens: "+t.Issue.Link)
	}
	var made task
	what := map[string]string{"name": connect.TaskTitle(t), "description": strings.Join(append(lines, connect.TaskMark(t)), "\n\n")}
	if err := c.ask(ctx, http.MethodPost, "/list/"+c.list+"/task", what, &made); err != nil {
		return "", err
	}
	if made.ID == "" {
		return "", errors.New("the answer of ClickUp does not say which task it created")
	}
	return made.address(), nil
}

func (c clickUp) Find(ctx context.Context, mark string, since time.Time) (address string, found bool, err error) {
	for page := range maxPages {
		var answer struct {
			Tasks    []task `json:"tasks"`
			LastPage bool   `json:"last_page"`
		}
		query := url.Values{"include_closed": {"true"}, "page": {fmt.Sprint(page)}, "date_created_gt": {fmt.Sprint(since.Add(-clocks).UnixMilli())}}
		if err := c.ask(ctx, http.MethodGet, "/list/"+c.list+"/task?"+query.Encode(), nil, &answer); err != nil {
			return "", false, err
		}
		for _, t := range answer.Tasks {
			if strings.Contains(t.Description+" "+t.Text, mark) {
				return t.address(), true, nil
			}
		}
		if answer.LastPage || len(answer.Tasks) == 0 {
			break
		}
	}
	return "", false, nil
}

var taskPath = regexp.MustCompile(`^/t/[A-Za-z0-9_/-]{1,100}$`)

// address is that of a task for people. It is empty when it leads to another place.
func (t task) address() string {
	u, err := url.Parse(t.URL)
	if err != nil || u.Scheme != "https" || u.Host != "app.clickup.com" || u.User != nil || !taskPath.MatchString(u.EscapedPath()) {
		return ""
	}
	return "https://app.clickup.com" + u.Path
}
