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

func isScript(name string) bool {
	switch path.Ext(name) {
	case ".js", ".mjs", ".cjs":
		return true
	}
	return false
}

var (
	hexHash = regexp.MustCompile(`^[0-9a-f]{8,}$`)          // webpack
	capital = regexp.MustCompile(`^[A-Z2-7]{8}$`)           // esbuild
	mixed   = regexp.MustCompile(`^[0-9A-Za-z_-]{8}$`)      // Vite and Rollup
	pieces  = regexp.MustCompile(`[A-Z]?[a-z]+|[A-Z]+|\d+`) // of a name such as HTMLView2
)

// hasHash says that a name seems to have a hash of the script in it, so that another build of the script has another
// name: app-Czouq0r6.js, main.4c4be5744e5a883df0af.js, chunk-HXQ3KZLM.js. About 1 in 10 of Vite's hashes could as well be
// a word, such as SaveItem, and does not count: see readManifest.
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
	hasLetter, hasDigit := strings.ContainsFunc(text, unicode.IsLetter), strings.ContainsFunc(text, unicode.IsDigit)
	switch {
	case hexHash.MatchString(text):
		return hasLetter && hasDigit
	case capital.MatchString(text):
		return hasLetter
	case mixed.MatchString(text) && strings.ContainsFunc(text, unicode.IsUpper):
		return !isWords(pieces.FindAllString(text, -1))
	}
	return false
}

// isWords says that somebody can have written this: a few words, none of one letter, and a number only after them.
func isWords(pieces []string) bool {
	for i, piece := range pieces {
		isNumber := unicode.IsDigit(rune(piece[0]))
		if isNumber && i < len(pieces)-1 || !isNumber && (len(piece) == 1 || i > 2) {
			return false
		}
	}
	return true
}

// endsInHash is for a name that is known without its hash.
func endsInHash(file, name string) bool {
	end, found := strings.CutPrefix(strings.TrimSuffix(path.Base(file), path.Ext(file)), name)
	return found && len(end) == 9 && strings.ContainsRune("-._", rune(end[0])) && mixed.MatchString(end[1:]) &&
		strings.ContainsFunc(end[1:], func(r rune) bool { return unicode.IsUpper(r) || unicode.IsDigit(r) }) &&
		strings.ContainsFunc(end[1:], unicode.IsLetter)
}
