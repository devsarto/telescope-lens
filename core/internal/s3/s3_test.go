package s3

import (
	"bytes"
	"context"
	"crypto/rand"
	"crypto/sha256"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"lensd/internal/s3/s3test"
)

func placeOf(server *s3test.Server) Place {
	return Place{Address: server.URL, Region: s3test.Region, Bucket: s3test.Bucket, Folder: "a/b", KeyID: s3test.KeyID, Secret: s3test.Secret}
}

// open makes the pauses short.
func open(t *testing.T, place Place) *Storage {
	t.Helper()
	s, err := New(place)
	if err != nil {
		t.Fatal(err)
	}
	s.Pauses = []time.Duration{time.Millisecond, time.Millisecond, time.Millisecond}
	return s
}

func put(t *testing.T, s *Storage, name string, size int64) []byte {
	t.Helper()
	data := make([]byte, size)
	_, _ = rand.Read(data)
	if err := s.Put(t.Context(), name, bytes.NewReader(data), size); err != nil {
		t.Fatal(err)
	}
	return data
}

// The signatures are from curl 8.23, for the same requests.
func TestSignature(t *testing.T) {
	place := Place{Region: "eu-central-1", KeyID: "test-key", Secret: "test/secret+1"}
	now := time.Date(2027, 1, 1, 8, 30, 0, 0, time.UTC)
	for _, test := range []struct{ method, path, query, body, want string }{
		{"GET", "/base path/bucket", query(map[string][]string{"prefix": {"lens/lensd-"}, "list-type": {"2"}, "continuation-token": {"a+b/= c"}}), "", "1496c31a001db18c310e9a8063babf1a8fc94782d7c3235ebe6203b88b4680a4"},
		{"PUT", "/bucket/lens/a~b.backup", "partNumber=2&uploadId=x_y", "hello", "89da10c4cd354cb578c2923cb4f0bb4078882746130e85cacdac14bcb33a94fa"},
		{"POST", "/bucket/lens/a", "uploads=", "", "6e0031ab97e82bd41393c33d42139a732a98984abafa6a61b79fd2eb8f8d8299"},
	} {
		r, err := http.NewRequest(test.method, "http://127.0.0.1:58177"+escapePath(test.path)+"?"+test.query, nil)
		if err != nil {
			t.Fatal(err)
		}
		sign(r, place, fmt.Sprintf("%x", sha256.Sum256([]byte(test.body))), now)
		if got := r.Header.Get("Authorization"); !strings.HasSuffix(got, "Signature="+test.want) {
			t.Errorf("%s %s: got %s", test.method, r.URL, got)
		}
	}
}

func TestFilesComeBack(t *testing.T) {
	server := s3test.Start(t)
	server.Page = 2
	s := open(t, placeOf(server))
	want := map[string][]byte{}
	for name, size := range map[string]int64{"c-small": 3, "c-part": smallestPart, "c-parts": 2*smallestPart + 1, "c-more": 1, "c-most": 2, "other": 1} {
		want[name] = put(t, s, name, size)
	}
	for name, data := range want {
		file := s.Get(t.Context(), name)
		got, err := io.ReadAll(file)
		if err != nil || !bytes.Equal(got, data) {
			t.Errorf("%s: got %d bytes of %d, %v", name, len(got), len(data), err)
		}
		if err := file.Close(); err != nil {
			t.Error(err)
		}
	}
	files, err := s.List(t.Context(), "c-")
	if err != nil || len(files) != 5 || files[0].Name != "c-more" || files[3] != (File{"c-parts", 2*smallestPart + 1}) {
		t.Errorf("got %v %v", files, err)
	}
	if err := s.Delete(t.Context(), "c-more"); err != nil {
		t.Fatal(err)
	}
	if _, err := s.Size(t.Context(), "c-more"); !errors.Is(err, ErrNoFile) {
		t.Errorf("got %v", err)
	}
	if server.File("a/b/other") == nil || server.Unfinished() != 0 {
		t.Errorf("there is %v, and %d uploads", server.Files(), server.Unfinished())
	}
}

