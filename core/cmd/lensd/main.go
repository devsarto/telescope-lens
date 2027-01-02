// Command lensd is the core of Lens: it reads the messages an application leaves in a local folder,
// and those browsers send when that is turned on, stores them in its own SQLite file, and shows them on its dashboard.
// It can tell Slack and others about new issues, have tasks made in Jira and ClickUp, and make a copy of its file each night.
// When somebody asks for it, a provider of AI explains an issue.
//
// main.go only builds the parts and connects them. The other files here are about the process itself: its settings,
// what it inherits, its limits, its locks, its log, its status page and the commands: to add users and connections, to
// set who explains issues, to make and restore backups, to take the source maps of a front end, and to answer an assistant.
package main

import (
	"context"
	"fmt"
	"io"
	"log/slog"
	"os"
	"os/signal"
	"runtime"
	"runtime/debug"
	"sync"
	"syscall"
	"time"

	"lensd/internal/alert"
	"lensd/internal/backup"
	"lensd/internal/clean"
	"lensd/internal/connect/clickup"
	"lensd/internal/connect/jira"
	"lensd/internal/connect/mail"
	"lensd/internal/connect/slack"
	"lensd/internal/connect/webhook"
	"lensd/internal/db"
	"lensd/internal/deploy"
	"lensd/internal/explain"
	"lensd/internal/intake"
	"lensd/internal/intake/httpin"
	"lensd/internal/intake/inbox"
	"lensd/internal/intake/sentry"
	"lensd/internal/issue"
	"lensd/internal/metric"
	"lensd/internal/pipeline"
	"lensd/internal/schedule"
	"lensd/internal/sourcemap"
	"lensd/internal/trace"
	"lensd/internal/web"
)

// version is set when a release is built: -ldflags "-X main.version=2.0.0".
var version = "dev"

// kinds are the services that can be told about issues, and those that make tasks. A new one is a folder in connect, and
// a name here.
func kinds() []alert.Kind {
	return []alert.Kind{slack.Kind(), webhook.Kind(), mail.Kind(), jira.Kind(), clickup.Kind()}
}

func main() {
	commands := map[string]func(words []string, in *os.File, out io.Writer) error{
		"user": userCommand, "connection": connectionCommand, "backup": backupCommand, "restore": restoreCommand,
		"maps": mapsCommand, "mcp": mcpCommand, "ai": aiCommand}
	if len(os.Args) > 1 && commands[os.Args[1]] != nil {
		if err := commands[os.Args[1]](os.Args[2:], os.Stdin, os.Stdout); err != nil {
			fmt.Fprintf(os.Stderr, "lensd %s: %v\n", os.Args[1], err)
			os.Exit(1)
		}
		return
	}
	s := readSettings()
	if s.showVersion {
		fmt.Println("lensd", version)
		return
	}
	log := slog.New(newQuietHandler(slog.NewTextHandler(os.Stderr, nil)))
	if err := run(s, log); err != nil {
		log.Error("lensd stopped", "error", err)
		os.Exit(1)
	}
	log.Info("lensd stopped")
}

func run(s settings, log *slog.Logger) error {
	if err := closeInherited(); err != nil {
		log.Warn("cannot close what was open before the start", "error", err)
	}
	if err := s.complete(); err != nil {
		return err
	}
	signals, stopSignals := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stopSignals()
	ctx, stop := context.WithCancelCause(signals)
	defer stop(nil)

	if err := giveWay(s.memoryMB << 20); err != nil {
		log.Warn("cannot set the lowest priority", "error", err)
	}

	locks, err := lockAll(s.inbox, s.database)
	if err != nil {
		return err
	}
	defer locks.close()

	store, err := db.Open(s.database)
	if err != nil {
		return err
	}
	defer store.Close()
	reader, err := db.OpenReader(s.database)
	if err != nil {
		return err
	}
	defer reader.Close()
	file, err := db.Watch(s.database, s.reserveMB<<20, s.maxDBMB<<20)
	if err != nil {
		return err
	}

	telling := alert.Settings{Database: s.database, WebURL: s.webURL, Kinds: kinds(), Numbers: numbers, Reader: reader}
	alerts := alert.New(store, log, telling)
	deploys := deploy.New(store)
	traces, issues, metrics := trace.New(store), issue.New(store, tellOf(alerts, deploys)), metric.New(store)
	issues.Count = countIn(metrics)
	crons := schedule.New(store)
	pipe := pipeline.New(store, file, log, traces, issues, metrics, deploys, crons)
	cleaner := clean.New(store, file, log, s.keep, func(ctx context.Context, now time.Time) (bool, error) {
		if err := issues.WakeRested(ctx, now); err != nil {
			return false, err
		}
		return metrics.HoursToDays(ctx, now)
	}, traces, issues, alerts)
	box := inbox.New(s.inbox, store, log)
	maps := sourcemap.New(sourcemap.Beside(s.database), log)
	remote := httpin.New(s.http, httpin.Format{Path: sentry.Path, Key: sentry.Key, KeyHeader: sentry.KeyHeader, Read: readMapped(maps), WhenSkipped: sentry.StopSending}, store, log)
	backups := backup.New(store, s.database, (s.reserveMB+moreForBackup)<<20)
	backups.Log, backups.Tell = log, tellOfBackups(alerts)
	explainer := explain.New(store, s.database, false, log)
	dashboard := web.New(web.Settings{Address: s.webAddress, Inbox: s.inbox, AddUser: s.addUser(), Alerts: telling, Backups: backups, Explainer: explainer},
		reader, store, log)
	sources := []intake.Source{box, remote}

	// The limits are asked back from Go, to show what is really in use.
	log.Info("lensd started", "version", version, "inbox", s.inbox, "db", s.database,
		"cores", runtime.GOMAXPROCS(0), "memory_mb", debug.SetMemoryLimit(-1)>>20)
	var running sync.WaitGroup
	running.Go(func() { watch(ctx, stop, file.CheckSame, locks.check) })
	running.Go(func() { cleaner.Run(ctx) })
	running.Go(func() { alerts.Run(ctx) })
	running.Go(func() { backups.Run(ctx) })
	running.Go(func() { crons.Watch(ctx, tellOfCrons(alerts), log) })
	running.Go(func() { explainer.Run(ctx) })
	running.Go(func() { maps.Run(ctx) })
	running.Go(func() {
		serveStatus(ctx, s.port, log, statusPage{file: file, pipe: pipe,
			waiting: []waiting{pipe.Waiting, box.Waiting}, parts: []counts{pipe.Counts, box.Counts, remote.Counts, alerts.Counts}})
	})
	running.Go(func() { dashboard.Run(ctx) })
	for _, source := range sources {
		running.Go(func() {
			if err := source.Run(ctx, pipe); err != nil {
				log.Error("a source stopped", "error", err)
			}
		})
	}
	running.Wait()
	if signals.Err() != nil {
		return nil
	}
	return context.Cause(ctx)
}
