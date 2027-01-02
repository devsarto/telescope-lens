package issue

import (
	"context"
	"crypto/sha256"
	"database/sql"
	"encoding/binary"
	"fmt"
	"math"
	"slices"
)

// maxMarks is up to how many different users of an issue the count is exact. Above it is an estimate, right to about
// three in a hundred: nobody has to be remembered by name, and an issue never holds more than 8 KB for this.
const maxMarks = 1000

// marks are numbers made from the users an issue happened to, the lowest first. They are spread evenly, so how close
// together the lowest ones are says how many there are in all.
type marks []uint64

func markOf(user string) uint64 {
	hash := sha256.Sum256([]byte(user))
	return binary.BigEndian.Uint64(hash[:])
}

// with returns the same marks when nobody is new.
func (m marks) with(user string) (all marks, added bool) {
	mark := markOf(user)
	i, known := slices.BinarySearch(m, mark)
	if known || i >= maxMarks {
		return m, false
	}
	m = slices.Insert(m, i, mark)
	return m[:min(len(m), maxMarks)], true
}

// and is the users of two issues. The lowest marks of both are among the lowest of each.
func (m marks) and(more marks) marks {
	all := slices.Concat(m, more)
	slices.Sort(all)
	all = slices.Compact(all)
	return all[:min(len(all), maxMarks)]
}

func (m marks) count() int64 {
	if len(m) < maxMarks {
		return int64(len(m))
	}
	return int64(float64(maxMarks-1) / (float64(m[maxMarks-1]) / math.MaxUint64))
}

func (m marks) pack() []byte {
	packed := make([]byte, 0, 8*len(m))
	for _, mark := range m {
		packed = binary.BigEndian.AppendUint64(packed, mark)
	}
	return packed
}

func unpackMarks(packed []byte) marks {
	m := make(marks, 0, len(packed)/8+1)
	for ; len(packed) >= 8; packed = packed[8:] {
		m = append(m, binary.BigEndian.Uint64(packed))
	}
	return m
}

// noteUsers adds the users of the happenings to the issue, and gives how many it has now.
func noteUsers(ctx context.Context, tx *sql.Tx, s *saved, list []happening) error {
	if !slices.ContainsFunc(list, func(h happening) bool { return h.in.User != "" }) {
		return nil
	}
	var packed []byte
	if err := tx.QueryRowContext(ctx, "SELECT user_marks FROM issues WHERE id = ?", s.ID).Scan(&packed); err != nil {
		return fmt.Errorf("read the users of issue %d: %w", s.ID, err)
	}
	all, some := unpackMarks(packed), false
	for _, h := range list {
		if h.in.User != "" {
			var added bool
			all, added = all.with(h.in.User)
			some = some || added
		}
	}
	if !some {
		return nil
	}
	s.Users = all.count()
	if _, err := tx.ExecContext(ctx, "UPDATE issues SET users = ?, user_marks = ? WHERE id = ?", s.Users, all.pack(), s.ID); err != nil {
		return fmt.Errorf("note the users of issue %d: %w", s.ID, err)
	}
	return nil
}
