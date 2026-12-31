// Package trace keeps each request, job, command and cron run as a whole, for its timeline page, and
// deletes it when it is old.
//
// It must not group or count anything, and it does not keep messages of the kind error: those have no
// timeline, and belong to issues.
package trace
