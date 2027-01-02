package main

import (
	"path/filepath"
	"strings"
	"testing"
)

func TestBadSettingsAreRefused(t *testing.T) {
	t.Parallel()
	for _, bad := range []string{"-keep=0", "-keep=-1h", "-memory-mb=0", "-reserve-mb=-1", "-reserve-mb=1", "-reserve-mb=15", "-max-db-mb=0", "-web-url=lens.example.com", "-web-url=https://lens>.example.com", "-web-url=https://lens|x.example.com", "-web-url=https://lens.example.com/lens", "-web-url=https://me:word@lens.example.com", "-repository=git@github.com:acme/shop.git", "-repository=https://me:word@github.com/acme/shop", "-max-db-mb=63", "-http-address=127.0.0.1:0 -http-keys=a -http-origins=https://*.example.com"} {
		l := start(t, newPlace(t), strings.Fields(bad)...)
		if err := l.waitForEnd(t); err == nil || !strings.Contains(l.log.String(), "must be") {
			t.Errorf("%s: got %v\n%s", bad, err, l.log)
		}
	}
}

func TestWebURL(t *testing.T) {
	t.Parallel()
	for given, ok := range map[string]bool{
		"": true, "https://lens.example.com": true, "http://127.0.0.1:4880/": true, "http://[::1]:4880": true, "https://münchen.example": true,
		"https://a b": false, "https://a>": false, "https://a<b": false, "https://a|b": false, `https://a"b`: false, "https://a'b": false,
		"https://a`b": false, "https://a&b": false, "https://a*b": false, "https://a?b": false, "https://a/#b": false, "https://a\n": false, "https://a%3Eb": false,
	} {
		s := settings{webURL: given}
		if err := s.checkWebURL(); (err == nil) != ok {
			t.Errorf("%q: got %v", given, err)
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
