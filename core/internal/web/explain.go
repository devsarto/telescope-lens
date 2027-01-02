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
	"lensd/internal/issue"
	"lensd/internal/trace"
)

const aiPath = "/ai"

func (w *Web) addExplain(routes *http.ServeMux) {
	routes.HandleFunc("GET "+aiPath, w.page(w.showAI))
	routes.HandleFunc("POST "+aiPath, w.forUser(w.setAI))
	routes.HandleFunc("POST "+aiPath+"/test", w.forUser(w.testAI))
	routes.HandleFunc("POST "+aiPath+"/remove", w.change(func(r *http.Request) (string, error) {
		return aiPath, w.settings.Explainer.Remove(r.Context())
	}))
}

// asking is what would be sent for a new explanation of an issue.
type asking struct {
	Issue    issue.Issue
	Settings explain.Settings
	Question explain.Question // empty when none can be asked
	Sign     string
	Error    time.Time // when the error that it is about happened; zero when none is kept
}

// askingOf takes the newest error, and the queries of what it happened in.
func (w *Web) askingOf(ctx context.Context, id int64) (a asking, err error) {
	e := w.settings.Explainer
	if a.Issue, err = w.issues.Get(ctx, id); err != nil {
		return a, err
	}
	if a.Settings, err = e.Look(ctx, w.reader); err != nil {
		return a, err
	}
	known, err := e.Of(ctx, w.reader, id, a.Issue.LastSeen)
	if err != nil || !a.Settings.IsSet || a.Settings.Problem != "" || !known.MayAsk() {
		return a, err
	}
	about := explain.About{Errors: []event.Error{{Class: a.Issue.Class, Message: a.Issue.Message}}}
	kept, err := w.issues.Kept(ctx, id)
	if err != nil {
		return a, err
	}
	if len(kept) > 0 {
		o, err := w.issues.Occurrence(ctx, id, kept[0])
		if err != nil {
			return a, err
		}
		about = explain.About{Kind: o.Kind, InBrowser: isBrowser(&o), Name: o.Name, Path: o.Path, User: o.User, Errors: o.Errors, Queries: o.Queries}
		if o.Kind != event.Failure {
			message, err := w.message(ctx, o.MessageID)
			if err != nil && !errors.Is(err, trace.ErrNotFound) {
				return a, err
			}
			about.Queries = message.Queries
		}
		a.Error = o.Time
	}
	a.Question = explain.NewQuestion(about)
	a.Sign = e.Sign(a.Settings, a.Question)
	return a, nil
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
		return http.StatusConflict, "what would be sent, or to whom, has changed since it was shown. Look at it below, then press the button again", nil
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
