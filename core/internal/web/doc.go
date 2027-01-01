// Package web is the dashboard: its pages, and the login in front of them.
//
// A new page is one file with its handler, such as issues.go, one template in templates, and one line in routes.
// The handler returns a view; page checks the login before it and puts the layout around it. What a page shows comes
// from the feature it belongs to: no SQL for issues or traces here. store.go has only users and sessions.
// templates/parts.html has what several pages show.
//
// Requests, jobs, commands and cron runs have the same three pages: names.go, latest.go and showwork.go. Another kind is one
// line in sections.go.
//
// The box at the top of each page searches: search.go. Text has no index, so each group is read newest first and only for a
// part of the page's time, and says how far it came. An index of all words would cost every message that is stored. What
// somebody searches for can be a secret: it is in the address of the page, and never in the log.
//
// Everything that came from an application or a browser is hostile text. html/template escapes it, so never turn it
// into template.HTML or its relatives. The headers tell the browser to run only scripts from
// assets, where there are none yet.
//
// A page says what its numbers and its list cover, and what it left out: lists that were cut, details that did not fit in
// a message, and a search that stopped.
//
// connections.go sets up who is told about issues. Its form is made from what alert.Kind says, so a new service needs
// nothing here. A secret never goes back to the browser, also not after a mistake in another field. A test waits for a
// service somewhere, so it holds nothing that others need, has an end before the answer is cut off, and has a limit for
// each session and for all together. What a connection hears of and when is a form of its own, in rules.go, so that
// changing it asks for no secret.
//
// tasks.go is the button on the page of an issue that has a task made in such as Jira. It waits as a test does, and
// has limits as a test has. What came of it is in the database, so everybody sees it.
//
// explain.go is the page AI, where a provider is entered, and the button on the page of an issue that asks it for an
// explanation. The button only begins: the page comes back at once and says that an answer is waited for. What would be sent
// is on the page word for word, with a sign of it in the form, and nothing else is sent. The answer is text for a person, and
// nothing is done with it. An address on the page for what a provider says would be a link that it can choose: never make one.
//
// backup.go is the page of the backup. What it shows comes from backup.Look, which does not ask the storage. Only the form
// that sets one up waits, as a test of a connection does. Its answer has the recovery key, the only time it is shown, and is
// given to the browser that sent the form or to nobody. No secret that was typed goes back, in whatever field it was.
//
// It reads through connections of its own, so that a slow page does not hold up storing, and each session has a number of
// pages in a minute: storing and pages share one processor core. Only a login, a logout,
// a new password, and what somebody changes write, through the one connection that everything is written with.
//
// Users are made with the command "lensd user", never here. A session is a random number in a cookie. The database
// has only its SHA-256, so who reads the database cannot log in with it. It ends after 14 days, at the logout, or when
// the password changes.
//
// Against guessing: each client address has a number of failed tries in a minute, one password is checked at a time,
// and an e-mail that is not known gets the same answer after the same work. The package client says how the address
// is found behind a proxy.
//
// It speaks plain HTTP. To reach it from elsewhere put a proxy with HTTPS in front of it, which passes on the Host
// header and adds X-Forwarded-For and X-Forwarded-Proto.
package web
