// Package sourcemap finds the real file, line and function of a place in a script that a build tool made, such as
// app-Cz0uq0r6.js:1:48213. Take keeps the maps of a build, and Apply uses them for an error before it is grouped.
//
// It was written from the public standard for source maps, ECMA-426, and the proposal for debug ids in it.
//
// # Which map fits
//
// A wrong map shows a wrong line, which is worse than none. So a map is used only when one of these is certain, in this
// order:
//  1. The script and the map have the same debug id. When both have one and it differs, the map is never used.
//  2. The name of the script has a hash, so another script has another name. Vite's manifest.json says so by giving the
//     name without it, as Laravel's does. By its look (hasHash) only a part is sure: many could be words. Two builds that
//     have different scripts with one name prove that it has none.
//  3. The page sends the same release as the command was given, the script came over HTTP from the host of the page, and
//     its whole path is the one that the file has below the folder public. A script on another host, such as a CDN or
//     an advertisement, or of a web root with another name needs a hash or a debug id. Two different scripts for one
//     release are again no proof.
//
// One script can have several maps, when only comments changed: then it is the map of the same release, or else the newest.
//
// A place after the end of the script proves that the browser ran another one. In all other cases the frame stays as it
// was, and NoMap says why, also for a place that is not in a script.
//
// A hash of 32 letters from 0 to f or more in a name is masked when the error comes in, as a secret would be (package
// sentry), so such a script is never found. The 20 that webpack uses by itself are kept.
//
// # What a frame gets
//
// The file as a path from the project, the line and the column. The function is the one around the place in the script,
// by the name that the map or the source has for it. It stays empty when it has none, and when the build tool put the
// code of one function into another: the name would then be that of the wrong one. Code from node_modules, vendor and the
// build tool itself is not the application's own. The place that a person looks at first also gets a few lines of the
// source, when the map has it.
//
// An error is never repaired later: one whose map came a moment after it keeps the place in the script.
//
// # Where the maps are
//
// In a folder beside the database, lens.sqlite.maps. They are not in the database, because they are large and can be made
// again, and for the same reason no backup has them. The command makes each map into a form of about a quarter of its size
// or less, in which a place is found by reading a few kilobytes (form.go). That takes a second for 20 MB and up to 120 MB
// of memory, so lensd must not do it itself when an error comes.
//
// A script that is the same in two builds has one file. The index says which build has what, and is replaced as a whole:
// lensd sees a build with all its maps or without any, also when the command is killed. Two commands wait for each other.
//
// Maps of a build go 30 days after the next build came, or earlier when all together are larger than the limit. Those of
// the newest build are never deleted. So everything that is deployed together has to be taken together: a build that
// comes alone is the newest, and another front end in the same lensd is then an old one, which goes after 30 days.
//
// # Maps are not trusted
//
// Everything in a map is counted before it costs memory, and a map that is broken or too large is named and left out. A
// name in it is only shown, never opened. Control characters are taken out of it, and the page escapes the rest. Links in
// the folder of a build are not followed. Only what reads as the map of a script or a style is deleted.
//
// It must not group or store anything (issue, trace), or know what an envelope looks like (sentry). Only cmd may use it.
package sourcemap
