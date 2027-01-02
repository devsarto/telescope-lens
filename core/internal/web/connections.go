package web

import (
	"context"
	"errors"
	"net/http"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"lensd/internal/alert"
	"lensd/internal/client"
)

const connectionsPath = "/connections"

func (w *Web) addConnections(routes *http.ServeMux) {
	routes.HandleFunc("GET "+connectionsPath, w.page(w.listConnections))
	routes.HandleFunc("GET "+connectionsPath+"/add", w.page(w.askConnection))
	routes.HandleFunc("POST "+connectionsPath+"/add", w.forUser(w.addConnection))
	routes.HandleFunc("GET "+connectionsPath+"/{id}", w.page(w.showConnection))
	routes.HandleFunc("POST "+connectionsPath+"/{id}", w.forUser(w.changeConnection))
	routes.HandleFunc("POST "+connectionsPath+"/{id}/test", w.forUser(w.testConnection))
	routes.HandleFunc("POST "+connectionsPath+"/{id}/rules", w.forUser(w.changeRules))
	routes.HandleFunc("GET "+connectionsPath+"/{id}/remove", w.page(w.askRemoval))
	routes.HandleFunc("POST "+connectionsPath+"/{id}/remove", w.change(w.removeConnection))
}

// fact is one line about a connection.
type fact struct{ Name, Value string }

// connection is one as the pages show it.
type connection struct {
	alert.Connection
	Service alert.Kind // without fields when this lensd does not know it
	Facts   []fact     // what it is set to
}

// Address is the page of the connection.
func (c connection) Address() string { return connectionsPath + "/" + c.ID }

func (w *Web) newConnection(c alert.Connection) connection {
	shown := connection{Connection: c}
	if shown.Name == "" { // it is damaged
		shown.Name = "No name"
	}
	shown.Service, _ = w.service(c.Kind)
	if shown.Service.Title == "" {
		shown.Service.Title = c.Kind
	}
	for _, f := range shown.Service.Fields {
		shown.Facts = append(shown.Facts, fact{Name: f.Label, Value: valueOf(f, c)})
	}
	return shown
}

// valueOf is what people see of a field.
func valueOf(f alert.Field, c alert.Connection) string {
	value := c.Settings[f.Name]
	switch {
	case slices.Contains(c.Stored, f.Name):
		return "Secret, never shown"
	case f.Secret && c.Problem != "":
		return "Cannot be read"
	case value == "":
		return "Empty"
	}
	for _, choice := range f.Choices {
		if strings.EqualFold(choice.Value, value) {
			return choice.Label
		}
	}
	return value
}

func (w *Web) service(name string) (alert.Kind, error) {
	for _, kind := range w.alerts.Kinds() {
		if kind.Name == name {
			return kind, nil
		}
	}
	return alert.Kind{}, errNoPage
}

func (w *Web) listConnections(r *http.Request) (view, error) {
	all, err := w.alerts.Connections(r.Context())
	if err != nil {
		return view{}, err
	}
	shown := struct {
		Services   []connection
		Repository string
	}{Repository: w.settings.Repository.String()}
	for _, c := range all {
		shown.Services = append(shown.Services, w.newConnection(c))
	}
	return view{Template: "connections.html", Title: "Connections", Section: connectionsPath, Data: shown}, nil
}

// connectionForm is what a person fills in.
type connectionForm struct {
	Name    string
	Fields  []formField
	Problem string // what is wrong with what was sent
}

type formField struct {
	alert.Field
	Hidden    bool   // it is a secret, or has the text of one
	Value     string // never that of a secret
	Note      string
	CanForget bool // a secret is stored that the connection can be without
	Forget    bool // the box for that is ticked
}

// Options are the choices, with the one that is set.
func (f formField) Options() []choice {
	var all []choice
	for _, c := range f.Choices {
		all = append(all, choice{c, strings.EqualFold(c.Value, f.Value)})
	}
	return all
}

type choice struct {
	alert.Choice
	Current bool
}

