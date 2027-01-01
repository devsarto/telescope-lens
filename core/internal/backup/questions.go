package backup

import "lensd/internal/s3"

// Question is what a person is asked to set up a storage, by the command and by the page.
type Question struct {
	Name   string // in a form
	Label  string
	Secret bool
	Of     func(*s3.Place) *string
}

// Questions are in the order in which they are asked.
func Questions() []Question {
	return []Question{
		{Name: "address", Label: "Address of the storage, such as https://s3.example.com", Of: func(p *s3.Place) *string { return &p.Address }},
		{Name: "region", Label: "Region, or nothing when it has none", Of: func(p *s3.Place) *string { return &p.Region }},
		{Name: "bucket", Label: "Bucket", Of: func(p *s3.Place) *string { return &p.Bucket }},
		{Name: "folder", Label: "Folder in it, one for each lensd; nothing for lens", Of: func(p *s3.Place) *string { return &p.Folder }},
		{Name: "key", Label: "Key id", Of: func(p *s3.Place) *string { return &p.KeyID }},
		{Name: "secret", Label: "Secret of the key", Secret: true, Of: func(p *s3.Place) *string { return &p.Secret }},
	}
}
