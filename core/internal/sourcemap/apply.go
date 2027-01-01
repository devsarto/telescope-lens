package sourcemap

import (
	"context"
	"errors"
	"io/fs"
	"log/slog"
	"os"
	"path"
	"path/filepath"
	"strings"
	"sync"
	"time"

	"lensd/internal/event"
)

// Maps are those that lensd looks things up in.
type Maps struct {
	folder string
	log    *slog.Logger

	mutex   sync.Mutex
	read    os.FileInfo // the index that scripts came from, nil when there was none
	scripts map[string][]known
}

// known is a script of a build.
type known struct {
	scriptFile
	release string
}

func New(folder string, log *slog.Logger) *Maps { return &Maps{folder: folder, log: log} }

// Run deletes the maps of old builds once an hour, until ctx is done.
func (m *Maps) Run(ctx context.Context) {
	tick := time.NewTicker(time.Hour)
	defer tick.Stop()
	for {
		if err := deleteOld(m.folder, time.Now()); err != nil {
			m.log.Error("cannot delete old source maps, trying again", "error", err)
		}
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
	}
}

// Apply puts the real places into an error that came from a browser, where a map surely fits. A frame that stays as it
// was says why.
func (m *Maps) Apply(e *event.Event) {
	opened := map[string]*openedForm{} // most frames are in the same script
	defer func() {
		for _, one := range opened {
			one.close()
		}
	}()
	for i := range e.Errors {
		hasCode := false // only the place a person looks at first has it: that keeps a message small
		for j := range e.Errors[i].Frames {
			f := &e.Errors[i].Frames[j]
			if !isScript(path.Base(pathOf(f.File))) {
				continue
			}
			form, why := m.choose(f.File, e.App.Release, f.DebugID)
			if why == "" {
				if opened[form] == nil {
					opened[form] = m.open(form)
				}
				why = opened[form].apply(f, !hasCode)
				hasCode = hasCode || f.Code != ""
			}
			f.NoMap = why
			if why == event.MapHasNoPlace { // the build tool made this code
				f.InApp = false
			}
		}
	}
}

// choose returns the form of the map that surely belongs to a script, or why there is none.
func (m *Maps) choose(address, release, debugID string) (form string, why event.NoMap) {
	where := pathOf(address)
	var byID, byHash, byRelease []known
	all := m.named(path.Base(where))
	for _, k := range all {
		switch {
		case debugID != "" && k.DebugID == debugID:
			byID = append(byID, k)
		case debugID != "" && k.DebugID != "": // another build
		case k.HasHash:
			byHash = append(byHash, k)
		}
		// The address has to be the end of the path on the disk: another folder can have a script with the same name.
		if release != "" && k.release == release && strings.HasSuffix(k.Path, where) && (debugID == "" || k.DebugID == "") {
			byRelease = append(byRelease, k)
		}
	}
	for _, fitting := range [][]known{byID, byHash, byRelease} {
		if form := onlyOne(fitting); form != "" {
			return form, ""
		}
	}
	if len(all) == 0 {
		return "", event.NoMapThere
	}
	return "", event.NoMapSurelyFits
}

// onlyOne returns the newest form when all are of the same script. Two scripts with one name prove that the name has
// no hash, whatever it looks like.
func onlyOne(list []known) string {
	form := ""
	for _, k := range list {
		if k.Hash != list[0].Hash {
			return ""
		}
		form = k.Form
	}
	return form
}

// named returns the scripts with this name of all builds, the newest last. It reads the index again when that is another file.
func (m *Maps) named(name string) []known {
	m.mutex.Lock()
	defer m.mutex.Unlock()
	now, err := os.Stat(filepath.Join(m.folder, indexName))
	if err != nil {
		if !errors.Is(err, fs.ErrNotExist) {
			m.log.Error("cannot read which source maps there are", "error", err)
		}
		m.read, m.scripts = nil, nil
		return nil
	}
	if m.read == nil || !os.SameFile(m.read, now) || !m.read.ModTime().Equal(now.ModTime()) {
		all, err := readIndex(m.folder)
		if err != nil {
			m.log.Error("cannot read which source maps there are", "error", err)
			return nil
		}
		m.read, m.scripts = now, map[string][]known{}
		for _, b := range all.Builds {
			for _, s := range b.Scripts {
				m.scripts[filepath.Base(s.Path)] = append(m.scripts[filepath.Base(s.Path)], known{s, b.Release})
			}
		}
	}
	return m.scripts[name]
}

type openedForm struct {
	*form
	file *os.File
	log  *slog.Logger
}

func (m *Maps) open(name string) *openedForm {
	one := &openedForm{log: m.log}
	file, err := os.Open(filepath.Join(m.folder, filepath.Base(name)))
	if err != nil {
		one.say(err)
		return one
	}
	one.file = file
	info, err := file.Stat()
	if err == nil {
		one.form, err = openForm(file, info.Size())
	}
	if err != nil {
		one.say(err)
	}
	return one
}

func (o *openedForm) say(err error) { o.log.Error("cannot use a source map", "error", err) }

func (o *openedForm) close() {
	if o.file != nil {
		o.file.Close()
	}
}

// apply changes the frame only when all of it is known.
func (o *openedForm) apply(f *event.Frame, withCode bool) event.NoMap {
	if o.form == nil {
		return event.MapNotReadable
	}
	if f.Line < 1 || f.Column < 1 {
		return event.NoMapSurelyFits
	}
	at := newPlace(f.Line-1, f.Column-1)
	if at > o.end {
		return event.NoMapSurelyFits // the script that the browser ran is another one
	}
	found, ok, err := o.look(at)
	code, first := "", 0
	if err == nil && ok && withCode && f.InApp && !found.library {
		code, first, err = o.code(found)
	}
	if err != nil {
		o.say(err)
		return event.MapNotReadable
	}
	if !ok {
		return event.MapHasNoPlace
	}
	*f = event.Frame{File: found.file, Line: found.line, Column: found.column, Function: found.function,
		InApp: f.InApp && !found.library, Code: code, CodeFrom: first}
	return ""
}
