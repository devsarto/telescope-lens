package main

import (
	"encoding/json/v2"
	"math/rand/v2"
	"os"
	"os/exec"
	"path/filepath"
	"testing"
	"time"
)

// The arguments: Inbox.php, which has the classes it needs beside it, the folder, a limit in bytes, and a file with one message on each line.
const phpWriter = `
[, $class, $folder, $limit, $messages] = $argv;
spl_autoload_register(static fn (string $name) => require dirname($class) . '/' . substr($name, 5) . '.php');
$inbox = new Lens\Inbox($folder, (int) $limit);
$result = ['kept' => [], 'dropped' => 0, 'dropped_errors' => 0];
foreach (file($messages, FILE_IGNORE_NEW_LINES) as $n => $line) {
    $isError = $n % 4 === 0;
    if ($inbox->put($line, $isError)) {
        $result['kept'][] = json_decode($line)->id;
    } else {
        $result[$isError ? 'dropped_errors' : 'dropped']++;
    }
    usleep(1000);
}
echo json_encode($result);`

// The other tests write as the package inbox says an SDK does. Here the PHP SDK itself writes, with a
// limit so low that it has to drop messages, while lensd is killed and started again.
func TestWithThePHPInbox(t *testing.T) {
	t.Parallel()
	class, err := filepath.Abs("../../../sdk/php/src/Inbox.php")
	if err != nil {
		t.Fatal(err)
	}
	// In CI it must run: without php it fails there.
	if _, err := exec.LookPath("php"); err != nil && os.Getenv("CI") == "" {
		t.Skip("php is not installed")
	}

	const writers, messages = 3, 1000
	p := newPlace(t)
	running := make([]*exec.Cmd, writers)
	results := make([]output, writers)
	for w := range writers {
		file := filepath.Join(t.TempDir(), "messages")
		text := ""
		for n := range messages {
			text += message(newID(w, n)) + "\n"
		}
		if err := os.WriteFile(file, []byte(text), 0o600); err != nil {
			t.Fatal(err)
		}
		running[w] = exec.Command("php", "-r", phpWriter, "--", class, p.inbox, "1000000", file)
		running[w].Stdout, running[w].Stderr = &results[w], &results[w]
		if err := running[w].Start(); err != nil {
			t.Fatal(err)
		}
	}
	for range 10 {
		l := start(t, p)
		l.waitForLog(t, "lensd started")
		time.Sleep(time.Duration(rand.IntN(100)) * time.Millisecond)
		l.kill(t)
	}

	var ids []string
	var want status
	for w, cmd := range running {
		if err := cmd.Wait(); err != nil {
			t.Fatalf("%v\n%s", err, &results[w])
		}
		var result struct {
			Kept          []string `json:"kept"`
			Dropped       int64    `json:"dropped"`
			DroppedErrors int64    `json:"dropped_errors"`
		}
		if err := json.Unmarshal([]byte(results[w].String()), &result); err != nil {
			t.Fatalf("%v\n%s", err, &results[w])
		}
		ids = append(ids, result.Kept...)
		want.Dropped += result.Dropped
		want.DroppedErrors += result.DroppedErrors
	}
	want.Stored = int64(len(ids))
	l := start(t, p)
	l.waitFor(t, want)
	l.stop(t)
	checkEachOnce(t, p, ids)
	t.Logf("%+v", want)
	if want.Stored == 0 || want.Dropped == 0 {
		t.Error("nothing was kept or nothing was dropped, so this proves little")
	}
}
