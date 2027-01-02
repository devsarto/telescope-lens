package pest

import (
	"encoding/json/jsontext"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"lensd/internal/event"
	"lensd/internal/issue"
)

const evil = "a'; system('id'); ?> <?php \\' // \n system('id');\u2028"

func TestWrite(t *testing.T) {
	i := issue.Issue{ID: 7, Class: `App\NoStock`, Message: "no stock for jane@example.com " + evil, Place: "app/Cart.php:12", Culprit: "POST /cart/{id}", Count: 3, Users: 2, LastSeen: time.UnixMilli(1_800_000_000_000), LastRelease: evil}
	request := &event.Event{Kind: event.Request, Name: "POST /cart/{id}", Path: "/cart/7'" + evil, Status: 404, User: evil,
		Input:   jsontext.Value(`{"amount":2,"note":"it's \\ fine ?>","on":true,"none":null,"list":[1,2.5,{"a":[]}],"it's":{"x":"y"}}`),
		Queries: []event.Query{{SQL: "select * from `sessions` where id = ?", N: 1}, {SQL: "select * from stock ?> where\nid = ?", N: 1}}}
	command := &event.Event{Kind: event.Command, Name: "stock:count", Input: jsontext.Value(`{"shop":"north","--force":true}`)}
	for name, test := range map[string]struct {
		in       *event.Event
		has, not []string
	}{
		"request": {request, []string{"$this->json('POST', ", "'amount' => 2,", `'note' => 'it\'s \\ fine ?>',`, "'on' => true,", "            'a' => [],", "[401, 403, 419]", `assertNotReported('App\\NoStock')`,
			"//   select * from stock ? > where id = ?", "markTestIncomplete", "[email]"}, []string{"sessions", "jane@example.com"}},
		"command": {command, []string{"$this->artisan('stock:count', [\n        'shop' => 'north',\n        '--force' => true,\n    ])->assertSuccessful();"}, nil},
		"job":     {&event.Event{Kind: event.Job}, []string{"neither a request nor a command", "markTestIncomplete"}, nil},
		"gone":    {nil, []string{"does not have the request", "POST /cart/{id}"}, nil},
	} {
		t.Run(name, func(t *testing.T) {
			got := Write(i, test.in)
			for _, text := range test.has {
				if !strings.Contains(got, text) {
					t.Errorf("no %q in\n%s", text, got)
				}
			}
			for _, text := range test.not {
				if strings.Contains(got, text) {
					t.Errorf("%q is in\n%s", text, got)
				}
			}
			checkPHP(t, got)
		})
	}
}

// checkPHP asks PHP, where there is one, what it makes of the file: everything that is hostile is in a string or a comment.
func checkPHP(t *testing.T, source string) {
	php, err := exec.LookPath("php")
	if err != nil {
		t.Skip("no PHP here")
	}
	folder := t.TempDir()
	file, look := filepath.Join(folder, "test.php"), filepath.Join(folder, "look.php")
	const script = `<?php
foreach (token_get_all(file_get_contents($argv[1]), TOKEN_PARSE) as $token) {
    if (is_array($token) && ($token[1] === 'system' || in_array($token[0], [T_CLOSE_TAG, T_INLINE_HTML]))) { echo 'left: ', $token[1]; }
}`
	for name, text := range map[string]string{file: source, look: script} {
		if err := os.WriteFile(name, []byte(text), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	if out, err := exec.Command(php, look, file).CombinedOutput(); err != nil || len(out) > 0 {
		t.Errorf("%s %v in\n%s", out, err, source)
	}
}
