package main

import (
	"bufio"
	"context"
	"errors"
	"flag"
	"fmt"
	"io"
	"log/slog"
	"os"
	"strings"
	"time"

	"lensd/internal/alert"
	"lensd/internal/db"
	"lensd/internal/explain"
)

const aiUsage = `lensd ai set [-db path]      enters who explains an issue when somebody presses the button for that; it sends nothing
lensd ai show [-db path]
lensd ai try [-db path]      sends one short sentence, and nothing of the application
lensd ai remove [-db path]   turns it off and deletes the key; explanations stay

set reads from standard input, each on a line of its own. On a terminal answer one at a time: a key that is pasted before it
is asked for can be seen. Ollama on this server speaks as openai, at http://127.0.0.1:11434/v1, and needs no key.`

// aiCommand works while lensd runs, which reads the settings again each time.
func aiCommand(words []string, in *os.File, out io.Writer) error {
	actions := map[string]func(ctx context.Context, e *explain.Explainer, store db.Querier, in *os.File, out io.Writer) error{
		"set": setAI, "show": showAI, "try": tryAI, "remove": removeAI}
	flags := flag.NewFlagSet("lensd ai", flag.ExitOnError)
	database := flags.String("db", defaultDatabase, "the SQLite file of the lensd that is meant")
	flags.Usage = func() {
		fmt.Fprintln(flags.Output(), aiUsage)
		for _, f := range aiFields() {
			fmt.Fprintf(flags.Output(), "  %s\n", labelOf(f))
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
		return errors.New("say what to do: set, show, try or remove")
	}
	_ = flags.Parse(words) // it ends the program itself
	if flags.NArg() != 0 {
		flags.Usage() // the words are not repeated: one can be a secret
		return fmt.Errorf("%s takes no words. A key is read from standard input: other users can see the words of a command", name)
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
	return action(context.Background(), explain.New(store, path, true, slog.New(slog.DiscardHandler)), store, in, out)
}

func aiFields() []alert.Field {
	var kinds []alert.Choice
	for _, k := range explain.Kinds() {
		kinds = append(kinds, alert.Choice{Value: k.Name, Label: k.Title})
	}
	return []alert.Field{{Label: "What the provider speaks", Choices: kinds}, {Label: "Address, or nothing for that of Anthropic or OpenAI itself"},
		{Label: "Key, or nothing when it needs none or stays the same", Secret: true}, {Label: "Model"}}
}

func setAI(ctx context.Context, e *explain.Explainer, store db.Querier, in *os.File, out io.Writer) error {
	var entry explain.Entry
	lines := bufio.NewReader(in)
	for i, into := range []*string{&entry.Kind, &entry.Address, &entry.Key, &entry.Model} {
		value, err := ask(aiFields()[i], lines, in, out)
		if err != nil {
			return err
		}
		*into = value
	}
	if err := e.Set(ctx, entry); err != nil {
		return err
	}
	fmt.Fprintln(out, "Saved, and nothing was sent. lensd ai try shows whether it works.")
	return showAI(ctx, e, store, in, out)
}

func showAI(ctx context.Context, e *explain.Explainer, store db.Querier, _ *os.File, out io.Writer) error {
	s, err := e.Look(ctx, store)
	if err != nil {
		return err
	}
	if !s.IsSet {
		fmt.Fprintln(out, "It is off: no provider is set up.")
		return nil
	}
	key := "no key"
	if s.HasKey {
		key = "a key that is never shown"
	}
	fmt.Fprintf(out, "%s at %s, with %s. The model is %s.\n", s.Kind.Name, s.Address, key, s.Model)
	if s.Unprotected() {
		fmt.Fprintln(out, "Warning: the address begins with http://. Anybody on the way can read what is sent, and the key.")
	}
	if s.Problem != "" {
		return errors.New(s.Problem)
	}
	return nil
}

func tryAI(ctx context.Context, e *explain.Explainer, _ db.Querier, _ *os.File, out io.Writer) error {
	began := time.Now()
	x, err := e.Test(ctx)
	if err != nil {
		return err
	}
	fmt.Fprintf(out, "It works: %s answered in %v.", x.To, time.Since(began).Round(100*time.Millisecond))
	if x.In > 0 || x.Out > 0 {
		fmt.Fprintf(out, " It used %d tokens for the question and %d for the answer.", x.In, x.Out)
	}
	fmt.Fprintf(out, "\nIt said: %s\n", strings.ReplaceAll(x.Text, "\n", " "))
	return nil
}

func removeAI(ctx context.Context, e *explain.Explainer, _ db.Querier, _ *os.File, out io.Writer) error {
	if err := e.Remove(ctx); err != nil {
		return err
	}
	fmt.Fprintln(out, "It is off, and the key is deleted. Explanations stay.")
	return nil
}
