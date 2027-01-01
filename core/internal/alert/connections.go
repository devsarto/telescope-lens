package alert

import (
	"context"
	"crypto/rand"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"maps"
	"slices"
	"strings"
	"time"
	"unicode"
	"unicode/utf8"

	"lensd/internal/db"
)

// Kind is a kind of service. Each has a folder in connect.
type Kind struct {
	Name   string // as it is stored, such as slack
	Title  string // as people know it, such as Slack
	Help   string // one sentence: where a person finds what Fields ask for
	Link   string // a page that says more about that; empty when there is none
	Fields []Field
	// Check says what is wrong with the settings. It must not repeat a secret.
	Check func(settings map[string]string) error
	// Connect gets near when the channel may reach this machine and private networks. Without it, what a person types on
	// the dashboard would be a way into the network behind lensd: connect.Dialer checks each address.
	Connect func(settings map[string]string, near bool) Channel
	// Tasks is instead of Connect, for a service in which people have tasks made. It hears no alerts.
	Tasks func(settings map[string]string, near bool) Tasks
	Place string // for Tasks: what Check looks for besides the login, such as "the list"
}

// MakesTasks is false for a service that is told about issues.
func (k Kind) MakesTasks() bool { return k.Tasks != nil }

// Field is one setting that a person fills in.
type Field struct {
	Name   string // as it is stored, such as address
	Label  string // what a person is asked for
	Secret bool   // stored encrypted, and never shown again
	Target bool   // decides where the secrets are sent: after a change of it they have to be entered again
	// CanBeSecret is for a field that can have the same text as a secret. Then it is stored as one; others are refused.
	CanBeSecret bool
	Choices     []Choice // what it can be; empty: any text. Check has to refuse the rest
}

// Choice is one value that a field can have.
type Choice struct {
	Value string // as it is stored
	Label string // what it means
}

// chosen is the value as it is stored, when somebody has written a choice with other capitals.
func (f Field) chosen(value string) string {
	for _, c := range f.Choices {
		if strings.EqualFold(c.Value, value) {
			return c.Value
		}
	}
	return value
}

// WrongError is for what a person has filled in and can put right. It repeats no value.
type WrongError struct {
	Err  error
	Hide []string // the fields with a secret that does not belong there, and NameField: do not show these again
}

// NameField is the name of the connection in WrongError.
const NameField = ""

func (e *WrongError) Error() string { return e.Err.Error() }
func (e *WrongError) Unwrap() error { return e.Err }

// Connection is a service that a person has set up.
type Connection struct {
	ID       string
	Kind     string
	Name     string            // given by a person
	Settings map[string]string // without the secrets
	Problem  string            // why it does not work until its secrets are entered again; empty when they can be read
	Stored   []string          // the fields whose value is a secret that is stored; empty when it cannot be read
	Near     bool              // it may reach this machine and private networks
	Waiting  int               // issues
	GivenUp  int               // issues, since it was added or changed
	Worked   time.Time         // the last success since it was added or changed; zero: none
	Failed   time.Time         // the first failure since then; zero: none
	Reason   string            // of the last failure
	Missed   string            // who did not get the last message that was sent, and why; empty when everybody got it

	Rules      Rules
	RulesLost  bool      // they cannot be read, so it hears of everything
	QuietUntil time.Time // when the quiet hours end that are on now, in their time zone; zero: none are on
}

// Hears says for people what it hears of and when.
func (c Connection) Hears() string {
	if c.RulesLost {
		return "What it hears of was set but cannot be read, so it hears of everything, at any time. Set it again."
	}
	return c.Rules.Sentence()
}

// stored is a connection as it is in the database.
type stored struct {
	ID       string            `json:"id"`
	Kind     string            `json:"kind"`
	Name     string            `json:"name"`
	Settings map[string]string `json:"settings,omitempty"`
	Secrets  []byte            `json:"secrets,omitempty"` // JSON like Settings, encrypted
	Near     bool              `json:"near,omitempty"`    // where it goes was chosen with the command, on the server
	row      string            // as it was read
	damaged  bool              // only the id is known
	rules    storedRules       // they have a row of their own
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
		shown, err := a.show(ctx, c)
		if err != nil {
			return nil, err
		}
		list = append(list, shown)
	}
	return list, nil
}

// Connection is one of them.
func (a *Alerts) Connection(ctx context.Context, id string) (Connection, error) {
	c, err := readConnection(ctx, a.db, id)
	if err != nil {
		return Connection{}, err
	}
	return a.show(ctx, c)
}