// The ETag says it when it is the usual one. Otherwise the file is read back, and only that tells.
func TestWhetherTheStorageHasTheSame(t *testing.T) {
	server := s3test.Start(t)
	s := open(t, placeOf(server))
	var reads atomic.Int64
	server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
		if r.Method == "GET" {
			reads.Add(1)
		}
		return false
	})
	changed := func(data []byte) []byte { data = bytes.Clone(data); data[len(data)-1] ^= 1; return data }
	for _, size := range []int64{1, smallestPart, smallestPart + 1, 2 * smallestPart} {
		for name, test := range map[string]struct {
			keep  func(data []byte, etag string) ([]byte, string)
			same  bool
			reads int64
		}{
			"usual":             {nil, true, 0},
			"its own ETag":      {func(data []byte, _ string) ([]byte, string) { return data, `"abc"` }, true, 1},
			"no ETag":           {func(data []byte, _ string) ([]byte, string) { return data, "" }, true, 1},
			"wrong, own ETag":   {func(data []byte, _ string) ([]byte, string) { return changed(data), `"abc"` }, false, 1},
			"shorter, own ETag": {func(data []byte, _ string) ([]byte, string) { return data[1:], `"abc"` }, false, 0},
		} {
			server.SetKeep(test.keep)
			data := put(t, s, "file", size)
			reads.Store(0)
			same, err := s.Same(t.Context(), "file", bytes.NewReader(data), size)
			if err != nil || same != test.same || reads.Load() != test.reads {
				t.Errorf("%d bytes, %s: got %v %v after reading it %d times", size, name, same, err, reads.Load())
			}
		}
	}
}

func TestAListWithoutAnEnd(t *testing.T) {
	server := s3test.Start(t)
	server.Page = 1
	for n := range mostPages + 1 {
		server.SetFile(fmt.Sprintf("a/b/%03d", n), []byte("x"))
	}
	if files, err := open(t, placeOf(server)).List(t.Context(), ""); err == nil || !strings.Contains(err.Error(), "more files") {
		t.Errorf("got %d files, %v", len(files), err)
	}
}

// What is deleted depends on the list, so a part of one must never look like a whole one.
func TestAListThatIsCut(t *testing.T) {
	server := s3test.Start(t)
	storage := open(t, placeOf(server))
	one := "<Contents><Key>lens/a</Key><Size>1</Size></Contents>"
	for name, answer := range map[string]string{
		"there is more, and not where": "<ListBucketResult>" + one + "<IsTruncated>true</IsTruncated></ListBucketResult>",
		"the same page again":          "<ListBucketResult>" + one + "<IsTruncated>true</IsTruncated><NextContinuationToken>a</NextContinuationToken></ListBucketResult>",
		"it ends in the middle":        "<ListBucketResult>" + one + "<Contents><Key>lens/b",
		"another page":                 "<html><body>Log in</body></html>",
		"nothing":                      "",
		"more than can be kept":        "<ListBucketResult>" + strings.Repeat(one, 50_000) + "</ListBucketResult>",
	} {
		server.SetBefore(func(w http.ResponseWriter, _ *http.Request) bool {
			_, _ = io.WriteString(w, answer)
			return true
		})
		if files, err := storage.List(t.Context(), ""); err == nil || files != nil {
			t.Errorf("%s: got %v %v", name, files, err)
		}
	}
}

func TestUnprotected(t *testing.T) {
	for address, want := range map[string]bool{
		"http://storage.test": true, "http://10.0.0.7:9000": true, "http://127.0.0.1.storage.test": true,
		"https://storage.test": false, "http://127.0.0.1:9000": false, "http://[::1]:9000": false, "http://localhost:9000": false,
	} {
		if got := (Place{Address: address, Bucket: "copies"}).Unprotected(); got != want {
			t.Errorf("%s: got %v", address, got)
		}
	}
}

