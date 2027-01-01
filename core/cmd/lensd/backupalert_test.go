package main

import (
	"fmt"
	"net/http"
	"strings"
	"testing"

	"lensd/internal/alert"
	"lensd/internal/s3/s3test"
)

// From a storage that refuses to the message in a service, once, over restarts. And once when it works again.
func TestAFailedBackupIsTold(t *testing.T) {
	t.Parallel()
	p, h, server := newPlace(t), &hook{}, s3test.Start(t)
	l := startWithWebhook(t, p, h.serve(t))
	l.stop(t)
	p.setBackup(t, server)
	p.missNight(t, 3)
	server.SetBefore(func(w http.ResponseWriter, _ *http.Request) bool {
		s3test.Refuse(w, 403, "AccessDenied")
		return true
	})
	store := func(n int) {
		p.putMessage(t, newID(0, n))
		l.waitFor(t, status{Stored: int64(n + 1)})
	}
	told := func(n int) []alert.Message { // without the issue of the messages that are stored
		var messages []alert.Message
		l.eventually(t, func() bool {
			messages = nil
			for _, n := range h.notices() {
				if n.Message.About != "" {
					messages = append(messages, n.Message)
				}
			}
			return len(messages) >= n
		}, func() string { return fmt.Sprintf("%d messages, want %d", len(messages), n) })
		return messages
	}
	l = start(t, p)
	m := told(1)[0]
	if m.Good || m.Title != "No backup was made" || !strings.Contains(m.Reason, "right to list") {
		t.Errorf("got %+v", m)
	}
	store(0)
	l.stop(t)
	l = start(t, p)
	store(1)
	l.stop(t)

	server.SetBefore(nil)
	p.change(t, "UPDATE state SET value = json_set(value, '$.tried', 1) WHERE key = 'backup.history'") // the pause is over
	l = start(t, p)
	if m := told(2)[1]; !m.Good || m.Title != "Backups work again" || m.Reason != "" {
		t.Errorf("got %+v", m)
	}
	store(2)
	l.checkNoSecret(t)
	l.stop(t)
	if got := told(2); len(got) != 2 {
		t.Errorf("told %+v", got)
	}
	if strings.Contains(l.log.String(), s3test.Secret) {
		t.Error("the secret of the storage is in the log")
	}
}