// newForm shows what is set. c is empty for a new connection.
func newForm(kind alert.Kind, c alert.Connection) connectionForm {
	form := connectionForm{Name: c.Name}
	for _, f := range kind.Fields {
		stored := slices.Contains(c.Stored, f.Name)
		lost := f.Secret && !stored && c.Problem != ""
		one := formField{Field: f, Hidden: f.Secret || stored, CanForget: (stored || lost) && !f.Target}
		switch {
		case stored:
			one.Note = noteForStored(kind, f)
		case lost:
			one.Note = "What is stored cannot be read. Enter it again."
		case f.Secret:
			one.Note = "It is a secret: stored encrypted, and never shown again."
		default:
			one.Value = c.Settings[f.Name]
		}
		form.Fields = append(form.Fields, one)
	}
	return form
}

// given is what a browser has sent.
type given struct {
	name     string
	settings map[string]string
	forget   []string // the fields whose stored secret is not wanted any more
}

// readForm fails when there is more than withHeaders lets through.
func readForm(r *http.Request) error {
	if err := r.ParseForm(); err != nil {
		return &alert.WrongError{Err: errors.New("this is too much text, or it did not arrive whole. Nothing was saved")}
	}
	return nil
}

func givenTo(kind alert.Kind, r *http.Request) given {
	g := given{name: r.PostFormValue("name"), settings: map[string]string{}}
	for _, f := range kind.Fields {
		g.settings[f.Name] = r.PostFormValue("field." + f.Name)
		if r.PostFormValue("forget."+f.Name) != "" {
			g.forget = append(g.forget, f.Name)
		}
	}
	return g
}

// onlyServer has nothing in it that can be a secret: no path, no user and nothing after a ? or #.
var onlyServer = regexp.MustCompile(`^(https?://)?[^/@?#\\]+/?$`)

// again is the form for somebody who has to put something right. No secret goes back to the browser.
func (g given) again(form connectionForm, wrong *alert.WrongError) connectionForm {
	var secrets []string
	for _, f := range form.Fields {
		if f.Hidden {
			secrets = append(secrets, g.settings[f.Name])
		}
	}
	// An address can be a secret that was put in the wrong place. In a field for an address, that of a server is none.
	safe := func(name, text string, isTarget bool) bool {
		return !slices.Contains(wrong.Hide, name) && (isTarget && onlyServer.MatchString(text) || !isTarget && !strings.Contains(text, "://")) &&
			!slices.ContainsFunc(secrets, func(secret string) bool { return alert.Repeats(text, secret) })
	}
	form.Problem, form.Name = wrong.Error(), ""
	if safe(alert.NameField, g.name, false) {
		form.Name = g.name
	}
	for i := range form.Fields {
		f := &form.Fields[i]
		typed := g.settings[f.Name]
		f.Forget = slices.Contains(g.forget, f.Name)
		switch {
		case !f.Hidden && safe(f.Name, typed, f.Target):
			f.Value = typed
		case typed != "":
			f.Value, f.Note = "", "Enter this again: what you typed here was not kept."
		}
	}
	return form
}

type addPage struct {
	Kinds []alert.Kind // to choose from; empty when Kind was chosen
	Kind  alert.Kind
	Form  connectionForm
}

// askConnection is /connections/add, and with ?kind=slack the form for that.
func (w *Web) askConnection(r *http.Request) (view, error) {
	name := r.FormValue("kind")
	if name == "" {
		return addView(addPage{Kinds: w.alerts.Kinds()}), nil
	}
	kind, err := w.service(name)
	form := newForm(kind, alert.Connection{Name: kind.Title})
	return addView(addPage{Kind: kind, Form: form}), err
}

func addView(p addPage) view {
	return view{Template: "connectionadd.html", Title: "Add a connection", Section: connectionsPath, Data: p}
}

func (w *Web) addConnection(rw http.ResponseWriter, r *http.Request, who visitor) error {
	tooMuch := readForm(r)
	kind, err := w.service(r.FormValue("kind")) // it is in the address, so it is there without a form too
	if err != nil {
		return err
	}
	g, id := givenTo(kind, r), ""
	if err = tooMuch; err == nil {
		id, err = w.setUp.Add(r.Context(), kind.Name, g.name, g.settings)
	}
	if wrong, ok := errors.AsType[*alert.WrongError](err); ok {
		w.show(rw, http.StatusUnprocessableEntity, who, addView(addPage{Kind: kind, Form: g.again(newForm(kind, alert.Connection{}), wrong)}))
		return nil
	}
	if err == nil {
		http.Redirect(rw, r, connectionsPath+"/"+id+"?saved=yes", http.StatusSeeOther)
	}
	return err
}

