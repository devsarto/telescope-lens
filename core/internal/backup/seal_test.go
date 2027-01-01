package backup

import (
	"archive/tar"
	"bytes"
	"compress/gzip"
	"crypto/rand"
	"errors"
	"io"
	"os"
	"strings"
	"testing"
	"time"
)

func random(size int) []byte {
	data := make([]byte, size)
	_, _ = rand.Read(data)
	return data
}

func sealed(t *testing.T, recovery, content []byte) []byte {
	t.Helper()
	var out bytes.Buffer
	s, err := seal(&out, recovery)
	if err != nil {
		t.Fatal(err)
	}
	for rest := content; len(rest) > 0; { // in writes that do not fit the pieces
		n := min(len(rest), 10_007)
		if _, err := s.Write(rest[:n]); err != nil {
			t.Fatal(err)
		}
		rest = rest[n:]
	}
	if err := s.Close(); err != nil {
		t.Fatal(err)
	}
	return out.Bytes()
}

func unseal(data, recovery []byte) ([]byte, error) {
	o, err := open(bytes.NewReader(data), recovery)
	if err != nil {
		return nil, err
	}
	return io.ReadAll(o)
}

const (
	beginSize = len(format) + saltSize
	fullPiece = pieceSize + 16
)

func TestSealAndOpen(t *testing.T) {
	recovery := random(recoverySize)
	for _, size := range []int{0, 1, pieceSize - 1, pieceSize, pieceSize + 1, 3 * pieceSize, 3*pieceSize + 5} {
		content := random(size)
		data := sealed(t, recovery, content)
		if want := beginSize + size + 16*max(1, (size+pieceSize-1)/pieceSize); len(data) != want {
			t.Errorf("%d bytes became %d, want %d", size, len(data), want)
		}
		if got, err := unseal(data, recovery); err != nil || !bytes.Equal(got, content) {
			t.Errorf("%d bytes: got %d, %v", size, len(got), err)
		}
	}
}

// The same content twice, with the same recovery key: nothing of it may look the same.
func TestEachCopyHasAKeyOfItsOwn(t *testing.T) {
	recovery, content := random(recoverySize), make([]byte, 2*pieceSize)
	one, two := sealed(t, recovery, content), sealed(t, recovery, content)
	if bytes.Equal(one[beginSize:beginSize+32], two[beginSize:beginSize+32]) {
		t.Error("two copies begin the same")
	}
	if bytes.Equal(one[beginSize:beginSize+32], one[beginSize+fullPiece:beginSize+fullPiece+32]) {
		t.Error("two pieces begin the same")
	}
}

