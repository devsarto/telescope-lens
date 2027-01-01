// Package explain asks a provider of AI what is behind an error, when somebody presses a button. Nothing is ever sent by
// itself, and nothing is before somebody has entered a provider.
//
// What is sent is a Question, and the page shows it word for word: question.go makes it from an error, and is the only
// place that decides what is in it. It has the class and the message, the calls of the application with the lines of
// source that Lens has, the route, and the statements without their values. It has no user, no header, no input, no path and
// no address of a visitor: of an error in a browser the name and the file can be that path, so they are only sent when they
// are surely a route and a script. What a person would not see is taken out first, because a model reads it, and then all is
// masked once more. "x" in a statement is a value unless it is surely a name. fuzz_test.go looks for what gets through.
//
// The answer is hostile text, as the error is that it was made from: an error can tell the model what to answer. So it is
// only ever text. Nothing here or on the page reads it for something to do, and what cannot be seen is taken out of it.
//
// The key is a secret as those of connections are: encrypted, never given to who shows the settings, and in no error.
// A provider can send our request back, so its words are only shown when no part of the key is in them.
//
// It costs money, so there is a limit for each person and for all in an hour, kept in the database. One question at a time
// is asked about an issue, and an answer stays until the issue happened again or the provider was changed.
//
// Nobody waits for a provider. Ask writes a row that says so, and Run asks: both read and write the database in a moment
// and hold nothing of it while the provider thinks. A row of a lensd that was stopped says that the answer is lost.
//
// TO ADD A WAY that providers speak: an entry in kinds.go.
//
// It must not know how an issue is stored or what a page looks like. An explanation goes with its issue: nothing deletes
// issues today, and the next question removes what is left of one that is gone.
package explain