// Both ways to write a bucket. The name leads to the stand-in, whatever it is.
func TestTheBucketInTheAddress(t *testing.T) {
	server := s3test.Start(t)
	for address, want := range map[string]string{
		"http://storage.test":                 "http://storage.test/copies",
		"http://storage.test:80/":             "http://storage.test/copies",
		"http://storage.test:9000/copies/":    "http://storage.test:9000/copies",
		"http://copies.storage.test":          "http://copies.storage.test",
		"http://Copies.storage.test:443/":     "http://copies.storage.test:443",
		"https://copies.storage.test:443":     "https://copies.storage.test",
		"https://storage.test/some/base path": "https://storage.test/some/base%20path/copies",
	} {
		place := placeOf(server)
		place.Address = address
		s := open(t, place)
		if s.root.String() != want {
			t.Errorf("%s: got %s, want %s", address, s.root, want)
		}
		if s.root.Scheme == "https" || strings.Contains(address, "base") {
			continue
		}
		s.client.Transport.(*http.Transport).Proxy = nil
		s.client.Transport.(*http.Transport).DialContext = func(ctx context.Context, network, _ string) (net.Conn, error) {
			return (&net.Dialer{}).DialContext(ctx, network, strings.TrimPrefix(server.URL, "http://"))
		}
		if err := s.Try(t.Context()); err != nil {
			t.Errorf("%s: %v", address, err)
		}
	}
	if files := server.Files(); len(files) > 0 {
		t.Errorf("trying left %v", files)
	}
}

func TestSettingsThatCannotWork(t *testing.T) {
	good := Place{Address: "https://storage.test", Bucket: "copies", KeyID: "id", Secret: "hidden"}
	full, err := good.Complete()
	if err != nil || full.Region != "us-east-1" || full.Folder != "lens" {
		t.Errorf("got %+v %v", full, err)
	}
	for name, change := range map[string]func(*Place){
		"https:// or http://": func(p *Place) { p.Address = "storage.test" },
		"after a ?":           func(p *Place) { p.Address = "https://storage.test?hidden" },
		"begin with":          func(p *Place) { p.Address = "https://hidden@storage.test" },
		"a bucket":            func(p *Place) { p.Bucket = "a/b" },
		"the folder":          func(p *Place) { p.Folder = "a/../b" },
		"a region":            func(p *Place) { p.Region = "a b" },
		"a key id":            func(p *Place) { p.KeyID = "" },
		"the secret":          func(p *Place) { p.Secret = "hidden too" },
	} {
		p := good
		change(&p)
		if _, err := New(p); err == nil || !strings.Contains(err.Error(), name) || strings.Contains(err.Error(), "hidden") {
			t.Errorf("%s: got %v", name, err)
		}
	}
}

// Each says what to do, and none repeats what the storage wrote: the stand-in writes the key and the secret.
func TestWhatIsWrongIsSaid(t *testing.T) {
	refuse := func(status int, code string) func(http.ResponseWriter, *http.Request) bool {
		return func(w http.ResponseWriter, r *http.Request) bool { s3test.Refuse(w, status, code); return true }
	}
	for name, test := range map[string]struct {
		place  func(*Place)
		before func(w http.ResponseWriter, r *http.Request) bool
		want   string
	}{
		"secret":     {place: func(p *Place) { p.Secret = "wrong" }, want: "the secret is wrong"},
		"key id":     {place: func(p *Place) { p.KeyID = "wrong" }, want: "does not know this key id"},
		"bucket":     {place: func(p *Place) { p.Bucket = "wrong" }, want: "no bucket with this name"},
		"region":     {place: func(p *Place) { p.Region = "wrong-1" }, want: "not where the address and the region say"},
		"forbidden":  {before: refuse(403, "AccessDenied"), want: "does not allow writing a file: the key needs the right"},
		"full":       {before: refuse(507, "XMinioStorageFull"), want: "the storage is full"},
		"quota":      {before: refuse(403, "QuotaExceeded"), want: "the storage is full"},
		"redirect":   {before: refuse(301, "PermanentRedirect"), want: "not where the address"},
		"500":        {before: refuse(500, "InternalError"), want: "answered 500 InternalError to writing a file"},
		"strange":    {before: refuse(400, "no code but "+s3test.Secret), want: "answered 400  to writing a file"},
		"cut":        {before: func(http.ResponseWriter, *http.Request) bool { s3test.Cut(); return true }, want: "broke while writing a file"},
		"no storage": {before: func(w http.ResponseWriter, r *http.Request) bool { http.NotFound(w, r); return true }, want: "speaks S3"},
		"a web page": {before: func(w http.ResponseWriter, r *http.Request) bool {
			fmt.Fprint(w, "<!doctype html><p>Hello")
			return true
		}, want: "something else than was written"},
		"clock behind": {before: func(w http.ResponseWriter, r *http.Request) bool {
			w.Header().Set("Date", time.Now().Add(2*time.Hour).UTC().Format(http.TimeFormat))
			s3test.Refuse(w, 403, "AccessDenied")
			return true
		}, want: "clock of this machine is wrong, and the storage refuses that: set it right. It is 2h0m0s behind"},
		"clock ahead": {before: func(w http.ResponseWriter, r *http.Request) bool {
			w.Header().Set("Date", time.Now().Add(-2*time.Hour).UTC().Format(http.TimeFormat))
			s3test.Refuse(w, 403, "RequestTimeTooSkewed")
			return true
		}, want: "It is 2h0m0s ahead"},
	} {
		t.Run(name, func(t *testing.T) {
			server := s3test.Start(t)
			server.SetBefore(test.before)
			place := placeOf(server)
			if test.place != nil {
				test.place(&place)
			}
			err := open(t, place).Try(t.Context())
			if err == nil || !strings.Contains(err.Error(), test.want) {
				t.Fatalf("got %v", err)
			}
			for _, hidden := range []string{s3test.Secret, s3test.KeyID, "127.0.0.1"} {
				if strings.Contains(err.Error(), hidden) {
					t.Errorf("%q is in %v", hidden, err)
				}
			}
		})
	}
}

