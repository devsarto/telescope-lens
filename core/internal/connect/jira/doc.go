// Package jira makes tasks in a project of Jira Cloud, with the e-mail and the API token of a person there. It is for
// the site https://<name>.atlassian.net: Jira on a server of your own has other tokens, and a token "with scopes" works
// only at another address.
//
// The title and the text are sent as text, in Atlassian's document format. Nothing in them can become a link or ping
// anybody, whatever an error says. The address of a task is made here, from the site and the key that Jira gives.
//
// Jira cannot be told that two requests are the same one. So each task has a word of its own in its description, and
// Find asks Jira's search for it. Jira says that a new task may not be found at once: then a second one is possible, and
// the page says so.
//
// What Jira says about why it refuses is shown, such as the name of a field that the project requires: only Jira knows
// its fields. Lens fills in the title, the description, the project and the type.
//
// It must not decide when a task is made: alert does.
package jira
