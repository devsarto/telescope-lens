package web

import (
	"context"
	"crypto/pbkdf2"
	"crypto/rand"
	"crypto/sha256"
	"crypto/subtle"
	"database/sql"
	"errors"
	"fmt"
	"net/mail"
	"strings"
	"unicode/utf8"
)

const (
	rounds      = 600_000
	minPassword = 10
	maxPassword = 1000 // bytes
)

// user is stored as JSON.
type user struct {
	Email  string `json:"email"`
	Rounds int    `json:"rounds"`
	Salt   []byte `json:"salt"`
	Hash   []byte `json:"hash"`
}

// newUser takes the time of one login.
func newUser(email, password string) (user, error) {
	u := user{Email: email, Rounds: rounds, Salt: make([]byte, 16)}
	_, _ = rand.Read(u.Salt) // never fails
	hash, err := u.hash(password)
	u.Hash = hash
	return u, err
}

// nobody takes as long to check as a real user, and no password is right.
func nobody() user {
	u := user{Rounds: rounds, Salt: make([]byte, 16), Hash: make([]byte, sha256.Size)}
	_, _ = rand.Read(u.Hash)
	return u
}

func (u user) hash(password string) ([]byte, error) {
	return pbkdf2.Key(sha256.New, password, u.Salt, u.Rounds, sha256.Size)
}

func (u user) hasPassword(password string) (bool, error) {
	hash, err := u.hash(password)
	return err == nil && subtle.ConstantTimeCompare(hash, u.Hash) == 1, err
}

// SetPassword adds a user, or changes the password of one and ends the sessions. isNew says which of the two.
func SetPassword(ctx context.Context, store *sql.DB, email, password string) (isNew bool, err error) {
	if err := CheckEmail(email); err != nil {
		return false, err
	}
	if utf8.RuneCountInString(password) < minPassword {
		return false, fmt.Errorf("the password must have %d characters or more", minPassword)
	}
	if len(password) > maxPassword {
		return false, fmt.Errorf("the password is longer than %d bytes", maxPassword)
	}
	u, err := newUser(sameEmail(email), password)
	if err != nil {
		return false, fmt.Errorf("hash the password: %w", err)
	}
	return saveUser(ctx, store, u)
}

// CheckEmail finds typing mistakes. Lens sends nothing to this address.
func CheckEmail(email string) error {
	parsed, err := mail.ParseAddress(email)
	if err != nil || parsed.Address != email || len(email) > 254 {
		return errors.New("this is not an e-mail address: " + fmt.Sprintf("%.300q", email))
	}
	return nil
}

// sameEmail: a phone begins it with a capital letter, and adds a space at the end.
func sameEmail(email string) string { return strings.ToLower(strings.TrimSpace(email)) }
