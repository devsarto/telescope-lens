package sourcemap

import (
	"encoding/binary"
	"errors"
	"io"
	"sort"
)

var errDamaged = errors.New("the file is damaged")

// table is a sorted list of places with some numbers each. Rows are stored as the difference to the one before, in blocks
// that begin anew, so a lookup reads the list of blocks at a few places and then one block.
//
// A table begins with the number of blocks, then has the first place of each block and where it ends, then the blocks.
type tableWriter struct {
	blocks, rows []byte
	inBlock      int
	last         place
	was          []int32
}

const (
	blockRows = 256
	blockHead = 12
)

func (w *tableWriter) add(at place, numbers ...int32) {
	if w.inBlock == blockRows || w.was == nil {
		w.endBlock()
		w.blocks = binary.LittleEndian.AppendUint64(w.blocks, uint64(at))
		w.inBlock, w.last, w.was = 0, at, make([]int32, len(numbers))
	}
	w.rows = binary.AppendUvarint(w.rows, uint64(at-w.last))
	for i, n := range numbers {
		w.rows = binary.AppendVarint(w.rows, int64(n-w.was[i]))
		w.was[i] = n
	}
	w.last = at
	w.inBlock++
}

func (w *tableWriter) endBlock() {
	if w.was != nil {
		w.blocks = binary.LittleEndian.AppendUint32(w.blocks, uint32(len(w.rows)))
	}
}

func (w *tableWriter) bytes() []byte {
	w.endBlock()
	w.was = nil
	all := binary.LittleEndian.AppendUint32(nil, uint32(len(w.blocks)/blockHead))
	return append(append(all, w.blocks...), w.rows...)
}

// find returns the last row that begins at a place or before it. ok is false when there is none.
func find(table *io.SectionReader, p place, width int) (at place, numbers []int32, ok bool, err error) {
	count, err := readUint32(table, 0)
	if err != nil {
		return 0, nil, false, err
	}
	headsEnd := 4 + int64(count)*blockHead
	if headsEnd > table.Size() {
		return 0, nil, false, errDamaged
	}
	head := make([]byte, blockHead)
	block := sort.Search(int(count), func(i int) bool {
		if _, problem := table.ReadAt(head, 4+int64(i)*blockHead); problem != nil {
			err = problem
			return true
		}
		return place(binary.LittleEndian.Uint64(head)) > p
	}) - 1
	if err != nil || block < 0 {
		return 0, nil, false, err
	}
	if _, err := table.ReadAt(head, 4+int64(block)*blockHead); err != nil {
		return 0, nil, false, err
	}
	first, to, from := place(binary.LittleEndian.Uint64(head)), binary.LittleEndian.Uint32(head[8:]), uint32(0)
	if block > 0 {
		if from, err = readUint32(table, 4+int64(block)*blockHead-4); err != nil {
			return 0, nil, false, err
		}
	}
	if to < from || to-from > blockRows*binary.MaxVarintLen64*uint32(width+1) {
		return 0, nil, false, errDamaged
	}
	rows := make([]byte, to-from)
	if _, err := table.ReadAt(rows, headsEnd+int64(from)); err != nil {
		return 0, nil, false, err
	}
	return lastRow(rows, first, p, width)
}

func lastRow(rows []byte, next, p place, width int) (at place, numbers []int32, ok bool, err error) {
	numbers = make([]int32, width)
	for len(rows) > 0 {
		distance, n := binary.Uvarint(rows)
		if n <= 0 {
			return 0, nil, false, errDamaged
		}
		rows = rows[n:]
		if next += place(distance); next > p {
			break
		}
		at, ok = next, true
		for i := range numbers {
			difference, n := binary.Varint(rows)
			if n <= 0 {
				return 0, nil, false, errDamaged
			}
			numbers[i] += int32(difference)
			rows = rows[n:]
		}
	}
	return at, numbers, ok, nil
}

func readUint32(from io.ReaderAt, at int64) (uint32, error) {
	var b [4]byte
	_, err := from.ReadAt(b[:], at)
	return binary.LittleEndian.Uint32(b[:]), err
}

// packList puts texts one after the other, with their number and where each ends before them.
func packList(texts [][]byte) []byte {
	all := binary.LittleEndian.AppendUint32(nil, uint32(len(texts)))
	to := 0
	for _, text := range texts {
		to += len(text)
		all = binary.LittleEndian.AppendUint32(all, uint32(to))
	}
	for _, text := range texts {
		all = append(all, text...)
	}
	return all
}

// entry is one text of a list.
func entry(list *io.SectionReader, i int32) (*io.SectionReader, error) {
	count, err := readUint32(list, 0)
	if err != nil {
		return nil, err
	}
	if i < 0 || uint32(i) >= count {
		return nil, errDamaged
	}
	from := uint32(0)
	if i > 0 {
		if from, err = readUint32(list, 4*int64(i)); err != nil {
			return nil, err
		}
	}
	to, err := readUint32(list, 4*int64(i)+4)
	if err != nil {
		return nil, err
	}
	begin := 4 + 4*int64(count)
	if to < from || begin+int64(to) > list.Size() {
		return nil, errDamaged
	}
	return io.NewSectionReader(list, begin+int64(from), int64(to-from)), nil
}

// shortEntry is for a text that has a limit.
func shortEntry(list *io.SectionReader, i int32, limit int64) (string, error) {
	text, err := entry(list, i)
	if err != nil {
		return "", err
	}
	if text.Size() > limit {
		return "", errDamaged
	}
	all, err := io.ReadAll(text)
	return string(all), err
}
