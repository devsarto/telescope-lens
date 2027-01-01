package secret

import (
	"bytes"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestEncrypt(t *testing.T) {
	database := filepath.Join(t.TempDir(), "lens.sqlite")
	key, text := Beside(database), []byte("hidden")
	if _, err := key.Decrypt(text, "one"); err == nil || !strings.Contains(err.Error(), "is missing") {
		t.Errorf("without a key: got %v", err)
	}
	first, err := key.Encrypt(text, "one")
	if err != nil {
		t.Fatal(err)
	}
	second, err := Beside(database).Encrypt(text, "one")
	if err != nil {
		t.Fatal(err)
	}
	if bytes.Equal(first, second) || bytes.Contains(first, text) {
		t.Error("it is not encrypted well")
	}
	for _, secret := range [][]byte{first, second} {
		if got, err := key.Decrypt(secret, "one"); err != nil || !bytes.Equal(got, text) {
			t.Errorf("got %q %v", got, err)
		}
	}
	if _, err := key.Decrypt(first, "two"); err == nil {
		t.Error("a secret was read for another owner")
	}
	if info, err := os.Stat(database + ".key"); err != nil || info.Mode() != 0o600 || info.Size() != Size {
		t.Errorf("the key: %v %v", info, err)
	}
}
