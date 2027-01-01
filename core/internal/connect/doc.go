// Package connect is shared by the services in the folders below it: how something is sent over HTTP to an address that
// is a secret, and how text from an application is made harmless for a chat.
//
// A new service is a folder here with a function Kind, and a line in lensd's main.go. Kind says which settings a person
// fills in, which of these are secrets and which decide where it is sent, and where to find them. It checks them, and
// makes an alert.Channel of them. The command and the dashboard show what Kind says, so they need no change; encrypting,
// waiting and trying again are alert's.
//
// A service that makes tasks, such as jira and clickup, has Tasks in its Kind and not Connect. api.go asks such a service
// with a login and reads its answers, and task.go has the text of a task. An error says whether the service has surely
// done nothing, because after a lost answer there can be a task all the same.
//
// Everything that connects uses Dialer, with the near that Connect or Tasks is given. It keeps what somebody enters on the
// dashboard out of this machine and the private networks behind it, and everything out of link-local addresses. It looks
// at the address that is really connected to, so a name cannot hide it. What goes through a proxy of this server, which
// is only so for what the command added, is not checked behind that proxy.
//
// A notice with a Summary is not news: its issues are those that came in most often in a day. Numbers, Since and Times say it in
// words. A kind that makes something of each new issue must look at Summary first.
//
// The folder webhook is the shortest example. Mail is one that uses only Title and Dialer from here: it has several fields,
// of which one is a secret and three decide where that goes, and speaks SMTP. Its answers of 5xx wrap alert.ErrRefused, those of 4xx do not.
//
// It must not know one service, or decide when something is sent again.
package connect
