package web

import (
	"context"
	"errors"
	"net/http"
	"slices"
	"strconv"
	"strings"
	"time"

	"lensd/internal/alert"
)

const connectionsPath = "/connections"

func (w *Web) addConnections(routes *http.ServeMux) {
	routes.HandleFunc("GET "+connectionsPath, w.page(w.listConnections))
	routes.HandleFunc("GET "+connectionsPath+"/add", w.page(w.askConnection))
	routes.HandleFunc("POST "+connectionsPath+"/add", w.forUser(w.addConnection))
	routes.HandleFunc("GET "+connectionsPath+"/{id}", w.page(w.showConnection))
	routes.HandleFunc("POST "+connectionsPath+"/{id}", w.forUser(w.changeConnection))
	routes.HandleFunc("POST "+connectionsPath+"/{id}/test", w.forUser(w.testConnection))
	routes.HandleFunc("GET "+connectionsPath+"/{id}/remove", w.page(w.askRemoval))
	routes.HandleFunc("POST "+connectionsPath+"/{id}/remove", w.change(w.removeConnection))
}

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
		one := fact{Name: f.Label, Value: c.Settings[f.Name]}
		switch {
		case f.Secret:
			one.Value = "Secret, never shown"
		case one.Value == "":
			one.Value = "Empty"
		}
		shown.Facts = append(shown.Facts, one)
	}
	return shown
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
	var shown []connection
	for _, c := range all {
		shown = append(shown, w.newConnection(c))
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
	Value string // never that of a secret
	Note  string
}

// given is what a browser has sent.
type given struct {
	name     string
	settings map[string]string
}

func readForm(rw http.ResponseWriter, r *http.Request) error {
	r.Body = http.MaxBytesReader(rw, r.Body, maxForm)
	if err := r.ParseForm(); err != nil {
		return &alert.WrongError{Err: errors.New("this is too much text, or it did not arrive whole. Nothing was saved")}
	}
	return nil
}

func givenTo(kind alert.Kind, r *http.Request) given {
	g := given{name: r.PostFormValue("name"), settings: map[string]string{}}
	for _, f := range kind.Fields {
		g.settings[f.Name] = r.PostFormValue("field." + f.Name)
	}
	return g
}

// again is the form for somebody who has to put something right. No secret goes back to the browser.
func (g given) again(kind alert.Kind, problem error) connectionForm {
	form := connectionForm{Name: g.safe(kind, g.name), Problem: problem.Error()}
	for _, f := range kind.Fields {
		one := formField{Field: f}
		switch {
		case !f.Secret:
			one.Value = g.safe(kind, g.settings[f.Name])
		case g.settings[f.Name] != "":
			one.Note = "Enter this again: what you typed here was not kept."
		}
		form.Fields = append(form.Fields, one)
	}
	return form
}

// safe is the text, or nothing when somebody has put a secret in the wrong place. An address can be one.
func (g given) safe(kind alert.Kind, text string) string {
	hasSecret := slices.ContainsFunc(kind.Fields, func(f alert.Field) bool {
		secret := strings.TrimSpace(g.settings[f.Name])
		return f.Secret && secret != "" && strings.Contains(text, secret)
	})
	if hasSecret || strings.Contains(text, "://") {
		return ""
	}
	return text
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
	form := connectionForm{Name: kind.Title}
	for _, f := range kind.Fields {
		one := formField{Field: f}
		if f.Secret {
			one.Note = "It is a secret: stored encrypted, and never shown again."
		}
		form.Fields = append(form.Fields, one)
	}
	return addView(addPage{Kind: kind, Form: form}), err
}

func addView(p addPage) view {
	return view{Template: "connectionadd.html", Title: "Add a connection", Section: connectionsPath, Data: p}
}

func (w *Web) addConnection(rw http.ResponseWriter, r *http.Request, who visitor) error {
	tooMuch := readForm(rw, r)
	kind, err := w.service(r.FormValue("kind")) // it is in the address, so it is there without a form too
	if err != nil {
		return err
	}
	g, id := givenTo(kind, r), ""
	if err = tooMuch; err == nil {
		id, err = w.setUp.Add(r.Context(), kind.Name, g.name, g.settings)
	}
	if wrong, ok := errors.AsType[*alert.WrongError](err); ok {
		w.show(rw, http.StatusUnprocessableEntity, who, addView(addPage{Kind: kind, Form: g.again(kind, wrong)}))
		return nil
	}
	if err == nil {
		http.Redirect(rw, r, connectionsPath+"/"+id, http.StatusSeeOther)
	}
	return err
}

type connectionPage struct {
	connection
	Form       connectionForm
	Tested     bool   // just now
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
	p.Form.Name = c.Name
	for _, f := range p.Service.Fields {
		one := formField{Field: f, Value: c.Settings[f.Name]}
		if f.Secret {
			one.Value, one.Note = "", noteForStored(p.Service, f)
		}
		p.Form.Fields = append(p.Form.Fields, one)
	}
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
	return p.view(), err
}

func (w *Web) changeConnection(rw http.ResponseWriter, r *http.Request, who visitor) error {
	p, err := w.readConnection(r.Context(), r.PathValue("id"))
	if err != nil {
		return err
	}
	err = readForm(rw, r)
	g := givenTo(p.Service, r)
	if err == nil {
		err = w.setUp.Change(r.Context(), p.ID, g.name, g.settings)
	}
	if wrong, ok := errors.AsType[*alert.WrongError](err); ok {
		p.Form = g.again(p.Service, wrong)
		w.show(rw, http.StatusUnprocessableEntity, who, p.view())
		return nil
	}
	if err == nil {
		http.Redirect(rw, r, p.Address(), http.StatusSeeOther)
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
	if wait := w.takeTest(sessionOf(r), time.Now()); wait > 0 {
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
	if failure != nil {
		p.TestFailed, p.TestCut = alert.Reason(failure), ctx.Err() != nil
	}
	w.show(rw, http.StatusOK, who, p.view())
	return nil
}

// takeTest counts a test, or returns how long to wait.
func (w *Web) takeTest(session string, now time.Time) time.Duration {
	if wait := w.tests.Take(session, now); wait > 0 {
		return wait
	}
	return w.allTests.Take("", now)
}

func (w *Web) askRemoval(r *http.Request) (view, error) {
	p, err := w.readConnection(r.Context(), r.PathValue("id"))
	return view{Template: "connectionremove.html", Title: "Remove " + p.Name, Section: connectionsPath, Data: p}, err
}

func (w *Web) removeConnection(r *http.Request) (string, error) {
	return connectionsPath, w.setUp.Remove(r.Context(), r.PathValue("id"))
}
