package web

import (
	"os/exec"
	"strings"
	"testing"
)

// The licences ask that their texts go with the program.
func TestEveryLicenceIsThere(t *testing.T) {
	notice, err := appFiles.ReadFile("app/NOTICE.txt")
	if err != nil {
		t.Fatal(err)
	}
	command := exec.Command("go", "list", "-deps", "-f", "{{with .Module}}{{if .Version}}{{.Path}} {{.Version}}{{end}}{{end}}", "lensd/cmd/lensd")
	command.Env = append(command.Environ(), "GOOS=linux", "CGO_ENABLED=0")
	modules, err := command.Output()
	if err != nil {
		t.Fatal(err)
	}
	for _, module := range append(strings.Fields("Alpine.js Bootstrap Figtree go.dev"), strings.Split(strings.TrimSpace(string(modules)), "\n")...) {
		if module != "" && !strings.Contains(string(notice), module) {
			t.Errorf("the licence of %s is missing: run release/notices.sh", module)
		}
	}
}
