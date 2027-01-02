package repo

import (
	"strings"
	"testing"

	"lensd/internal/event"
)

const older, newer = "64c632bf00000000000000000000000000000000", "ba8bdd2900000000000000000000000000000000"

func TestLinks(t *testing.T) {
	p := Place{File: "app/Price.php", Line: 9}
	for address, want := range map[string][3]string{
		"https://github.com/acme/shop.git":     {"https://github.com/acme/shop/commit/" + newer, "https://github.com/acme/shop/compare/" + older + "..." + newer, "https://github.com/acme/shop/blame/" + newer + "/app/Price.php#L9"},
		"https://gitlab.acme.test/web/a/shop/": {"https://gitlab.acme.test/web/a/shop/-/commit/" + newer, "https://gitlab.acme.test/web/a/shop/-/compare/" + older + "..." + newer, "https://gitlab.acme.test/web/a/shop/-/blame/" + newer + "/app/Price.php#L9"},
		"https://bitbucket.org/acme/shop":      {"https://bitbucket.org/acme/shop/commits/" + newer, "https://bitbucket.org/acme/shop/branches/compare/" + newer + ".." + older, "https://bitbucket.org/acme/shop/annotate/" + newer + "/app/Price.php#lines-9"},
		"http://git.acme.test:3000/acme/shop":  {"http://git.acme.test:3000/acme/shop/commit/" + newer, "http://git.acme.test:3000/acme/shop/compare/" + older + "..." + newer, ""},
		"":                                     {},
	} {
		a, err := ReadAddress(address)
		if err != nil {
			t.Fatalf("%s: %v", address, err)
		}
		if got := [3]string{a.Commit(newer), a.Compare(older, newer), a.BlameOf(newer, p)}; got != want {
			t.Errorf("%s: got %q, want %q", address, got, want)
		}
		for _, bad := range []string{"", "main", "abc", newer + "/../..", `"><script>`} {
			if got := a.Commit(bad) + a.Compare(older, bad) + a.Compare(bad, newer) + a.BlameOf(bad, p); got != "" {
				t.Errorf("%s: a link for commit %q: %s", address, bad, got)
			}
		}
	}
}

func TestBadAddresses(t *testing.T) {
	for _, bad := range []string{"github.com/acme/shop", "git@github.com:acme/shop.git", "javascript:alert(1)//a/b", "https://token@github.com/acme/shop", "https://github.com", "https://github.com/acme",
		"https://github.com/acme/shop?a=b", "https://github.com/acme/shop#a", "https://github.com/a/../b", "https://github.com/acme/shop\"onclick", "https:///acme/shop", "https://github.com/acme/%s"} {
		if a, err := ReadAddress(bad); err == nil {
			t.Errorf("%q was taken as %q", bad, a.text)
		}
	}
}

func TestPlacesAreSafe(t *testing.T) {
	for _, f := range []event.Frame{{File: "app/a.php"}, {File: "/etc/passwd", Line: 1}, {File: "app/../../a.php", Line: 1}, {File: "a';id'.php", Line: 1}, {File: "-o", Line: 1}, {File: "app/$(id).php", Line: 1},
		{File: "app/a b.php", Line: 1}, {File: "app/a.js", Line: 1, NoMap: "no map"}, {File: strings.Repeat("a", 251), Line: 1}} {
		if p, ok := PlaceOf(f); ok {
			t.Errorf("%+v was taken: %+v", f, p)
		}
	}
	p, ok := PlaceOf(event.Frame{File: "app/Price.php", Line: 2})
	if want := "git blame -w -M -C --date=iso -L 1,4 '" + newer + "' -- './app/Price.php'"; !ok || p.Blame(newer) != want {
		t.Errorf("got %s", p.Blame(newer))
	}
}

func TestWhereAProgramStartsIsNoPlace(t *testing.T) {
	got := Own([]event.Error{{Frames: []event.Frame{{File: "artisan", Line: 13, InApp: true}, {File: "app/Job.php", Line: 4, InApp: true}, {File: "vendor/a.php", Line: 1}, {File: "public/index.php", Line: 17, InApp: true}}}})
	if len(got) != 1 || got[0].File != "app/Job.php" {
		t.Errorf("got %+v", got)
	}
}
