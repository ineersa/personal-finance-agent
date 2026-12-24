# ADR 0042: Daily backups to Google Cloud Storage

- Status: Accepted
- Date: 2026-12-24
- Amends [0038](0038-permanent-lan-install.md)

## Context

The permanent installation had no backups. The owner wants them done as in their Librarian application: Symfony Scheduler, the existing worker, `tar.gz` and Google's PHP library, without cron on the host or another container. The computer is off at night. Librarian also showed what to avoid: a credential got into an archive, databases could not be opened on a read-only mount, and "keep the newest three uploads" let incomplete backups push out good ones.

## Decision

**When.** The Scheduler looks every five minutes. A UTC day with a success is skipped, and an error is tried again after half an hour. Without `BACKUP_BUCKET` nothing runs.

**Own process.** The worker starts `app:backup` as a child process and waits without blocking. Imports run in the same single-threaded worker, which renews their leases (90 seconds) between steps. An upload can take longer than that, and a blocked worker would have its imports delivered twice.

**Contents.** Only listed paths are packed. Hatfield's session queue (`messenger-queue.sqlite`) contains the owner's access token, so of a session only the conversation (`events.jsonl`) and its kept attachments are taken; Hatfield builds the rest again. The private volume, the queue, exports, logs and caches are left out. A symbolic link stops the backup, because commands of the model could point one at the key.

**Databases** are copied first, with `VACUUM INTO`: one consistent state while others write, without leftovers of deleted rows. SQLite cannot open Hatfield's database on the read-only mount while Hatfield has it closed. The files are then copied and opened from the copy.

**Check.** The finished archive is unpacked again. Its files must match the manifest, each database must pass SQLite's integrity check, and there must be a user. After the upload, size and MD5 must match, or the object is deleted.

**Retention.** An archive is named after its day, so a second attempt replaces the first. The archives of the last 14 days that have one are kept, however long ago these days are. Old archives are deleted only after today's was verified. Objects with other names are never touched.

**Credentials.** The key file is mounted read-only into the worker only. The bucket name reaches the application's containers through the private environment file, but not Hatfield's. Errors show the step, the class and the code, never the message: Google's library puts an address into it with which anyone can continue the upload.

**Storage** is Flysystem, already used for statements, with its Google adapter. `BACKUP_STORAGE=backups.local` writes to a local folder instead, to try a backup without Google.

**State** is a small JSON file next to the databases, which Settings reads. There is no table, list of runs, mail or button.

The application does not encrypt the archives, as in Librarian. Google encrypts stored objects.

## Consequences

- Whoever can read the bucket can read the finances. The service account can also delete backups; a retention policy or versioning of the bucket would protect against that and is the owner's choice.
- A backup needs free disk space for about twice the data.
- A conversation in the middle of a reply is saved up to its last complete record.
- The owner must keep `.env.lan.local` themselves. The [restore procedure](../../README.md#restore-a-backup) says what to set without it.
- The adapter brings Google's client libraries and Guzzle as dependencies.
