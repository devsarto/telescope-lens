package s3

import (
	"bytes"
	"context"
	"crypto/md5"
	"crypto/rand"
	"encoding/hex"
	"encoding/xml"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"
)

// maxAnswer is more than a page of a list has: 1,000 names of 1,024 bytes. In memory it becomes several times as much.
const maxAnswer = 2 << 20

// File is one in the folder.
type File struct {
	Name string
	Size int64
}

// mostPages is for a storage that never comes to an end. A page has 1,000 files mostly.
const mostPages = 100

const mostFiles = mostPages * 1000

// List gives the files whose name begins with a text, in the order of their names: all of them or an error, because who
// deletes old files must not take a part for the whole.
func (s *Storage) List(ctx context.Context, begin string) ([]File, error) {
	folder := s.place.Folder + "/"
	var files []File
	next := ""
	for range mostPages {
		values := url.Values{"list-type": {"2"}, "prefix": {folder + begin}}
		if next != "" {
			values.Set("continuation-token", next)
		}
		var page struct {
			XMLName  xml.Name `xml:"ListBucketResult"`
			Contents []struct {
				Key  string
				Size int64
			}
			IsTruncated           bool
			NextContinuationToken string
		}
		if err := s.repeat(ctx, call{doing: "listing the files", method: http.MethodGet, values: values}, into(&page)); err != nil {
			return nil, err
		}
		for _, found := range page.Contents {
			files = append(files, File{Name: strings.TrimPrefix(found.Key, folder), Size: found.Size})
		}
		if len(files) > mostFiles {
			break
		}
		if !page.IsTruncated {
			return files, nil
		}
		if page.NextContinuationToken == "" || page.NextContinuationToken == next {
			return nil, errors.New("the storage has more files than it lists, and does not say how to get the rest")
		}
		next = page.NextContinuationToken
	}
	return nil, errors.New("the storage lists more files in this folder than there can be: choose a folder that only lensd uses")
}

// into reads an answer. What is not the XML that belongs there did not come from a storage.
func into(page any) func(*http.Response) error {
	return func(answer *http.Response) error {
		text, err := io.ReadAll(io.LimitReader(answer.Body, maxAnswer))
		if err != nil {
			return err
		}
		if err := xml.Unmarshal(text, page); err != nil {
			return &failure{text: "what answers at this address does not speak S3"}
		}
		return nil
	}
}

// Size returns ErrNoFile when there is none.
func (s *Storage) Size(ctx context.Context, name string) (size int64, err error) {
	err = s.repeat(ctx, call{doing: "looking for a file", method: http.MethodHead, name: name}, func(answer *http.Response) error {
		size = answer.ContentLength
		return nil
	})
	return size, err
}

func (s *Storage) Delete(ctx context.Context, name string) error {
	return s.repeat(ctx, call{doing: "deleting a file", method: http.MethodDelete, name: name}, nil)
}

// Try does once everything that is needed later, with a small file. When it is killed in between, that file stays: it
// has a few bytes, and its name begins with lensd-test-.
func (s *Storage) Try(ctx context.Context) error {
	once := s.Once()
	name, text := "lensd-test-"+strings.ToLower(rand.Text()), []byte("lensd was here")
	if err := once.Put(ctx, name, bytes.NewReader(text), int64(len(text))); err != nil {
		return err
	}
	err := once.tryRest(ctx, name, text)
	// Also when the time is over, but somebody can be waiting for the answer.
	deleting, cancel := context.WithTimeout(context.WithoutCancel(ctx), 2*time.Second)
	defer cancel()
	return errors.Join(err, once.Delete(deleting, name))
}

func (s *Storage) tryRest(ctx context.Context, name string, text []byte) error {
	file := s.Get(ctx, name)
	defer file.Close()
	got, err := io.ReadAll(io.LimitReader(file, maxAnswer))
	if err != nil {
		return err
	}
	if !bytes.Equal(got, text) {
		return errors.New("the storage gave back something else than was written")
	}
	files, err := s.List(ctx, name)
	if err != nil {
		return err
	}
	if len(files) != 1 || files[0].Name != name {
		return errors.New("the storage does not list a file that was just written")
	}
	return s.GiveUp(ctx, name)
}

// Get reads a file from its beginning to its end. Errors come from reading.
func (s *Storage) Get(ctx context.Context, name string) io.ReadCloser {
	return &file{storage: s, ctx: ctx, name: name}
}

