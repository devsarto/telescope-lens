package web

import (
	"context"
	"encoding/json/v2"
	"errors"
	"net/http"
	"slices"
	"strconv"
	"strings"
	"time"

	"lensd/internal/event"
	"lensd/internal/issue"
	"lensd/internal/trace"
)

// failedNear is how long before an error in a browser a failed request is more likely behind it than a later good one.
const failedNear = time.Minute

func issueID(r *http.Request) (int64, error) {
	id, err := strconv.ParseInt(r.PathValue("id"), 10, 64)
	if err != nil {
		return 0, errNoPage
	}
	return id, nil
}

func (w *Web) message(ctx context.Context, id string) (e event.Event, err error) {
	data, err := w.traces.Get(ctx, id)
	if err != nil {
		return e, err
	}
	return e, json.Unmarshal(data, &e)
}

// requestBehind chooses the work on the server that says most about an error that came on its own: the last that failed
// shortly before it, or else the last before it. It is nil when there is none.
func (w *Web) requestBehind(ctx context.Context, o *issue.Occurrence) (*event.Event, error) {
	earlier, err := readMessages(w.traces.Before(ctx, o.Trace, o.Time, linkedAtMost))
	if err != nil || len(earlier) == 0 {
		return nil, err
	}
	at := slices.IndexFunc(earlier, func(e event.Event) bool {
		return (e.Outcome == event.Failed || len(e.Errors) > 0) && o.Time.Sub(time.UnixMilli(e.Time)) <= failedNear
	})
	e, err := w.message(ctx, earlier[max(at, 0)].ID)
	if errors.Is(err, trace.ErrNotFound) { // deleted in this moment
		return nil, nil
	}
	return &e, err
}

func isBrowser(o *issue.Occurrence) bool {
	return o.Kind == event.Failure && isBrowserSDK(o.App.SDK.Name)
}

// onServers are the SDKs of Sentry for JavaScript that do not run in a browser.
var onServers = []string{"node", "node-core", "nestjs", "bun", "deno", "cloudflare", "vercel-edge", "serverless",
	"aws-serverless", "google-cloud-serverless", "hono", "elysia"}

// isBrowserSDK: the message format does not say where an error happened. An SDK for both sides, such as nextjs, has one
// name for the two and counts as a browser.
func isBrowserSDK(name string) bool {
	kind, isJavaScript := strings.CutPrefix(name, "sentry.javascript.")
	return isJavaScript && !slices.Contains(onServers, kind)
}

// firstError is the one an issue is about. It is empty when there is none: a page must not fail for that.
func firstError(list []event.Error) event.Error {
	if len(list) == 0 {
		return event.Error{}
	}
	return list[0]
}