type connectionPage struct {
	connection
	Form       connectionForm
	RulesForm  rulesForm
	Saved      bool   // just now
	RulesSaved bool   // just now
	Tested     bool   // just now
	TestMissed string // who did not get the test, when others did
	TestFailed string // why
	TestCut    bool   // the time for a test was over
	TestLater  bool   // there were too many
}

func (w *Web) readConnection(ctx context.Context, id string) (connectionPage, error) {
	c, err := w.alerts.Connection(ctx, id)
	if err != nil {
		return connectionPage{}, err
	}
	p := connectionPage{connection: w.newConnection(c)}
	p.Form, p.RulesForm = newForm(p.Service, c), newRulesForm(c.Rules)
	return p, nil
}

// noteForStored says when a secret that is stored can stay.
func noteForStored(kind alert.Kind, secret alert.Field) string {
	var targets []string
	for _, f := range kind.Fields {
		if f.Target && f.Name != secret.Name {
			targets = append(targets, "“"+f.Label+"”")
		}
	}
	note := "One is stored, and never shown. Leave this empty to keep it."
	if len(targets) > 0 {
		note += " But enter it again when you change " + strings.Join(targets, " or ") + ": it would go to another place then."
	}
	return note
}

func (p connectionPage) view() view {
	return view{Template: "connection.html", Title: p.Name, Section: connectionsPath, Data: p}
}

func (w *Web) showConnection(r *http.Request) (view, error) {
	p, err := w.readConnection(r.Context(), r.PathValue("id"))
	saved := r.FormValue("saved")
	p.Saved, p.RulesSaved = saved == "yes", saved == "rules"
	return p.view(), err
}

func (w *Web) changeConnection(rw http.ResponseWriter, r *http.Request, who visitor) error {
	p, err := w.readConnection(r.Context(), r.PathValue("id"))
	if err != nil {
		return err
	}
	err = readForm(r)
	g := givenTo(p.Service, r)
	if err == nil {
		err = w.setUp.Change(r.Context(), p.ID, g.name, g.settings, g.forget...)
	}
	if wrong, ok := errors.AsType[*alert.WrongError](err); ok {
		p.Form = g.again(p.Form, wrong)
		w.show(rw, http.StatusUnprocessableEntity, who, p.view())
		return nil
	}
	if err == nil {
		http.Redirect(rw, r, p.Address()+"?saved=yes", http.StatusSeeOther)
	}
	return err
}

// testConnection waits for the service without holding anything that others need: no connection to the database, and no
// turn.
func (w *Web) testConnection(rw http.ResponseWriter, r *http.Request, who visitor) error {
	p, err := w.readConnection(r.Context(), r.PathValue("id"))
	if err != nil {
		return err
	}
	if wait := take(w.tests, w.allTests, sessionOf(r)); wait > 0 {
		rw.Header().Set("Retry-After", strconv.Itoa(int(wait/time.Second)+1))
		p.TestLater = true
		w.show(rw, http.StatusTooManyRequests, who, p.view())
		return nil
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(r.Context()), w.testTimeout)
	defer cancel()
	failure := w.setUp.Try(ctx, p.ID)
	after, cancel := limited(r) // the time of the page's first queries is over
	defer cancel()
	if p, err = w.readConnection(after, p.ID); err != nil { // with how the test went
		return err
	}
	p.Tested = true
	if _, partly := errors.AsType[*alert.PartlyError](failure); partly {
		p.TestMissed = alert.Reason(failure)
	} else if failure != nil {
		p.TestFailed, p.TestCut = alert.Reason(failure), ctx.Err() != nil
	}
	w.show(rw, http.StatusOK, who, p.view())
	return nil
}

// take counts what asks a service somewhere, or returns how long to wait.
func take(own, all *client.PerMinute, session string) time.Duration {
	now := time.Now()
	if wait := own.Take(session, now); wait > 0 {
		return wait
	}
	return all.Take("", now)
}

func (w *Web) askRemoval(r *http.Request) (view, error) {
	p, err := w.readConnection(r.Context(), r.PathValue("id"))
	return view{Template: "connectionremove.html", Title: "Remove " + p.Name, Section: connectionsPath, Data: p}, err
}

func (w *Web) removeConnection(r *http.Request) (string, error) {
	return connectionsPath, w.setUp.Remove(r.Context(), r.PathValue("id"))
}