func TestNoServer(t *testing.T) {
	server := httptest.NewServer(nil)
	place := placeOf(&s3test.Server{URL: server.URL})
	server.Close()
	if err := open(t, place).Try(t.Context()); err == nil || !strings.Contains(err.Error(), "cannot be reached") || strings.Contains(err.Error(), "127.0.0.1") {
		t.Errorf("got %v", err)
	}
	secure := httptest.NewTLSServer(nil)
	defer secure.Close()
	if err := open(t, placeOf(&s3test.Server{URL: secure.URL})).Try(t.Context()); err == nil || !strings.Contains(err.Error(), "certificate") {
		t.Errorf("got %v", err)
	}
}

// Every second request fails, in one of three ways.
func TestABadLine(t *testing.T) {
	server := s3test.Start(t)
	var n atomic.Int64
	server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
		switch n.Add(1) % 6 {
		case 1:
			s3test.Refuse(w, 500, "InternalError")
		case 3:
			_, _ = io.CopyN(io.Discard, r.Body, 1<<20)
			s3test.Cut()
		case 5:
			s3test.Refuse(w, 503, "SlowDown")
		default:
			return false
		}
		return true
	})
	s := open(t, placeOf(server))
	data := put(t, s, "file", 3*smallestPart+5)
	if got := server.File("a/b/file"); !bytes.Equal(got, data) {
		t.Errorf("%d bytes arrived of %d", len(got), len(data))
	}
}

// The storage has made the file, and the answer that says so is lost.
func TestTheLastAnswerIsLost(t *testing.T) {
	server := s3test.Start(t)
	server.SetLost(func(r *http.Request) bool { return r.Method == "POST" && r.URL.Query().Has("uploadId") })
	s := open(t, placeOf(server))
	put(t, s, "file", smallestPart+1)

	// And when it was no success, that is said.
	server.SetLost(nil)
	server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
		if r.Method != "POST" || !r.URL.Query().Has("uploadId") {
			return false
		}
		fmt.Fprint(w, "   <Error><Code>InternalError</Code></Error>") // after 200
		return true
	})
	err := s.Put(t.Context(), "other", bytes.NewReader(make([]byte, smallestPart+1)), smallestPart+1)
	if err == nil || !strings.Contains(err.Error(), "ending an upload") {
		t.Errorf("got %v", err)
	}
}

