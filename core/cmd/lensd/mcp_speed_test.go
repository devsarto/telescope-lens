package main

import (
	"fmt"
	"net/http"
	"net/url"
	"os"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"lensd/internal/db"
)

// TestSpeedBesideAssistants measures and does not judge: what ten questions at once cost storing and the dashboard, with
// 1 million requests and 10,000 issues. It wants a quiet machine and 2 GB:
//
//	LENS_TEST_SPEED=1 TMPDIR=/a/real/disk go test -count=1 -v -run TestSpeedBesideAssistants ./cmd/lensd
func TestSpeedBesideAssistants(t *testing.T) {
	if os.Getenv("LENS_TEST_SPEED") == "" {
		t.Skip("only when LENS_TEST_SPEED is set")
	}
	p := newPlace(t)
	fillMillion(t, p)
	l, address, browser := startWithDashboard(t, p, "-max-db-mb", "8000")
	if out, err := lensdUser(password, "-db", p.database, "jane@example.com"); err != nil {
		t.Fatalf("%v %s", err, out)
	}
	answer, err := browser.PostForm(address+"/login", url.Values{"email": {"jane@example.com"}, "password": {password}})
	read(t, answer, err)

	one := startAssistant(t, p)
	for _, q := range assistantQuestions {
		took := one.ask(t, 5, q)
		t.Logf("alone  %-70s median %6.0f ms, slowest %6.0f ms", q[0]+" "+q[1], ms(took[len(took)/2]), ms(took[len(took)-1]))
	}
	t.Logf("its memory: %s at most", peakMemory(t, &lensd{Cmd: one.Cmd}))

	storeSome(t, l, p, 5000) // the first ones find nothing of the database in memory
	for range 3 {
		for _, test := range []struct {
			when       string
			assistants int
		}{{"no questions", 0}, {"ten questions of one assistant", 1}, {"ten assistants with one each", 10}} {
			stop := make(chan struct{})
			var asking sync.WaitGroup
			for n := range test.assistants {
				a := startAssistant(t, p)
				asking.Go(func() {
					for i := n; ; i++ {
						select {
						case <-stop:
							return
						default:
							a.askTogether(t, 10/test.assistants, i)
						}
					}
				})
			}
			line := fmt.Sprintf("%-31s %5.0f messages/s", test.when, storeSome(t, l, p, 10_000))
			for _, path := range []string{"/api/issues", "/api/performance", "/api/entries"} {
				var took []time.Duration
				for range 15 {
					began := time.Now()
					answer, err := browser.Get(address + path)
					if read(t, answer, err); answer.StatusCode != http.StatusOK {
						t.Fatalf("%s: %s", path, answer.Status)
					}
					took = append(took, time.Since(began))
				}
				slices.Sort(took)
				line += fmt.Sprintf("; %s %.0f ms, slowest %.0f", path, ms(took[7]), ms(took[14]))
			}
			t.Log(line)
			close(stop)
			asking.Wait()
		}
	}
	l.stop(t)
}

func ms(d time.Duration) float64 { return d.Seconds() * 1000 }

var assistantQuestions = [][2]string{
	{"list_issues", "{}"}, {"list_issues", `{"text":"nothing has this"}`}, {"get_issue", `{"id":77}`}, {"list_runs", "{}"}, {"list_runs", `{"failed":true}`},
	{"list_runs", `{"order":"slowest"}`}, {"list_runs", `{"text":"nothing has this"}`}, {"top_costs", `{"since":"30d"}`}, {"search", `{"text":"nothing has this"}`}, {"search", `{"text":"route7"}`},
}

func (a assistant) ask(t *testing.T, times int, q [2]string) (took []time.Duration) {
	for range times {
		began := time.Now()
		if line := a.askOnce(t, q); !strings.Contains(line, `"isError":false`) {
			t.Fatalf("%v: %s", q, line)
		}
		took = append(took, time.Since(began))
	}
	slices.Sort(took)
	return took
}

