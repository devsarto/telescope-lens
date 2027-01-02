package alert

import (
	"bytes"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"syscall"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/secret"
)

func (x *test) connections() []Connection {
	x.Helper()
	all, err := x.Connections(x.Context())
	if err != nil {
		x.Fatal(err)
	}
	return all
}

func TestListingGivesNoSecret(t *testing.T) {
	x := setUp(t)
	x.add("another")
	all := x.connections()
	if len(all) != 2 || all[0].Name != "another" || all[1].ID != x.id || all[1].Kind != "test" || all[1].Settings["place"] != "one" || all[1].Problem != "" {
		t.Errorf("got %+v", all)
	}
	if strings.Contains(fmt.Sprint(all), "secret of") {
		t.Errorf("a secret is in %+v", all)
	}
}

// Its -wal file too: a backup can be a copy of both.
func TestTheDatabaseGivesNoSecretAway(t *testing.T) {
	x := setUp(t)
	x.note(1, 1)
	for _, end := range []string{"", "-wal"} {
		data, err := os.ReadFile(x.settings.Database + end)
		if err != nil {
			t.Fatal(err)
		}
		if bytes.Contains(data, []byte("secret of")) {
			t.Errorf("a secret can be read in the database%s", end)
		}
	}
	// JSON holds bytes as base64, which hides them from the search above without any key.
	c, err := readConnection(t.Context(), x.db, x.id)
	if err != nil || len(c.Secrets) == 0 || bytes.Contains(c.Secrets, []byte("secret of")) {
		t.Errorf("the secrets are not encrypted: %q %v", c.Secrets, err)
	}
	if info, err := os.Stat(x.key.Path); err != nil || info.Mode() != 0o600 || info.Size() != secret.Size {
		t.Errorf("the key: %v %v", info, err)
	}
}

func TestChange(t *testing.T) {
	x := setUp(t)
	change := func(id, name string, settings map[string]string) error {
		return x.Change(t.Context(), id, name, settings)
	}
	x.services["elsewhere"] = &service{}
	if err := change(x.id, " new name ", map[string]string{"place": "elsewhere", "token": " "}); err != nil {
		t.Fatal(err)
	}
	if c := x.connections()[0]; c.Name != "new name" || c.Settings["place"] != "elsewhere" || c.ID != x.id {
		t.Errorf("got %+v", c)
	}
	if err := x.Try(t.Context(), x.id); err != nil || x.services["elsewhere"].token != "secret of one" {
		t.Errorf("the secret was not kept: %v %+v", err, x.services["elsewhere"])
	}
	if err := errors.Join(x.Change(t.Context(), "none", "a", nil)); !errors.Is(err, ErrNoConnection) {
		t.Errorf("got %v", err)
	}
}

func TestWhatIsRefused(t *testing.T) {
	x := setUp(t)
	good := map[string]string{"token": "t0ken"}
	for name, try := range map[string]func() error{
		"no token":           func() error { _, err := x.Add(t.Context(), "test", "a", nil); return err },
		"must be one of":     func() error { _, err := x.Add(t.Context(), "t0ken", "a", good); return err },
		"needs a name":       func() error { _, err := x.Add(t.Context(), "test", " ", good); return err },
		"be an address":      func() error { _, err := x.Add(t.Context(), "test", "https://t0ken", good); return err },
		"cannot be shown":    func() error { _, err := x.Add(t.Context(), "test", "a\nt0ken", good); return err },
		"longer than":        func() error { _, err := x.Add(t.Context(), "test", strings.Repeat("é", maxName+1), good); return err },
		"no such connection": func() error { return errors.Join(x.Remove(t.Context(), ""), x.Try(t.Context(), x.id+"%")) },
	} {
		if err := try(); err == nil || !strings.Contains(err.Error(), name) || strings.Contains(err.Error(), "t0ken") {
			t.Errorf("%s: got %v", name, err)
		}
	}
	if all := x.connections(); len(all) != 1 {
		t.Errorf("stored %+v", all)
	}
}

