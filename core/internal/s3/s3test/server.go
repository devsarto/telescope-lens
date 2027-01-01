// Package s3test is a small storage that speaks as much S3 as lensd uses, in memory and on 127.0.0.1. It is for tests
// only. It computes each signature itself, from what arrived.
package s3test

import (
	"bytes"
	"crypto/hmac"
	"crypto/md5"
	"crypto/sha256"
	"encoding/hex"
	"encoding/xml"
	"fmt"
	"io"
	"maps"
	"net/http"
	"net/http/httptest"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"sync"
	"testing"
	"time"
)

// What opens the storage.
const (
	Region = "test-1"
	Bucket = "copies"
	KeyID  = "test-key"
	Secret = "test/secret+1"
)

// Server is a storage with one bucket.
type Server struct {
	URL  string
	Page int // how many files one answer lists; set it before the first request

	mutex   sync.Mutex
	before  func(w http.ResponseWriter, r *http.Request) (answered bool)
	lost    func(r *http.Request) bool
	keep    func(data []byte, etag string) ([]byte, string)
	etags   map[string]string
	files   map[string][]byte
	uploads map[string]*upload
	began   int
}

type upload struct {
	key   string
	parts map[int][]byte
}

func Start(t *testing.T) *Server {
	t.Helper()
	s := &Server{Page: 1000, files: map[string][]byte{}, etags: map[string]string{}, uploads: map[string]*upload{}}
	server := httptest.NewServer(s)
	t.Cleanup(server.Close)
	s.URL = server.URL
	return s
}

// Cut ends the connection without an answer.
func Cut() { panic(http.ErrAbortHandler) }

// Refuse answers like a storage.
func Refuse(w http.ResponseWriter, status int, code string) {
	w.WriteHeader(status)
	fmt.Fprintf(w, "<?xml version=\"1.0\"?>\n<Error><Code>%s</Code><Message>about %s and %s</Message></Error>", code, KeyID, Secret)
}

// SetBefore is for a function, or nil, that can answer a request in place of the storage, or wait. It can read the body.
func (s *Server) SetBefore(before func(w http.ResponseWriter, r *http.Request) (answered bool)) {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	s.before = before
}

// SetLost is for a function, or nil, that says whether a request is done without that its answer arrives.
func (s *Server) SetLost(lost func(r *http.Request) bool) {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	s.lost = lost
}

// SetKeep is for a function, or nil, that changes what is kept of a file, and what its ETag is.
func (s *Server) SetKeep(keep func(data []byte, etag string) ([]byte, string)) {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	s.keep = keep
}

func (s *Server) store(key string, data []byte, etag string) {
	if s.keep != nil {
		data, etag = s.keep(data, etag)
	}
	s.files[key], s.etags[key] = data, etag
}

// Files are the names, with their folder.
func (s *Server) Files() []string {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	return slices.Sorted(maps.Keys(s.files))
}

func (s *Server) File(name string) []byte {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	return s.files[name]
}

func (s *Server) SetFile(name string, data []byte) {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	s.files[name] = data
}

// Unfinished is how many uploads cost money without being a file.
func (s *Server) Unfinished() int {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	return len(s.uploads)
}

// Parts is how many parts the unfinished uploads have.
func (s *Server) Parts() (n int) {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	for _, u := range s.uploads {
		n += len(u.parts)
	}
	return n
}

func (s *Server) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	s.mutex.Lock()
	before, lost := s.before, s.lost
	s.mutex.Unlock()
	if before != nil && before(w, r) {
		return
	}
	body, err := io.ReadAll(r.Body)
	if err != nil {
		Cut()
	}
	if status, code := check(r, body); code != "" {
		Refuse(w, status, code)
		return
	}
	// The bucket is the beginning of the path, or of the name.
	key, inPath := strings.CutPrefix(r.URL.Path, "/"+Bucket)
	if !inPath && !strings.HasPrefix(r.Host, Bucket+".") {
		Refuse(w, 404, "NoSuchBucket")
		return
	}
	key = strings.TrimPrefix(key, "/")
	if lost != nil && lost(r) {
		s.answer(httptest.NewRecorder(), r, key, body)
		Cut()
	}
	s.answer(w, r, key, body)
}

func (s *Server) answer(w http.ResponseWriter, r *http.Request, key string, body []byte) {
	s.mutex.Lock()
	defer s.mutex.Unlock()
	values := r.URL.Query()
	id := values.Get("uploadId")
	u := s.uploads[id]
	if id != "" && (u == nil || u.key != key) {
		Refuse(w, 404, "NoSuchUpload")
		return
	}
	switch {
	case key == "" && r.Method == "GET" && values.Has("uploads"):
		s.listUploads(w, values.Get("prefix"))
	case key == "" && r.Method == "GET":
		s.list(w, values.Get("prefix"), values.Get("continuation-token"))
	case r.Method == "POST" && values.Has("uploads"):
		s.began++
		id := fmt.Sprintf("upload+%d/", s.began)
		s.uploads[id] = &upload{key: key, parts: map[int][]byte{}}
		fmt.Fprintf(w, "<InitiateMultipartUploadResult><UploadId>%s</UploadId></InitiateMultipartUploadResult>", id)
	case r.Method == "PUT" && id != "":
		number, _ := strconv.Atoi(values.Get("partNumber"))
		u.parts[number] = body
		w.Header().Set("ETag", tag(body))
	case r.Method == "POST" && id != "":
		s.finish(w, id, u, body)
	case r.Method == "DELETE" && id != "":
		delete(s.uploads, id)
		w.WriteHeader(204)
	case r.Method == "PUT":
		s.store(key, body, tag(body))
	case r.Method == "DELETE":
		delete(s.files, key)
		w.WriteHeader(204)
	case s.files[key] == nil:
		Refuse(w, 404, "NoSuchKey")
	default:
		w.Header().Set("ETag", s.etags[key])
		http.ServeContent(w, r, "", time.Time{}, bytes.NewReader(s.files[key]))
	}
}