// askTogether sends some questions, and then waits for all of their answers.
func (a assistant) askTogether(t *testing.T, count, from int) {
	for n := range count {
		q := assistantQuestions[(from+n)%len(assistantQuestions)]
		fmt.Fprintln(a.in, strings.Replace(question(q[0], q[1]), `"id":1`, fmt.Sprintf(`"id":%d`, n), 1))
	}
	for range count {
		if line, err := a.out.ReadString('\n'); err != nil || !strings.Contains(line, `"isError":false`) {
			t.Errorf("%v %s", err, line)
		}
	}
}

var storedBefore int

func storeSome(t *testing.T, l *lensd, p place, count int) float64 {
	t.Helper()
	var all strings.Builder
	for n := range count {
		all.WriteString("\n" + message(newID(1, storedBefore+n)) + "\n")
	}
	storedBefore += count
	began := time.Now()
	if err := p.put(inboxFile, all.String()); err != nil {
		t.Fatal(err)
	}
	l.waitFor(t, status{Stored: int64(storedBefore)})
	return float64(count) / time.Since(began).Seconds()
}

func fillMillion(t *testing.T, p place) {
	t.Helper()
	store, err := db.Open(p.database)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	now := time.Now().UnixMilli()
	const app = `"app":{"release":"1.4.0","environment":"production","sdk":{"name":"lens-laravel","version":"2"}}`
	const numbers = "WITH RECURSIVE n (n) AS (VALUES (0) UNION ALL SELECT n + 1 FROM n WHERE n < ? - 1) "
	for _, fill := range []struct {
		query  string
		values []any
	}{
		{numbers + `INSERT INTO issues (fingerprint, spot, class, message, place, count, first_seen, last_seen, environments)
			SELECT 'f' || n, 's' || n, 'App\Exceptions\Problem' || n, 'order ' || n || ' could not be paid', 'app/Services/Pay' || n || '.php:12', 3, ? - n * 60000, ? - n * 10000, '["production"]' FROM n`, []any{10_000, now, now}},
		{numbers + `INSERT INTO events (kind, message_id, trace, issue_id, time, data)
			SELECT 'occurrence', printf('%032x', n), NULL, n % 10000 + 1, ? - n * 1000, '{"kind":"request","name":"GET /route","path":"/route","errors":[{"class":"Problem","message":"could not be paid","frames":[{"file":"app/Services/Pay.php","line":12,"in_app":true}]}],` + app + `}' FROM n`, []any{30_000, now}},
		{numbers + `INSERT INTO events (kind, message_id, trace, time, data)
			SELECT 'request', printf('%032x', n), printf('%032x', n), ? - n * 150, json_object('v', 1, 'id', printf('%032x', n), 'kind', 'request', 'time', ? - n * 150, 'name', 'GET /route' || (n % 200) || '/{id}', 'path', '/route' || (n % 200) || '/' || n,
				'outcome', iif(n % 500, 'ok', 'failed'), 'status', iif(n % 500, 200, 500), 'ms', n * 7919 % 900, 'user', '' || (n % 5000), 'app', json('{"release":"1.4.0","environment":"production","sdk":{"name":"lens-laravel","version":"2"}}'),
				'queries', json('[{"sql":"select * from orders where id = ? and deleted_at is null limit 1","n":3,"ms":1.4},{"sql":"select * from users where id = ? limit 1","n":1,"ms":0.4}]'),
				'timeline', json('[{"type":"query","at":1.5,"ms":0.4,"ref":1},{"type":"query","at":2.5,"ms":1.4,"ref":0},{"type":"log","at":9,"text":"info: done"}]')) FROM n`, []any{1_000_000, now, now}},
		{`WITH RECURSIVE h (h) AS (VALUES (0) UNION ALL SELECT h + 1 FROM h WHERE h < 720), n (n) AS (VALUES (0) UNION ALL SELECT n + 1 FROM n WHERE n < 199)
			INSERT INTO metrics (kind, hour, key, count, failed, total_ms, max_ms, extra, times) SELECT kind, ? - h * 3600000, name || n, 20 + n, n % 3, (20 + n) * (5 + h % 7), 50 + h % 90, n, x'280329041E02' FROM h, n, (SELECT 'request' AS kind, 'GET /route' AS name UNION ALL SELECT 'query', 'select * from table')`, []any{now - now%3_600_000}},
	} {
		if _, err := store.Exec(fill.query, fill.values...); err != nil {
			t.Fatal(err)
		}
	}
}
