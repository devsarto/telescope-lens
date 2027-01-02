# Backup and restore

An encrypted copy of everything, each night, to a storage that speaks S3.

![The page Backup](images/backup.webp)

## Set it up

1. Make a bucket, and a key that may list, read, write and delete in it.
2. Open **Settings > Backup** and enter them. Give each Lens its own folder in the bucket.
3. **Save the recovery key outside of this server.** It is shown once, and without it nobody can open a copy.

Copies are made at 04:00, and the newest 14 are kept. You can change both. A failed copy is tried again four times, and your
[connections](alerts.md) are told when a whole night fails.

Is the storage on this server or in a private network? The page refuses that address, so use the command:

```bash
sudo -u www-data storage/lens/lensd backup set -db storage/lens/lens.sqlite
```

`backup now` and `backup list` work the same way.

## Restore on a new server

1. Deploy the application, and run `lens:install`. Do not start `lensd` yet.
2. Restore. It asks for the storage and the recovery key. It replaces nothing, so move an existing `lens.sqlite` away first.

   ```bash
   sudo -u www-data storage/lens/lensd restore -db storage/lens/lens.sqlite
   ```

3. Start `lensd`, and log in again.
4. Open **Backup**, and say where new copies go. Until then none are made.

Stop `lensd` on the old server, or both send alerts. If you clone a server, such as for staging, give the clone another backup
folder before its first night.

[Source maps](browser.md#source-maps) are not in the backup: take them from a build again.

<sub>Tested with Garage. Not tested yet with a rented storage.</sub>
