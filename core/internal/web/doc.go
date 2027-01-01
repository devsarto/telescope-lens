// Package web is the dashboard: its pages, and the login in front of them.
//
// A new page is one file with its handler, such as issues.go, one template in templates, and one line in routes.
// The handler returns a view; page checks the login before it and puts the layout around it. What a page shows comes
// from the feature it belongs to: no SQL for issues or traces here. store.go has only users and sessions.
//
// Everything that came from an application or a browser is hostile text. html/template escapes it, so never turn it
// into template.HTML or its relatives. The headers tell the browser to run only scripts from
// assets, where there are none yet.
//
// It reads through connections of its own, so that a slow page does not hold up storing, and each session has a number of
// pages in a minute: storing and pages share one processor core. Only a login, a logout and
// a new password write, through the one connection that everything is written with.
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
