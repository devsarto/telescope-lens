package sourcemap

import (
	"math/rand/v2"
	"strings"
	"testing"
)

func TestNamesOfSources(t *testing.T) {
	const base = "/srv/shop/releases/7/public/build/assets/"
	for _, c := range []struct {
		root, name, want string
		library          bool
	}{
		{"", "../../../resources/js/app.js", "resources/js/app.js", false},
		{"", "./app.js", "app.js", false},
		{"src", "app.js", "src/app.js", false},
		{"/srv/shop/releases/7/", "resources/js/app.js", "resources/js/app.js", false},
		{"", "/srv/shop/releases/7/resources/js/app.js", "resources/js/app.js", false}, // the 7 is another one in the next release
		{"", "file:///srv/shop/releases/7/resources/js/app.js", "resources/js/app.js", false},
		{"", "/home/ci/shop/app.js", "home/ci/shop/app.js", false},
		{"", "webpack://shop/./src/app.vue?a1b2", "src/app.vue", false},
		{"", "webpack:///./src/app.js", "src/app.js", false},
		{"", "webpack:///../node_modules/vue/index.js", "node_modules/vue/index.js", true},
		{"", "webpack://shop/webpack/bootstrap", "webpack/bootstrap", true},
		{"", "../../../vendor/acme/table/dist/table.js", "vendor/acme/table/dist/table.js", true},
		{"", "\x00vite/preload-helper.js", "vite/preload-helper.js", true},
		{"", "\x00plugin:helper", "plugin:helper", true},
		{"", "../../../resources/js/vendor.js", "resources/js/vendor.js", false},
		{"", "../../etc/passwd", "etc/passwd", false},
		{"", `<script>alert(1)</script>.js`, `<script>alert(1)</script>.js`, false}, // the page escapes it
		{"", "a\x1b[31m\u202e\r\nb.js", "a[31mb.js", false},
		{"", "/", "", false},
		{"", strings.Repeat("ä", 600) + ".js", strings.Repeat("ä", 500), false},
	} {
		if got := newSource(c.root, c.name, base); got.name != c.want || got.library != c.library {
			t.Errorf("%q: got %q %v, want %q %v", c.name, got.name, got.library, c.want, c.library)
		}
	}
}

func TestHashInAName(t *testing.T) {
	for name, want := range map[string]bool{
		"app-Cz0uq0r6.js": true, "index-legacy-B_x3-f9a.js": true, "main.4c4be5744e5a883df0af.js": true,
		"633.cf5b6e68e9005cbaabf2.js": true, "stock-R7n-3IBc.mjs": true, "app.3f2a9c1b.min.js": true, "3f2a9c1b.js": true,
		"app.js": false, "app.min.js": false, "user-settings.js": false, "admin-Settings.js": false, "admin-UserView.js": false, "admin-HTMLView.js": false,
		"admin-MyAPIKey.js": false, "app-20270101.js": false, "jquery-3.7.1.js": false, "admin-v2-final.js": false, "scene-3d-model.js": false,
		"user-my-pages.js": false, "myHTMLEditor.js": false, "vendor-html5shiv.js": false, "polyfills-es2015.js": false, "app-Version2.js": false,
		"app-deadbeef.js": false, "app-BxK3f9.js": false, "": false,
		// What looks most like a hash, and is none for sure.
		"app-iPhone12.js": false, "page-CHECKOUT.js": false, "I18nData.js": false, "page-Html5App.js": false, "page-WEB3AUTH.js": false,
		"page-A11yI18n.js": false, "page-MyUiToDo.js": false, "app-cafe2026.js": false, "app-2026dec.js": false, "app-20260101a.js": false,
		"stock-RNB73IBc.js": false, "chunk-HXQ3KZLM.js": false, "-.js": false,
	} {
		if got := hasHash(name); got != want {
			t.Errorf("%s: %v", name, got)
		}
	}
}

// How many hashes of Vite count without its manifest. The text of hasHash says 1 of 4.
func TestHashesOfViteThatAreKnown(t *testing.T) {
	const letters = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_"
	random := rand.New(rand.NewPCG(1, 2))
	known, sure := 0, 0
	const all = 10_000
	for range all {
		var hash [8]byte
		for i := range hash {
			hash[i] = letters[random.IntN(64)]
		}
		if hasHash("app-" + string(hash[:]) + ".js") {
			known++
		}
		if endsInHash("assets/app-"+string(hash[:])+".js", "app") {
			sure++
		}
	}
	if known < all*22/100 || sure < all*995/1000 {
		t.Errorf("%d of %d by their look, and %d with the manifest", known, all, sure)
	}
}

func TestHashBesideAKnownName(t *testing.T) {
	for _, c := range []struct {
		file, name string
		want       bool
	}{
		{"assets/app-SaveItem.js", "app", true},
		{"assets/app.js", "app", false},
		{"assets/app-SaveItem.js", "", false},
		{"assets/app-settings.js", "app", false},
		{"assets/app-20270101.js", "app", false},
		{"assets/app-legacy-SaveItem.js", "app", false},
	} {
		if got := endsInHash(c.file, c.name); got != c.want {
			t.Errorf("%+v: %v", c, got)
		}
	}
}

func TestPathBelowTheWebRoot(t *testing.T) {
	for file, want := range map[string]string{
		"/srv/shop/public/build/app.js": "/build/app.js", "/srv/shop/public/app.js": "/app.js", "/srv/shop/dist/app.js": "",
		"/srv/public/shop/public/build/app.js": "", "/srv/shop/public/public/app.js": "", "/srv/shop/public.js": "", "/srv/shop/my-public/app.js": "",
	} {
		if got := webPath(file); got != want {
			t.Errorf("%s: %q, want %q", file, got, want)
		}
	}
}
