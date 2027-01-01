package web

import (
	"strings"
	"testing"
	"time"

	"lensd/internal/event"
)

const commit = "3f2a91c0b7de4856a1c09e7f5b3d2468ace01357"

func TestFactsOfEveryKind(t *testing.T) {
	s := loggedIn(t)
	for kind, address := range map[event.Kind]string{event.Request: "/requests/", event.Job: "/jobs/", event.Command: "/commands/", event.Cron: "/cron/"} {
		s.work(string(kind), kind, "a", time.Minute, func(e *event.Event) {
			e.Facts = []byte(`{"queue":"<b>mails</b>","max_tries":3,"éa_b":true}`)
		})
		s.wantWords(address+string(kind), "Queue <b>mails</b> Max tries 3 Éa b true")
		s.wantTexts(address+string(kind), "&lt;b&gt;mails")
	}
}

func TestTheCacheIsOneLine(t *testing.T) {
	s := loggedIn(t)
	s.work("used", event.Job, "a", time.Minute, func(e *event.Event) {
		e.Facts = []byte(`{"queue":"mails","cache_hits":2,"cache_misses":39,"cache_writes":1,"cache_deletes":1}`)
	})
	s.wantWords("/jobs/used", "Queue mails Cache 2 hits, 39 misses, 1 write, 1 delete Input")
	s.work("unused", event.Job, "a", time.Minute, func(e *event.Event) { e.Facts = []byte(`{"queue":"mails"}`) })
	s.wantNo("/jobs/unused", "Cache")
}

func TestACommitIsShort(t *testing.T) {
	s := loggedIn(t)
	s.work("both", event.Job, "a", time.Minute, func(e *event.Event) { e.App.Release, e.App.Commit = "1.4.0", commit })
	s.wantWords("/jobs/both", "Release 1.4.0 Commit 3f2a91c0b7de")
	s.wantTexts("/jobs/both", `<bdi title="`+commit+`">3f2a91c0b7de</bdi>`)

	// The issue keeps it, also when the job is gone.
	s.work("only", event.Job, "a", time.Minute, func(e *event.Event) { failed(e); e.App.Release, e.Errors = commit, []event.Error{{Class: "E"}} })
	s.wantTexts("/jobs/only", `<dt>Release</dt><dd class="code"><bdi title="`+commit+`">3f2a91c0b7de</bdi>`)
	if _, err := s.store.Exec("DELETE FROM events WHERE kind = 'job'"); err != nil {
		t.Fatal(err)
	}
	s.wantTexts(s.address("E"), `<bdi title="`+commit+`">3f2a91c0b7de</bdi>`)
	if page := s.get(s.address("E")).text; strings.Contains(page, "<dt>Commit") {
		t.Error("the commit is there twice")
	}
}
