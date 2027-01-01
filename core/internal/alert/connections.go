package alert

import (
	"context"
	"crypto/rand"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"maps"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"

	"lensd/internal/db"
)

// Kind is a kind of service. Each has a folder in connect.
type Kind struct {
	Name   string // as it is stored, such as slack
	Fields []Field
	// Check says what is wrong with the settings. It must not repeat a secret.
	Check   func(settings map[string]string) error
	Connect func(settings map[string]string) Channel
}

// Field is one setting that a person fills in.
type Field struct {
	Name   string // as it is stored, such as address
	Label  string // what a person is asked for
	Secret bool   // stored encrypted, and never shown again
}

// Connection is a service that a person has set up.
type Connection struct {
	ID       string
	Kind     string
	Name     string            // given by a person
	Settings map[string]string // without the secrets
	Problem  string            // why it does not work until its secrets are entered again; empty when they can be read
}

// stored is a connection as it is in the database.
type stored struct {
	ID       string            `json:"id"`
	Kind     string            `json:"kind"`
	Name     string            `json:"name"`
	Settings map[string]string `json:"settings,omitempty"`
	Secrets  []byte            `json:"secrets,omitempty"` // JSON like Settings, encrypted
	row      string            // as it was read
	damaged  bool              // only the id is known
}

// owner is what its secrets are bound to.
func (c stored) owner() string { return c.Kind + "/" + c.ID }

const maxName = 100

// ErrNoConnection is for an id that nothing has, or has any more.
var ErrNoConnection = errors.New("there is no such connection")

// Kinds are those that can be added.
func (a *Alerts) Kinds() []Kind { return a.settings.Kinds }

// Connections lists them by name. No secret is in there.
func (a *Alerts) Connections(ctx context.Context) ([]Connection, error) {
	all, err := readConnections(ctx, a.db)
	if err != nil {
		return nil, err
	}
	var list []Connection
	for _, c := range all {
		shown := Connection{ID: c.ID, Kind: c.Kind, Name: c.Name, Settings: c.Settings}
		if _, err := a.channel(c); err != nil {
			shown.Problem = err.Error()
		}
		list = append(list, shown)
	}
	return list, nil
}

// Add stores a new connection and returns its id. Like Change and Remove it works while lensd runs, from another
// process too.
func (a *Alerts) Add(ctx context.Context, kind, name string, settings map[string]string) (id string, err error) {
	id = strings.ToLower(rand.Text()[:8]) // never used again, as a number would be
	return id, inTransaction(ctx, a.db, func(tx *sql.Tx) error {
		return a.save(ctx, tx, stored{ID: id, Kind: kind}, name, settings)
	})
}

// Change gives a connection another name and other settings. A secret that is left empty stays as it is.
func (a *Alerts) Change(ctx context.Context, id, name string, settings map[string]string) error {
	return inTransaction(ctx, a.db, func(tx *sql.Tx) error {
		c, err := readConnection(ctx, tx, id)
		if err != nil {
			return err
		}
		if c.damaged {
			return errDamaged
		}
		return a.save(ctx, tx, c, name, settings)
	})
}

// Remove also forgets what waits for the connection.
func (a *Alerts) Remove(ctx context.Context, id string) error {
	return inTransaction(ctx, a.db, func(tx *sql.Tx) error { return deleteConnection(ctx, tx, id) })
}

// Try sends a made-up notice at once. The error says what a person can do about it.
func (a *Alerts) Try(ctx context.Context, id string) error {
	c, err := readConnection(ctx, a.db, id)
	if err != nil {
		return err
	}
	channel, err := a.channel(c)
	if err != nil {
		return err
	}
	return channel.Send(ctx, Notice{Link: a.link(""), Issues: []Issue{{
		Class: "LensTest", Message: "This is a test, nothing is wrong", Place: "app/Example.php:1",
		FirstSeen: time.Now().UTC().Truncate(time.Second), Count: 1, Link: a.link(""),
	}}})
}

