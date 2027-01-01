package mask

import (
	"encoding/json/v2"
	"math"
	"os"
	"slices"
	"strings"
	"testing"
	"time"
)

// The examples are those of the PHP SDK too. An example with core is one where the two differ on purpose.
func TestMaskExamples(t *testing.T) {
	data, err := os.ReadFile("../../../protocol/masking.json")
	if err != nil {
		t.Fatal(err)
	}
	var examples []struct {
		Text, Masked string
		Core         *string
		Why          string
	}
	if err := json.Unmarshal(data, &examples, json.MatchCaseInsensitiveNames(true)); err != nil || len(examples) < 100 {
		t.Fatalf("%d examples, %v", len(examples), err)
	}
	for _, example := range examples {
		want := example.Masked
		if example.Core != nil {
			want = *example.Core
			if example.Why == "" || want == example.Masked {
				t.Errorf("%q: say why it differs, or leave core out", example.Text)
			}
		}
		if got := Text(example.Text); got != want {
			t.Errorf("%q: got %q, want %q", example.Text, got, want)
		}
		if again := Text(want); again != want {
			t.Errorf("%q: masked twice it becomes %q", example.Text, again)
		}
	}
}

func TestSecretAcrossTheCutIsNotShown(t *testing.T) {
	for n := maxLook - 60; n < maxLook; n++ {
		if got := Text(strings.Repeat("x", n-1) + " " + strings.Repeat("3f9a", 20)); strings.Contains(got, "3f9a") {
			t.Fatalf("at %d: %s", n, got[n:])
		}
	}
}

// With 8 times the text, time that grows in proportion is 8 times as long, and with the square 64 times. So this
// does not depend on how fast the machine is. mask looks only at the beginning of a text; the parts of it that
// are our own loops are tested alone here. The shapes are not: Go's regexp takes time in proportion, but
// changes to a slower way of its own for long texts, which looks like more.
func TestMaskingTakesTimeInProportion(t *testing.T) {
	parts := []string{
		"?", "#", "/?", "/ ?", "a?", "/a?b ", "a", "1", "aB3", "a.", "a@", "a@a.", "a%40", "@", "%40", "4242 ", "4242-", "4", " ", "\n", "\\", "\"", "'", ":", "=", ">", "=>", "::", "[", "{", "]", "}",
		"pin=", "pin=a", "pin=a ", "pin=no ", "pin:", "pin=\"", "pin=\"\"", "pin='", "pin=\\\"", "pin={", "pin[", "pin[0]", "pin\"'`]", "token=a.token", "token=a.", "token=a.token=", "cookie: ", "cookie:",
		"value\":", "\"name\":\"pin\",\"value\":", "name:pin,value:", "tokens=1", "Unexpected token: ", "sk_", "sk-a ", "xoxb-", "ghp_", "eyJ", "eyJaaaaaaaa.", "SG.", "://", "://a:", "://a:b", "hooks.slack.com/", "discord.com/api/", "bot123456:", "1234567:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa ",
		"Bearer ", "basic ", "-----BEGIN ", "-----BEGIN PRIVATE KEY-----", "-----BEGIN PRIVATE KEY----- -----END ", "\u00e9", "\xff",
	}
	telegram := shapes[slices.IndexFunc(shapes, func(x shape) bool { return x.only != nil })]
	telegram.only = nil // the slow part, at its slowest
	ways := map[string]func(string){
		"telegram": func(s string) { telegram.mask(s) },
		"queries":  func(s string) { maskQueries(s) }, "named": func(s string) { maskNamed(s) }, "emails": func(s string) { Emails(s) },
		"words": func(s string) { maskLongWords(s) }, "cards": func(s string) { maskCards(s) },
	}
	for name, way := range ways {
		for _, part := range parts {
			best := func(length int) time.Duration {
				text := "x " + strings.Repeat(part, length/len(part)) + "!"
				least := time.Duration(math.MaxInt64) // other work on the machine only makes it longer
				for range 3 {
					began := time.Now()
					way(text)
					least = min(least, time.Since(began))
				}
				return least
			}
			for try := 1; ; try++ { // a busy machine can spoil one try, and the square of the time spoils all
				short, long := best(20_000), best(160_000)
				if long <= 30*short+5*time.Millisecond {
					break
				}
				if try == 5 {
					t.Errorf("%s of %q: %v, and %v for 8 times as much", name, part, short, long)
					break
				}
			}
		}
	}
}

// Only the beginning of a value is compared with the name of a column. A secret that is longer must not pass
// for one, wherever that beginning ends.
func TestLongSecretsAreMaskedWhole(t *testing.T) {
	for length := 1; length < 2*maxColumn; length++ {
		for _, middle := range []string{".token", ".key", ".x_password"} {
			secret := strings.Repeat("a", length) + middle + strings.Repeat("b", 200)
			if got := maskNamed("password=" + secret + " end"); got != "password=[redacted] end" {
				t.Fatalf("%d letters and %s: %s", length, middle, got)
			}
		}
	}
	if column := "password=users.token end"; maskNamed(column) != column {
		t.Error("the name of a column was masked")
	}
}
