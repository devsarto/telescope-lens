package web

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"strconv"
	"time"

	"lensd/internal/event"
	"lensd/internal/explain"
)

const aiPath = "/ai"

func (w *Web) addExplain(routes *http.ServeMux) {
	routes.HandleFunc("GET "+aiPath, w.page(w.showAI))
	routes.HandleFunc("POST "+aiPath, w.forUser(w.setAI))
	routes.HandleFunc("POST "+aiPath+"/test", w.forUser(w.testAI))
	routes.HandleFunc("POST "+aiPath+"/remove", w.change(func(r *http.Request) (string, error) {
		return aiPath, w.settings.Explainer.Remove(r.Context())
	}))
	routes.HandleFunc("POST /issues/{id}/explain", w.forUser(w.explainIssue))
}

// explainPart is the explanation of an issue on its page, and what would be sent for a new one.
type explainPart struct {
	explain.Explanation
	Settings explain.Settings
	Question explain.Question // empty when none can be asked
	Sign     string
	ErrorID  int64  // the id of the error that Question is about; 0 when none is kept
	NotSent  string // why nothing was sent just now
}

// explainPart needs the error of the page and what it happened in.
func (w *Web) explainPart(ctx context.Context, p *issuePage) (part explainPart, err error) {
	e := w.settings.Explainer
	if part.Settings, err = e.Look(ctx, w.reader); err != nil {
		return part, err
	}
	if part.Explanation, err = e.Of(ctx, w.reader, p.Issue.ID, p.Issue.LastSeen); err != nil {
		return part, err
	}
	if !part.Settings.IsSet || part.Settings.Problem != "" || !part.MayAsk() {
		return part, nil
	}
	about := explain.About{Errors: []event.Error{{Class: p.Issue.Class, Message: p.Issue.Message}}}
	if o := p.Error; o != nil {
		part.ErrorID = o.ID
		about = explain.About{Kind: o.Kind, InBrowser: p.InBrowser, Name: o.Name, Path: o.Path, User: o.User, Errors: o.Errors, Queries: p.Queries}
	}
	part.Question = explain.NewQuestion(about)
	part.Sign = e.Sign(part.Settings, part.Question)
	return part, nil
}

// explainIssue only begins. What came of it is on the page of the issue, for everybody.
func (w *Web) explainIssue(rw http.ResponseWriter, r *http.Request, who visitor) error {
	if err := readForm(r); err != nil {
		return errNoPage // our own form is never that large
	}
	v, err := w.showIssue(r)
	if errors.Is(err, errNoPage) && r.Form.Has("error") { // that error was deleted since the page was made: what would be sent is another one
		r.Form.Del("error")
		v, err = w.showIssue(r)
	}
	if err != nil {
		return err
	}
	p := v.Data.(issuePage)
	wanted := explain.Wanted{Issue: p.Issue.ID, Who: who.User, Question: p.Explain.Question, Sign: r.PostFormValue("sign"), LastSeen: p.Issue.LastSeen}
	if p.Error != nil {
		wanted.Error = p.Error.Time
	}
	err = w.settings.Explainer.Ask(r.Context(), wanted)
	status, reason, err := notSent(rw, err)
	if err != nil {
		return err
	}
	if reason == "" {
		http.Redirect(rw, r, fmt.Sprintf("/issues/%d", p.Issue.ID), http.StatusSeeOther)
		return nil
	}
	p.Explain.NotSent = reason
	v.Data = p
	w.show(rw, status, who, v)
	return nil
}

