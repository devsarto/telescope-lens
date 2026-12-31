package main

import (
	"errors"
	"flag"
	"fmt"
	"path/filepath"
	"time"
)

type settings struct {
	inbox       string
	database    string
	port        int
	memoryMB    int64
	reserveMB   int64
	keep        time.Duration
	showVersion bool
}

// minReserveMB: with the largest messages, one batch can take 10 MB before the next check of the free space. With
// nothing left even deleting fails.
const minReserveMB = 16

func readSettings() settings {
	var s settings
	flag.StringVar(&s.inbox, "inbox", "storage/lens/inbox", "folder the application writes to; run lensd as the same user")
	flag.StringVar(&s.database, "db", "storage/lens/lens.sqlite", "SQLite file, made when it is not there")
	flag.IntVar(&s.port, "port", 4870, "port of the status page on 127.0.0.1; 0 picks a free one")
	flag.Int64Var(&s.memoryMB, "memory-mb", 64, "memory to stay under, in MB; a soft limit")
	// While storing waits, the inbox can still grow by its limit: 64 MB, and 128 MB for errors. The rest is
	// for deleting old data, which needs some room itself.
	flag.Int64Var(&s.reserveMB, "reserve-mb", 200, "disk space to leave free, in MB: with less, storing waits; at least 16, or 0 to turn this off")
	flag.DurationVar(&s.keep, "keep", 48*time.Hour, "how long requests, jobs, commands, cron runs and errors are kept; issues and their newest error stay")
	flag.BoolVar(&s.showVersion, "version", false, "print the version and stop")
	flag.Parse()
	return s
}

// complete checks the values, and makes the paths absolute so that the log says where the files are.
func (s *settings) complete() error {
	if s.keep <= 0 {
		return errors.New("-keep must be more than 0")
	}
	if s.memoryMB <= 0 {
		return errors.New("-memory-mb must be more than 0")
	}
	if s.reserveMB != 0 && s.reserveMB < minReserveMB {
		return fmt.Errorf("-reserve-mb must be %d or more, or 0 to turn it off: with less there can be no room left to delete old data", minReserveMB)
	}
	for _, path := range []*string{&s.inbox, &s.database} {
		absolute, err := filepath.Abs(*path)
		if err != nil {
			return err
		}
		*path = absolute
	}
	return nil
}
