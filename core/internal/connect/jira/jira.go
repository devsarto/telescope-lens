package jira

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json/jsontext"
	"errors"
	"fmt"
	"maps"
	"net/http"
	"net/url"
	"regexp"
	"slices"
	"strings"
	"time"
	"unicode"

	"lensd/internal/alert"
	"lensd/internal/connect"
)

// Kind is what a person sets up.
func Kind() alert.Kind {
	return alert.Kind{
		Name:  "jira",
		Title: "Jira",
		Help: "The address is what you see when Jira Cloud is open, such as https://example.atlassian.net. Make the API token on " +
			"id.atlassian.com under Security, API tokens, with “Create API token” and not the one with scopes. " +
			"From 1 March 2027 Atlassian ends a token that was not used for 90 days. " +
			"The project key is the part before the number of each task, such as SHOP in SHOP-12, and the type is one that the project has, such as Task or Bug.",
		Link: "https://support.atlassian.com/atlassian-account/docs/manage-api-tokens-for-your-atlassian-account/",
		Fields: []alert.Field{
			{Name: "site", Label: "Address of your Jira", Target: true},
			{Name: "email", Label: "E-mail of the account that the token is from"},
			{Name: "token", Label: "API token", Secret: true},
			{Name: "project", Label: "Project key"},
			{Name: "type", Label: "Type of task"},
		},
		Check: check,
		Place: "the project and the type of task",
		Tasks: func(settings map[string]string, near bool) alert.Tasks { return newJira(settings, near) },
	}
}

var projectKey = regexp.MustCompile(`^[A-Za-z][A-Za-z0-9_]*$`)

func check(settings map[string]string) error {
	site, err := url.Parse(strings.TrimSuffix(settings["site"], "/"))
	switch {
	case err != nil || site.Scheme != "https" || site.Hostname() == "" || site.Scheme+"://"+site.Host != strings.TrimSuffix(settings["site"], "/"):
		return errors.New("the address of Jira must be like https://example.atlassian.net, with nothing after the name")
	case !strings.Contains(settings["email"], "@"):
		return errors.New("the e-mail is missing, or is not one")
	case settings["token"] == "" || strings.ContainsFunc(settings["token"], unicode.IsSpace):
		return errors.New("the API token is missing, or has a space in it")
	case !projectKey.MatchString(settings["project"]):
		return errors.New("the project key must be letters and digits, such as SHOP: it is the part before the number of each task")
	case settings["type"] == "":
		return errors.New("the type of the tasks is missing, such as Task")
	}
	return nil
}

type jira struct {
	connect.API
	project string
	kind    string // the type of the tasks
}

func newJira(settings map[string]string, near bool) jira {
	login := base64.StdEncoding.EncodeToString([]byte(settings["email"] + ":" + settings["token"]))
	return jira{project: strings.ToUpper(settings["project"]), kind: settings["type"], API: connect.API{
		Who: "Jira", Address: strings.TrimSuffix(settings["site"], "/"), Login: "Basic " + login, Near: near,
		Words: words, Secrets: []string{settings["token"], login},
	}}
}

// words puts Jira's two lists together. The second is by field, and the name that people know is mostly in its text.
func words(answer []byte) string {
	var why struct {
		General []string          `json:"errorMessages"`
		Fields  map[string]string `json:"errors"`
	}
	if connect.ReadJSON(bytes.NewReader(answer), &why) != nil {
		return ""
	}
	for _, field := range slices.Sorted(maps.Keys(why.Fields)) {
		why.General = append(why.General, field+": "+why.Fields[field])
	}
	return strings.Join(why.General, " ")
}

func (j jira) ask(ctx context.Context, method, path string, what, into any) error {
	err := j.Ask(ctx, method, path, what, into)
	if connect.Status(err) == http.StatusUnauthorized {
		return &alert.NotDoneError{Err: errors.New("the e-mail and the token are not accepted by Jira (401). A token with scopes does not work here. Others end after a year at most and, from 1 March 2027, after 90 days without use. Look at the e-mail, or make a new token and enter it on the page of this connection")}
	}
	return err
}

// Check asks for the account first: a login that is wrong can look like a project that is not there.
func (j jira) Check(ctx context.Context) error {
	if err := j.ask(ctx, http.MethodGet, "/rest/api/3/myself", nil, new(struct{})); err != nil {
		return err
	}
	_, err := j.typeID(ctx)
	return err
}

