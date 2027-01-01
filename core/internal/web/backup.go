package web

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"
	"unicode"

	"lensd/internal/alert"
	"lensd/internal/backup"
	"lensd/internal/s3"
)

const (
	backupPath = "/backup"
	// mostShown is how many copies the page lists, and how many names of those that were deleted.
	mostShown = 30
)

func (w *Web) addBackup(routes *http.ServeMux) {
	routes.HandleFunc("GET "+backupPath, w.page(w.showBackup))
	routes.HandleFunc("POST "+backupPath+"/storage", func(rw http.ResponseWriter, r *http.Request) {
		browser := r.Context() // forUser hides it, because a query must not end when a browser leaves
		w.forUser(func(rw http.ResponseWriter, r *http.Request, who visitor) error {
			return w.setBackup(rw, r, who, browser)
		})(rw, r)
	})
	routes.HandleFunc("POST "+backupPath+"/plan", w.forUser(w.planBackup))
	routes.HandleFunc("POST "+backupPath+"/now", w.change(func(*http.Request) (string, error) {
		w.settings.Backups.Ask()
		return backupPath, nil
	}))
	routes.HandleFunc("POST "+backupPath+"/go-on", w.change(func(r *http.Request) (string, error) {
		return backupPath, w.settings.Backups.GoOn(r.Context())
	}))
}

type backupPage struct {
	backup.State
	Storage storageForm
	Form    planForm
	Saved   string // what was saved just now: storage or plan
}

// storageForm has what a person is asked for. The secret is never in it.
type storageForm struct {
	Fields  []storageField
	Problem string
}

type storageField struct {
	backup.Question
	Value, Note string
}

type planForm struct {
	At, Zone, Keep string
	Problem        string
}

// Zones has the one that is set also when it is an old name that is not in the list.
func (f planForm) Zones() []choice {
	all := zoneChoices()
	if !slices.ContainsFunc(all, func(c alert.Choice) bool { return c.Value == f.Zone }) {
		all = append(all, alert.Choice{Value: f.Zone, Label: f.Zone})
	}
	return options(f.Zone, all...)
}

// shownCopy is one as the page lists it.
type shownCopy struct {
	backup.Copy
	IsGood      bool // the last one that was checked
	IsUnchecked bool
	IsAhead     bool
}

// Shown are the newest copies, the newest first.
func (p backupPage) Shown() (shown []shownCopy) {
	for _, c := range slices.Backward(p.Copies) {
		if len(shown) == mostShown {
			break
		}
		c.Time = c.Time.Local() // as every time of the dashboard
		shown = append(shown, shownCopy{Copy: c, IsGood: c.Name == p.Good.Name, IsUnchecked: slices.Contains(p.Unchecked, c.Name),
			IsAhead: time.Until(c.Time) > time.Hour})
	}
	return shown
}

// More is how many are not shown.
func (p backupPage) More() int { return max(0, len(p.Copies)-mostShown) }

// Next is in the time zone of the plan.
func (p backupPage) Next() string {
	if p.State.Next.IsZero() {
		return ""
	}
	return p.State.Next.Format("2 Jan 2006, 15:04") + " (" + p.Plan.Zone + ")"
}

func (w *Web) readBackup(ctx context.Context) (p backupPage, err error) {
	p.State, err = w.settings.Backups.Look(ctx, w.reader, time.Now())
	p.Storage = newStorageForm(p.Place, p.IsSet)
	p.Form = planForm{At: p.Plan.At, Zone: p.Plan.Zone, Keep: strconv.Itoa(p.Plan.Keep)}
	if p.NoPlan {
		p.Form = planForm{}
	}
	return p, err
}

func newStorageForm(place s3.Place, isSet bool) (form storageForm) {
	for _, q := range backup.Questions() {
		f := storageField{Question: q}
		switch {
		case q.Secret && isSet:
			f.Note = "One is stored, and never shown. Each change here needs it again."
		case q.Secret:
			f.Note = "It is stored encrypted, and never shown again."
		default:
			f.Value = *q.Of(&place)
		}
		form.Fields = append(form.Fields, f)
	}
	return form
}

func (p backupPage) view() view {
	return view{Template: "backup.html", Title: "Backup", Section: backupPath, Data: p}
}

func (w *Web) showBackup(r *http.Request) (view, error) {
	p, err := w.readBackup(r.Context())
	p.Saved = r.FormValue("saved")
	return p.view(), err
}

