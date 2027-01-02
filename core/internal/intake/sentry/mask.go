package sentry

import (
	"lensd/internal/event"
	"lensd/internal/mask"
)

// What a browser sends was not masked by anybody. An application masks what only it knows in the SDK's beforeSend.

// maskEvent goes over every text a page can fill, except the ids, which are checked elsewhere.
func maskEvent(e *event.Event) {
	// An id of a user can look like a token. Masked, different users would become one.
	e.User = mask.Emails(e.User)

	texts := []*string{&e.Name, &e.Path, &e.App.Environment, &e.App.Host, &e.App.Language, &e.App.Framework, &e.App.SDK.Name, &e.App.SDK.Version}
	for _, s := range []*string{&e.App.Release, &e.App.Commit} {
		if !event.IsCommit(*s) { // which looks like a secret, and is how an error finds its commit
			texts = append(texts, s)
		}
	}
	for i := range e.Errors {
		failure := &e.Errors[i]
		texts = append(texts, &failure.Class, &failure.Message)
		for j := range failure.Frames {
			texts = append(texts, &failure.Frames[j].File, &failure.Frames[j].Function)
		}
	}
	for i := range e.Timeline {
		texts = append(texts, (*string)(&e.Timeline[i].Type), &e.Timeline[i].Text)
	}
	known := map[string]string{} // most frames are in the same file
	for _, s := range texts {
		done, found := known[*s]
		if !found {
			done = mask.Text(*s)
			known[*s] = done
		}
		*s = done
	}
}