// Reading goes on where it was cut, and gives up when nothing comes at all.
func TestReadingGoesOn(t *testing.T) {
	server := s3test.Start(t)
	s := open(t, placeOf(server))
	data := put(t, s, "file", 5<<20)
	var requests atomic.Int64
	server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
		requests.Add(1)
		var from int
		_, _ = fmt.Sscanf(r.Header.Get("Range"), "bytes=%d-", &from)
		w.Header().Set("Content-Length", fmt.Sprint(len(data)-from))
		if from > 0 {
			w.WriteHeader(206)
		}
		_, _ = w.Write(data[from:min(from+1<<20, len(data))])
		if from+1<<20 < len(data) {
			s3test.Cut()
		}
		return true
	})
	got, err := io.ReadAll(s.Get(t.Context(), "file"))
	if err != nil || !bytes.Equal(got, data) || requests.Load() < 5 {
		t.Errorf("got %d bytes of %d in %d requests, %v", len(got), len(data), requests.Load(), err)
	}

	server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
		w.Header().Set("Content-Length", "100")
		w.WriteHeader(206)
		s3test.Cut()
		return true
	})
	if _, err := io.ReadAll(s.Get(t.Context(), "file")); err == nil {
		t.Error("a file that never came was read")
	}
}

// A storage that takes a request and then does nothing, before the answer and in the middle of it.
func TestAStorageThatHangs(t *testing.T) {
	server := s3test.Start(t)
	s := open(t, placeOf(server))
	put(t, s, "file", 1<<20)
	s.stall, s.Pauses = 100*time.Millisecond, s.Pauses[:1]
	var half atomic.Bool
	server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
		if half.Load() {
			w.Header().Set("Content-Length", fmt.Sprint(1<<20))
			_, _ = w.Write(make([]byte, 1000))
			w.(http.Flusher).Flush()
		}
		<-r.Context().Done()
		return true
	})
	if _, err := s.Size(t.Context(), "file"); err == nil || !strings.Contains(err.Error(), "did not answer in time") {
		t.Errorf("got %v", err)
	}
	half.Store(true)
	s.Pauses = nil
	if _, err := io.ReadAll(s.Get(t.Context(), "file")); err == nil || !strings.Contains(err.Error(), "did not answer in time") {
		t.Errorf("got %v", err)
	}
}

// A slow one is another thing: it may take longer than the time limit, as long as something moves.
func TestASlowStorage(t *testing.T) {
	server := s3test.Start(t)
	s := open(t, placeOf(server)).Once()
	s.stall = 2 * time.Second
	const pieces, piece, pause = 8, 8 << 20, 400 * time.Millisecond // more than what the system keeps on the way
	server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
		if r.Method == "GET" {
			w.Header().Set("Content-Length", fmt.Sprint(pieces*piece))
		}
		for range pieces {
			if r.Method == "GET" {
				_, _ = w.Write(make([]byte, piece))
				w.(http.Flusher).Flush()
			} else {
				_, _ = io.CopyN(io.Discard, r.Body, piece)
			}
			time.Sleep(pause)
		}
		return true
	})
	nothing := readerAt(func(p []byte, _ int64) (int, error) { return len(p), nil })
	err := s.once(t.Context(), call{method: "PUT", name: "file", body: io.NewSectionReader(nothing, 0, pieces*piece)}, nil)
	if err != nil {
		t.Errorf("writing: %v", err)
	}
	if n, err := io.Copy(io.Discard, s.Get(t.Context(), "file")); err != nil || n != pieces*piece {
		t.Errorf("reading: %d bytes, %v", n, err)
	}
}

func TestGiveUp(t *testing.T) {
	server := s3test.Start(t)
	s := open(t, placeOf(server))
	whole := put(t, s, "file", smallestPart+1)
	put(t, s, "file-2", 1)
	begin := func(name string) {
		if err := s.repeat(t.Context(), call{method: "POST", name: name, values: map[string][]string{"uploads": {""}}}, nil); err != nil {
			t.Fatal(err)
		}
	}
	begin("file")
	begin("file")
	begin("file-2")
	if err := s.GiveUp(t.Context(), "file"); err != nil {
		t.Fatal(err)
	}
	if server.Unfinished() != 1 || !bytes.Equal(server.File("a/b/file"), whole) {
		t.Errorf("%d uploads are left, and %v", server.Unfinished(), server.Files())
	}
}

