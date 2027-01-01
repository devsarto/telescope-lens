// Package slack sends notices to a channel of Slack, through an address that a person makes there: an incoming webhook.
// That address belongs to one channel, and is a secret: who knows it can write there.
//
// One issue is a message of its own, several are a list. All text from an application is shown as code and escaped: it
// must not make a link, ping anybody or look like a text of Lens.
//
// Slack says with a word why it refuses a message. The words known here are explained, and the answer itself is never
// shown. What Slack refuses, such as an address that was removed, is tried a few times only. When it is told too much
// (429) it says how long to wait.
//
// It must not decide what is sent or when it is tried again: alert does.
package slack
