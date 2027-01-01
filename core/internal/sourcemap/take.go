package sourcemap

import (
	"bytes"
	"cmp"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json/v2"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"maps"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"strings"
	"time"

	"lensd/internal/db"
)

// Settings are those of one run of the command.
type Settings struct {
	Release string        // what the pages of this build send as their release, or nothing
	Delete  bool          // the .map files, when all was taken
	Keep    time.Duration // how long the maps of a build stay after a newer one came
	MaxSize int64         // bytes, of all builds
	Reserve int64         // bytes of the disk to leave free
}

// Taken is what came of it.
type Taken struct {
	Scripts int      // that have a map now
	Known   int      // of these, those whose map was there already
	Size    int64    // of the maps of this build here
	Deleted int      // .map files
	Left    int      // .map files that were not deleted, because they are no source maps of scripts or styles
	Older   int      // builds that were deleted
	NoRoom  bool     // some of these before their time, because all together were too large
	Without []string // scripts without a map
	Unsure  []string // scripts whose name can be the same in another build
	Skipped []string // maps that cannot be used, and why
}

// ErrNone says that a folder has no maps at all.
var ErrNone = errors.New("there is no script with a source map")

const maxScript = 50 << 20

// Take keeps the maps of a build. folder is where they go, builds are the folders of the build. It can be stopped at any
// moment: then the builds from before are all that is there.
func Take(folder string, builds []string, s Settings) (t Taken, err error) {
	if err := os.MkdirAll(folder, 0o700); err != nil {
		return t, err
	}
	unlock, err := lockFolder(folder, true)
	if err != nil {
		return t, err
	}
	defer unlock()
	all, err := readIndex(folder)
	if err != nil {
		return t, err
	}
	if err := deleteUnused(folder, all); err != nil {
		return t, err
	}
	k := keeper{folder: folder, settings: s, known: all.newestForms(s.Release), taken: &t}
	defer k.close()
	defer func() {
		if err != nil { // what was written for this build
			err = errors.Join(err, deleteUnused(folder, all))
		}
	}()
	for _, name := range builds {
		if err := k.walk(name); err != nil {
			return t, err
		}
	}
	if len(k.scripts) == 0 {
		return t, ErrNone
	}
	now := time.Now()
	left := index{Builds: append(all.Builds[:len(all.Builds):len(all.Builds)], build{
		Taken: now.Unix(), Keep: int64(s.Keep / time.Second), Release: s.Release, Scripts: k.scripts})}
	left, t.NoRoom = left.limited(now, s.MaxSize, sizeOf(folder))
	if err := left.write(folder); err != nil {
		return t, fmt.Errorf("write which maps there are: %w", err)
	}
	t.Scripts, t.Older = len(k.scripts), len(all.Builds)+1-len(left.Builds)
	all = left
	if err := deleteUnused(folder, all); err != nil {
		return t, fmt.Errorf("the maps were taken, but old ones cannot be deleted: %w", err)
	}
	if s.Delete {
		for _, file := range k.maps {
			if !isMap(file) {
				t.Left++
				continue
			}
			if err := file.remove(); err != nil && !errors.Is(err, fs.ErrNotExist) {
				return t, fmt.Errorf("the maps were taken, but visitors can still read the sources: %w", err)
			}
			t.Deleted++
		}
	}
	return t, nil
}

// isMap says that a file is a source map of a script or a style, and not another kind of map, such as one of a game. Only
// such a file is deleted.
func isMap(file mapFile) bool {
	before := strings.TrimSuffix(file.name, ".map")
	if !isScript(before) && path.Ext(before) != ".css" {
		return false
	}
	data, err := readSome(file.root, file.name, maxMap)
	return err == nil && looksLikeMap(data)
}

// newestForms has the form of each script by its hash, that of the same release before all others. It is for a script
// whose .map file was deleted after it was taken.
func (all index) newestForms(release string) map[string]scriptFile {
	forms, same := map[string]scriptFile{}, map[string]scriptFile{}
	for _, b := range all.Builds {
		for _, s := range b.Scripts {
			forms[s.Hash] = s
			if release != "" && b.Release == release {
				same[s.Hash] = s
			}
		}
	}
	maps.Copy(forms, same)
	return forms
}

// keeper collects one build.
type keeper struct {
	folder   string
	settings Settings
	known    map[string]scriptFile
	named    map[string]string // scripts of one folder in the manifest, by their path in it: the name without the hash
	scripts  []scriptFile
	counted  map[string]bool // forms
	maps     []mapFile       // every .map file of the build
	roots    []*os.Root      // the folders of the build
	taken    *Taken
}

// mapFile is found through its root again when it is deleted, so a folder that became a link leads nowhere outside.
type mapFile struct {
	root *os.Root
	name string
}

func (f mapFile) remove() error { return f.root.Remove(f.name) }

func (k *keeper) close() {
	for _, root := range k.roots {
		root.Close()
	}
}

// walk takes the scripts of one folder and of those in it, but not of node_modules or a folder whose name begins with a dot.
// It follows no links in it.
func (k *keeper) walk(name string) error {
	top, err := filepath.Abs(name)
	if err == nil {
		top, err = filepath.EvalSymlinks(top)
	}
	if err != nil {
		return err
	}
	root, err := os.OpenRoot(top)
	if err != nil {
		return err
	}
	k.roots = append(k.roots, root)
	own, err := os.Stat(k.folder)
	if err != nil {
		return err
	}
	k.named = readManifest(root)
	return fs.WalkDir(root.FS(), ".", func(file string, entry fs.DirEntry, err error) error {
		switch {
		case err != nil:
			return err
		case entry.IsDir():
			if file != "." && (entry.Name() == "node_modules" || strings.HasPrefix(entry.Name(), ".")) {
				return fs.SkipDir
			}
			if info, err := entry.Info(); err != nil || os.SameFile(info, own) {
				return cmp.Or(err, fs.SkipDir)
			}
			return nil
		case !entry.Type().IsRegular():
			return nil
		case path.Ext(file) == ".map":
			k.maps = append(k.maps, mapFile{root, file})
			return nil
		case !isScript(file):
			return nil
		}
		if err := k.take(root, top, file); err != nil {
			return fmt.Errorf("%s: %w", filepath.Join(name, file), err)
		}
		return nil
	})
}

