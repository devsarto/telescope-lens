// Package s3 keeps files in a storage that speaks the protocol of Amazon's S3, which most storages for rent do, and
// programs such as MinIO and Garage.
//
// It uses nothing but the standard library: signature version 4, one request for a small file, and parts of 8 MB or more
// for a large one. A file is read from the disk while it is sent, so memory stays flat.
//
// The bucket can be in the address in both ways. When the name of the server begins with it, as in
// https://my-bucket.s3.example.com, it is not written again. Otherwise it goes in the path: https://s3.example.com/my-bucket.
//
// What a storage shows: a file is there as a whole or not at all, because parts become a file only with the last request.
// The storage gets the signed SHA-256 of each part with it, and refuses one that is not the same. Same then asks
// what it has made of them.
//
// List gives all files with a beginning of a name, or an error: what is deleted depends on it, so a list that the storage
// did not give to its end is never taken for a whole one.
//
// Parts of an upload that was cut stay and cost money, without being in any list of files, until GiveUp is called with
// the name of the file. So whoever calls Put writes the name down first. What cannot be cleaned up like that is only an
// upload whose name was lost with the server: a rule of the bucket that ends unfinished uploads after some days does it.
//
// A try ends when nothing has moved for two minutes, not after a time in all: a slow line may take hours. What can get better
// by itself, such as a broken connection or an answer of 500, is tried again a few times, and a file that is being read
// goes on where it was cut.
//
// Errors say what a person can do. They never repeat what the storage wrote, which can hold anything, nor the key.
//
// It must not know what is in the files. It is its own package because several features have files to keep.
package s3
