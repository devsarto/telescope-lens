package sourcemap

import (
	"encoding/json/v2"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"time"
)

// The folder has a file for each form, named by what it was made of, and the index, which says what each build has.
// Nothing counts before the index names it, and the index is replaced as a whole. So lensd sees a build with all its
// maps or not at all, also when the command is killed at any moment. What was left then is deleted the next time.
const (
	indexName  = "index.json"
	lockName   = "lock"
	formEnd    = ".map"
	unfinished = ".part" // at the end of the name of a file that is still written
)

// maxFiles is how many scripts all builds may have together: lensd keeps the index in memory.
const maxFiles = 20_000

type index struct {
	Builds []build `json:"builds"` // the newest is the last, and in use
}

// build is what one run of the command took.
type build struct {
	Taken   int64        `json:"taken"` // unix seconds
	Keep    int64        `json:"keep"`  // seconds, after a newer build came
	Release string       `json:"release"`
	Scripts []scriptFile `json:"scripts"`
}

type scriptFile struct {
	Path    string `json:"path"`     // on the disk
	Hash    string `json:"hash"`     // of the script
	Form    string `json:"form"`     // the name of its file here
	HasHash bool   `json:"has_hash"` // its name is that of no other script
	DebugID string `json:"debug_id"`
}

// Beside is the folder for the maps of the lensd that has this database.
func Beside(database string) string { return database + ".maps" }

// lockFolder keeps two that change the folder apart. The system lets go of it when the program ends, however it ends.
func lockFolder(folder string, wait bool) (unlock func(), err error) {
	file, err := os.OpenFile(filepath.Join(folder, lockName), os.O_RDWR|os.O_CREATE, 0o600)
	if err != nil {
		return nil, err
	}
	how := syscall.LOCK_EX
	if !wait {
		how |= syscall.LOCK_NB
	}
	for {
		if err = syscall.Flock(int(file.Fd()), how); !errors.Is(err, syscall.EINTR) {
			break
		}
	}
	if err != nil {
		return nil, errors.Join(err, file.Close())
	}
	return func() { file.Close() }, nil
}

// readIndex returns an empty one when there is none, or none that can be read: the maps of the next build are worth
// more than an error each time.
func readIndex(folder string) (index, error) {
	var all index
	data, err := os.ReadFile(filepath.Join(folder, indexName))
	if errors.Is(err, fs.ErrNotExist) {
		return all, nil
	}
	if err != nil {
		return all, err
	}
	if err := json.Unmarshal(data, &all); err != nil {
		return index{}, nil
	}
	return all, nil
}

func (all index) write(folder string) error {
	data, err := json.Marshal(all, json.OmitZeroStructFields(true))
	if err != nil {
		return err
	}
	return writeFile(folder, indexName, data)
}

// writeFile gives a file its name only when all of it is on the disk.
func writeFile(folder, name string, data []byte) error {
	path := filepath.Join(folder, name)
	file, err := os.OpenFile(path+unfinished, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o600)
	if err != nil {
		return err
	}
	_, err = file.Write(data)
	err = errors.Join(err, file.Sync(), file.Close())
	if err == nil {
		err = os.Rename(path+unfinished, path)
	}
	if err != nil {
		return errors.Join(err, os.Remove(path+unfinished))
	}
	return syncFolder(folder)
}

func syncFolder(folder string) error {
	opened, err := os.Open(folder)
	if err != nil {
		return err
	}
	return errors.Join(opened.Sync(), opened.Close())
}

// limited leaves out the oldest builds: those that are too old, and those that are too much. Never the newest. size
// says how large the file of a form is. noRoom is true when one had to go before its time.
func (all index) limited(now time.Time, maxSize int64, size func(form string) int64) (left index, noRoom bool) {
	builds := all.Builds
	if len(builds) == 0 {
		return all, false
	}
	counted := map[string]bool{}
	var bytes int64
	scripts := 0
	for i := len(builds) - 1; i >= 0; i-- {
		b := builds[i]
		for _, s := range b.Scripts {
			if !counted[s.Form] {
				counted[s.Form] = true
				bytes += size(s.Form)
			}
		}
		scripts += len(b.Scripts)
		if i == len(builds)-1 {
			continue
		}
		tooMuch, tooOld := bytes > maxSize || scripts > maxFiles, now.Unix()-builds[i+1].Taken > b.Keep
		if tooMuch || tooOld {
			return index{Builds: builds[i+1:]}, !tooOld
		}
	}
	return all, false
}

// deleteUnused deletes what no build has, and what was left half-written. It touches only names of its own.
func deleteUnused(folder string, all index) error {
	used := map[string]bool{}
	for _, b := range all.Builds {
		for _, s := range b.Scripts {
			used[s.Form] = true
		}
	}
	entries, err := os.ReadDir(folder)
	if err != nil {
		return err
	}
	var failed []error
	for _, entry := range entries {
		name := entry.Name()
		if !strings.HasSuffix(name, unfinished) && (!strings.HasSuffix(name, formEnd) || used[name]) {
			continue
		}
		if err := os.Remove(filepath.Join(folder, name)); err != nil {
			failed = append(failed, err)
		}
	}
	return errors.Join(failed...)
}

func sizeOf(folder string) func(form string) int64 {
	return func(form string) int64 {
		info, err := os.Stat(filepath.Join(folder, filepath.Base(form)))
		if err != nil {
			return 0
		}
		return info.Size()
	}
}

// deleteOld is for a lensd whose builds do not change any more: each new build deletes old ones itself.
func deleteOld(folder string, now time.Time) error {
	if _, err := os.Stat(folder); err != nil {
		if errors.Is(err, fs.ErrNotExist) {
			return nil
		}
		return err
	}
	unlock, err := lockFolder(folder, false)
	if errors.Is(err, syscall.EWOULDBLOCK) {
		return nil // the command is at work, and deletes them
	}
	if err != nil {
		return err
	}
	defer unlock()
	all, err := readIndex(folder)
	if err != nil {
		return err
	}
	left, _ := all.limited(now, 1<<62, func(string) int64 { return 0 })
	if len(left.Builds) < len(all.Builds) {
		if err := left.write(folder); err != nil {
			return fmt.Errorf("write which maps there are: %w", err)
		}
	}
	return deleteUnused(folder, left)
}