// take fails only when nothing can go on, such as on a full disk. A map that is no good is only noted.
func (k *keeper) take(root *os.Root, top, file string) error {
	script, err := readSome(root, file, maxScript)
	if errors.Is(err, errTooLarge) {
		k.skip(file, err)
		return nil
	}
	if err != nil {
		return err
	}
	one := scriptFile{Path: filepath.Join(top, file), Hash: hash(script), HasHash: hasHash(path.Base(file)) || endsInHash(file, k.named[file])}
	data, err := readSome(root, file+".map", maxMap)
	switch {
	case errors.Is(err, fs.ErrNotExist):
		before, known := k.known[one.Hash]
		if !known {
			k.taken.Without = append(k.taken.Without, file)
			return nil
		}
		one.Form, one.DebugID = before.Form, before.DebugID
		k.taken.Known++
	case errors.Is(err, errTooLarge):
		k.skip(file, err)
		return nil
	case err != nil:
		return err
	default:
		one.Form = hash([]byte(formName), script, data) + formEnd
		if before, known := k.known[one.Hash]; known && before.Form == one.Form {
			one.DebugID = before.DebugID
			k.taken.Known++
			break
		}
		m, err := readMap(bytes.NewReader(data), filepath.Dir(one.Path)+"/")
		if err != nil {
			k.skip(file, err)
			return nil
		}
		one.DebugID = cmp.Or(m.debugID, debugIDOf(script))
		form, err := makeForm(m, string(script))
		if err != nil {
			return err
		}
		if err := k.write(one.Form, form); err != nil {
			return err
		}
	}
	return k.add(file, one)
}

func (k *keeper) skip(file string, why error) {
	k.taken.Skipped = append(k.taken.Skipped, fmt.Sprintf("%s: %v", file, why))
}

func (k *keeper) write(name string, form []byte) error {
	free, err := db.FreeBytes(k.folder)
	if err != nil {
		return err
	}
	if free-int64(len(form)) < k.settings.Reserve {
		return fmt.Errorf("the disk is almost full: %d MB are free, and %d MB must stay free", free>>20, k.settings.Reserve>>20)
	}
	return writeFile(k.folder, name, form)
}

func (k *keeper) add(file string, one scriptFile) error {
	if k.counted == nil {
		k.counted = map[string]bool{}
	}
	if !k.counted[one.Form] {
		k.counted[one.Form] = true
		k.taken.Size += sizeOf(k.folder)(one.Form)
	}
	if k.taken.Size > k.settings.MaxSize {
		return fmt.Errorf("the maps of this build alone need more than the limit of %d MB", k.settings.MaxSize>>20)
	}
	if k.scripts = append(k.scripts, one); len(k.scripts) > maxFiles {
		return fmt.Errorf("the build has more than %d scripts", maxFiles)
	}
	if !one.HasHash && one.DebugID == "" {
		k.taken.Unsure = append(k.taken.Unsure, file)
	}
	return nil
}

func hash(parts ...[]byte) string {
	sum := sha256.New()
	for _, part := range parts {
		sum.Write(part)
	}
	return hex.EncodeToString(sum.Sum(nil)[:16])
}

var errTooLarge = errors.New("it is too large")

func readSome(root *os.Root, name string, limit int64) ([]byte, error) {
	info, err := root.Lstat(name)
	if err != nil {
		return nil, err
	}
	if !info.Mode().IsRegular() {
		return nil, fs.ErrNotExist
	}
	if info.Size() > limit {
		return nil, fmt.Errorf("%w: %d MB, and the limit is %d MB", errTooLarge, info.Size()>>20, limit>>20)
	}
	file, err := root.Open(name)
	if err != nil {
		return nil, err
	}
	defer file.Close()
	data := make([]byte, info.Size())
	n, err := io.ReadFull(file, data)
	if err == io.ErrUnexpectedEOF || err == io.EOF { // it became smaller
		err = nil
	}
	return data[:n], err
}

var debugComment = regexp.MustCompile(`(?m)^//# debugId=([0-9a-fA-F-]+)\s*$`)

// debugIDOf looks in the last 5 lines, as the proposal for debug ids says.
func debugIDOf(script []byte) string {
	from := len(script)
	for range 6 {
		if from = bytes.LastIndexByte(script[:from], '\n'); from < 0 {
			from = 0
			break
		}
	}
	if found := debugComment.FindSubmatch(script[max(from, len(script)-10_000):]); found != nil {
		return debugID(string(found[1]))
	}
	return ""
}

// readManifest reads what Vite writes beside a build when it is asked to, as Laravel does: the name of each script
// without its hash. So a hash that looks like a word is known too. Without it nothing is wrong.
func readManifest(root *os.Root) map[string]string {
	names := map[string]string{}
	for _, file := range []string{"manifest.json", ".vite/manifest.json"} {
		data, err := readSome(root, file, 10<<20)
		if err != nil {
			continue
		}
		var chunks map[string]struct {
			File string `json:"file"`
			Name string `json:"name"`
		}
		if json.Unmarshal(data, &chunks) != nil {
			continue
		}
		for _, chunk := range chunks {
			if chunk.Name != "" {
				names[chunk.File] = chunk.Name
			}
		}
	}
	return names
}
