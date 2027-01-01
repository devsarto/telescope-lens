package backup

import (
	"context"
	"errors"
	"fmt"
	"slices"

	"lensd/internal/s3"
)

// old are the copies that go when made is there and so many are kept, which are at least 1. One with a later time than
// made was made with a wrong clock, now or then: it is not counted, and does not go because of its time.
func old(copies []Copy, made Copy, keep int) []Copy {
	var before []Copy
	for _, c := range copies {
		if c.Name != made.Name && !c.Time.After(made.Time) {
			before = append(before, c)
		}
	}
	return before[:max(0, len(before)-(keep-1))]
}

// without leaves out the copies with these names.
func without(copies []Copy, names []string) []Copy {
	return slices.DeleteFunc(slices.Clone(copies), func(c Copy) bool { return slices.Contains(names, c.Name) })
}

func namesOf(copies []Copy) (names []string) {
	for _, c := range copies {
		names = append(names, c.Name)
	}
	return names
}

// deleteOld is called when made is in the storage and was checked. Those that were never checked go too: nobody knows
// whether they open, and they must not be counted. It returns how many it deleted.
func (b *Backups) deleteOld(ctx context.Context, storage *s3.Storage, made Copy) (deleted int, err error) {
	copies, err := list(ctx, storage)
	if err != nil {
		return 0, fmt.Errorf("read which copies there are: %w", err)
	}
	if !slices.ContainsFunc(copies, func(c Copy) bool { return c.Name == made.Name && c.Size == made.Size }) {
		return 0, errors.New("the storage does not list the copy that was just made, so its list is not complete")
	}
	b.saw(copies)
	plan, ok, err := readPlan(ctx, b.db)
	if err != nil || !ok { // nobody has said how many are kept
		return 0, err
	}
	unchecked, err := readUnchecked(ctx, b.db)
	if err != nil {
		return 0, err
	}
	var gone []string
	for _, c := range copies {
		if c.Name != made.Name && slices.Contains(unchecked, c.Name) {
			gone = append(gone, c.Name)
		}
	}
	gone = append(gone, namesOf(old(without(copies, unchecked), made, plan.Keep))...)
	if len(gone) == 0 {
		return 0, nil
	}
	b.Log.Info("deleting old copies of the database", "count", len(gone), "names", shortList(gone), "kept", plan.Keep)
	for i, name := range gone {
		// First, so that it is said also when lensd is killed now.
		if err := b.changeHistory(ctx, func(h *history) { h.Deleted, h.DeletedNames = i+1, shortList(gone[:i+1]) }); err != nil {
			return i, err
		}
		if err := storage.Delete(ctx, name); err != nil {
			return i, errors.Join(err, b.changeHistory(ctx, func(h *history) { h.Deleted, h.DeletedNames = i, shortList(gone[:i]) }))
		}
	}
	left, err := list(ctx, storage)
	if err != nil {
		return len(gone), nil // they are deleted, and the page reads the list itself
	}
	b.saw(left)
	if slices.ContainsFunc(left, func(c Copy) bool { return slices.Contains(gone, c.Name) }) {
		return len(gone), errors.New("the storage still lists copies that it was told to delete")
	}
	return len(gone), nil
}

const mostNames = 20

// shortList is for the log and the page: after a smaller number was chosen there can be hundreds.
func shortList(names []string) []string { return names[:min(len(names), mostNames)] }
