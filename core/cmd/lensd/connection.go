package main

import (
	"bufio"
	"context"
	"database/sql"
	"errors"
	"flag"
	"fmt"
	"io"
	"log/slog"
	"os"
	"strconv"
	"strings"
	"text/tabwriter"
	"time"

	"lensd/internal/alert"
	"lensd/internal/backup"
	"lensd/internal/db"
	"lensd/internal/deploy"
	"lensd/internal/issue"
	"lensd/internal/metric"
	"lensd/internal/schedule"
)

// tellOf connects features that must not know each other.
func tellOf(alerts *alert.Alerts, deploys *deploy.Deploys) issue.Tell {
	return func(ctx context.Context, tx *sql.Tx, news []issue.News) error {
		var issues []alert.Issue
		for _, n := range news {
			if n.First != nil {
				began := deploy.Beginning{Version: deploy.VersionOf(n.First.App), Environment: n.First.App.Environment, At: n.First.At.UnixMilli(), Back: n.CameBack, Alone: n.First.Alone}
				if err := deploys.NoteIssue(ctx, tx, n.Issue.ID, began); err != nil {
					return err
				}
			}
			var alsoIn []alert.Seen
			for _, app := range n.AlsoIn {
				alsoIn = append(alsoIn, alert.Seen{Environment: app.Environment, Release: app.Release})
			}
			issues = append(issues, alert.Issue{ID: n.Issue.ID, Class: n.Issue.Class, Message: n.Issue.Message, Place: n.Issue.Place,
				Environment: n.App.Environment, Release: n.App.Release, AlsoIn: alsoIn, Before: n.Before,
				CameBack: n.CameBack, FirstSeen: n.Issue.FirstSeen.UTC(), Count: n.Issue.Count})
		}
		return alerts.Note(ctx, tx, issues)
	}
}

// countIn counts the errors of each issue by the hour, where the numbers of everything else are.
func countIn(metrics *metric.Metrics) func(context.Context, *sql.Tx, []issue.Counted) error {
	return func(ctx context.Context, tx *sql.Tx, list []issue.Counted) error {
		happened := make([]metric.Happened, len(list))
		for i, c := range list {
			happened[i] = metric.Happened{Name: strconv.FormatInt(c.Issue, 10), Time: c.Time, Times: c.Times}
		}
		return metrics.Count(ctx, tx, metric.Issue, happened)
	}
}

// tellOfBackups gives what happens to the backups to everybody who hears of issues.
func tellOfBackups(alerts *alert.Alerts) func(context.Context, *sql.Tx, backup.News) error {
	return func(ctx context.Context, tx *sql.Tx, n backup.News) error {
		return alerts.Tell(ctx, tx, alert.Message{About: "backup", Good: n.Good, Again: n.Again, Title: n.Title, Text: n.Text, Reason: n.Reason})
	}
}

// tellOfCrons gives what happens to the scheduled tasks to everybody who hears of issues.
func tellOfCrons(alerts *alert.Alerts) schedule.Tell {
	return func(ctx context.Context, tx *sql.Tx, n schedule.News) error {
		return alerts.Tell(ctx, tx, alert.Message{About: "cron", Good: n.Good, Again: n.Again, Title: n.Title, Text: n.Text, Reason: n.Reason})
	}
}

// numbers is what a daily summary says about all issues.
func numbers(ctx context.Context, tx *sql.Tx, before map[int64]int64, most int) (alert.Numbers, error) {
	c, err := issue.ChangeSince(ctx, tx, before, most)
	n := alert.Numbers{New: c.New, Open: c.Open, Counts: c.Counts}
	for _, o := range c.Most {
		n.Most = append(n.Most, alert.Issue{ID: o.Issue.ID, Class: o.Issue.Class, Message: o.Issue.Message, Place: o.Issue.Place,
			FirstSeen: o.Issue.FirstSeen.UTC(), Count: o.Times})
	}
	return n, err
}

const connectionUsage = `lensd connection add [-db path] <kind> <name>     adds a service that is told about issues, or that makes tasks
lensd connection list [-db path]
lensd connection try [-db path] <id>             sends a made-up issue; one for tasks is only checked
lensd connection remove [-db path] <id>

The kinds and what add reads from standard input, each on a line of its own:`