// file goes on where it was when the connection breaks.
type file struct {
	storage *Storage
	ctx     context.Context
	name    string
	body    io.ReadCloser // nil before the first read, and after a break
	at      int64
	size    int64
	breaks  int // since something came
}

func (f *file) Read(p []byte) (int, error) {
	for {
		if f.body == nil {
			if f.at > 0 && f.at == f.size {
				return 0, io.EOF
			}
			if err := f.open(); err != nil {
				return 0, err
			}
		}
		n, err := f.body.Read(p)
		f.at += int64(n)
		if n > 0 {
			f.breaks = 0
			return n, nil
		}
		if err == nil || err == io.EOF && f.at == f.size {
			return 0, err
		}
		f.Close()
		f.breaks++
		if f.breaks > len(f.storage.Pauses) || !wait(f.ctx, f.storage.Pauses[f.breaks-1]) {
			return 0, noAnswer("reading a file", err)
		}
	}
}

func (f *file) open() error {
	return f.storage.again(f.ctx, func() error {
		answer, err := f.storage.send(f.ctx, call{doing: "reading a file", method: http.MethodGet, name: f.name, from: f.at})
		if err != nil {
			return err
		}
		if (answer.StatusCode == http.StatusPartialContent) != (f.at > 0) || answer.ContentLength < 0 {
			answer.Body.Close()
			return errors.New("the connection broke, and the storage cannot give the rest of a file")
		}
		f.body, f.size = answer.Body, f.at+answer.ContentLength
		return nil
	})
}

func (f *file) Close() error {
	if f.body == nil {
		return nil
	}
	err := f.body.Close()
	f.body = nil
	return err
}

const (
	smallestPart = 8 << 20
	mostParts    = 5000 // half of what is allowed
)

// Put writes a file. See the text of the package for what stays when it is cut.
func (s *Storage) Put(ctx context.Context, name string, from io.ReaderAt, size int64) error {
	if size > smallestPart {
		return s.putParts(ctx, name, from, size)
	}
	return s.repeat(ctx, call{doing: "writing a file", method: http.MethodPut, name: name, body: io.NewSectionReader(from, 0, size)}, nil)
}

func partSizeOf(size int64) int64 { return max(smallestPart, size/mostParts+1) }

type part struct {
	PartNumber int
	ETag       string
}

func (s *Storage) putParts(ctx context.Context, name string, from io.ReaderAt, size int64) error {
	var upload struct {
		XMLName  xml.Name `xml:"InitiateMultipartUploadResult"`
		UploadID string   `xml:"UploadId"`
	}
	if err := s.repeat(ctx, call{doing: "beginning an upload", method: http.MethodPost, name: name, values: url.Values{"uploads": {""}}}, into(&upload)); err != nil {
		return err
	}
	if upload.UploadID == "" {
		return errors.New("the storage did not begin the upload")
	}
	partSize := partSizeOf(size)
	var parts []part
	for at := int64(0); at < size; at += partSize {
		one := part{PartNumber: len(parts) + 1}
		values := url.Values{"partNumber": {strconv.Itoa(one.PartNumber)}, "uploadId": {upload.UploadID}}
		err := s.repeat(ctx, call{doing: "writing a part of a file", method: http.MethodPut, name: name, values: values, body: io.NewSectionReader(from, at, min(partSize, size-at))},
			func(answer *http.Response) error { one.ETag = answer.Header.Get("ETag"); return nil })
		if err != nil {
			return err
		}
		parts = append(parts, one)
	}
	return s.finish(ctx, name, upload.UploadID, parts, size)
}

// finish makes a file of the parts. When the answer was lost, the next try is told that there is no such upload: then
// the file says whether it is done.
func (s *Storage) finish(ctx context.Context, name, upload string, parts []part, size int64) error {
	text, err := xml.Marshal(struct {
		XMLName xml.Name `xml:"CompleteMultipartUpload"`
		Part    []part
	}{Part: parts})
	if err != nil {
		return fmt.Errorf("write the list of parts: %w", err)
	}
	const doing = "ending an upload"
	err = s.repeat(ctx, call{doing: doing, method: http.MethodPost, name: name, values: url.Values{"uploadId": {upload}},
		body: io.NewSectionReader(bytes.NewReader(text), 0, int64(len(text)))},
		func(answer *http.Response) error {
			// It can begin with 200 and tell of an error later, because this takes long.
			var said struct {
				XMLName xml.Name
				Code    string
			}
			if err := into(&said)(answer); err != nil {
				return err
			}
			if said.XMLName.Local == "Error" {
				return explain(doing, http.StatusInternalServerError, said.Code, "", 0)
			}
			return nil
		})
	if err != nil {
		if there, lost := s.Size(ctx, name); lost != nil || there != size {
			return err
		}
	}
	return nil
}

