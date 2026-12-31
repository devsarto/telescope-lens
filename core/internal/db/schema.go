package db

// steps build the tables, in order. A database's user_version is the number of steps it has had, so
// a step that was released is never changed: add a new one below it.
//
// All times are unix milliseconds.
var steps = []string{
	`CREATE TABLE issues (
		id          INTEGER PRIMARY KEY,
		fingerprint TEXT    NOT NULL UNIQUE,
		class       TEXT    NOT NULL,
		message     TEXT    NOT NULL,
		place       TEXT    NOT NULL, -- file:line shown for the issue
		status      TEXT    NOT NULL DEFAULT 'open',
		count       INTEGER NOT NULL,
		first_seen  INTEGER NOT NULL,
		last_seen   INTEGER NOT NULL
	) STRICT;

	CREATE TABLE metrics (
		kind     TEXT    NOT NULL, -- what is counted: request, query
		key      TEXT    NOT NULL, -- which one: a route, a statement
		hour     INTEGER NOT NULL, -- when the hour began
		count    INTEGER NOT NULL,
		failed   INTEGER NOT NULL,
		total_ms REAL    NOT NULL,
		max_ms   REAL    NOT NULL,
		PRIMARY KEY (kind, key, hour)
	) STRICT, WITHOUT ROWID;

	CREATE TABLE events (
		id         INTEGER PRIMARY KEY,
		kind       TEXT    NOT NULL, -- request, job, command, cron: a whole message; occurrence: one error of an issue
		message_id TEXT    NOT NULL, -- the id of the message it came from
		issue_id   INTEGER,          -- only for an occurrence
		time       INTEGER NOT NULL,
		data       TEXT    NOT NULL  -- JSON
	) STRICT;
	CREATE INDEX events_message ON events (message_id);
	CREATE INDEX events_issue ON events (issue_id, id) WHERE issue_id IS NOT NULL;
	CREATE INDEX events_age ON events (kind, time);

	CREATE TABLE state (
		key   TEXT PRIMARY KEY,
		value ANY  NOT NULL -- a number, or JSON as text
	) STRICT, WITHOUT ROWID;`,

	// For issue, metric and trace. Nothing wrote to metrics before this step, so there is nothing to move.
	`ALTER TABLE issues ADD COLUMN resolved_at INTEGER; -- when it was last resolved
	ALTER TABLE issues ADD COLUMN regressed INTEGER NOT NULL DEFAULT 0; -- 1: open because it came back
	CREATE INDEX issues_status ON issues (status, last_seen);

	ALTER TABLE events ADD COLUMN trace TEXT; -- the trace id of the message, when it has one
	CREATE INDEX events_trace ON events (trace) WHERE trace IS NOT NULL;
	-- By time and not by id: a message can arrive late.
	DROP INDEX events_issue;
	CREATE INDEX events_issue ON events (issue_id, time) WHERE issue_id IS NOT NULL;

	-- The hour comes before the key: an hour is written, counted and shown as a whole. One key over many
	-- hours is one lookup for each hour, so a second index, with every statement in it again, is not needed.
	DROP TABLE metrics;
	CREATE TABLE metrics (
		kind     TEXT    NOT NULL, -- what is counted: request, job, command, cron, query
		hour     INTEGER NOT NULL, -- when the hour began
		key      TEXT    NOT NULL, -- which one: a name, a statement
		count    INTEGER NOT NULL,
		failed   INTEGER NOT NULL,
		total_ms REAL    NOT NULL,
		max_ms   REAL    NOT NULL,
		PRIMARY KEY (kind, hour, key)
	) STRICT, WITHOUT ROWID;`,
}