// typeID finds the type among those that the account may make in the project.
func (j jira) typeID(ctx context.Context) (string, error) {
	var found struct {
		Types []struct {
			ID      string `json:"id"`
			Name    string `json:"name"`
			Subtask bool   `json:"subtask"`
		} `json:"issueTypes"`
	}
	err := j.ask(ctx, http.MethodGet, "/rest/api/3/issue/createmeta/"+url.PathEscape(j.project)+"/issuetypes?maxResults=200", nil, &found)
	if status := connect.Status(err); status == http.StatusNotFound || status == http.StatusForbidden || err == nil && len(found.Types) == 0 {
		return "", fmt.Errorf("there is no project %s in Jira in which this account may create tasks", j.project)
	}
	if err != nil {
		return "", err
	}
	var names []string
	for _, t := range found.Types {
		if t.Subtask { // it needs a task above it
			continue
		}
		if strings.EqualFold(t.Name, j.kind) {
			return t.ID, nil
		}
		names = append(names, t.Name)
	}
	return "", errors.New(connect.Line("the project has no such type of task. It has: "+strings.Join(names, ", "), 500))
}

func (j jira) Make(ctx context.Context, t alert.Task) (string, error) {
	kind, err := j.typeID(ctx)
	if err != nil {
		return "", &alert.NotDoneError{Err: err}
	}
	var made struct {
		Key string `json:"key"`
	}
	task := map[string]any{"fields": map[string]any{
		"project":     map[string]string{"key": j.project},
		"issuetype":   map[string]string{"id": kind},
		"summary":     connect.TaskTitle(t),
		"description": description(t),
	}}
	if err := j.ask(ctx, http.MethodPost, "/rest/api/3/issue", task, &made); err != nil {
		return "", err
	}
	if made.Key == "" {
		return "", errors.New("the answer of Jira does not say which task it created")
	}
	return j.address(made.Key), nil
}

func (j jira) Find(ctx context.Context, mark string, _ time.Time) (address string, found bool, err error) {
	var answer struct {
		Issues []struct {
			Key    string `json:"key"`
			Fields struct {
				Description jsontext.Value `json:"description"`
			} `json:"fields"`
		} `json:"issues"`
	}
	query := url.Values{"jql": {`description ~ "` + mark + `"`}, "fields": {"description"}, "maxResults": {"10"}}
	if err := j.ask(ctx, http.MethodGet, "/rest/api/3/search/jql?"+query.Encode(), nil, &answer); err != nil {
		return "", false, err
	}
	for _, issue := range answer.Issues { // the search also finds what is only like it
		if strings.Contains(string(issue.Fields.Description), mark) {
			return j.address(issue.Key), true, nil
		}
	}
	return "", false, nil
}

var taskKey = regexp.MustCompile(`^[A-Z][A-Z0-9_]*-[0-9]+$`)

// address is that of a task for people. It is empty for a key that is none.
func (j jira) address(key string) string {
	if !taskKey.MatchString(key) {
		return ""
	}
	return j.Address + "/browse/" + key
}

// node is a part of a text in Atlassian's document format.
type node struct {
	Type    string `json:"type"`
	Version int    `json:"version,omitzero"`
	Text    string `json:"text,omitzero"`
	Marks   []mark `json:"marks,omitempty"`
	Content []node `json:"content,omitempty"`
}

type mark struct {
	Type  string            `json:"type"`
	Attrs map[string]string `json:"attrs"`
}

func description(t alert.Task) node {
	paragraph := func(text node) node { return node{Type: "paragraph", Content: []node{text}} }
	all := node{Type: "doc", Version: 1}
	for _, fact := range connect.TaskFacts(t) {
		all.Content = append(all.Content, paragraph(node{Type: "text", Text: fact}))
	}
	if t.Issue.Link != "" {
		all.Content = append(all.Content, paragraph(node{Type: "text", Text: "Open the issue in Lens",
			Marks: []mark{{Type: "link", Attrs: map[string]string{"href": t.Issue.Link}}}}))
	}
	all.Content = append(all.Content, paragraph(node{Type: "text", Text: connect.TaskMark(t)}))
	return all
}