func tag(data []byte) string { return fmt.Sprintf("\"%x\"", md5.Sum(data)) }

func (s *Server) finish(w http.ResponseWriter, id string, u *upload, body []byte) {
	var list struct {
		Part []struct {
			PartNumber int
			ETag       string
		}
	}
	if err := xml.Unmarshal(body, &list); err != nil || len(list.Part) == 0 {
		Refuse(w, 400, "MalformedXML")
		return
	}
	var all, sums []byte
	for i, part := range list.Part {
		data, there := u.parts[part.PartNumber]
		if !there || part.ETag != tag(data) || part.PartNumber != i+1 {
			Refuse(w, 400, "InvalidPart")
			return
		}
		if len(data) < 5<<20 && i < len(list.Part)-1 {
			Refuse(w, 400, "EntityTooSmall")
			return
		}
		all = append(all, data...)
		sum := md5.Sum(data)
		sums = append(sums, sum[:]...)
	}
	s.store(u.key, all, fmt.Sprintf("\"%x-%d\"", md5.Sum(sums), len(list.Part)))
	delete(s.uploads, id)
	fmt.Fprint(w, "\n  <CompleteMultipartUploadResult><ETag>x</ETag></CompleteMultipartUploadResult>")
}

func (s *Server) list(w http.ResponseWriter, prefix, after string) {
	type content struct {
		Key  string
		Size int
	}
	var page struct {
		XMLName               xml.Name `xml:"ListBucketResult"`
		Contents              []content
		IsTruncated           bool
		NextContinuationToken string `xml:",omitempty"`
	}
	for _, key := range slices.Sorted(maps.Keys(s.files)) {
		if !strings.HasPrefix(key, prefix) || after != "" && key <= strings.TrimPrefix(after, "+ /") {
			continue
		}
		if len(page.Contents) == s.Page {
			page.IsTruncated, page.NextContinuationToken = true, "+ /"+page.Contents[s.Page-1].Key
			break
		}
		page.Contents = append(page.Contents, content{key, len(s.files[key])})
	}
	_ = xml.NewEncoder(w).Encode(page)
}

func (s *Server) listUploads(w http.ResponseWriter, prefix string) {
	type one struct {
		Key      string
		UploadId string
	}
	var page struct {
		XMLName xml.Name `xml:"ListMultipartUploadsResult"`
		Upload  []one
	}
	for id, u := range s.uploads {
		if strings.HasPrefix(u.key, prefix) {
			page.Upload = append(page.Upload, one{u.key, id})
		}
	}
	_ = xml.NewEncoder(w).Encode(page)
}

var authorization = regexp.MustCompile(`^AWS4-HMAC-SHA256 Credential=([^/]+)/(\d{8})/([^/]+)/s3/aws4_request, SignedHeaders=([a-z0-9;-]+), Signature=([0-9a-f]{64})$`)

// check follows the description of signature version 4, and not the code it tests.
func check(r *http.Request, body []byte) (status int, code string) {
	said := authorization.FindStringSubmatch(r.Header.Get("Authorization"))
	if said == nil {
		return 403, "AccessDenied"
	}
	keyID, day, region, names, signature := said[1], said[2], said[3], said[4], said[5]
	moment := r.Header.Get("X-Amz-Date")
	at, err := time.Parse("20060102T150405Z", moment)
	switch {
	case keyID != KeyID:
		return 403, "InvalidAccessKeyId"
	case region != Region:
		return 400, "AuthorizationHeaderMalformed"
	case err != nil || time.Since(at).Abs() > 15*time.Minute || at.Format("20060102") != day:
		return 403, "RequestTimeTooSkewed"
	case r.Header.Get("X-Amz-Content-Sha256") != fmt.Sprintf("%x", sha256.Sum256(body)):
		return 400, "XAmzContentSHA256Mismatch"
	}
	path, rawQuery, _ := strings.Cut(r.RequestURI, "?")
	pairs := strings.Split(rawQuery, "&")
	slices.Sort(pairs)
	text := r.Method + "\n" + path + "\n" + strings.Join(pairs, "&") + "\n"
	for name := range strings.SplitSeq(names, ";") {
		value := r.Header.Get(name)
		if name == "host" {
			value = r.Host
		}
		text += name + ":" + strings.TrimSpace(value) + "\n"
	}
	text += "\n" + names + "\n" + r.Header.Get("X-Amz-Content-Sha256")
	text = fmt.Sprintf("AWS4-HMAC-SHA256\n%s\n%s/%s/s3/aws4_request\n%x", moment, day, region, sha256.Sum256([]byte(text)))
	key := "AWS4" + Secret
	for _, word := range []string{day, region, "s3", "aws4_request", text} {
		h := hmac.New(sha256.New, []byte(key))
		h.Write([]byte(word))
		key = string(h.Sum(nil))
	}
	if hex.EncodeToString([]byte(key)) != signature {
		return 403, "SignatureDoesNotMatch"
	}
	return 0, ""
}
