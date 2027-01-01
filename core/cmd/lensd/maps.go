package main

import (
	"errors"
	"flag"
	"fmt"
	"io"
	"os"
	"strings"
	"syscall"
	"time"

	"lensd/internal/event"
	"lensd/internal/intake/sentry"
	"lensd/internal/sourcemap"
)

const mapsUsage = `lensd maps [-db path] [-release name] [-delete] <folder>...
Keeps the source maps of a front end that was just built, so that errors from browsers show their real file and line. Run it
after each build, as the user that lensd runs as. The folder is that of the build, such as public/build. Give all folders
of one deploy at once: the newest build is the one that is never deleted.`

// mapsCommand works while lensd runs, which finds the new maps by itself.
func mapsCommand(words []string, _ *os.File, out io.Writer) error {
	flags := flag.NewFlagSet("lensd maps", flag.ExitOnError)
	database := flags.String("db", defaultDatabase, "the SQLite file of the lensd that is meant; the maps go into a folder beside it")
	var s sourcemap.Settings
	flags.StringVar(&s.Release, "release", "", "the release that the pages of this build send; needed when the names of the scripts have no hash")
	flags.BoolVar(&s.Delete, "delete", false, "afterwards delete the source maps of scripts and styles in the folders, so that visitors cannot read the sources")
	flags.DurationVar(&s.Keep, "keep", 30*24*time.Hour, "how long these maps stay after a newer build came")
	size := flags.Int64("max-mb", 500, "the most that the maps of all builds may take on the disk, in MB: the oldest builds are deleted first")
	reserve := flags.Int64("reserve-mb", 300, "disk space to leave free, in MB; more than that of lensd, which waits with less")
	flags.Usage = func() {
		fmt.Fprintln(flags.Output(), mapsUsage)
		flags.PrintDefaults()
	}
	_ = flags.Parse(words) // it ends the program itself
	if flags.NArg() == 0 {
		flags.Usage()
		return errors.New("say where the build is, such as public/build, after the options")
	}
	if s.Keep <= 0 || *size <= 0 || *reserve < 0 {
		return errors.New("-keep and -max-mb must be more than 0, and -reserve-mb not less")
	}
	s.MaxSize, s.Reserve = *size<<20, *reserve<<20
	path, err := findDatabase(*database)
	if err != nil {
		return err
	}
	if err := checkOwner(path); err != nil {
		return err
	}
	const memory = 64 << 20 // as lensd itself; a large map needs more
	if err := giveWay(memory); err != nil {
		fmt.Fprintf(out, "The lowest priority cannot be set: %v.\n", err)
	}
	taken, err := sourcemap.Take(sourcemap.Beside(path), flags.Args(), s)
	sayTaken(out, taken)
	if errors.Is(err, sourcemap.ErrNone) {
		return errors.New(`no source maps were taken. Does the build make them? In Vite that is build: { sourcemap: 'hidden' }`)
	}
	return err
}

// checkOwner is for a deploy that runs as somebody else: lensd could not read the maps.
func checkOwner(database string) error {
	info, err := os.Stat(database)
	if err != nil {
		return err
	}
	if owner := info.Sys().(*syscall.Stat_t).Uid; int(owner) != os.Geteuid() {
		return fmt.Errorf("run this as the user that lensd runs as, such as with sudo -u: the database belongs to the user %d, and this is %d", owner, os.Geteuid())
	}
	return nil
}

func sayTaken(out io.Writer, t sourcemap.Taken) {
	if t.Scripts > 0 {
		fmt.Fprintf(out, "Took the maps of %s: %s. %d of them were there already.\n", scripts(t.Scripts), megabytes(t.Size), t.Known)
	}
	sayList(out, t.Skipped, "These maps cannot be used")
	sayList(out, t.Without, "No map for")
	sayList(out, t.Unsure, "These names can be the same in the next build. Their errors show the real place only when the page sends the same -release as was given here, and the scripts are on its host, below a folder public")
	if t.Older > 0 {
		why := ""
		if t.NoRoom {
			why = ", because all together were larger than -max-mb allows or had too many scripts"
		}
		fmt.Fprintf(out, "Deleted the maps of %d older builds%s.\n", t.Older, why)
	}
	if t.Deleted > 0 {
		fmt.Fprintf(out, "Deleted %d .map files from the build.\n", t.Deleted)
	}
	if t.Left > 0 {
		fmt.Fprintf(out, "Left %d .map files alone: they are not source maps of scripts or styles, or cannot be read.\n", t.Left)
	}
}

func scripts(n int) string {
	if n == 1 {
		return "1 script"
	}
	return fmt.Sprintf("%d scripts", n)
}

// sayList names a few: a build can have hundreds.
func sayList(out io.Writer, list []string, title string) {
	const shown = 5
	if len(list) == 0 {
		return
	}
	more := ""
	if len(list) > shown {
		more = fmt.Sprintf(" and %d more", len(list)-shown)
		list = list[:shown]
	}
	fmt.Fprintf(out, "%s: %s%s.\n", title, strings.Join(list, ", "), more)
}

// readMapped reads what a browser sent and puts the real places into it. That has to come before anything is grouped or
// stored, and is done here so that the database does not wait for it.
func readMapped(maps *sourcemap.Maps) func(io.Reader, time.Time) (*event.Event, int, error) {
	return func(body io.Reader, now time.Time) (*event.Event, int, error) {
		e, skipped, err := sentry.Read(body, now)
		if err == nil && e != nil {
			maps.Apply(e)
		}
		return e, skipped, err
	}
}
