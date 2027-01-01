// Package clickup makes tasks in a list of ClickUp, with the API token of a person there. ClickUp has one address for
// everybody, so there is none to enter.
//
// The text is sent as a description and not as Markdown, whatever an error says. The address of a task comes from
// ClickUp, and is used only when it leads to a task on app.clickup.com.
//
// ClickUp cannot be told that two requests are the same one, and has no search for a word. So each task has a word of
// its own in its description, and Find reads the tasks of the list that were made since, up to 500. Then a second task
// is possible, such as when somebody has moved the first one to another list, and the page says so.
//
// Fields that a list requires are not asked for: ClickUp ignores that for tasks made this way.
//
// It must not decide when a task is made: alert does.
package clickup
