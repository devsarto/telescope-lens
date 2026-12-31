// Package event is the message: its types, how a line becomes one, and what makes it valid. The
// format is described in the protocol folder, whose examples are this package's tests.
// Run them with -count=1 after changing only an example: Go would show the cached result.
//
// It must not import another package of ours, read files, or decide what a message means: grouping,
// counting and alerting belong to the features.
//
// Store an event, never the line it came from: the line can hold unknown fields nested so deep that
// SQLite cannot read them.
//
// To add a field:
//   - protocol/README.md: its type, limit and meaning
//   - event.go: the field in its struct
//   - validate.go: its limit and its check
//   - protocol/valid, invalid or repaired: the value at the limit and one over it
//   - parse_test.go: the reason the new example is refused, and TestParseReadsEveryField
//
// To add a kind: the constant in event.go, validateKind in validate.go, the README and an example.
package event
