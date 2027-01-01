// Package backup makes a compressed and encrypted copy of the database in a storage, while lensd goes on storing, and
// makes a database of such a copy on a new server. It does so each night, and deletes old copies.
//
// # Making a copy
//
// The database is read through SQLite inside one transaction, so a copy is the database as it was at one moment. It is
// compressed, encrypted and written to a file without a name in the folder of the database, and sent from there. So
// reading takes as long as the processor needs, and not as long as a slow line does: 5 seconds for 1 GB, on a fast laptop.
//
// The room it needs on the disk:
//   - The copy itself, until it was sent: a part of the size of the database, and never much more than it.
//   - While the database is read, the -wal file holds everything that is stored meanwhile, and nothing old is deleted,
//     as the text of the package clean says. When the database is near its size limit, storing waits for these seconds;
//     what comes in stays in the inbox.
//
// It stops with a text before less than the reserve is free, at the start and while it writes. The file has no name, so
// the system deletes it when the program ends, however it ends.
//
// What arrived is compared with what was sent. Mostly that is one small request. A storage that encrypts with a key of its
// own does not say what it has: then the copy is read back once, which costs as much traffic as sending it, and the time
// for that. A copy that is not the same is deleted.
//
// A copy is in the storage as a whole or not at all: see the package s3. The name of an upload is stored in the table
// state before it begins, and the next backup deletes what a cut one left there. Until then these parts can cost money.
//
// # Each night
//
// Run looks every 5 seconds whether a copy is due, which is a question to the table state only. One is due when the last
// good copy, whoever asked for it, is older than the last time of the hour that was chosen. So a night that was missed is
// made up once, and an hour that a day has twice or not at all makes one copy. A time more than a day ahead was written
// with a wrong clock, and is ignored.
//
// A try is noted before it begins. After one that failed, or that lensd did not survive, the next comes after 10 minutes,
// then 30, 1 hour and 2 hours; then the next night. Stopping lensd takes the note back: it says nothing about the storage.
// Two copies at once are impossible because of the lock on the key file, and who finds it taken has not failed.
//
// Everything that a page shows comes from Look: the table state, and the last list of the copies, which is kept in memory
// and read in the background. So no page waits for the storage. Only Set does, which tries it.
//
// # Telling people
//
// Who does not look at the page hears of it through Tell, which main connects with the alerts. There are two reasons: all
// tries of a night have failed, or there was no good copy for 3 days, whatever the cause is, such as a restored server or
// settings that cannot be read, or a key file that keeps each try from beginning. Nothing is told when somebody chose no hour. It is told once, again each week, and once when
// there is a good copy again. backup.told says that, and is written in the transaction that tells it, so a restart neither
// loses nor repeats it. Whether a copy is another one than the last one then goes by its name: a clock can be wrong.
//
// # Deleting old copies
//
// This can destroy what somebody needs, so it happens only after a new copy was sent and checked, and only when the
// storage then lists that copy, in a list that was read to its end. Then the newest copies stay, as many as were chosen,
// the new one included. What counts is how many there are, never how old one is. So a clock that is wrong by years makes
// one copy go, as in any night. These are never deleted:
//
//   - What does not have a name exactly as lensd gives it, or is in another folder.
//   - A copy whose time is later than that of the new one. It is not counted either. A person has to delete it.
//   - Anything, while nobody has chosen a number. A storage that is set up with a folder that has copies already gets a
//     number that keeps them all.
//
// A copy that was sent and not checked, because lensd was killed or the line broke, is remembered. It is not counted, and
// goes after the next good one. What goes is noted before it goes, and written to the log.
//
// Two lensds in one folder would count and delete the copies of each other. With another recovery key no copy is made, when
// the newest one is not ours and our key does not open it. A clone of a server has the same key. So nothing is deleted
// while there are copies from the time of our last three good ones that this database did not make. In the first night
// after the cloning that can be too late for one copy.
//
// A restored server has the settings of the old one, which may still run. HoldBack marks it, and then it writes and
// deletes nothing in the storage, whoever asks, until a person has said that the folder is its own now: with Set or GoOn.
// Then as many are kept as there are, because the number in the copy can be an old one.
//
// # The settings
//
// They are rows of the table state: backup.storage, backup.plan, backup.history with what the last copies did,
// backup.restored, backup.told, and backup.upload. with the name of each upload that is not known to be good.
//
// An address that was entered on the dashboard may not lead to this machine or a private network, or who can log in there
// could look around in it. The command on the server may use one, and the page keeps it.
//
// # The recovery key
//
// It is made with the settings and shown once. Who has lost the server needs it and the storage, and nothing else. It is
// also in the database, encrypted like the secrets of connections, because each copy is made with it. Settings that are
// entered again keep it when the folder has a copy. Without one they make a new key: perhaps nobody saw the one from before,
// as after two clicks on the button of the page, where a browser shows only the second answer. All copies in a folder are made with one key, so each lensd needs a folder of its own.
//
// The key file beside the database is in the copy. So the connections of a restored server work at once.
//
// # The format, version 1
//
// It uses known parts only, so that it can be read without this program:
//
//	16 bytes    "lensd backup v1" and a newline
//	32 bytes    salt, random for each copy
//	pieces      each up to 65,536 bytes of content, and 16 bytes that AES-256-GCM adds
//
// The recovery key is 20 random bytes, written in base32 (RFC 4648, without =, and with - between groups of 4).
//
// The key of a copy is HKDF-SHA256 (RFC 5869) of these 20 bytes, with the salt, the first 16 bytes of the file as info,
// and a length of 32 bytes.
//
// Every piece but the last one is full. The nonce of a piece is its number, from 0, as 11 bytes with the highest first,
// and then 1 byte: 1 for the last piece, 0 for the others. There is no additional data. So a piece that was changed,
// left out, moved or taken from another copy does not open, and a file that was cut does not end with a last piece.
//
// The content is a tar archive that was compressed with gzip. It has two files, in this order: lens.key, the 32 bytes of
// the key file, and lens.sqlite, the database. The time of both is when the copy was made, in seconds, and the same as in
// the name of the copy in the storage: lensd-20270131T083000Z-abcdefgh.backup, in UTC, with 8 random letters. A copy whose
// name says another time was renamed, and is refused: it would be taken for a newer one. The database says itself
// which version of its tables it has.
//
// # Restoring
//
// Everything is written beside its place with .restoring at the end of its name, checked as a whole, changed by whoever
// knows what a copy must not bring back, such as the sessions of the dashboard, and only then given its
// name, the key first. A file that is there is never replaced. Killed at any moment, it can be started again.
//
// It must not know what is in the tables. It must not keep two lensds apart: main does that.
package backup
