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

// mayImport holds the rules. folder is where the file is, such as internal/issue.
func mayImport(folder, imported string) bool {
	target, ours := strings.CutPrefix(imported, module+"/")
	switch {
	case !ours && imported != module:
		return true // the standard library or a dependency
	case target == folder:
		return true // a test that sits outside its own package
	case within(folder, "cmd"):
		return true
	case within(folder, "internal/event"), within(folder, "internal/db"):
		return false
	case target == "internal/event", target == "internal/db":
		return true
	case target == "internal/intake":
		return within(folder, "internal/intake")
	}
	return false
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
	add("internal/issue/issue.go", "lensd/internal/event", "lensd/internal/db", "database/sql", "modernc.org/sqlite")
	add("internal/issue/issue_test.go", "lensd/internal/issue")
	add("internal/intake/inbox/inbox.go", "lensd/internal/intake", "lensd/internal/event")
	if bad, err := badImports(tree); err != nil || len(bad) != 0 {
		t.Fatalf("a good tree: %v %v", bad, err)
	}

	add("internal/alert/alert.go", "lensd/internal/event", "lensd/internal/issue")
	add("internal/alert/alert_test.go", "lensd/internal/trace")
	add("internal/connect/slack/slack.go", "lensd/internal/connect/mail")
	add("internal/db/open.go", "lensd/internal/issue")
	add("internal/event/parse.go", "lensd/internal/db")
	add("internal/intake/sentry/sentry.go", "lensd/internal/intake/inbox")
	add("internal/pipeline/pipeline.go", "lensd/internal/intake")
	add("internal/web/web.go", "lensd")
	add("other/other.go", "lensd/internal/issue")
	want := []string{
		"internal/alert/alert.go must not import lensd/internal/issue",
		"internal/alert/alert_test.go must not import lensd/internal/trace",
		"internal/connect/slack/slack.go must not import lensd/internal/connect/mail",
		"internal/db/open.go must not import lensd/internal/issue",
		"internal/event/parse.go must not import lensd/internal/db",
		"internal/intake/sentry/sentry.go must not import lensd/internal/intake/inbox",
		"internal/pipeline/pipeline.go must not import lensd/internal/intake",
		"internal/web/web.go must not import lensd",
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