func TestTry(t *testing.T) {
	x := setUp(t)
	x.service.answer = func(Notice) error { return errors.New("closed") }
	if err := x.Try(t.Context(), x.id); err == nil || err.Error() != "closed" {
		t.Errorf("got %v", err)
	}
	if got := x.service.got[0].Issues[0]; !strings.Contains(got.Message, "This is a test") || got.Link != "https://lens.test/?view=issues" {
		t.Errorf("got %+v", got)
	}
	x.counts(0, 0, 0)
}

// A lost, damaged or other key: that connection says so and waits, one with a new secret goes on.
func TestWithoutTheRightKey(t *testing.T) {
	for name, damage := range map[string]func(path string) error{
		"is missing":      os.Remove,
		"is not a key":    func(path string) error { return os.WriteFile(path, []byte("half"), 0o600) },
		"is not the one":  func(path string) error { return os.WriteFile(path, make([]byte, secret.Size), 0o600) },
		"cannot be read:": func(path string) error { return errors.Join(os.Remove(path), os.Mkdir(path, 0o700)) },
	} {
		t.Run(name, func(t *testing.T) {
			x := setUp(t)
			key, err := os.ReadFile(x.key.Path)
			if err != nil {
				t.Fatal(err)
			}
			x.note(1, 1)
			if err := damage(x.key.Path); err != nil {
				t.Fatal(err)
			}
			if c := x.connections()[0]; !strings.Contains(c.Problem, "entered again") || !strings.Contains(c.Problem, name) {
				t.Errorf("got %+v", c)
			}
			if err := x.Try(t.Context(), x.id); err == nil || !strings.Contains(err.Error(), "entered again") {
				t.Errorf("got %v", err)
			}
			if err := x.Change(t.Context(), x.id, "one", map[string]string{"place": "one"}); err == nil || !strings.Contains(err.Error(), "entered again") {
				t.Errorf("a secret that cannot be read was kept: %v", err)
			}
			x.after(0)
			x.sent()
			x.counts(1, 0, 0)
			if !strings.Contains(x.logged.String(), "entered again") {
				t.Errorf("logged %s", x.logged)
			}

			if name == "is missing" || name == "is not the one" { // the others have to be taken away first
				x.add("two")
				x.note(2, 2)
				x.after(time.Second)
				x.sentTo(x.services["two"], "2 1+0")
				if err := x.Change(t.Context(), x.id, "one", map[string]string{"place": "one", "token": "again"}); err != nil {
					t.Fatal(err)
				}
				x.after(time.Second)
				x.sent("1 2+0")
				return
			}
			if _, err := x.Add(t.Context(), "test", "two", map[string]string{"token": "t"}); err == nil {
				t.Error("a file that is no key was replaced")
			}
			if err := errors.Join(os.Remove(x.key.Path), os.WriteFile(x.key.Path, key, 0o600)); err != nil {
				t.Fatal(err)
			}
			x.after(time.Hour)
			x.sent("1 1+0")
		})
	}
}

// A secret of one connection is no use in another one, for somebody who can change the database but not read the key.
func TestASecretCannotBeMoved(t *testing.T) {
	x := setUp(t)
	two := x.add("two")
	_, err := x.db.Exec(`UPDATE state SET value = json_set(value, '$.secrets', (SELECT value->>'secrets' FROM state WHERE key = ?)) WHERE key = ?`,
		keyConnection+x.id, keyConnection+two)
	if err != nil {
		t.Fatal(err)
	}
	if err := x.Try(t.Context(), two); err == nil || !strings.Contains(err.Error(), "entered again") {
		t.Errorf("got %v", err)
	}
}

// Somebody who can write in the folder must not make root write into another file, and give that away.
func TestTheNewKeyFollowsNoLink(t *testing.T) {
	x := setUp(t)
	x.remove(x.id)
	other := filepath.Join(t.TempDir(), "other")
	err := errors.Join(os.Remove(x.key.Path), os.WriteFile(other, []byte("precious"), 0o644), os.Symlink(other, x.key.Path+".new"))
	if err != nil {
		t.Fatal(err)
	}
	x.add("one")
	if data, err := os.ReadFile(other); err != nil || string(data) != "precious" {
		t.Errorf("the other file has %q, %v", data, err)
	}
	if info, err := os.Lstat(x.key.Path); err != nil || info.Mode() != 0o600 {
		t.Errorf("the key: %v %v", info, err)
	}
	if c := x.connections()[0]; c.Problem != "" {
		t.Errorf("got %+v", c)
	}
}