// notSent says why a question was not begun, when a person can do something about it. Other errors come back.
func notSent(rw http.ResponseWriter, err error) (status int, reason string, other error) {
	var limit *explain.LimitError
	var wrong *explain.WrongError
	switch {
	case errors.As(err, &limit):
		rw.Header().Set("Retry-After", strconv.Itoa(int(limit.Wait/time.Second)+1))
		return http.StatusTooManyRequests, fmt.Sprintf("%s, and that is the limit, because each question can cost money. The next one is possible in %d min", limit, int(limit.Wait/time.Minute)+1), nil
	case errors.Is(err, explain.ErrBusy):
		rw.Header().Set("Retry-After", "30")
		return http.StatusTooManyRequests, "Lens waits for some other answers already. Try again in a minute", nil
	case errors.Is(err, explain.ErrChanged):
		return http.StatusConflict, "what would be sent, or to whom, has changed since this page was loaded. Look at it below, then press the button again", nil
	case errors.Is(err, explain.ErrOff):
		return http.StatusConflict, "no provider is set up any more", nil
	case errors.As(err, &wrong):
		return http.StatusConflict, wrong.Error(), nil
	}
	return 0, "", err
}

type aiPage struct {
	explain.Settings
	Kinds        []explain.Kind
	Form         aiForm
	Tried        explain.Explanation
	Asked        int // in the last hour
	PerOne, Most int
	Saved        bool // just now
	NotSent      string
}

// aiForm is what a person fills in, but for the key: that never goes back to the browser.
type aiForm struct {
	Kind, Address, Model string
	Problem              string
	AddressLost          bool // it was not kept, because a secret can be in it
	ModelLost            bool
}

func (w *Web) readAI(ctx context.Context) (p aiPage, err error) {
	e := w.settings.Explainer
	p.Kinds = explain.Kinds()
	p.PerOne, p.Most = explain.Limits()
	if p.Settings, err = e.Look(ctx, w.reader); err != nil {
		return p, err
	}
	p.Form = aiForm{Kind: p.Kind.Name, Model: p.Model}
	if p.Address != p.Kind.Address {
		p.Form.Address = p.Address
	}
	if p.Tried, err = e.Tried(ctx, w.reader); err != nil {
		return p, err
	}
	p.Asked, err = e.Asked(ctx, w.reader)
	return p, err
}

func (p aiPage) view() view {
	return view{Template: "ai.html", Title: "AI", Section: aiPath, Data: p}
}

func (w *Web) showAI(r *http.Request) (view, error) {
	p, err := w.readAI(r.Context())
	p.Saved = r.FormValue("saved") != ""
	return p.view(), err
}

func (w *Web) setAI(rw http.ResponseWriter, r *http.Request, who visitor) error {
	p, err := w.readAI(r.Context())
	if err != nil {
		return err
	}
	if err := readForm(r); err != nil {
		p.Form.Problem = err.Error()
		w.show(rw, http.StatusUnprocessableEntity, who, p.view())
		return nil
	}
	typed := explain.Entry{Kind: r.PostFormValue("kind"), Address: r.PostFormValue("address"), Key: r.PostFormValue("key"), Model: r.PostFormValue("model")}
	err = w.settings.Explainer.Set(r.Context(), typed)
	if wrong, ok := errors.AsType[*explain.WrongError](err); ok {
		p.Form = aiForm{Kind: typed.Kind, Problem: wrong.Error(), AddressLost: !wrong.Shows("address"), ModelLost: !wrong.Shows("model")}
		if !p.Form.AddressLost {
			p.Form.Address = typed.Address
		}
		if !p.Form.ModelLost {
			p.Form.Model = typed.Model
		}
		w.show(rw, http.StatusUnprocessableEntity, who, p.view())
		return nil
	}
	if err == nil {
		http.Redirect(rw, r, aiPath+"?saved=yes", http.StatusSeeOther)
	}
	return err
}

func (w *Web) testAI(rw http.ResponseWriter, r *http.Request, who visitor) error {
	status, reason, err := notSent(rw, w.settings.Explainer.AskTest(r.Context(), who.User))
	if err != nil {
		return err
	}
	if reason == "" {
		http.Redirect(rw, r, aiPath, http.StatusSeeOther)
		return nil
	}
	p, err := w.readAI(r.Context())
	if err != nil {
		return err
	}
	p.NotSent = reason
	w.show(rw, status, who, p.view())
	return nil
}
