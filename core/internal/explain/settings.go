package explain

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"net/netip"
	"net/url"
	"slices"
	"strings"
	"unicode"

	"lensd/internal/db"
	"lensd/internal/mask"
)

// Entry is what a person fills in.
type Entry struct {
	Kind    string
	Address string // empty for that of the kind
	Key     string // empty keeps the one that is stored, as long as it goes to the same place
	Model   string
}

// Settings are what is set, for people: the key is not in there.
type Settings struct {
	IsSet   bool
	Kind    Kind
	Address string
	To      string // the name of the server in Address
	Model   string
	HasKey  bool
	Near    bool   // entered on the server, so it may reach this machine and private networks
	Used    bool   // something of an error was sent with these settings
	Problem string // why it cannot be used
}

// Unprotected is true when anybody on the way can read what is sent.
func (s Settings) Unprotected() bool {
	u, err := url.Parse(s.Address)
	if err != nil || u.Scheme != "http" || u.Hostname() == "localhost" {
		return false
	}
	ip, err := netip.ParseAddr(u.Hostname())
	return err != nil || !ip.IsLoopback()
}

// WrongError is for what a person can put right. It repeats no value.
type WrongError struct {
	Err  error
	Hide []string // address and model, when a secret can be in them: do not show these again
}

func (e *WrongError) Error() string { return e.Err.Error() }
func (e *WrongError) Unwrap() error { return e.Err }

// provider is who is asked, with the key.
type provider struct {
	Kind    string `json:"kind"`
	Address string `json:"address"`
	Model   string `json:"model"`
	Near    bool   `json:"near,omitzero"`
	Used    bool   `json:"used,omitzero"`
	Secret  []byte `json:"secret,omitempty"` // the key, encrypted
	Key     string `json:"-"`
}

func (p provider) host() string {
	u, err := url.Parse(p.Address)
	if err != nil {
		return "the provider"
	}
	return u.Host
}

// owner binds the key to where it is sent: who changes the address in the database does not get the key there.
func (p provider) owner() string { return "explain/" + p.Kind + "/" + p.Address }

// Look reads what is set.
func (e *Explainer) Look(ctx context.Context, from db.Querier) (Settings, error) {
	p, isSet, err := readProvider(ctx, from)
	if err != nil || !isSet {
		return Settings{}, err
	}
	return e.shown(p), nil
}

func (e *Explainer) shown(p provider) Settings {
	s := Settings{IsSet: true, Address: p.Address, To: p.host(), Model: p.Model, HasKey: p.Secret != nil, Near: p.Near, Used: p.Used}
	s.Kind, _ = kindOf(p.Kind)
	if _, err := e.opened(p); err != nil {
		s.Problem = err.Error()
	}
	return s
}

// opened has the key.
func (e *Explainer) opened(p provider) (provider, error) {
	if _, known := kindOf(p.Kind); !known {
		return p, errors.New("the settings are damaged, or of a newer lensd: enter them again")
	}
	if p.Secret == nil {
		return p, nil
	}
	key, err := e.key.Decrypt(p.Secret, p.owner())
	if err != nil {
		return p, fmt.Errorf("the key has to be entered again: %w", err)
	}
	p.Key = string(key)
	return p, nil
}

// Set stores who is asked from now on. Nothing is sent.
func (e *Explainer) Set(ctx context.Context, entry Entry) error {
	for _, field := range []*string{&entry.Kind, &entry.Address, &entry.Key, &entry.Model} {
		*field = strings.TrimSpace(*field)
	}
	if hide := secretsIn(entry); len(hide) > 0 {
		return &WrongError{Hide: hide, Err: errors.New("the address or the model looks as if a key is in it, and everybody who can log in would see it there. The key has a field of its own")}
	}
	return inTransaction(ctx, e.db, func(tx *sql.Tx) error {
		before, _, err := readProvider(ctx, tx)
		if err != nil {
			return err
		}
		p, err := e.filledIn(before, entry)
		if err != nil {
			return &WrongError{Err: err}
		}
		if p.Key != "" {
			if p.Secret, err = e.key.Encrypt([]byte(p.Key), p.owner()); err != nil {
				return &WrongError{Err: err}
			}
		}
		if err := remove(ctx, tx, keyTry); err != nil { // it says nothing about the new settings
			return err
		}
		return store(ctx, tx, keyProvider, p)
	})
}

