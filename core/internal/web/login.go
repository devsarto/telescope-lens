package web

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"lensd/internal/client"
)

const (
	cookieName = "lens_session"
	sessionFor = 14 * 24 * time.Hour
	maxForm    = 16 << 10
	checkWait  = 5 * time.Second // for the passwords that are checked before this one
)

type loginPage struct {
	Email   string
	Next    string // where to go after it
	Problem string
	NoUsers bool // nobody can log in yet
}

func (w *Web) showLogin(rw http.ResponseWriter, r *http.Request) {
	ctx, cancel := limited(r)
	defer cancel()
	if user, err := w.userOf(ctx, r); err == nil && user != "" {
		http.Redirect(rw, r, ownPath(r.FormValue("next")), http.StatusSeeOther)
		return
	}
	w.askLogin(ctx, rw, http.StatusOK, loginPage{Next: r.FormValue("next")})
}

func (w *Web) askLogin(ctx context.Context, rw http.ResponseWriter, status int, p loginPage) {
	some, err := hasUsers(ctx, w.reader)
	if err != nil {
		w.fail(rw, visitor{}, err)
		return
	}
	p.NoUsers = !some
	w.show(rw, status, visitor{}, view{Template: "login.html", Title: "Log in", Data: p})
}

var (
	errWrong = errors.New("the e-mail or the password is wrong")
	errBusy  = errors.New("other logins are being checked")
)

// tooMany is how long to wait.
type tooMany time.Duration

func (tooMany) Error() string { return "too many failed tries" }

func (w *Web) login(rw http.ResponseWriter, r *http.Request) {
	r.Body = http.MaxBytesReader(rw, r.Body, maxForm)
	email, password := sameEmail(r.PostFormValue("email")), r.PostFormValue("password")
	p := loginPage{Email: email, Next: r.PostFormValue("next")}

	token, err := w.startSession(r, email, password)
	ctx, cancel := limited(r)
	defer cancel()
	var wait tooMany
	switch {
	case errors.As(err, &wait):
		rw.Header().Set("Retry-After", strconv.Itoa(int(time.Duration(wait)/time.Second)+1))
		p.Problem = "Too many tries from your address. Wait a minute, then try again."
		w.askLogin(ctx, rw, http.StatusTooManyRequests, p)
	case errors.Is(err, errBusy):
		p.Problem = "Many logins are waiting right now. Try again in a moment."
		w.askLogin(ctx, rw, http.StatusServiceUnavailable, p)
	case errors.Is(err, errWrong):
		p.Problem = "The e-mail or the password is wrong."
		w.askLogin(ctx, rw, http.StatusForbidden, p)
	case err != nil:
		w.fail(rw, visitor{}, err)
	default:
		http.SetCookie(rw, sessionCookie(r, token, int(sessionFor/time.Second)))
		http.Redirect(rw, r, ownPath(p.Next), http.StatusSeeOther)
	}
}

// startSession checks the password and returns the number for the cookie. One at a time: a hash takes a processor
// core for a moment, and the failed tries are then counted before the next one is looked at.
func (w *Web) startSession(r *http.Request, email, password string) (token string, err error) {
	select {
	case w.checking <- struct{}{}:
		defer func() { <-w.checking }()
	case <-time.After(checkWait):
		return "", errBusy
	case <-r.Context().Done():
		return "", errBusy
	}
	address := client.Address(r)
	if wait := w.failed.Look(address, time.Now()); wait > 0 {
		return "", tooMany(wait)
	}
	reading, cancel := limited(r)
	defer cancel()
	u, err := readUser(reading, w.reader, email)
	if err != nil {
		return "", err
	}
	right, err := u.hasPassword(password)
	if err != nil {
		return "", err
	}
	if !right {
		w.failed.Take(address, time.Now())
		return "", errWrong
	}
	writing, cancel := limited(r) // the hash took some time
	defer cancel()
	token = rand.Text() + rand.Text() // 2 × 130 bits
	now := time.Now()
	saved, err := saveSession(writing, w.writer, hashToken(token), session{Email: u.Email, Ends: now.Add(sessionFor).UnixMilli()}, u, now)
	if err == nil && !saved { // the password was changed in this moment
		err = errWrong
	}
	return token, err
}

func (w *Web) logout(rw http.ResponseWriter, r *http.Request) {
	if cookie, err := r.Cookie(cookieName); err == nil {
		ctx, cancel := limited(r)
		defer cancel()
		if err := deleteSession(ctx, w.writer, hashToken(cookie.Value)); err != nil {
			w.fail(rw, visitor{}, err)
			return
		}
	}
	http.SetCookie(rw, sessionCookie(r, "", -1))
	http.Redirect(rw, r, "/login", http.StatusSeeOther)
}

// userOf returns the e-mail of who is logged in, or nothing.
func (w *Web) userOf(ctx context.Context, r *http.Request) (email string, err error) {
	session := sessionOf(r)
	if session == "" {
		return "", nil
	}
	return readSession(ctx, w.reader, session, time.Now())
}

// sessionOf returns the name of the session in the database, which does not have to be there, or nothing.
func sessionOf(r *http.Request) string {
	cookie, err := r.Cookie(cookieName)
	if err != nil {
		return ""
	}
	return hashToken(cookie.Value)
}

func hashToken(token string) string {
	hash := sha256.Sum256([]byte(token))
	return hex.EncodeToString(hash[:])
}

// sessionCookie with a maxAge below 0 takes it away. With SameSite=Lax it is not sent when another site posts here.
func sessionCookie(r *http.Request, value string, maxAge int) *http.Cookie {
	return &http.Cookie{
		Name: cookieName, Value: value, Path: "/", MaxAge: maxAge, HttpOnly: true, SameSite: http.SameSiteLaxMode,
		Secure: r.TLS != nil || r.Header.Get("X-Forwarded-Proto") == "https",
	}
}

// ownPath keeps a made-up link to the login from leading to another site. A browser reads \ as /, and // as the
// beginning of a site's name.
func ownPath(next string) string {
	u, err := url.Parse(next)
	if err != nil || u.Scheme != "" || u.Host != "" || !strings.HasPrefix(next, "/") || strings.HasPrefix(next, "//") || strings.Contains(next, `\`) {
		return "/issues"
	}
	return next
}
