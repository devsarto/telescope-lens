package secret

import (
	"crypto/aes"
	"crypto/cipher"
	"crypto/rand"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"syscall"
)

// Size is that of the key, in bytes.
const Size = 32 // AES-256

// KeyFile holds the key that the secrets in the database are encrypted with.
type KeyFile struct {
	Path     string
	database string // lensd's user owns it, so the key has to be that user's as well
}

// Beside is the key that belongs to a database.
func Beside(database string) KeyFile { return KeyFile{Path: database + ".key", database: database} }

// Encrypt makes the key when there is none. Call it inside a transaction: these wait for each other, also those of
// another process, so that only one key is made. owner is checked when decrypting: a secret cannot be moved to another
// connection, or be used by another kind, which could send it elsewhere.
func (f KeyFile) Encrypt(text []byte, owner string) ([]byte, error) {
	key, err := f.Ensure()
	if err != nil {
		return nil, err
	}
	aead, err := f.cipher(key)
	if err != nil {
		return nil, err
	}
	return aead.Seal(nil, nil, text, []byte(owner)), nil
}

// Ensure makes the key when there is none. Call it inside a transaction, like Encrypt.
func (f KeyFile) Ensure() (key []byte, err error) {
	key, err = os.ReadFile(f.Path)
	if errors.Is(err, fs.ErrNotExist) {
		key, err = f.make()
	}
	if err != nil {
		return nil, fmt.Errorf("the key for secrets: %w", err)
	}
	return key, nil
}

// Decrypt says what a person can do when the key is not the right one.
func (f KeyFile) Decrypt(secret []byte, owner string) ([]byte, error) {
	key, err := os.ReadFile(f.Path)
	if errors.Is(err, fs.ErrNotExist) {
		return nil, fmt.Errorf("the key %s is missing", f.Path)
	}
	if err != nil {
		return nil, fmt.Errorf("the key cannot be read: %w", err)
	}
	aead, err := f.cipher(key)
	if err != nil {
		return nil, err
	}
	text, err := aead.Open(nil, nil, secret, []byte(owner))
	if err != nil {
		return nil, fmt.Errorf("the key %s is not the one they were encrypted with", f.Path)
	}
	return text, nil
}

func (f KeyFile) cipher(key []byte) (cipher.AEAD, error) {
	if len(key) != Size {
		return nil, fmt.Errorf("%s is not a key: put the right one back, or delete it and enter the secrets again", f.Path)
	}
	block, err := aes.NewCipher(key)
	if err != nil {
		return nil, err
	}
	return cipher.NewGCMWithRandomNonce(block)
}

// make writes another file first, so that a crash never leaves half a key. It is on the disk before the secrets are.
// That file must be a new one: root can run this in a folder of another user, who could put a link there.
func (f KeyFile) make() ([]byte, error) {
	key := make([]byte, Size)
	_, _ = rand.Read(key) // never fails
	if err := os.Remove(f.Path + ".new"); err != nil && !errors.Is(err, fs.ErrNotExist) {
		return nil, err
	}
	file, err := os.OpenFile(f.Path+".new", os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o600)
	if err != nil {
		return nil, err
	}
	_, err = file.Write(key)
	if err := errors.Join(err, f.giveToOwner(file), file.Sync(), file.Close()); err != nil {
		return nil, err
	}
	if err := os.Rename(f.Path+".new", f.Path); err != nil {
		return nil, err
	}
	folder, err := os.Open(filepath.Dir(f.Path))
	if err != nil {
		return nil, err
	}
	return key, errors.Join(folder.Sync(), folder.Close())
}

// giveToOwner is for a command that root runs: lensd itself could not read the key otherwise.
func (f KeyFile) giveToOwner(file *os.File) error {
	if os.Geteuid() != 0 {
		return nil
	}
	info, err := os.Stat(f.database)
	if err != nil {
		return err
	}
	owner := info.Sys().(*syscall.Stat_t)
	return file.Chown(int(owner.Uid), int(owner.Gid))
}
