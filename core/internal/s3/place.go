package s3

import (
	"errors"
	"net/netip"
	"net/url"
	"regexp"
	"strings"
)

// Place is where the files are, and what opens it.
type Place struct {
	Address string `json:"address"` // of the storage, with the bucket in front of its name or without
	Region  string `json:"region"`
	Bucket  string `json:"bucket"`
	Folder  string `json:"folder"` // in the bucket
	KeyID   string `json:"key_id"`
	Secret  string `json:"-"`
}

// usualRegion is what storages without regions take.
const usualRegion = "us-east-1"

var (
	goodBucket = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{1,62}$`)
	goodFolder = regexp.MustCompile(`^[A-Za-z0-9_-][A-Za-z0-9._-]*(/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$`)
	goodWord   = regexp.MustCompile(`^[!-~]+$`)
)

// Complete fills in what may be left empty, and says what is wrong with the rest.
func (p Place) Complete() (Place, error) {
	for _, text := range []*string{&p.Address, &p.Region, &p.Bucket, &p.Folder, &p.KeyID, &p.Secret} {
		*text = strings.TrimSpace(*text)
	}
	p.Folder = strings.Trim(p.Folder, "/")
	if p.Region == "" {
		p.Region = usualRegion
	}
	if p.Folder == "" {
		p.Folder = "lens"
	}
	switch _, err := p.root(); {
	case err != nil:
		return p, err
	case !goodBucket.MatchString(p.Bucket):
		return p, errors.New("this is not the name of a bucket")
	case !goodFolder.MatchString(p.Folder) || len(p.Folder) > 200:
		return p, errors.New("the folder may have letters, numbers and . _ - in it, and / between folders")
	case !goodWord.MatchString(p.Region) || strings.Contains(p.Region, "/"):
		return p, errors.New("this is not a region, such as eu-central-1")
	case !goodWord.MatchString(p.KeyID) || strings.ContainsAny(p.KeyID, "/,"):
		return p, errors.New("this is not a key id")
	case !goodWord.MatchString(p.Secret):
		return p, errors.New("the secret is empty, or has a space in it")
	}
	return p, nil
}

// Unprotected says that the way to the storage can be read and changed by others: it is not encrypted, and leaves this
// machine.
func (p Place) Unprotected() bool {
	root, err := p.root()
	if err != nil || root.Scheme == "https" {
		return false
	}
	ip, err := netip.ParseAddr(root.Hostname())
	return root.Hostname() != "localhost" && (err != nil || !ip.Unmap().IsLoopback())
}

var errAddress = errors.New("the address must begin with https:// or http://, and have nothing after a ?")

// root is the address of the bucket.
func (p Place) root() (*url.URL, error) {
	root, err := url.Parse(p.Address)
	if err != nil || root.Hostname() == "" || root.Scheme != "https" && root.Scheme != "http" || root.User != nil || root.RawQuery != "" || root.Fragment != "" {
		return nil, errAddress
	}
	// The signature holds the name of the server as it is sent, and a storage leaves these away.
	if port := root.Port(); root.Scheme == "https" && port == "443" || root.Scheme == "http" && port == "80" {
		root.Host = strings.TrimSuffix(root.Host, ":"+port)
	}
	root.Host = strings.ToLower(root.Host)
	root.Path, root.RawPath = strings.TrimSuffix(root.Path, "/"), ""
	inName := strings.HasPrefix(root.Host, strings.ToLower(p.Bucket)+".")
	if !inName && !strings.HasSuffix(root.Path, "/"+p.Bucket) {
		root.Path += "/" + p.Bucket
	}
	return root, nil
}
