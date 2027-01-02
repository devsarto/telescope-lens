package lensd

import (
	"fmt"
	"go/parser"
	"go/token"
	"io/fs"
	"os"
	"path"
	"slices"
	"strconv"
	"strings"
	"testing"
	"testing/fstest"
)

const module = "lensd"

func TestImportsPointOneWay(t *testing.T) {
	bad, err := badImports(os.DirFS("."))
	if err != nil {
		t.Fatal(err)
	}
	for _, line := range bad {
		t.Error(line)
	}
}

// badImports reads every Go file, tests included, and lists the imports that break the rules. It
// needs no list of folders, so a new one is checked from its first file.
func badImports(tree fs.FS) ([]string, error) {
	var bad []string
	err := fs.WalkDir(tree, ".", func(file string, entry fs.DirEntry, err error) error {
		if err != nil {
			return err
		}
		if entry.IsDir() || path.Ext(file) != ".go" {
			return nil
		}
		source, err := fs.ReadFile(tree, file)
		if err != nil {
			return err
		}
		parsed, err := parser.ParseFile(token.NewFileSet(), file, source, parser.ImportsOnly)
		if err != nil {
			return err
		}
		for _, spec := range parsed.Imports {
			imported, err := strconv.Unquote(spec.Path.Value)
			if err != nil {
				return err
			}
			if !mayImport(path.Dir(file), imported) {
				bad = append(bad, fmt.Sprintf("%s must not import %s", file, imported))
			}
		}
		return nil
	})
	return bad, err
}

// shown are the features that web has pages for. Nothing but cmd may import web.
var shown = []string{"internal/issue", "internal/trace", "internal/metric", "internal/alert", "internal/backup", "internal/explain", "internal/deploy", "internal/schedule"}

// shared are for every feature, and import nothing of ours.
var shared = []string{"internal/event", "internal/db", "internal/client", "internal/secret", "internal/s3", "internal/reach", "internal/clock", "internal/mask"}

// mayImport holds the rules. folder is where the file is, such as internal/issue.
func mayImport(folder, imported string) bool {
	if !within(imported, module) {
		return isStandard(imported) || folder == "internal/db" && within(imported, "modernc.org/sqlite")
	}
	target := strings.TrimPrefix(imported, module+"/")
	switch {
	case target == folder:
		return true // a test that sits outside its own package
	case within(folder, "cmd"):
		return true
	case target == "internal/s3/s3test":
		return within(folder, "internal/s3") || within(folder, "internal/backup") || within(folder, "internal/web") // their tests
	case slices.ContainsFunc(shared, func(one string) bool { return within(folder, one) }):
		return false
	case slices.Contains(shared, target):
		return true
	case within(folder, "internal/web"):
		return slices.Contains(shown, target) || within(target, "internal/web")
	case folder != "internal" && within(target, folder):
		return true // a feature's own subfolder
	case target == "internal/intake":
		return within(folder, "internal/intake")
	case target == "internal/connect":
		return within(folder, "internal/connect")
	case target == "internal/alert":
		return within(folder, "internal/connect") // a service sends alert's Notice
	}
	return false
}

// isStandard: a dependency's path begins with a domain name, the standard library's never does.
func isStandard(imported string) bool {
	first, _, _ := strings.Cut(imported, "/")
	return !strings.Contains(first, ".")
}

func within(folder, parent string) bool {
	return folder == parent || strings.HasPrefix(folder, parent+"/")
}

