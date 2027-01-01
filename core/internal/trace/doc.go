// Package trace keeps each request, job, command and cron run as a whole, for its timeline page. It
// deletes the oldest ones when the package clean asks for it.
//
// It must not group or count anything, and it does not keep messages of the kind error: those have no
// timeline, and belong to issues.
package trace
