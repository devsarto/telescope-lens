// Package mail sends notices as mail, through a mail server that a person names.
//
// The connection is encrypted from the start (tls), after asking the server (starttls), or not at all (none). The
// certificate is always checked. A server that does not offer STARTTLS when that was chosen gets nothing: somebody in
// between could have removed the offer. Without encryption a password is only sent when the connection really ends on this
// machine. A server that stops answering, or does not stop talking, is left after a while.
//
// A mail has a subject that says enough in a list, and a plain text. Text from an application is one line, cut and
// without signs that cannot be seen, before it comes near a header or the mail server.
//
// What the server answers decides what happens next. 4xx is tried again. 5xx is refused, so it is tried a few times
// only. When it takes some receivers and not others, those it takes get the mail, and the mail says who did not and why:
// trying again would send it twice to the others, and sending nothing would let one old address silence everybody. Send
// returns an alert.PartlyError then, which names them for the page and the log. When it takes none, that is refused only
// if every answer was 5xx. The words of a server are never shown, as they can repeat what it was told: only its numbers
// are.
//
// Each Send uses only the settings it was made with. The server, the port and the encryption decide where the password
// goes, so each is a Target: after a change of one the password has to be entered again.
//
// It must not decide what is sent, when it is tried again or, later, who is told: alert does.
package mail
