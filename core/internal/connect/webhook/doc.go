// Package webhook sends notices as JSON to one address, with POST:
//
//	{"text": "...", "issues": [{"id": 7, "class": "...", "message": "...", "place": "app/Order.php:12",
//	  "environment": "production", "release": "1.4.2", "came_back": false, "first_seen": "2027-01-31T10:00:00Z",
//	  "count": 1, "link": "https://lens.example.com/?view=issues&issue=7"}], "more": 37}
//
// An issue that is known and happened for the first time in an environment that the connection chose also has
// "reached": true. first_seen says since when it is known. With "came_back": true too, it was resolved, came back in another
// environment, and has now reached this one.
//
// The daily summary has one more, and its issues are those that came in most often, with their count since then:
//
//	"summary": {"since": "2027-01-30T09:00:00+02:00", "new": 3, "came_back": 1, "open": 12}
//
// What is about Lens itself has no issues, and a message. about says which page of the dashboard has more, and good that
// what was wrong before is over:
//
//	"message": {"about": "backup", "good": false, "title": "No backup was made", "reason": "...", "text": "...",
//	  "link": "https://lens.example.com/backup"}
//
// What is not known is left out. text says the same for people, in the way that Slack and many chats like it take it
// from an incoming webhook. Text from an application is shown as code in it: a name or link in there must not ping
// anybody.
//
// The address is a secret, because who knows it can write there.
//
// It must not decide what is sent or when it is tried again: alert does.
package webhook
