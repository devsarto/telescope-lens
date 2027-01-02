package web

import (
	"slices"

	"lensd/internal/event"
)

// whyMinified says why an error in a browser shows a place in the script, and what to do. It goes by the call that a
// person looks at first, and is empty when that one is a place in a source.
func whyMinified(chain []event.Error) string {
	frames := firstError(chain).Frames
	at := max(0, slices.IndexFunc(frames, func(f event.Frame) bool { return f.InApp }))
	if at >= len(frames) {
		return ""
	}
	switch frames[at].NoMap {
	case event.NoMapThere:
		return "This is the place in the script that the browser ran, because Lens had no source map for it when the error came: run \"lensd maps\" after each build, and later errors show the real file and line."
	case event.NoMapSurelyFits:
		return "This is the place in the script that the browser ran, because Lens cannot be sure that its source map for this name is from the same build: the scripts need a hash in their names that Lens knows, or a page on the same host that sends the release given to \"lensd maps -release\"."
	case event.MapEndsBefore:
		return "This is the place in the script that the browser ran, because it is not in the script that Lens has the source map for, or the browser gave no exact place: make sure that nothing changes the scripts after \"lensd maps\" took their maps."
	case event.MapHasNoPlace:
		return "This is the place in the script that the browser ran, because its source map says nothing about it: most likely the build tool made this code itself."
	case event.MapNotReadable:
		return "This is the place in the script that the browser ran, because Lens could not read its source map: the log of lensd says why, and \"lensd maps\" makes it again after the next build."
	}
	return ""
}

// isSameError looks at the calls too: two functions can throw the same class with the same message.
func isSameError(a, b event.Error) bool {
	return a.Class == b.Class && a.Message == b.Message && slices.Equal(a.Frames, b.Frames)
}