func (a *Alerts) show(ctx context.Context, c stored) (Connection, error) {
	shown := Connection{ID: c.ID, Kind: c.Kind, Name: c.Name, Settings: c.Settings, Near: c.Near}
	if _, _, err := a.opened(c); err != nil {
		shown.Problem = err.Error()
	} else if secrets, err := a.secrets(c); err == nil {
		shown.Stored = slices.Collect(maps.Keys(secrets))
	}
	last, err := readResult(ctx, a.db, c.ID)
	if err != nil {
		return shown, err
	}
	shown.Worked, shown.Failed, shown.Reason = timeOf(last.Worked), timeOf(last.Failed), last.Reason
	shown.GivenUp, shown.Missed = last.GivenUp, last.Missed
	shown.Rules, shown.RulesLost, shown.QuietUntil = c.rules.Rules, c.rules.lost, c.rules.quietTime().end(time.Now())
	shown.Waiting, err = readWaiting(ctx, a.db, c.ID)
	return shown, err
}

func timeOf(ms int64) time.Time {
	if ms == 0 {
		return time.Time{}
	}
	return time.UnixMilli(ms)
}

// Add stores a new connection and returns its id. Like Change and Remove it works while lensd runs, from another
// process too.
func (a *Alerts) Add(ctx context.Context, kind, name string, settings map[string]string) (id string, err error) {
	id = strings.ToLower(rand.Text()[:8]) // never used again, as a number would be
	return id, inTransaction(ctx, a.db, func(tx *sql.Tx) error {
		return a.save(ctx, tx, stored{ID: id, Kind: kind, Near: a.settings.OnServer}, name, settings, nil)
	})
}

// Change gives a connection another name and other settings. A secret that is left empty stays as it is, unless it would
// go to another place now, or its field is one of those to forget.
func (a *Alerts) Change(ctx context.Context, id, name string, settings map[string]string, forget ...string) error {
	return inTransaction(ctx, a.db, func(tx *sql.Tx) error {
		c, err := readConnection(ctx, tx, id)
		if err != nil {
			return err
		}
		if c.damaged {
			return &WrongError{Err: errDamaged}
		}
		return a.save(ctx, tx, c, name, settings, forget)
	})
}

// Remove also forgets what waits for the connection.
func (a *Alerts) Remove(ctx context.Context, id string) error {
	return inTransaction(ctx, a.db, func(tx *sql.Tx) error { return deleteConnection(ctx, tx, id) })
}

// Try sends a made-up notice at once, whatever the rules say, and keeps how that went. The error says what a person can
// do about it. After a PartlyError some have got it. A service for tasks is only asked whether it would work: a made-up
// task would stay there.
func (a *Alerts) Try(ctx context.Context, id string) error {
	c, err := readConnection(ctx, a.db, id)
	if err != nil {
		return err
	}
	kind, settings, err := a.opened(c)
	if err != nil {
		return err
	}
	if kind.MakesTasks() {
		err = kind.Tasks(settings, c.Near).Check(ctx)
	} else {
		err = kind.Connect(settings, c.Near).Send(ctx, a.madeUp(c))
	}
	if err != nil && !isPartly(err) && ctx.Err() != nil {
		return err // a notice gets more time than this, so it says nothing about the service
	}
	if problem := a.keepResult(ctx, c, err, 0); problem != nil {
		a.log.Error("cannot keep how a test went", "connection", c.Name, "error", problem)
	}
	return err
}

func (a *Alerts) madeUp(c stored) Notice {
	message := "This is a test, nothing is wrong"
	if end := c.rules.quietTime().end(time.Now()); !end.IsZero() {
		message += fmt.Sprintf(". Quiet hours are on until %s, and only a test comes now", end.Format(clockLayout))
	}
	return Notice{Link: a.link(""), Issues: []Issue{{
		Class: "LensTest", Message: message, Place: "app/Example.php:1",
		FirstSeen: time.Now().UTC().Truncate(time.Second), Count: 1, Link: a.link(""),
	}}}
}

func (a *Alerts) save(ctx context.Context, tx *sql.Tx, c stored, name string, settings map[string]string, forget []string) error {
	c, err := a.filledIn(c, name, settings, forget)
	if wrong, ok := errors.AsType[*WrongError](err); ok {
		return wrong
	}
	if err != nil {
		return &WrongError{Err: err}
	}
	if err := deleteResult(ctx, tx, c.ID); err != nil { // it says nothing about the new settings
		return err
	}
	return storeConnection(ctx, tx, c)
}