// Same says whether the storage has what was sent. It asks for the ETag of the file, which most storages compute from
// what they got: the MD5 of a file, and of the MD5s of its parts. One that encrypts with a key of its own gives
// something else there. Then, and when the two differ, the file is read back as a whole and compared.
func (s *Storage) Same(ctx context.Context, name string, sent io.ReaderAt, size int64) (bool, error) {
	want, err := etagOf(sent, size)
	if err != nil {
		return false, fmt.Errorf("read what was sent: %w", err)
	}
	var there int64
	var etag string
	err = s.repeat(ctx, call{doing: "looking for a file", method: http.MethodHead, name: name}, func(answer *http.Response) error {
		there, etag = answer.ContentLength, strings.Trim(answer.Header.Get("ETag"), `"`)
		return nil
	})
	if err != nil || there != size || etag == want {
		return err == nil && there == size, err
	}
	file := s.Get(ctx, name)
	defer file.Close()
	return sameBytes(file, io.NewSectionReader(sent, 0, size))
}

// etagOf is for a file that Put has sent.
func etagOf(sent io.ReaderAt, size int64) (string, error) {
	if size <= smallestPart {
		sum, err := md5Of(io.NewSectionReader(sent, 0, size))
		return hex.EncodeToString(sum), err
	}
	var sums []byte
	parts, partSize := 0, partSizeOf(size)
	for at := int64(0); at < size; at += partSize {
		sum, err := md5Of(io.NewSectionReader(sent, at, min(partSize, size-at)))
		if err != nil {
			return "", err
		}
		sums = append(sums, sum...)
		parts++
	}
	sum := md5.Sum(sums)
	return fmt.Sprintf("%x-%d", sum, parts), nil
}

// md5Of is no protection from somebody who wants to deceive: each copy is encrypted so that it cannot be changed.
func md5Of(from io.Reader) ([]byte, error) {
	hash := md5.New()
	_, err := io.Copy(hash, from)
	return hash.Sum(nil), err
}

func sameBytes(got, want io.Reader) (bool, error) {
	a, b := make([]byte, 64<<10), make([]byte, 64<<10)
	for {
		n, err := io.ReadFull(got, a)
		if err != nil && err != io.EOF && err != io.ErrUnexpectedEOF {
			return false, err
		}
		m, problem := io.ReadFull(want, b)
		if problem != nil && problem != io.EOF && problem != io.ErrUnexpectedEOF {
			return false, fmt.Errorf("read what was sent: %w", problem)
		}
		if !bytes.Equal(a[:n], b[:m]) {
			return false, nil
		}
		if err != nil {
			return true, nil
		}
	}
}

// GiveUp deletes the parts of all unfinished uploads of a file. The file itself stays when there is one.
func (s *Storage) GiveUp(ctx context.Context, name string) error {
	// A part that was still on its way can come after its upload was ended, and begin it again in some storages.
	for range 3 {
		some, err := s.giveUpOnce(ctx, name)
		if err != nil || !some {
			return err
		}
	}
	return errors.New("the storage still lists an upload that was ended")
}

func (s *Storage) giveUpOnce(ctx context.Context, name string) (some bool, err error) {
	var page struct {
		XMLName xml.Name `xml:"ListMultipartUploadsResult"`
		Upload  []struct {
			Key      string
			UploadID string `xml:"UploadId"`
		}
	}
	key := s.place.Folder + "/" + name
	err = s.repeat(ctx, call{doing: "listing unfinished uploads", method: http.MethodGet, values: url.Values{"uploads": {""}, "prefix": {key}}}, into(&page))
	if err != nil {
		return false, err
	}
	for _, upload := range page.Upload {
		if upload.Key != key {
			continue
		}
		some = true
		err := s.repeat(ctx, call{doing: "ending an unfinished upload", method: http.MethodDelete, name: name, values: url.Values{"uploadId": {upload.UploadID}}}, nil)
		if err != nil && !errors.Is(err, errNoUpload) {
			return some, err
		}
	}
	return some, nil
}
