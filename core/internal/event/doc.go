// Package event is the message: its types, how a line becomes one, and what makes it valid. The
// format is described in the protocol folder, whose examples are this package's tests.
//
// It must not import another package of ours, read files, or decide what a message means: grouping,
// counting and alerting belong to the features.
package event
