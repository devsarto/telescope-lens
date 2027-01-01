package s3

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"net/http"
	"net/url"
	"strings"
	"time"
)

const (
	timeFormat = "20060102T150405Z"
	algorithm  = "AWS4-HMAC-SHA256"
	signed     = "host;x-amz-content-sha256;x-amz-date"
)

// sign adds signature version 4, which the storage computes again from the secret it knows. bodyHash is the SHA-256 of
// what is sent: with it the storage refuses a body that was changed or cut on the way.
func sign(r *http.Request, p Place, bodyHash string, now time.Time) {
	moment := now.UTC().Format(timeFormat)
	r.Header.Set("X-Amz-Date", moment)
	r.Header.Set("X-Amz-Content-Sha256", bodyHash)
	request := strings.Join([]string{
		r.Method, r.URL.EscapedPath(), r.URL.RawQuery,
		"host:" + r.URL.Host, "x-amz-content-sha256:" + bodyHash, "x-amz-date:" + moment, "",
		signed, bodyHash,
	}, "\n")
	scope := strings.Join([]string{moment[:8], p.Region, "s3", "aws4_request"}, "/")
	hash := sha256.Sum256([]byte(request))
	text := strings.Join([]string{algorithm, moment, scope, hex.EncodeToString(hash[:])}, "\n")

	key := []byte("AWS4" + p.Secret)
	for word := range strings.SplitSeq(scope, "/") {
		key = mac(key, word)
	}
	r.Header.Set("Authorization", algorithm+" Credential="+p.KeyID+"/"+scope+", SignedHeaders="+signed+", Signature="+hex.EncodeToString(mac(key, text)))
}

func mac(key []byte, text string) []byte {
	h := hmac.New(sha256.New, key)
	h.Write([]byte(text))
	return h.Sum(nil)
}

// query writes the values in the one way that can be signed: sorted, and with %20 for a space.
func query(values url.Values) string { return strings.ReplaceAll(values.Encode(), "+", "%20") }

// escapePath is for the same reason: everything but letters, numbers and -._~ is escaped.
func escapePath(path string) string {
	parts := strings.Split(path, "/")
	for i, part := range parts {
		parts[i] = strings.ReplaceAll(url.QueryEscape(part), "+", "%20")
	}
	return strings.Join(parts, "/")
}
