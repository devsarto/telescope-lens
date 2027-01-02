// Package mcp answers the questions of an assistant, such as the one in the editor of a developer. It speaks the Model
// Context Protocol over standard input and output: revision 2026-07-28, in which each request stands for itself, and the
// older ones that begin with "initialize".
//
//   - serve.go reads and writes messages, and runs, limits and cancels questions.
//   - protocol.go has the methods and what differs between revisions.
//   - tools.go has the tools: their names, descriptions and arguments.
//   - lens.go has what this package needs to know. main gets it from the other features: this one must not import them,
//     and has no SQL.
//   - commits.go says from which version to which the cause of an error has to be looked for, and with which commands of
//     Git. Lens does not run them: the repository is where the assistant is, and often not where lensd is.
//   - answer.go writes text that fits a limit, and keeps what was recorded apart from the words of Lens. The other files
//     write one answer each.
//
// Whatever an application or a browser sent is hostile here: an assistant reads it, and can run commands. So each recorded
// text stands between « and », has neither of these itself, no control characters and nothing invisible, and is on one
// line. Only the type own is written without them, and what is not a number, a time or own is taken for recorded. Whoever
// adds to an answer has to make a text own on purpose.
//
// The commands for Git are own text that an assistant puts into a shell. Of what was recorded they have only a commit, a
// path and the number of a line, each only when the whole of it is of a few harmless characters. See commitIn and pathIn.
//
// It must not write anything but the protocol to standard output, open a port, or read connections, users, sessions, keys
// or settings. It changes an issue only when main gives it a function for that.
package mcp