func (a *Alerts) save(ctx context.Context, tx *sql.Tx, c stored, name string, settings map[string]string) error {
	kind, err := a.kind(c.Kind)
	if err != nil {
		return err
	}
	if c.Name, err = checkName(name); err != nil {
		return err
	}
	old, lost := a.secrets(c)
	plain, secret := map[string]string{}, map[string]string{}
	for _, field := range kind.Fields {
		value := strings.TrimSpace(settings[field.Name])
		switch {
		case !field.Secret:
			plain[field.Name] = value
		case value != "":
			secret[field.Name] = value
		case lost != nil:
			return lost
		case old[field.Name] != "":
			secret[field.Name] = old[field.Name]
		}
	}
	if err := kind.Check(together(plain, secret)); err != nil {
		return err
	}
	c.Settings = plain
	if c.Secrets, err = a.encrypted(secret, c.owner()); err != nil {
		return err
	}
	return storeConnection(ctx, tx, c)
}

func (a *Alerts) encrypted(secrets map[string]string, owner string) ([]byte, error) {
	if len(secrets) == 0 {
		return nil, nil
	}
	text, err := json.Marshal(secrets)
	if err != nil {
		return nil, errors.New("the secrets cannot be written as JSON") // the cause could repeat them
	}
	return a.key.encrypt(text, owner)
}

func checkName(name string) (string, error) {
	name = strings.TrimSpace(name)
	switch {
	case name == "":
		return "", errors.New("the connection needs a name")
	case utf8.RuneCountInString(name) > maxName:
		return "", fmt.Errorf("the name is longer than %d characters", maxName)
	case strings.ContainsFunc(name, func(r rune) bool { return !unicode.IsPrint(r) }):
		return "", errors.New("the name has a character that cannot be shown")
	case strings.Contains(name, "://"): // put in the wrong place, and everybody would see it
		return "", errors.New("the name must not be an address: that is often a secret, and a name is shown")
	}
	return name, nil
}

func (a *Alerts) kind(name string) (Kind, error) {
	var names []string
	for _, kind := range a.settings.Kinds {
		if kind.Name == name {
			return kind, nil
		}
		names = append(names, kind.Name)
	}
	return Kind{}, fmt.Errorf("the kind must be one of: %s", strings.Join(names, ", ")) // the other one can be a secret
}

var errDamaged = errors.New("it is damaged: remove it and add it again")

func (a *Alerts) kindOf(c stored) (Kind, error) {
	if c.damaged {
		return Kind{}, errDamaged
	}
	return a.kind(c.Kind)
}

// channel is the way to the service of a connection.
func (a *Alerts) channel(c stored) (Channel, error) {
	kind, err := a.kindOf(c)
	if err != nil {
		return nil, err
	}
	secrets, err := a.secrets(c)
	if err != nil {
		return nil, err
	}
	return kind.Connect(together(c.Settings, secrets)), nil
}

func (a *Alerts) secrets(c stored) (secrets map[string]string, err error) {
	if c.Secrets == nil { // it is new, or its kind needs none
		return nil, nil
	}
	text, err := a.key.decrypt(c.Secrets, c.owner())
	if err != nil {
		return nil, fmt.Errorf("its secrets have to be entered again: %w", err)
	}
	if err := json.Unmarshal(text, &secrets); err != nil {
		return nil, errors.New("its secrets have to be entered again: they are damaged") // the cause could repeat them
	}
	return secrets, nil
}

func together(plain, secret map[string]string) map[string]string {
	all := maps.Clone(plain)
	if all == nil {
		all = map[string]string{}
	}
	maps.Copy(all, secret)
	return all
}

// told are the connections that hear about issues. The others cannot: they are damaged, or of a kind that only a newer
// lensd knows. They are no error, because storing must go on.
func (a *Alerts) told(ctx context.Context, from db.Querier) (told, others []stored, err error) {
	all, err := readConnections(ctx, from)
	for _, c := range all {
		if _, err := a.kindOf(c); err == nil {
			told = append(told, c)
		} else {
			others = append(others, c)
		}
	}
	return told, others, err
}
