package web

import (
	"cmp"
	"context"
	"fmt"
	"time"

	"lensd/internal/deploy"
	"lensd/internal/event"
	"lensd/internal/issue"
	"lensd/internal/repo"
)

// Which commit likely caused an issue: the version it began with, the one before, and who knows who changed the lines. Lens
// has no right to read the code, so names come from the links and the commands, for an assistant as for a person.

type originAnswer struct {
	Began       *versionAnswer  `json:"began"` // null when it is not known
	Back        bool            `json:"back"`  // it came back with that version, after it was resolved
	At          *string         `json:"at"`
	Environment string          `json:"environment"`
	Before      []versionAnswer `json:"before"` // that ran last before it. More than one: it is not certain which
	CompareURL  *string         `json:"compare_url"`
	Compare     *string         `json:"compare"` // the same as a command
	Places      []lineAnswer    `json:"places"`
	Notes       []string        `json:"notes"`
}

type versionAnswer struct {
	Name    string  `json:"name"` // the release, or the beginning of the commit
	Commit  *string `json:"commit"`
	URL     *string `json:"url"`
	FirstAt *string `json:"first_at"` // of its messages; null when that is not noted
	LastAt  *string `json:"last_at"`
}

type lineAnswer struct {
	Place string  `json:"place"`
	URL   *string `json:"url"`
	Blame string  `json:"blame"`
	Log   string  `json:"log"`
}

const (
	maxPlaces   = 3
	maxVersions = 3
	longAfter   = 24 * time.Hour
)

// originOf takes the newest error for the lines, as the commit that ran is known for it.
func (w *Web) originOf(ctx context.Context, i issue.Issue, kept []issue.Occurrence) (o originAnswer, err error) {
	o.Before, o.Places, o.Notes = []versionAnswer{}, []lineAnswer{}, []string{}
	if len(kept) > 0 {
		if commit := repo.Commit(kept[0].App); commit != "" {
			for _, f := range repo.Own(kept[0].Errors) {
				if p, ok := repo.PlaceOf(f); ok && len(o.Places) < maxPlaces {
					o.Places = append(o.Places, lineAnswer{fmt.Sprintf("%s:%d", p.File, p.Line), orNil(w.settings.Repository.BlameOf(commit, p)), p.Blame(commit), p.Log(commit)})
				}
			}
		}
	}
	b, noted, err := w.deploys.Began(ctx, i.ID)
	if err != nil || !noted {
		return o, err
	}
	at := time.UnixMilli(b.At)
	o.Back, o.At, o.Environment = b.Back, isoTime(at), b.Environment
	if b.Version == (deploy.Version{}) {
		return o, nil
	}
	around, err := w.deploys.Around(ctx, b.Environment, b.Version, at)
	if err != nil {
		return o, err
	}
	began := w.versionOf(b.Version)
	o.Began = &began
	o.Notes = notesOn(i, b, around)
	if around.This == nil {
		return o, nil
	}
	began.FirstAt, began.LastAt = isoTime(time.UnixMilli(around.This.From)), isoTime(time.UnixMilli(around.This.To))
	for _, s := range around.Before[:min(maxVersions, len(around.Before))] {
		before := w.versionOf(s.Version)
		before.FirstAt, before.LastAt = isoTime(time.UnixMilli(s.From)), isoTime(time.UnixMilli(s.To))
		o.Before = append(o.Before, before)
	}
	if len(o.Before) > 0 && o.Before[0].Commit != nil && began.Commit != nil {
		o.CompareURL = orNil(w.settings.Repository.Compare(*o.Before[0].Commit, *began.Commit))
		o.Compare = orNil(repo.Between(*o.Before[0].Commit, *began.Commit))
	}
	return o, nil
}

func (w *Web) versionOf(v deploy.Version) versionAnswer {
	commit := repo.Commit(event.App{Commit: v.Commit, Release: v.Release})
	return versionAnswer{Name: cmp.Or(v.Release, commit[:min(10, len(commit))], v.Commit), Commit: orNil(commit), URL: orNil(w.settings.Repository.Commit(commit))}
}

// notesOn says what makes it less sure. That it is never proven stands on the page.
func notesOn(i issue.Issue, b deploy.Beginning, around deploy.Around) []string {
	notes := []string{}
	if b.Back {
		notes = append(notes, "It had happened before it was resolved, so the version before can have had it too.")
	} else if i.FirstSeen.Before(time.UnixMilli(b.At)) {
		notes = append(notes, "An older error arrived later, so it can have begun with an older version.")
	}
	if b.Alone {
		notes = append(notes, "The error came on its own. When it is from a browser, the browser said which version it was.")
	}
	if i.Mixed {
		notes = append(notes, "This issue has various errors of one function, and each can have another cause.")
	}
	switch {
	case around.This == nil:
		notes = append(notes, "Lens did not note what ran before it.")
	case len(around.Before) == 0:
		notes = append(notes, "Lens knows of no version before it.")
	case len(around.Before) > 1:
		notes = append(notes, "Several versions ran at nearly the same time before it, so it is not certain which was the last.")
	}
	if around.This != nil {
		if after := time.Duration(b.At-around.This.From) * time.Millisecond; after >= longAfter {
			notes = append(notes, fmt.Sprintf("The version had run for %d days when it happened, so data, another service or code that is seldom used can be the cause as well.", int(after/longAfter)))
		}
	}
	return notes
}

// repositoryAnswer has the pattern for the links in the stack.
type repositoryAnswer struct {
	Template string `json:"template"`
	Ref      string `json:"ref"`
}

func (w *Web) repositoryOf(app event.App) *repositoryAnswer {
	if commit, file := repo.Commit(app), w.settings.Repository.File(); commit != "" && file != "" {
		return &repositoryAnswer{file, commit}
	}
	return nil
}
