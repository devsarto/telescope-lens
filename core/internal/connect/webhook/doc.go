// Package webhook sends notices as JSON to one address, with POST:
//
//	{"text": "...", "issues": [{"id": 7, "class": "...", "message": "...", "place": "app/Order.php:12",
//	  "environment": "production", "release": "1.4.2", "came_back": false, "first_seen": "2027-01-31T10:00:00Z",
//	  "count": 1}], "more": 37}
//
// What is not known is left out. text says the same for people, so that the incoming webhooks of Slack take it as it
// is. Text from an application is shown as code in it: a name or link in there must not ping anybody.
//
// Any 2xx is a success. A redirect is not followed: the notice would go to a place nobody has chosen. The address is a
// secret, because who knows it can write there. So no error contains any part of it.
//
// It must not decide what is sent or when it is tried again: alert does.
package webhook
