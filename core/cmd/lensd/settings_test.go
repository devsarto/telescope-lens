package main

import (
	"path/filepath"
	"strings"
	"testing"
)

func TestBadSettingsAreRefused(t *testing.T) {
	t.Parallel()
	for _, bad := range []string{"-keep=0", "-keep=-1h", "-memory-mb=0", "-reserve-mb=-1", "-reserve-mb=1", "-reserve-mb=15", "-max-db-mb=0", "-web-url=lens.example.com", "-web-url=https://lens.example.com/lens", "-web-url=https://me:word@lens.example.com", "-max-db-mb=63", "-http-address=127.0.0.1:0 -http-keys=a -http-origins=https://*.example.com"} {
		l := start(t, newPlace(t), strings.Fields(bad)...)
		if err := l.waitForEnd(t); err == nil || !strings.Contains(l.log.String(), "must be") {
			t.Errorf("%s: got %v\n%s", bad, err, l.log)
		}
	}
}

func TestLogSaysWhatIsUsed(t *testing.T) {
	t.Parallel()
	folder := newPlace(t)
	l := prepare(folder, "-inbox", "in", "-db", "data/lens.sqlite", "-memory-mb", "50")
	l.Dir = filepath.Dir(folder.inbox)
	l.begin(t)
	for _, text := range []string{"inbox=" + l.Dir + "/in ", "db=" + l.Dir + "/data/lens.sqlite ", "cores=1 ", "memory_mb=50"} {
		l.waitForLog(t, text)
	}
}