func TestBadImportsAreFound(t *testing.T) {
	tree := fstest.MapFS{}
	add := func(file string, imports ...string) {
		source := "package x\n"
		for _, name := range imports {
			source += "import _ " + strconv.Quote(name) + "\n"
		}
		tree[file] = &fstest.MapFile{Data: []byte(source)}
	}
	add("cmd/lensd/main.go", "lensd/internal/issue", "lensd/internal/intake/inbox", "lensd/internal/db")
	add("internal/event/event.go", "fmt")
	add("internal/issue/issue.go", "lensd/internal/event", "lensd/internal/db", "database/sql")
	add("internal/db/open.go", "modernc.org/sqlite", "modernc.org/sqlite/lib")
	add("internal/connect/slack/slack.go", "lensd/internal/alert", "lensd/internal/connect", "lensd/internal/event")
	add("internal/connect/post.go", "lensd/internal/alert", "net/http")
	add("internal/connect/webhook/webhook.go", "lensd/internal/alert", "net/http")
	add("internal/alert/send.go", "lensd/internal/db")
	add("internal/alert/alert.go", "lensd/internal/secret")
	add("internal/backup/backup.go", "lensd/internal/secret", "lensd/internal/s3", "lensd/internal/db")
	add("internal/backup/backup_test.go", "lensd/internal/s3/s3test")
	add("internal/s3/s3_test.go", "lensd/internal/s3/s3test")
	add("internal/web/web.go", "lensd/internal/web/login", "lensd/internal/issue", "lensd/internal/trace", "lensd/internal/metric", "lensd/internal/alert", "lensd/internal/client", "lensd/internal/db")
	add("internal/intake/httpin/httpin.go", "lensd/internal/client")
	add("internal/issue/issue_test.go", "lensd/internal/issue")
	add("internal/intake/inbox/inbox.go", "lensd/internal/intake", "lensd/internal/event")
	add("internal/mcp/lens.go", "lensd/internal/event")
	if bad, err := badImports(tree); err != nil || len(bad) != 0 {
		t.Fatalf("a good tree: %v %v", bad, err)
	}

	add("internal/alert/alert.go", "lensd/internal/event", "lensd/internal/issue")
	add("internal/alert/alert_test.go", "lensd/internal/trace")
	add("internal/connect/text.go", "lensd/internal/issue")
	add("internal/alert/channels.go", "lensd/internal/connect", "lensd/internal/connect/slack", "lensd/internal/connect/webhook")
	add("internal/connect/webhook/text.go", "lensd/internal/issue")
	add("internal/connect/mail/mail.go", "lensd/internal/connect/slack")
	add("internal/connect/mail/send.go", "github.com/someone/mail")
	add("internal/all.go", "lensd/internal/issue")
	add("internal/db/open.go", "lensd/internal/issue", "github.com/someone/orm", "modernc.org/sqlitelike")
	add("internal/issue/store.go", "modernc.org/sqlite")
	add("internal/issue/tell.go", "lensd/internal/alert", "lensd/internal/connect/webhook")
	add("internal/event/parse.go", "lensd/internal/db")
	add("internal/intake/sentry/sentry.go", "lensd/internal/intake/inbox")
	add("internal/pipeline/pipeline.go", "lensd/internal/intake")
	add("internal/deploy/store.go", "lensd/internal/issue")
	add("internal/mcp/detail.go", "lensd/internal/issue", "lensd/internal/web", "github.com/someone/mcp")
	add("internal/web/page.go", "lensd")
	add("internal/web/show.go", "lensd/internal/intake/httpin", "lensd/internal/clean", "lensd/internal/connect", "lensd/internal/connect/slack")
	add("internal/client/address.go", "lensd/internal/event")
	add("internal/issue/page.go", "lensd/internal/web")
	add("internal/secret/secret.go", "lensd/internal/db")
	add("internal/s3/place.go", "lensd/internal/secret")
	add("internal/backup/store.go", "lensd/internal/alert")
	add("internal/alert/store.go", "lensd/internal/backup", "lensd/internal/s3/s3test")
	add("internal/explain/question.go", "lensd/internal/issue")
	add("other/other.go", "lensd/internal/issue")
	want := []string{
		"internal/alert/alert.go must not import lensd/internal/issue",
		"internal/alert/alert_test.go must not import lensd/internal/trace",
		"internal/alert/channels.go must not import lensd/internal/connect",
		"internal/alert/channels.go must not import lensd/internal/connect/slack",
		"internal/alert/channels.go must not import lensd/internal/connect/webhook",
		"internal/alert/store.go must not import lensd/internal/backup",
		"internal/alert/store.go must not import lensd/internal/s3/s3test",
		"internal/all.go must not import lensd/internal/issue",
		"internal/backup/store.go must not import lensd/internal/alert",
		"internal/client/address.go must not import lensd/internal/event",
		"internal/connect/mail/mail.go must not import lensd/internal/connect/slack",
		"internal/connect/mail/send.go must not import github.com/someone/mail",
		"internal/connect/text.go must not import lensd/internal/issue",
		"internal/connect/webhook/text.go must not import lensd/internal/issue",
		"internal/db/open.go must not import lensd/internal/issue",
		"internal/db/open.go must not import github.com/someone/orm",
		"internal/db/open.go must not import modernc.org/sqlitelike",
		"internal/deploy/store.go must not import lensd/internal/issue",
		"internal/event/parse.go must not import lensd/internal/db",
		"internal/explain/question.go must not import lensd/internal/issue",
		"internal/intake/sentry/sentry.go must not import lensd/internal/intake/inbox",
		"internal/issue/page.go must not import lensd/internal/web",
		"internal/issue/store.go must not import modernc.org/sqlite",
		"internal/issue/tell.go must not import lensd/internal/alert",
		"internal/issue/tell.go must not import lensd/internal/connect/webhook",
		"internal/mcp/detail.go must not import lensd/internal/issue",
		"internal/mcp/detail.go must not import lensd/internal/web",
		"internal/mcp/detail.go must not import github.com/someone/mcp",
		"internal/pipeline/pipeline.go must not import lensd/internal/intake",
		"internal/s3/place.go must not import lensd/internal/secret",
		"internal/secret/secret.go must not import lensd/internal/db",
		"internal/web/page.go must not import lensd",
		"internal/web/show.go must not import lensd/internal/intake/httpin",
		"internal/web/show.go must not import lensd/internal/clean",
		"internal/web/show.go must not import lensd/internal/connect",
		"internal/web/show.go must not import lensd/internal/connect/slack",
		"other/other.go must not import lensd/internal/issue",
	}
	got, err := badImports(tree)
	if err != nil {
		t.Fatal(err)
	}
	if !slices.Equal(got, want) {
		t.Errorf("got\n%s\nwant\n%s", strings.Join(got, "\n"), strings.Join(want, "\n"))
	}
}
