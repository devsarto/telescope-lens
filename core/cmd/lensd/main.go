// Command lensd is the core of Lens: it reads the messages an application leaves in a local folder and
// stores them in its own SQLite file.
//
// main.go only builds the parts and connects them. The other files here are about the process itself:
// its limits, its locks, its log and its status page.
package main

import (
	"context"
	"flag"
	"fmt"
	"log/slog"
	"os"
	"os/signal"
	"path/filepath"
	"sync"
	"syscall"
	"time"

	"lensd/internal/db"
	"lensd/internal/intake"
	"lensd/internal/intake/inbox"
	"lensd/internal/pipeline"
	"lensd/internal/trace"
)

// version is set when a release is built: -ldflags "-X main.version=2.0.0".
var version = "dev"

type settings struct {
	inbox    string
	database string
	port     int
	memoryMB int64
	keep     time.Duration
}

func main() {
	var s settings
	flag.StringVar(&s.inbox, "inbox", "storage/lens/inbox", "folder the application writes to; run lensd as the same user")
	flag.StringVar(&s.database, "db", "storage/lens/lens.sqlite", "SQLite file, made when it is not there")
	flag.IntVar(&s.port, "port", 4870, "port of the status page on 127.0.0.1; 0 picks a free one")
	flag.Int64Var(&s.memoryMB, "memory-mb", 64, "memory to stay under, in MB; a soft limit")
	flag.DurationVar(&s.keep, "keep", 48*time.Hour, "how long requests, jobs, commands and cron runs are kept")
	showVersion := flag.Bool("version", false, "print the version and stop")
	flag.Parse()
	if *showVersion {
		fmt.Println("lensd", version)
		return
	}

	log := slog.New(newQuietHandler(slog.NewTextHandler(os.Stderr, nil)))
	if err := run(s, log); err != nil {
		log.Error("lensd cannot run", "error", err)
		os.Exit(1)
	}
}

func run(s settings, log *slog.Logger) error {
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	if err := giveWay(s.memoryMB << 20); err != nil {
		log.Warn("cannot set the lowest priority", "error", err)
	}

	unlock, err := lockAll(s.inbox, s.database)
	if err != nil {
		return err
	}
	defer unlock()

	store, err := db.Open(s.database)
	if err != nil {
		return err
	}
	defer store.Close()

	traces := trace.New(store, log, s.keep)
	pipe := pipeline.New(store, log, traces)
	box := inbox.New(s.inbox, store, log)
	sources := []intake.Source{box}

	log.Info("lensd started", "version", version, "inbox", filepath.Clean(s.inbox))
	var running sync.WaitGroup
	running.Go(func() { traces.Run(ctx) })
	running.Go(func() { serveStatus(ctx, s.port, log, pipe.Counts, box.Counts) })
	for _, source := range sources {
		running.Go(func() {
			if err := source.Run(ctx, pipe); err != nil {
				log.Error("a source stopped", "error", err)
			}
		})
	}
	running.Wait()
	log.Info("lensd stopped")
	return nil
}