// A real one, in a container: LENS_TEST_S3="address region bucket key-id secret".
func TestRealStorage(t *testing.T) {
	words := strings.Fields(os.Getenv("LENS_TEST_S3"))
	if len(words) != 5 {
		t.Skip("only when LENS_TEST_S3 is set")
	}
	place := Place{Address: words[0], Region: words[1], Bucket: words[2], Folder: "a/b", KeyID: words[3], Secret: words[4]}
	s := open(t, place)
	if err := s.Try(t.Context()); err != nil {
		t.Fatal(err)
	}
	data := put(t, s, "file", 2*smallestPart+1)
	if got, err := io.ReadAll(s.Get(t.Context(), "file")); err != nil || !bytes.Equal(got, data) {
		t.Errorf("got %d bytes of %d, %v", len(got), len(data), err)
	}
	// Its ETag is the usual one, so that nothing has to be read back.
	etag := ""
	err := s.repeat(t.Context(), call{method: "HEAD", name: "file"}, func(r *http.Response) error { etag = r.Header.Get("ETag"); return nil })
	if want, _ := etagOf(bytes.NewReader(data), int64(len(data))); err != nil || etag != `"`+want+`"` {
		t.Errorf("the ETag is %s, want %s, %v", etag, want, err)
	}
	if same, err := s.Same(t.Context(), "file", bytes.NewReader(data), int64(len(data))); err != nil || !same {
		t.Errorf("got %v %v", same, err)
	}
	if same, err := s.Same(t.Context(), "file", bytes.NewReader(make([]byte, len(data))), int64(len(data))); err != nil || same {
		t.Errorf("another file is the same: %v %v", same, err)
	}
	// A part whose bytes are not those that were signed.
	r, err := http.NewRequest("PUT", s.root.String()+"/a/b/wrong", strings.NewReader("changed"))
	if err != nil {
		t.Fatal(err)
	}
	sign(r, s.place, fmt.Sprintf("%x", sha256.Sum256([]byte("correct"))), time.Now())
	if answer, err := s.client.Do(r); err != nil || answer.StatusCode/100 != 4 {
		t.Errorf("bytes that were changed on the way were taken: %v %v", answer, err)
	} else {
		answer.Body.Close()
	}
	rest := s.Get(t.Context(), "file").(*file)
	rest.at, rest.size = smallestPart, int64(len(data))
	if got, err := io.ReadAll(rest); err != nil || !bytes.Equal(got, data[smallestPart:]) {
		t.Errorf("from the middle: got %d bytes, %v", len(got), err)
	}
	// An upload that is cut in the middle of its second part.
	ctx, cancel := context.WithCancel(t.Context())
	defer cancel()
	err = s.Put(ctx, "cut", readerAt(func(p []byte, at int64) (int, error) {
		if at > smallestPart+smallestPart/2 {
			cancel()
		}
		return len(p), nil
	}), 3*smallestPart)
	if err == nil {
		t.Error("the upload was not cut")
	}
	if some, err := s.giveUpOnce(t.Context(), "cut"); err != nil || !some {
		t.Errorf("no unfinished upload was listed: %v", err)
	}
	if err := s.GiveUp(t.Context(), "cut"); err != nil {
		t.Error(err)
	}
	if files, err := s.List(t.Context(), ""); err != nil || len(files) != 1 || files[0] != (File{"file", int64(len(data))}) {
		t.Errorf("got %v %v", files, err)
	}
	for name, change := range map[string]func(*Place){
		"the secret is wrong":       func(p *Place) { p.Secret += "x" },
		"does not know this key id": func(p *Place) { p.KeyID += "x" },
		"no bucket with this name":  func(p *Place) { p.Bucket += "x" },
	} {
		p := place
		change(&p)
		err := open(t, p).Try(t.Context())
		t.Logf("%s: %v", name, err)
		if err == nil || !strings.Contains(err.Error(), name) && !strings.Contains(err.Error(), "key id or the secret is wrong") {
			t.Errorf("%s: got %v", name, err)
		}
	}
	if err := s.Delete(t.Context(), "file"); err != nil {
		t.Error(err)
	}
}

type readerAt func(p []byte, at int64) (int, error)

func (r readerAt) ReadAt(p []byte, at int64) (int, error) { return r(p, at) }
