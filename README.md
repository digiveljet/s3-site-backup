# S3 Site Backup

Backs up the whole WordPress site (database, site files and media uploads) to Cloudflare R2
(default), Amazon S3 or any S3-compatible storage (Backblaze B2, Wasabi, Hetzner, UpCloud, MinIO…).
No AWS SDK: SigV4 signing and streamed multipart uploads are built in (needs PHP curl).

## Connecting (Tools → S3 Backup → Storage)

Cloudflare R2: create a token under R2 → Manage API tokens, then paste the **S3 API URL**, the
**Access Key ID** and the **Secret Access Key** and press Connect. The plugin detects the rest:

- account and jurisdiction (default / EU / FedRAMP) from the URL; region is always `auto`
- bucket: taken from the URL if it ends in one (the bucket's Settings page shows that form),
  otherwise listed so you can pick one or create `<your-domain>-backups`. Bucket listing and
  creation need an Admin Read & Write token; with an Object Read & Write token scoped to one
  bucket, the page asks for the bucket name instead
- folder: the site's domain, so a staging copy never writes into production's folder
- a write test proves access before anything is saved; daily backups at 03:00 start right away

Amazon S3: keys only; buckets are listed and the bucket's region is looked up.
Other providers: endpoint URL + keys (region optional).

## Media uploads

The uploads folder is read from WordPress itself (`wp_upload_dir()`, so `UPLOADS` and the
`upload_path` option are respected). The **Media uploads** checkbox on Schedule & contents
includes or skips it. A folder outside the site root is added to the archive under its own name.

## What a run does

```
s3://<bucket>/<prefix>/<YYYY-MM-DD_HHMMSS UTC>/
    database.sql.gz   mysqldump (falls back to a pure-PHP dumper)
    files.tar.gz      system tar (falls back to files.zip via ZipArchive)
    manifest.json     written last; its presence marks the backup complete (sizes + sha256)
```

- The database is uploaded and deleted locally before files are archived, so peak disk use is about one archive.
- Uploads are streamed in 64 MB parts (`S3B_PART_SIZE_MB` to change); each part is sha256-signed, so S3 rejects corrupted parts.
- Retention keeps the newest N complete backups and deletes older ones. Only dated folders under the prefix are touched.
- One run at a time (`flock`); leftovers from a killed run are cleaned on the next run.
- Failure email to the address in settings.

## Setup

Optional: lock the connection in `wp-config.php` instead of the database:

```php
define( 'S3B_PROVIDER',   'r2' );           // r2 | aws | other
define( 'S3B_ACCESS_KEY', '...' );
define( 'S3B_SECRET_KEY', '...' );
define( 'S3B_BUCKET',     'my-backups' );
define( 'S3B_ENDPOINT',   'https://<account-id>.r2.cloudflarestorage.com' ); // R2 / other providers
define( 'S3B_REGION',     'auto' );          // R2: auto; AWS: the bucket's region
```

Optional: `S3B_WORK_DIR` (temp dir, default `wp-content/s3-backup-tmp`; put it outside the web root if you can),
`S3B_MYSQLDUMP`, `S3B_TAR` (binary paths), `S3B_PART_SIZE_MB`.

Minimal IAM policy (replace bucket and prefix):

```json
{
  "Version": "2012-10-17",
  "Statement": [
    { "Effect": "Allow", "Action": ["s3:ListBucket"], "Resource": "arn:aws:s3:::my-backups",
      "Condition": { "StringLike": { "s3:prefix": ["example.com/*"] } } },
    { "Effect": "Allow", "Action": ["s3:PutObject", "s3:GetObject", "s3:DeleteObject", "s3:AbortMultipartUpload"],
      "Resource": "arn:aws:s3:::my-backups/example.com/*" }
  ]
}
```

Also add a bucket lifecycle rule "Delete incomplete multipart uploads after 1 day". The plugin aborts failed uploads itself, but a killed PHP process cannot.

## Large sites: use system cron

WP-Cron runs inside a web request, where PHP-FPM / nginx timeouts may kill a long backup. Set the schedule to Off and run:

```
15 3 * * *  cd /path/to/site && wp s3-backup run --quiet
```

WP-CLI: `wp s3-backup run [--skip-db] [--skip-files]`, `wp s3-backup test`, `wp s3-backup list`.

## Restore

```
tar -xzf files.tar.gz -C /path/to/site
gunzip -c database.sql.gz | mysql -u USER -p DBNAME
```