// connectionCommand adds, lists, tries and removes connections. It takes no lock, so it works while lensd runs, which
// reads them again each time.
func connectionCommand(words []string, in *os.File, out io.Writer) error {
	actions := map[string]struct {
		words int
		do    func(ctx context.Context, alerts *alert.Alerts, words []string, in *os.File, out io.Writer) error
	}{"add": {2, addConnection}, "list": {0, listConnections}, "try": {1, tryConnection}, "remove": {1, removeConnection}}

	flags := flag.NewFlagSet("lensd connection", flag.ExitOnError)
	database := flags.String("db", defaultDatabase, "the SQLite file of the lensd that is meant")
	flags.Usage = func() {
		fmt.Fprintln(flags.Output(), connectionUsage)
		for _, kind := range kinds() {
			fmt.Fprintf(flags.Output(), "  %s: %s\n", kind.Name, labels(kind))
		}
		flags.PrintDefaults()
	}
	name := ""
	if len(words) > 0 {
		name, words = words[0], words[1:]
	}
	action, known := actions[name]
	if !known {
		_ = flags.Parse([]string{name}) // for -h
		flags.Usage()
		return errors.New("say what to do: add, list, try or remove")
	}
	_ = flags.Parse(words) // it ends the program itself
	if flags.NArg() != action.words {
		flags.Usage() // the words are not repeated: one can be a secret
		return fmt.Errorf("%s needs %d words after -db. An address or a password is read from standard input: other users can see the words of a command", name, action.words)
	}
	path, err := findDatabase(*database)
	if err != nil {
		return err
	}
	store, err := db.Open(path)
	if err != nil {
		return err
	}
	defer store.Close()
	alerts := alert.New(store, slog.New(slog.DiscardHandler), alert.Settings{Database: path, Kinds: kinds(), OnServer: true})
	return action.do(context.Background(), alerts, flags.Args(), in, out)
}

func labels(kind alert.Kind) string {
	var all []string
	for _, field := range kind.Fields {
		all = append(all, labelOf(field))
	}
	return strings.Join(all, "; ")
}

// labelOf has what can be chosen too.
func labelOf(field alert.Field) string {
	var values []string
	for _, c := range field.Choices {
		values = append(values, c.Value)
	}
	if len(values) == 0 {
		return field.Label
	}
	return field.Label + ", one of: " + strings.Join(values, ", ")
}

func addConnection(ctx context.Context, alerts *alert.Alerts, words []string, in *os.File, out io.Writer) error {
	settings := map[string]string{}
	lines := bufio.NewReader(in)
	for _, kind := range alerts.Kinds() {
		if kind.Name != words[0] {
			continue // Add says it when none has this name
		}
		for _, field := range kind.Fields {
			value, err := ask(field, lines, in, out)
			if err != nil {
				return err
			}
			settings[field.Name] = value
		}
	}
	id, err := alerts.Add(ctx, words[0], words[1], settings)
	if err != nil {
		return err
	}
	fmt.Fprintf(out, "Added as %s. lensd connection try shows whether it works.\n", id)
	return nil
}

// ask says on a terminal what is needed, and does not show a secret that is typed there.
func ask(field alert.Field, lines *bufio.Reader, in *os.File, out io.Writer) (string, error) {
	show, isTerminal := hideTyping(in)
	if !isTerminal {
		return readLine(lines)
	}
	if !field.Secret {
		show()
	}
	defer show()
	for _, c := range field.Choices {
		fmt.Fprintf(out, "  %-10s %s\n", c.Value, c.Label)
	}
	fmt.Fprint(out, labelOf(field)+": ")
	value, err := readLine(lines)
	if field.Secret {
		fmt.Fprintln(out)
	}
	return value, err
}

func listConnections(ctx context.Context, alerts *alert.Alerts, _ []string, _ *os.File, out io.Writer) error {
	all, err := alerts.Connections(ctx)
	if err != nil {
		return err
	}
	table := tabwriter.NewWriter(out, 0, 0, 2, ' ', 0)
	fmt.Fprintln(table, "ID\tKIND\tNAME\tPROBLEM\tHEARS OF")
	for _, c := range all {
		hears := c.Hears()
		if placeForTasks(alerts, c) != "" {
			hears = "Nothing, it is for tasks."
		}
		fmt.Fprintf(table, "%s\t%s\t%s\t%s\t%s\n", c.ID, c.Kind, c.Name, c.Problem, hears)
	}
	return table.Flush()
}

func tryConnection(ctx context.Context, alerts *alert.Alerts, words []string, _ *os.File, out io.Writer) error {
	ctx, cancel := context.WithTimeout(ctx, time.Minute)
	defer cancel()
	c, err := alerts.Connection(ctx, words[0])
	if err != nil {
		return err
	}
	failure := alerts.Try(ctx, words[0])
	if _, partly := errors.AsType[*alert.PartlyError](failure); partly {
		failure = fmt.Errorf("it took the made-up issue, but not for everybody: %w", failure)
	}
	if !c.QuietUntil.IsZero() {
		fmt.Fprintf(out, "Quiet hours are on until %s. A test is sent all the same, alerts wait.\n", c.QuietUntil.Format("15:04 (MST)"))
	}
	if place := placeForTasks(alerts, c); failure == nil && place != "" {
		fmt.Fprintf(out, "The login works, and Lens found %s. No task was created.\n", place)
	} else if failure == nil {
		fmt.Fprintln(out, "It took the made-up issue.")
	}
	return failure
}

// placeForTasks is where a connection makes tasks, in words, or empty for one that hears of issues.
func placeForTasks(alerts *alert.Alerts, c alert.Connection) string {
	for _, kind := range alerts.Kinds() {
		if kind.Name == c.Kind && kind.MakesTasks() {
			return kind.Place
		}
	}
	return ""
}

func removeConnection(ctx context.Context, alerts *alert.Alerts, words []string, _ *os.File, out io.Writer) error {
	if err := alerts.Remove(ctx, words[0]); err != nil {
		return err
	}
	fmt.Fprintln(out, "Removed, with what was waiting for it.")
	return nil
}
