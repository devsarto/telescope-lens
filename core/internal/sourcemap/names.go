package sourcemap

import (
	"net/url"
	"path"
	"regexp"
	"strings"
	"unicode"
	"unicode/utf8"
)

// The limits of a message, in bytes: see the package event.
const (
	maxFile     = 1000
	maxFunction = 300
)

// newSource gives a source the name people know it by: its path in the project. A map has it from the folder of the
// script, such as ../../../resources/js/app.js, with a scheme, such as webpack://shop/./src/app.js, or as an absolute
// path, which would change with each release that has a folder of its own. The name is only ever shown.
func newSource(root, name, base string) source {
	if name == "" {
		return source{}
	}
	if root != "" {
		name = strings.TrimSuffix(root, "/") + "/" + name
	}
	made := strings.HasPrefix(name, "\x00") // how Rollup marks what no file has
	scheme, rest, hasScheme := strings.Cut(name, "://")
	switch {
	case !hasScheme:
	case scheme == "file":
		name = rest
	default: // the name of the project comes first, and can be empty
		_, name, _ = strings.Cut(rest, "/")
		name, _, _ = strings.Cut(name, "?") // webpack tells the parts of one file apart with it
	}
	if strings.HasPrefix(name, "/") {
		name = belowProject(path.Clean(name), base)
	}
	name = strings.TrimPrefix(path.Clean("/"+name), "/")
	name = clean(name, maxFile)
	return source{name: name, library: made || isLibrary(name)}
}

// belowProject cuts what a path has in common with the folder of the script: both are in the project.
func belowProject(name, base string) string {
	common := 0
	for i := 0; i < len(name) && i < len(base) && name[i] == base[i]; i++ {
		if name[i] == '/' {
			common = i
		}
	}
	return name[common:]
}

// isLibrary knows the folders that package managers use, and what webpack adds itself.
func isLibrary(name string) bool {
	for folder := range strings.SplitSeq(path.Dir(name), "/") {
		switch folder {
		case "node_modules", "bower_components", "vendor":
			return true
		}
	}
	return strings.HasPrefix(name, "webpack/") || strings.HasPrefix(name, "vite/")
}

// clean leaves out what cannot be seen or changes how the text around it is shown, and cuts what is too long.
func clean(text string, limit int) string {
	text = strings.Map(func(r rune) rune {
		if unicode.IsControl(r) || unicode.Is(unicode.Cf, r) || unicode.Is(unicode.Zl, r) || unicode.Is(unicode.Zp, r) {
			return -1
		}
		return r
	}, strings.ToValidUTF8(text, "?"))
	return cut(text, limit)
}

// cut never cuts inside a character.
func cut(text string, limit int) string {
	if len(text) <= limit {
		return text
	}
	for limit > 0 && !utf8.RuneStart(text[limit]) {
		limit--
	}
	return text[:limit]
}

var uuid = regexp.MustCompile(`^[0-9a-f]{8}(?:-?[0-9a-f]{4}){3}-?[0-9a-f]{12}$`)

// debugID returns the id without its dashes, or nothing when it is none.
func debugID(id string) string {
	id = strings.ToLower(id)
	if !uuid.MatchString(id) {
		return ""
	}
	return strings.ReplaceAll(id, "-", "")
}

// pathOf takes the path out of the address of a script.
func pathOf(address string) string {
	if _, rest, hasHost := strings.Cut(address, "://"); hasHost {
		_, address, _ = strings.Cut(rest, "/")
		address = "/" + address
	}
	if plain, err := url.PathUnescape(address); err == nil {
		return plain
	}
	return address
}

// webPath is the path of a script below the root of the web server, for a place on the disk. That root is known only when
// exactly one folder of the path has the name public, as Laravel's. Otherwise it is empty.
func webPath(file string) string {
	_, below, found := strings.Cut(file, "/public/")
	if !found || strings.Contains("/"+below, "/public/") {
		return ""
	}
	return "/" + below
}

func isScript(name string) bool {
	switch path.Ext(name) {
	case ".js", ".mjs", ".cjs":
		return true
	}
	return false
}

var (
	hexHash = regexp.MustCompile(`^(?:[a-f]+[0-9]+[a-f]|[0-9]+[a-f]+[0-9])[0-9a-f]*$`) // webpack
	mixed   = regexp.MustCompile(`^[0-9A-Za-z_-]{8}$`)                                 // Vite and Rollup
	// What somebody can have written: a word, or a short form such as i18n.
	wordLike = regexp.MustCompile(`[A-Z]{3}|[A-Za-z][a-z]{2}|[A-Za-z][0-9]{2}[A-Za-z]`)
	inside   = regexp.MustCompile(`[0-9][A-Za-z]`)
)

// hasHash says that a name surely has a hash of the script in it, so that another script has another name:
// main.4c4be5744e5a883df0af.js, app-Cz0uq0r6.js. It is strict, because page-CHECKOUT.js and app-iPhone12.js look much
// like a hash: only 1 in 4 of Vite's hashes counts by its look, and none of esbuild's. See readManifest for the others.
func hasHash(name string) bool {
	for part := range strings.SplitSeq(strings.TrimSuffix(name, path.Ext(name)), ".") {
		if isHash(part) {
			return true
		}
		for i, r := range part {
			if (r == '-' || r == '_') && isHash(part[i+1:]) {
				return true
			}
		}
	}
	return false
}

func isHash(text string) bool {
	if len(text) >= 8 && hexHash.MatchString(text) {
		return true
	}
	return mixed.MatchString(text) && strings.ContainsFunc(text, unicode.IsUpper) && inside.MatchString(text) && !wordLike.MatchString(text)
}

// endsInHash is for a name that is known without its hash.
func endsInHash(file, name string) bool {
	end, found := strings.CutPrefix(strings.TrimSuffix(path.Base(file), path.Ext(file)), name)
	return found && len(end) == 9 && strings.ContainsRune("-._", rune(end[0])) && mixed.MatchString(end[1:]) &&
		strings.ContainsFunc(end[1:], func(r rune) bool { return unicode.IsUpper(r) || unicode.IsDigit(r) }) &&
		strings.ContainsFunc(end[1:], unicode.IsLetter)
}
