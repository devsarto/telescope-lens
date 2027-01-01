package backup

import (
	"bufio"
	"crypto/aes"
	"crypto/cipher"
	"crypto/hkdf"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base32"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"strings"
)

// See the text of the package for the format. A change needs a new version.
const (
	formatOfAny  = "lensd backup v"
	format       = formatOfAny + "1\n"
	saltSize     = 32
	pieceSize    = 64 << 10
	recoverySize = 20
)

var (
	errOtherKey = errors.New("the recovery key is not the one this copy was made with, or the copy was changed")
	errDamaged  = errors.New("the copy is damaged: it was cut or changed. Name an older one")
	errNotOurs  = errors.New("this is not a copy of lensd")
)

var letters = base32.StdEncoding.WithPadding(base32.NoPadding)

// writeRecovery writes the key for people, in groups of 4.
func writeRecovery(key []byte) string {
	text := letters.EncodeToString(key)
	var groups []string
	for ; len(text) > 4; text = text[4:] {
		groups = append(groups, text[:4])
	}
	return strings.Join(append(groups, text), "-")
}

func readRecovery(text string) ([]byte, error) {
	text = strings.NewReplacer("-", "", " ", "").Replace(strings.ToUpper(text))
	key, err := letters.DecodeString(text)
	if err != nil || len(text) != letters.EncodedLen(recoverySize) {
		return nil, errors.New("this is not a recovery key: that has 8 groups of 4, with letters and the numbers 2 to 7")
	}
	return key, nil
}

func cipherOf(recovery, salt []byte) (cipher.AEAD, error) {
	key, err := hkdf.Key(sha256.New, recovery, salt, format, 32)
	if err != nil {
		return nil, err
	}
	block, err := aes.NewCipher(key)
	if err != nil {
		return nil, err
	}
	return cipher.NewGCM(block)
}

func nonceOf(number uint64, last bool) []byte {
	nonce := make([]byte, 12)
	binary.BigEndian.PutUint64(nonce[3:], number)
	if last {
		nonce[11] = 1
	}
	return nonce
}

// sealer encrypts what is written to it. Without Close the last piece is missing, and the copy does not open.
type sealer struct {
	to     io.Writer
	aead   cipher.AEAD
	piece  []byte // not encrypted yet
	number uint64
}

func seal(to io.Writer, recovery []byte) (*sealer, error) {
	salt := make([]byte, saltSize)
	_, _ = rand.Read(salt) // never fails
	aead, err := cipherOf(recovery, salt)
	if err != nil {
		return nil, err
	}
	if _, err := to.Write(append([]byte(format), salt...)); err != nil {
		return nil, err
	}
	return &sealer{to: to, aead: aead, piece: make([]byte, 0, pieceSize+aead.Overhead())}, nil
}

func (s *sealer) Write(p []byte) (written int, err error) {
	for len(p) > 0 {
		if len(s.piece) == pieceSize { // only now it is known that this is not the last one
			if err := s.send(false); err != nil {
				return written, err
			}
		}
		n := min(len(p), pieceSize-len(s.piece))
		s.piece = append(s.piece, p[:n]...)
		p = p[n:]
		written += n
	}
	return written, nil
}

func (s *sealer) Close() error { return s.send(true) }

func (s *sealer) send(last bool) error {
	_, err := s.to.Write(s.aead.Seal(s.piece[:0], nonceOf(s.number, last), s.piece, nil))
	s.piece = s.piece[:0]
	s.number++
	return err
}

// opener decrypts. It gives nothing that was not checked, and io.EOF only after the last piece.
type opener struct {
	from   *bufio.Reader
	aead   cipher.AEAD
	piece  []byte
	rest   []byte // of the piece that was opened
	number uint64
	done   bool
}

func open(from io.Reader, recovery []byte) (*opener, error) {
	begin := make([]byte, len(format)+saltSize)
	if _, err := io.ReadFull(from, begin); err != nil {
		if err == io.EOF || err == io.ErrUnexpectedEOF {
			err = errNotOurs
		}
		return nil, err
	}
	if got := string(begin[:len(format)]); got != format {
		if strings.HasPrefix(got, formatOfAny) {
			return nil, errors.New("the copy was made by a newer lensd: use that version to restore it")
		}
		return nil, errNotOurs
	}
	aead, err := cipherOf(recovery, begin[len(format):])
	if err != nil {
		return nil, err
	}
	size := pieceSize + aead.Overhead()
	return &opener{from: bufio.NewReaderSize(from, size), aead: aead, piece: make([]byte, size)}, nil
}

func (o *opener) Read(p []byte) (int, error) {
	for len(o.rest) == 0 {
		if o.done {
			return 0, io.EOF
		}
		if err := o.next(); err != nil {
			return 0, err
		}
	}
	n := copy(p, o.rest)
	o.rest = o.rest[n:]
	return n, nil
}

func (o *opener) next() error {
	n, err := io.ReadFull(o.from, o.piece)
	if err == nil {
		_, err = o.from.Peek(1) // is there another one?
	}
	last := err == io.EOF || err == io.ErrUnexpectedEOF
	if err != nil && !last {
		return fmt.Errorf("read the copy: %w", err)
	}
	o.rest, err = o.aead.Open(o.piece[:0], nonceOf(o.number, last), o.piece[:n], nil)
	if err != nil {
		if o.number == 0 {
			return errOtherKey
		}
		return errDamaged
	}
	o.number++
	o.done = last
	return nil
}
