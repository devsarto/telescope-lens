package db

// steps build the tables, in order. A database's user_version is the number of steps it has had, so
// a step that was released is never changed: add a new one below it.
//
// All times are unix milliseconds.
var steps = []string{
	`CREATE TABLE issues (
		id          INTEGER PRIMARY KEY,
		fingerprint TEXT    NOT NULL UNIQUE,
		spot        TEXT    NOT NULL, -- the class and function it came from, hashed: one spot has a limited number of issues
		mixed       INTEGER NOT NULL DEFAULT 0, -- 1: various errors, what its spot had over the limit
		class       TEXT    NOT NULL,
		message     TEXT    NOT NULL,
		place       TEXT    NOT NULL, -- file:line shown for the issue
		status      TEXT    NOT NULL DEFAULT 'open', -- or resolved
		resolved_at INTEGER,          -- when it was last resolved
		regressed   INTEGER NOT NULL DEFAULT 0, -- 1: open because it came back
		count       INTEGER NOT NULL,
		first_seen  INTEGER NOT NULL,
		last_seen   INTEGER NOT NULL
	) STRICT;
	CREATE INDEX issues_spot ON issues (spot);
	CREATE INDEX issues_status ON issues (status, last_seen);

	CREATE TABLE metrics (
		kind     TEXT    NOT NULL, -- what is counted: request, job, command, cron, query
		hour     INTEGER NOT NULL, -- when the hour began
		key      TEXT    NOT NULL, -- which one: a name, a statement
		count    INTEGER NOT NULL,
		failed   INTEGER NOT NULL,
		total_ms REAL    NOT NULL,
		max_ms   REAL    NOT NULL,
		PRIMARY KEY (kind, hour, key) -- an hour is written, counted and shown as a whole
	) STRICT, WITHOUT ROWID;

	CREATE TABLE events (
		id         INTEGER PRIMARY KEY,
		kind       TEXT    NOT NULL, -- request, job, command, cron: a whole message; occurrence: one error of an issue
		message_id TEXT    NOT NULL, -- the id of the message it came from
		trace      TEXT,             -- the trace id of the message, when it has one
		issue_id   INTEGER,          -- only for an occurrence
		time       INTEGER NOT NULL,
		data       TEXT    NOT NULL  -- JSON
	) STRICT;
	CREATE INDEX events_message ON events (message_id);
	CREATE INDEX events_trace ON events (trace) WHERE trace IS NOT NULL;
	CREATE INDEX events_issue ON events (issue_id, time) WHERE issue_id IS NOT NULL; -- a message can arrive late, so not by id
	CREATE INDEX events_age ON events (kind, time);

	CREATE TABLE state (
		key   TEXT PRIMARY KEY,
		value ANY  NOT NULL -- a number, or JSON as text
	) STRICT, WITHOUT ROWID;`,

	// The environments an issue has happened in since it was new or came back, as a JSON list. NULL for the issues that are
	// there already, until they come back: nobody has noted it for them, and to read it from their errors would take long,
	// and most of those are deleted.
	`ALTER TABLE issues ADD COLUMN environments TEXT`,
}