func (e *Explainer) filledIn(before provider, entry Entry) (provider, error) {
	kind, known := kindOf(entry.Kind)
	if !known {
		return provider{}, errors.New("choose what the provider speaks: " + names())
	}
	p := provider{Kind: kind.Name, Address: kind.Address, Model: entry.Model, Key: entry.Key}
	if entry.Address != "" {
		p.Address = strings.TrimSuffix(strings.TrimRight(entry.Address, "/"), kind.path)
	}
	isSame := p.Kind == before.Kind && p.Address == before.Address
	p.Near = e.onServer || isSame && before.Near
	if err := checkAddress(p.Address, p.Near); err != nil {
		return p, err
	}
	if p.Model == "" || len(p.Model) > maxModel || strings.ContainsFunc(p.Model, func(r rune) bool { return !unicode.IsPrint(r) || unicode.IsSpace(r) }) {
		return p, fmt.Errorf("enter the name of the model as the provider writes it, without spaces and with at most %d characters", maxModel)
	}
	if strings.ContainsFunc(p.Key, func(r rune) bool { return r <= ' ' || r > '~' }) || len(p.Key) > maxKey {
		return p, errors.New("this is not a key: it has a space or a special sign in it, or is too long")
	}
	switch {
	case p.Key != "":
		return p, nil
	case before.Secret != nil && !isSame:
		return p, errors.New("the key would go to another place now, so enter it again. When the new place needs none, turn this off first")
	case before.Secret != nil:
		old, err := e.opened(before)
		p.Key = old.Key
		return p, err
	case !kind.KeyFree || p.Address == kind.Address:
		return p, errors.New("enter the key")
	}
	return p, nil
}

const (
	maxModel   = 200
	maxKey     = 1000
	maxAddress = 500
)

func names() string {
	var all []string
	for _, k := range Kinds() {
		all = append(all, k.Name)
	}
	return strings.Join(all, " or ")
}

func checkAddress(address string, near bool) error {
	u, err := url.Parse(address)
	switch {
	case err != nil || u.Hostname() == "" || u.Scheme != "https" && u.Scheme != "http" || len(address) > maxAddress ||
		strings.ContainsFunc(address, func(r rune) bool { return !unicode.IsPrint(r) || unicode.IsSpace(r) }):
		return errors.New("this is not an address that begins with https://")
	case u.Scheme == "http" && !near:
		return fmt.Errorf("the address must begin with https://: otherwise anybody on the way can read the key. For a provider on this server or in a private network use the command \"%s\" on the server", setCommand)
	}
	return nil
}

// secretsIn names the fields that are shown and have a secret in them.
func secretsIn(entry Entry) (hide []string) {
	repeats := func(s string) bool { return entry.Key != "" && leaks(s, entry.Key) }
	u, err := url.Parse(entry.Address)
	if repeats(entry.Address) || mask.Text(entry.Address) != entry.Address || err == nil && (u.User != nil || u.RawQuery != "" || u.Fragment != "") {
		hide = append(hide, "address")
	}
	if repeats(entry.Model) || mask.Text(entry.Model) != entry.Model || looksRandom(entry.Model) {
		hide = append(hide, "model")
	}
	return hide
}

// looksRandom is for a key that was put in the field of the model. The name of a model of that length has a - or a /.
func looksRandom(s string) bool {
	return len(s) >= 30 && !strings.ContainsAny(s, "-./:") && strings.ContainsFunc(s, unicode.IsDigit)
}

// Remove turns it off and forgets the key. Explanations stay.
func (e *Explainer) Remove(ctx context.Context) error {
	return inTransaction(ctx, e.db, func(tx *sql.Tx) error { return remove(ctx, tx, keyProvider, keyTry) })
}

// Shows is false for what must not go back to the browser.
func (e *WrongError) Shows(field string) bool { return !slices.Contains(e.Hide, field) }
