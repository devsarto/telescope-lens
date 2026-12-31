package sentry

import (
	"net/http"
	"strings"
)

// Path is where an SDK sends to. The project is a part of its address that Lens does not use.
const Path = "/api/{project}/envelope/"

// KeyHeader is where Key looks when the address has no key. A page may only send a header it was allowed.
const KeyHeader = "X-Sentry-Auth"

// StopSending is for the answer to an envelope that had something Lens does not use. The SDK then keeps
// those types to itself for an hour, or until its page is closed.
var StopSending = [2]string{
	"X-Sentry-Rate-Limits",
	"3600:transaction;span;session;replay;profile;profile_chunk;attachment;feedback;log_item;trace_metric;monitor;internal:key",
}

// Key returns the public key of a request, or nothing.
func Key(r *http.Request) string {
	if key := r.URL.Query().Get("sentry_key"); key != "" {
		return key
	}
	// X-Sentry-Auth: Sentry sentry_version=7, sentry_key=abc
	fields, _ := strings.CutPrefix(r.Header.Get(KeyHeader), "Sentry ")
	for field := range strings.SplitSeq(fields, ",") {
		if key, found := strings.CutPrefix(strings.TrimSpace(field), "sentry_key="); found {
			return key
		}
	}
	return ""
}
