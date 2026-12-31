package main

import (
	"context"
	"errors"
	"time"
)

// watch runs the checks once a second and stops the program at the first that fails. What starts lensd
// starts it again, with the files that are there then.
func watch(ctx context.Context, stop context.CancelCauseFunc, checks ...func() error) {
	tick := time.NewTicker(time.Second)
	defer tick.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
		var errs []error
		for _, check := range checks {
			errs = append(errs, check())
		}
		if err := errors.Join(errs...); err != nil {
			stop(err)
			return
		}
	}
}