// setBackup waits for the storage, as a test of a connection does. It is stopped when the browser has left, which a second
// click on the button does too: the recovery key is only on this answer, and nobody would see it.
func (w *Web) setBackup(rw http.ResponseWriter, r *http.Request, who visitor, browser context.Context) error {
	p, err := w.readBackup(r.Context())
	if err != nil {
		return err
	}
	var place s3.Place
	refuse := func(status int, problem string) error {
		p.Storage = againStorage(p.Storage, place, problem)
		w.show(rw, status, who, p.view())
		return nil
	}
	if err := readForm(r); err != nil {
		return refuse(http.StatusUnprocessableEntity, err.Error())
	}
	for _, q := range backup.Questions() {
		*q.Of(&place) = r.PostFormValue(q.Name)
	}
	if repeatsSecret(place) {
		return refuse(http.StatusUnprocessableEntity, "the text of the secret is in another field too, and everybody who can log in would see it there")
	}
	if wait := take(w.tests, w.allTests, sessionOf(r)); wait > 0 {
		rw.Header().Set("Retry-After", strconv.Itoa(int(wait/time.Second)+1))
		return refuse(http.StatusTooManyRequests, "there were many tries in the last minute: wait a minute, then try again")
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(r.Context()), w.testTimeout)
	defer cancel()
	defer context.AfterFunc(browser, cancel)()
	done, err := w.settings.Backups.SetFromPage(ctx, place)
	if wrong, ok := errors.AsType[*backup.WrongError](err); ok {
		if ctx.Err() != nil {
			return refuse(http.StatusUnprocessableEntity, fmt.Sprintf("the storage did not answer everything in %v: is the address right?", w.testTimeout))
		}
		return refuse(http.StatusUnprocessableEntity, wrong.Error())
	}
	if errors.Is(err, backup.ErrBusy) {
		return refuse(http.StatusConflict, err.Error())
	}
	if err != nil {
		return err
	}
	if done.Left != nil {
		w.log.Warn("parts of an upload that was cut may still be in the storage from before", "reason", done.Left)
	}
	if done.Recovery == "" {
		http.Redirect(rw, r, backupPath+"?saved=storage", http.StatusSeeOther)
		return nil
	}
	w.show(rw, http.StatusOK, who, view{Template: "backupkey.html", Title: "Recovery key", Section: backupPath, Data: done})
	return nil
}

// onlyAddress is one with nothing in it that can be a secret: no user, nothing after a ?, and no long name of a bucket.
var onlyAddress = regexp.MustCompile(`^https?://[^/@?#\\]+(/[A-Za-z0-9._-]{1,29})?/?$`)

// againStorage is the form for somebody who has to put something right. The secret can be in the wrong field, so nothing
// goes back to the browser that could be one.
func againStorage(form storageForm, typed s3.Place, problem string) storageForm {
	form.Problem = problem
	for i := range form.Fields {
		f := &form.Fields[i]
		value := strings.TrimSpace(*f.Of(&typed))
		switch {
		case f.Secret:
			f.Note = "Enter this again: it was not kept."
		case value == f.Value: // it is stored
		case value != "" && (f.Name == "key" || alert.Repeats(value, typed.Secret) || looksSecret(value) || f.Name == "address" && !onlyAddress.MatchString(value)):
			f.Value, f.Note = "", "Enter this again: what you typed here was not kept."
		default:
			f.Value = value
		}
	}
	return form
}

// repeatsSecret is for what would be stored and shown.
func repeatsSecret(place s3.Place) bool {
	return slices.ContainsFunc(backup.Questions(), func(q backup.Question) bool { return !q.Secret && alert.Repeats(*q.Of(&place), place.Secret) })
}

// looksSecret is for keys as storages make them: long, with numbers and without the - and . of other names.
func looksSecret(value string) bool {
	return len(value) >= 30 && !strings.Contains(value, "://") && !strings.ContainsAny(value, "-.") && strings.ContainsFunc(value, unicode.IsDigit)
}

func (w *Web) planBackup(rw http.ResponseWriter, r *http.Request, who visitor) error {
	p, err := w.readBackup(r.Context())
	if err != nil {
		return err
	}
	if !p.IsSet {
		return errNoPage
	}
	err = readForm(r)
	p.Form = planForm{At: r.PostFormValue("at"), Zone: r.PostFormValue("zone"), Keep: strings.TrimSpace(r.PostFormValue("keep"))}
	plan := backup.Plan{At: p.Form.At, Zone: p.Form.Zone}
	plan.Keep, _ = strconv.Atoi(p.Form.Keep) // 0 is refused
	if err == nil {
		err = plan.Check()
	}
	if err == nil && (p.NoPlan || plan.Keep < p.Plan.Keep || p.Plan.KeepAll) && r.PostFormValue("sure") != strconv.Itoa(plan.Keep) {
		if sure := p.sure(plan); sure.Going > 0 || sure.Unknown {
			w.show(rw, http.StatusOK, who, view{Template: "backupless.html", Title: "Keep fewer copies", Section: backupPath, Data: sure})
			return nil
		}
	}
	if err == nil {
		err = w.settings.Backups.SetPlan(r.Context(), plan)
	}
	var wrong *backup.WrongError
	var tooMuch *alert.WrongError
	if errors.As(err, &wrong) || errors.As(err, &tooMuch) {
		p.Form.Problem = err.Error()
		w.show(rw, http.StatusUnprocessableEntity, who, p.view())
		return nil
	}
	if err == nil {
		http.Redirect(rw, r, backupPath+"?saved=plan", http.StatusSeeOther)
	}
	return err
}

// sure asks somebody who chose a smaller number.
type sure struct {
	backup.Plan
	There, Going int
	Unknown      bool // the list was not read yet
}

func (p backupPage) sure(plan backup.Plan) sure {
	return sure{Plan: plan, There: len(p.Copies), Going: p.WouldGo(plan.Keep, time.Now()), Unknown: p.Read.IsZero() || p.ReadError != ""}
}
