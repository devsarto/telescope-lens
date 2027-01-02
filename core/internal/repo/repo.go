// Package repo knows where a commit and a line are in the repository of an application: as a link to where its code is
// hosted, and as a command of Git. Two features need it, the page of an issue and the answers for an assistant.
//
// A commit and a path come from a message, so they are hostile. Each is used only when the whole of it is of a few harmless
// characters, in a link as in a command. It must not run Git, or ask a server for anything: lensd has no right to read the
// code.
package repo

import (
	"errors"
	"fmt"
	"net/url"
	"regexp"
	"slices"
	"strings"

	"lensd/internal/event"
)

const (
	maxPath    = 250
	linesRound = 2 // above and below the line of an error
)

var (
	safeCommit = regexp.MustCompile(`\A[0-9a-f]{7,64}\z`)
	safePath   = regexp.MustCompile(`\A[A-Za-z0-9_@.][A-Za-z0-9_@./-]*\z`)
)

// Commit returns a commit that is safe in a command and a link, or nothing.
func Commit(app event.App) string {
	for _, text := range []string{app.Commit, app.Release} {
		if safeCommit.MatchString(text) {
			return text
		}
	}
	return ""
}

// Place is a line in the folder of the application.
type Place struct {
	File     string
	Line     int
	From, To int // with the lines around it
}

// PlaceOf is false for what is no plain path and line, and for what a browser said without a source map.
func PlaceOf(f event.Frame) (Place, bool) {
	if f.NoMap != "" || f.Line < 1 || len(f.File) > maxPath || !safePath.MatchString(f.File) || strings.Contains(f.File, "..") {
		return Place{}, false
	}
	return Place{f.File, f.Line, max(1, f.Line-linesRound), f.Line + linesRound}, true
}

// Path is the file from this folder: the ./ makes it that for every command of Git.
func (p Place) Path() string { return "./" + p.File }

// Blame says who last changed the lines, as of a commit. Changed spaces and moved lines are passed over.
func (p Place) Blame(commit string) string {
	return fmt.Sprintf("git blame -w -M -C --date=iso -L %d,%d '%s' -- '%s'", p.From, p.To, commit, p.Path())
}

// Log shows the newest three changes of the lines, with what was there before.
func (p Place) Log(commit string) string {
	return fmt.Sprintf("git log -n 3 --date=iso --format='%%h %%an, %%ad: %%s' -L '%d,%d:%s' '%s'", p.From, p.To, p.Path(), commit)
}

// Between lists the commits from one to another: > came with the newer one, < was taken away by it.
func Between(older, newer string) string {
	return fmt.Sprintf("git log --left-right --date=iso --format='%%m %%h %%an, %%ad: %%s' '%s...%s'", older, newer)
}

// starts are in every stack, and never the cause.
var starts = []string{"artisan", "public/index.php", "index.php", "server.php"}

// Own are the calls of the application, each once: first where each error was thrown, as one often led to another.
func Own(errors []event.Error) (places []event.Frame) {
	var first, others []event.Frame
	for _, e := range errors {
		found := false
		for _, f := range e.Frames {
			switch {
			case !f.InApp || slices.Contains(starts, f.File):
			case !found:
				first, found = append(first, f), true
			default:
				others = append(others, f)
			}
		}
	}
	for _, f := range append(first, others...) {
		if !slices.ContainsFunc(places, func(p event.Frame) bool { return p.File == f.File && p.Line == f.Line }) {
			places = append(places, f)
		}
	}
	return places
}

// Address is where people read the code, such as https://github.com/acme/shop. The empty one has no links.
type Address struct{ text string }

func (a Address) String() string { return a.text }

var errAddress = errors.New("must be the page of the repository, such as https://github.com/acme/shop, without a user, a password or anything after the name")

func ReadAddress(text string) (Address, error) {
	if text == "" {
		return Address{}, nil
	}
	u, err := url.Parse(text)
	if err != nil || u.Scheme != "https" && u.Scheme != "http" || u.Host == "" || u.User != nil || u.RawQuery != "" || u.ForceQuery || u.Fragment != "" {
		return Address{}, errAddress
	}
	path := strings.TrimSuffix(strings.Trim(u.Path, "/"), ".git")
	if !safePath.MatchString(path) || strings.Contains(path, "..") || !strings.Contains(path, "/") {
		return Address{}, errAddress
	}
	return Address{u.Scheme + "://" + u.Host + "/" + path}, nil
}

// The pages of a host: %s is the commit, or the older and the newer one. In File and Blame the page puts in the rest.
type host struct{ commit, compare, file, blame string }

// GitHub's are also those of most others, such as Gitea, but for the lines of a file.
var hosts = []struct {
	name string // is in the name of the server
	host
}{
	{"gitlab", host{"/-/commit/%s", "/-/compare/%s...%s", "/-/blob/{ref}/{file}#L{line}", "/-/blame/{ref}/{file}#L{line}"}},
	{"bitbucket", host{"/commits/%s", "/branches/compare/%[2]s..%[1]s", "/src/{ref}/{file}#lines-{line}", "/annotate/{ref}/{file}#lines-{line}"}},
	{"github", host{"/commit/%s", "/compare/%s...%s", "/blob/{ref}/{file}#L{line}", "/blame/{ref}/{file}#L{line}"}},
	{"", host{"/commit/%s", "/compare/%s...%s", "", ""}},
}

func (a Address) host() host {
	u, _ := url.Parse(a.text)
	for _, one := range hosts {
		if strings.Contains(strings.ToLower(u.Host), one.name) {
			return one.host
		}
	}
	return host{}
}

// link is empty when there is no address, no such page or a commit that is not safe.
func (a Address) link(page string, commits ...any) string {
	if a.text == "" || page == "" || slices.ContainsFunc(commits, func(c any) bool { return !safeCommit.MatchString(c.(string)) }) {
		return ""
	}
	if len(commits) > 0 {
		page = fmt.Sprintf(page, commits...)
	}
	return a.text + page
}

func (a Address) Commit(commit string) string { return a.link(a.host().commit, commit) }

// Compare is what came after the older commit, up to the newer one.
func (a Address) Compare(older, newer string) string { return a.link(a.host().compare, older, newer) }

// File and Blame are patterns: {ref}, {file} and {line} are to be put in.
func (a Address) File() string  { return a.link(a.host().file) }
func (a Address) Blame() string { return a.link(a.host().blame) }

// BlameOf is where it says who last changed a line.
func (a Address) BlameOf(commit string, p Place) string {
	pattern := a.Blame()
	if !safeCommit.MatchString(commit) {
		return ""
	}
	return strings.NewReplacer("{ref}", commit, "{file}", p.File, "{line}", fmt.Sprint(p.Line)).Replace(pattern)
}
