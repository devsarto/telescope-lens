package event

import "unicode/utf8"

// Cut shortens what is over a limit, so that Check does not refuse the event for it. It is for a way in
// that translates another format, whose senders do not know our limits. Of a list the first entries stay:
// the error itself, and the frames nearest to where it was thrown.
func (e *Event) Cut() {
	cutText(&e.Name, maxName)
	cutText(&e.Path, maxPath)
	cutText(&e.User, maxUser)
	cutText(&e.App.Release, maxRelease)
	cutText(&e.App.Environment, maxEnvironment)
	cutText(&e.App.Host, maxHost)
	cutText(&e.App.Language, maxPlatform)
	cutText(&e.App.Framework, maxPlatform)
	cutText(&e.App.SDK.Name, maxSDK)
	cutText(&e.App.SDK.Version, maxSDK)

	e.DetailsDropped = cutList(&e.Errors, maxErrors) || e.DetailsDropped
	for i := range e.Errors {
		e.Errors[i].cut()
	}
	e.DetailsDropped = cutList(&e.Timeline, maxSteps) || e.DetailsDropped
	for i := range e.Timeline {
		cutText((*string)(&e.Timeline[i].Type), maxStepType)
		cutText(&e.Timeline[i].Text, maxStepText)
	}
}

func (e *Error) cut() {
	cutText(&e.Class, maxClass)
	cutText(&e.Message, maxMessage)
	cutList(&e.Frames, maxFrames)
	for i := range e.Frames {
		cutText(&e.Frames[i].File, maxFile)
		cutText(&e.Frames[i].Function, maxFunction)
	}
}

// cutText never cuts inside a character.
func cutText(text *string, limit int) {
	if len(*text) <= limit {
		return
	}
	for limit > 0 && !utf8.RuneStart((*text)[limit]) {
		limit--
	}
	*text = (*text)[:limit]
}

func cutList[T any](list *[]T, limit int) (cut bool) {
	if len(*list) <= limit {
		return false
	}
	*list = (*list)[:limit]
	return true
}