// filledIn is c with what a person wants it to be.
func (a *Alerts) filledIn(c stored, name string, settings map[string]string, forget []string) (stored, error) {
	kind, err := a.kind(c.Kind)
	if err != nil {
		return c, err
	}
	old, lost := a.secrets(c)
	moved := isMoved(kind, together(c.Settings, old), settings)
	if moved { // what the command allowed was for the old place
		c.Near = a.settings.OnServer
	}
	plain, secret := map[string]string{}, map[string]string{}
	var again []string
	for _, field := range kind.Fields {
		value := field.chosen(strings.TrimSpace(settings[field.Name]))
		switch {
		case value != "" && field.Secret:
			secret[field.Name] = value
		case value != "":
			plain[field.Name] = value
		case slices.Contains(forget, field.Name):
		case lost != nil && field.Secret:
			return c, lost
		case old[field.Name] == "":
		case moved:
			again = append(again, field.Label)
		default:
			secret[field.Name] = old[field.Name]
		}
	}
	if err := separate(kind, name, plain, secret); err != nil {
		return c, err
	}
	if c.Name, err = checkName(name); err != nil {
		return c, err
	}
	if len(again) > 0 {
		return c, fmt.Errorf("it would go to another place now, so this has to be entered again: %s", strings.Join(again, "; "))
	}
	if err := kind.Check(together(plain, secret)); err != nil {
		return c, err
	}
	c.Settings = plain
	c.Secrets, err = a.encrypted(secret, c.owner())
	return c, err
}

// separate refuses a name or an open setting with a secret in it: these are shown, logged and stored as they are. A field
// that can be one becomes a secret instead.
func separate(kind Kind, name string, plain, secret map[string]string) error {
	secrets := slices.Collect(maps.Values(secret))
	repeats := func(text string) bool {
		return slices.ContainsFunc(secrets, func(s string) bool { return Repeats(text, s) })
	}
	var hide, labels []string
	if repeats(name) {
		hide, labels = append(hide, NameField), append(labels, "Name")
	}
	for _, field := range kind.Fields {
		switch {
		case !repeats(plain[field.Name]):
		case field.CanBeSecret:
			secret[field.Name] = plain[field.Name]
			delete(plain, field.Name)
		default:
			hide, labels = append(hide, field.Name), append(labels, field.Label)
		}
	}
	if len(hide) == 0 {
		return nil
	}
	return &WrongError{Hide: hide, Err: fmt.Errorf("this has the text of a secret in it, and everybody who can log in would see it there: %s", strings.Join(labels, "; "))}
}

// shortSecret is how long a text is that can be in another one by chance, such as the password lens in lens@example.com.
const shortSecret = 8

// Repeats is true when a text that is shown would give a secret away. An address is one without its https:// too.
func Repeats(text, secret string) bool {
	text, secret = strings.ToLower(strings.TrimSpace(text)), strings.ToLower(strings.TrimSpace(secret))
	if _, rest, isAddress := strings.Cut(secret, "://"); isAddress {
		secret = strings.TrimSuffix(rest, "/")
	}
	return secret != "" && (text == secret || len(secret) >= shortSecret && strings.Contains(text, secret))
}

// isMoved is true when the secrets would go to another place than before. A secret that is left empty is no change.
func isMoved(kind Kind, before, settings map[string]string) bool {
	return slices.ContainsFunc(kind.Fields, func(field Field) bool {
		value := field.chosen(strings.TrimSpace(settings[field.Name]))
		return field.Target && value != before[field.Name] && (value != "" || !field.Secret)
	})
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

// opened is what the way to the service of a connection is made of: its settings, with the secrets.
func (a *Alerts) opened(c stored) (Kind, map[string]string, error) {
	kind, err := a.kindOf(c)
	if err != nil {
		return kind, nil, err
	}
	secrets, err := a.secrets(c)
	return kind, together(c.Settings, secrets), err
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
// lensd knows. They are no error, because storing must go on. Those that make tasks are in neither.
func (a *Alerts) told(ctx context.Context, from db.Querier) (told, others []stored, err error) {
	all, err := readConnections(ctx, from)
	for _, c := range all {
		kind, err := a.kindOf(c)
		switch {
		case err != nil:
			others = append(others, c)
		case !kind.MakesTasks():
			told = append(told, c)
		}
	}
	return told, others, err
}