// Root adds the first connection, and lensd runs as the user who owns the database. CI runs this as root.
func TestTheKeyOfRootBelongsToLensd(t *testing.T) {
	if os.Getuid() != 0 {
		t.Skip("only for root")
	}
	const user, group = 1234, 5678
	x := setUp(t)
	x.remove(x.id)
	if err := errors.Join(os.Remove(x.key.Path), os.Chown(x.settings.Database, user, group)); err != nil {
		t.Fatal(err)
	}
	x.add("one")
	info, err := os.Stat(x.key.Path)
	if err != nil {
		t.Fatal(err)
	}
	if owner := info.Sys().(*syscall.Stat_t); owner.Uid != user || owner.Gid != group || info.Mode() != 0o600 {
		t.Errorf("the key belongs to %d:%d, with %v", owner.Uid, owner.Gid, info.Mode())
	}
}

// The secret of a kind must not go where another kind sends it.
func TestASecretBelongsToItsKind(t *testing.T) {
	x := setUp(t)
	other := x.settings.Kinds[0]
	other.Name = "other"
	x.settings.Kinds = append(x.settings.Kinds, other)
	if _, err := x.db.Exec(`UPDATE state SET value = json_set(value, '$.kind', 'other') WHERE key = ?`, keyConnection+x.id); err != nil {
		t.Fatal(err)
	}
	if err := x.Try(t.Context(), x.id); err == nil || !strings.Contains(err.Error(), "entered again") {
		t.Errorf("got %v", err)
	}
}

// A connection that cannot be read must not stop the errors from being stored, or the other connections.
func TestADamagedConnectionIsLeftOut(t *testing.T) {
	for _, value := range []any{`{"id":"secret of`, `["secret of"]`, `{"name":7}`, `{}`, `null`, "", 7, []byte{0xff}} {
		t.Run(fmt.Sprint(value), func(t *testing.T) {
			x := setUp(t)
			bad := x.add("bad")
			if _, err := x.db.Exec("UPDATE state SET value = ? WHERE key = ?", value, keyConnection+bad); err != nil {
				t.Fatal(err)
			}
			x.note(1, 1)
			for range 3 {
				x.after(time.Minute)
			}
			x.sent("1 1+0")
			if log := x.logged.String(); strings.Count(log, bad) != 1 || strings.Contains(log, "secret of") {
				t.Errorf("logged %s", log)
			}
			all := x.connections()
			if len(all) != 2 || all[0].ID != bad || all[0].Problem == "" || all[1].Problem != "" || strings.Contains(fmt.Sprint(all), "secret of") {
				t.Errorf("got %+v", all)
			}
			if err := x.Try(t.Context(), bad); err == nil || strings.Contains(err.Error(), "secret of") {
				t.Errorf("got %v", err)
			}
			x.remove(bad)
		})
	}
}

// Two programs that add the first connection at the same moment use one key.
func TestOneKeyIsMade(t *testing.T) {
	x := setUp(t)
	x.remove(x.id)
	if err := os.Remove(x.key.Path); err != nil {
		t.Fatal(err)
	}
	var adding sync.WaitGroup
	for range 8 {
		adding.Go(func() {
			store, err := db.Open(x.settings.Database)
			if err != nil {
				t.Error(err)
				return
			}
			defer store.Close()
			if _, err := New(store, x.log, x.settings).Add(t.Context(), "test", "same", map[string]string{"place": "one", "token": "t"}); err != nil {
				t.Error(err)
			}
		})
	}
	adding.Wait()
	all := x.connections()
	for _, c := range all {
		if c.Problem != "" {
			t.Errorf("got %+v", c)
		}
	}
	if len(all) != 8 {
		t.Errorf("%d connections", len(all))
	}
}

// Such as after going back to an older lensd.
func TestAnUnknownKindIsLeftAlone(t *testing.T) {
	x := setUp(t)
	x.settings.Kinds[0].Name = "newer"
	x.note(1, 1)
	x.after(0)
	x.counts(0, 0, 0)
	if all := x.connections(); len(all) != 1 || all[0].Problem == "" {
		t.Errorf("got %+v", all)
	}
}