func TestWhatDoesNotOpen(t *testing.T) {
	recovery, content := random(recoverySize), random(3*pieceSize+100)
	good, other := sealed(t, recovery, content), sealed(t, recovery, content)
	piece := func(data []byte, n int) []byte {
		return data[beginSize+n*fullPiece : min(beginSize+(n+1)*fullPiece, len(data))]
	}
	join := func(parts ...[]byte) []byte { return bytes.Join(parts, nil) }
	flip := func(at int) []byte { data := bytes.Clone(good); data[at] ^= 1; return data }
	begin := good[:beginSize]

	for name, data := range map[string][]byte{
		"cut between two pieces":       good[:beginSize+2*fullPiece],
		"cut in a piece":               good[:beginSize+2*fullPiece+50],
		"cut before the last byte":     good[:len(good)-1],
		"nothing after the beginning":  begin,
		"more after the end":           join(good, []byte("x")),
		"a whole copy after the end":   join(good, piece(good, 3)),
		"two pieces in another order":  join(begin, piece(good, 1), piece(good, 0), piece(good, 2), piece(good, 3)),
		"a piece twice":                join(begin, piece(good, 0), piece(good, 1), piece(good, 1), piece(good, 3)),
		"a piece left out":             join(begin, piece(good, 0), piece(good, 2), piece(good, 3)),
		"a piece of another copy":      join(begin, piece(good, 0), piece(other, 1), piece(good, 2), piece(good, 3)),
		"the beginning of another one": join(other[:beginSize], good[beginSize:]),
		"a changed salt":               flip(len(format) + 3),
		"a changed first piece":        flip(beginSize + 10),
		"a changed third piece":        flip(beginSize + 2*fullPiece + 10),
		"a changed last byte":          flip(len(good) - 1),
	} {
		got, err := unseal(data, recovery)
		if !errors.Is(err, errDamaged) && !errors.Is(err, errOtherKey) {
			t.Errorf("%s: got %v", name, err)
		}
		if !bytes.HasPrefix(content, got) {
			t.Errorf("%s: gave %d bytes that were never in it", name, len(got))
		}
	}

	if _, err := unseal(good, random(recoverySize)); !errors.Is(err, errOtherKey) {
		t.Errorf("another key: got %v", err)
	}
	for text, want := range map[string]string{"": "not a copy", "lensd backup v1": "not a copy", strings.Repeat("x", 100): "not a copy", "lensd backup v2\n" + strings.Repeat("x", 100): "newer lensd"} {
		if _, err := unseal([]byte(text), recovery); err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("%q: got %v", text, err)
		}
	}
	broken := errors.New("the line broke")
	o, err := open(io.MultiReader(bytes.NewReader(good[:beginSize+fullPiece+100]), failing{broken}), recovery)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := io.ReadAll(o); !errors.Is(err, broken) {
		t.Errorf("a broken line: got %v", err)
	}
}

type failing struct{ err error }

func (f failing) Read([]byte) (int, error) { return 0, f.err }

func TestRecoveryKeyForPeople(t *testing.T) {
	key := random(recoverySize)
	text := writeRecovery(key)
	if len(text) != 8*4+7 {
		t.Errorf("got %q", text)
	}
	for _, typed := range []string{text, strings.ToLower(text), " " + strings.ReplaceAll(text, "-", " ") + " ", strings.ReplaceAll(text, "-", "")} {
		if got, err := readRecovery(typed); err != nil || !bytes.Equal(got, key) {
			t.Errorf("%q: got %v", typed, err)
		}
	}
	for _, typed := range []string{"", text[:len(text)-1], text + "A", strings.Repeat("0", 32)} {
		if _, err := readRecovery(typed); err == nil || typed != "" && strings.Contains(err.Error(), typed) {
			t.Errorf("%q: got %v", typed, err)
		}
	}
}

// A copy of version 1 from 2027-01-01 that has to open for ever. It was also opened by a program in Python that was
// written from the text of the package alone.
func TestAnOldCopyOpens(t *testing.T) {
	data, err := os.ReadFile("testdata/v1.backup")
	if err != nil {
		t.Fatal(err)
	}
	recovery, err := readRecovery("AAAQ-EAYE-AUDA-OCAJ-BIFQ-YDIO-B4IB-CEQT")
	if err != nil {
		t.Fatal(err)
	}
	opened, err := open(bytes.NewReader(data), recovery)
	if err != nil {
		t.Fatal(err)
	}
	pressed, err := gzip.NewReader(opened)
	if err != nil {
		t.Fatal(err)
	}
	archive := tar.NewReader(pressed)
	for _, want := range []struct {
		name  string
		size  int64
		begin string
	}{{nameOfKey, 32, ""}, {nameOfDatabase, 122880, "SQLite format 3\x00"}} {
		header, err := archive.Next()
		if err != nil || header.Name != want.name || header.Size != want.size || !header.ModTime.Equal(time.Date(2027, 1, 1, 8, 30, 0, 0, time.UTC)) {
			t.Fatalf("got %+v %v", header, err)
		}
		if content, err := io.ReadAll(archive); err != nil || !strings.HasPrefix(string(content), want.begin) {
			t.Errorf("%s: %v", want.name, err)
		}
	}
}
