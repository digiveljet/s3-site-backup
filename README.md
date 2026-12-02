<div align="center">

# S3 Site Backup

**Whole-site WordPress backups to Cloudflare R2, Amazon S3 or any S3-compatible storage.**
Paste a key pair, press Connect, done. Region, bucket and folder are detected for you.

[![WordPress 5.9+](https://img.shields.io/badge/WordPress-5.9%2B-21759b?logo=wordpress&logoColor=white)](https://wordpress.org/)
[![PHP 7.4+](https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white)](https://www.php.net/)
[![Cloudflare R2](https://img.shields.io/badge/Cloudflare-R2-f38020?logo=cloudflare&logoColor=white)](https://developers.cloudflare.com/r2/)
[![Amazon S3](https://img.shields.io/badge/Amazon-S3-569a31?logo=amazons3&logoColor=white)](https://aws.amazon.com/s3/)
[![WP-CLI](https://img.shields.io/badge/WP--CLI-ready-3858e9)](https://wp-cli.org/)
[![License: GPL v2+](https://img.shields.io/badge/License-GPL%20v2%2B-blue.svg)](LICENSE)

[Features](#features) ·
[Quick start](#quick-start) ·
[How it works](#how-a-backup-run-works) ·
[WP-CLI](#wp-cli) ·
[Configuration](#configuration) ·
[Restore](#restore)

</div>

<!-- Screenshot: add the Tools → S3 Backup overview here, e.g.
<p align="center"><img src=".github/screenshot-overview.png" alt="S3 Site Backup overview screen" width="820"></p>
-->

---

## Why another backup plugin?

Most backup plugins bundle a large SDK, ask for a dozen settings and hide whether last night's backup actually worked. S3 Site Backup does one thing well: it puts the **database and all site files** in **your own bucket** on a schedule, and shows the result of the last run at the top of the page.

- **No SDK, no Composer.** SigV4 signing and streamed multipart uploads come in about 550 lines of plain PHP. It needs only `curl`.
- **Connect in under a minute.** For R2, paste the S3 API URL and the token's two keys. The plugin works out the rest.
- **Built for hosts that kill long requests.** Uploads are streamed in parts, failed requests are retried, only one backup runs at a time, and a killed run is cleaned up on the next one.
- **Made for agencies.** WP-CLI commands, `wp-config.php` constants, a separate folder per domain and a status pill you can read at a glance on every site you manage.

## Features

| | |
|---|---|
| **Everything in one run** | Database, site files and media uploads. Each one can be switched on or off. |
| **Many providers** | Cloudflare R2 (default, including EU and FedRAMP jurisdictions), Amazon S3, Backblaze B2, Wasabi, Hetzner, UpCloud, MinIO and any other S3-compatible endpoint. |
| **Detects your setup** | Reads the R2 account and jurisdiction from the URL, looks up the S3 bucket region, lists buckets or creates `<your-domain>-backups`, and uses the site's domain as the folder. |
| **Proves access first** | A write and delete test must pass before any connection settings are saved. |
| **Schedules** | Off, twice daily, daily or weekly, at a time you choose. Daily at 03:00 starts as soon as you connect. |
| **Retention** | Keeps the newest *N* complete backups (14 by default) and deletes older dated folders. Nothing else in the bucket is touched. |
| **Checks every upload** | Each part is signed with its SHA-256, so storage rejects a corrupted part. `manifest.json` stores the size and SHA-256 of every file. |
| **Works on locked-down hosts** | Uses `mysqldump` or `mariadb-dump` and `tar` when the host allows them. Otherwise it falls back to a pure-PHP SQL dumper and `ZipArchive`. |
| **Download links** | The Backups tab lists every backup with signed download links that work for one hour. |
| **Storage classes** | Standard or Infrequent Access on R2. Standard-IA, One Zone-IA, Intelligent-Tiering or Glacier IR on AWS. |
| **Safe secrets** | Secrets saved from the admin page are encrypted with libsodium using the site's `AUTH` salt. You can also lock them in `wp-config.php`. |
| **Failure email** | A failed run sends an email to the address you choose. It contains the error, a suggested fix when one is known, and the last 30 log lines. |
| **Admin page** | One WordPress tab per job: *Overview · Backups · Storage · Schedule & contents · Log.* Every string can be translated. |

## Quick start

1. **Install.** Copy this folder to `wp-content/plugins/s3-site-backup` and activate **S3 Site Backup**.
   ```bash
   cd wp-content/plugins
   git clone https://github.com/digiveljet/s3-site-backup.git
   wp plugin activate s3-site-backup
   ```
2. **Create a token.** In Cloudflare, go to **R2 → Manage API tokens** and create a token.
3. **Connect.** In WordPress, open **Tools → S3 Backup → Storage**. Paste the **S3 API URL**, **Access Key ID** and **Secret Access Key**, then press **Connect**.
4. **Back up.** Press **Back up now** to confirm everything works end to end. Scheduled backups then run on their own.

### What gets detected

| Provider | You enter | The plugin works out |
|---|---|---|
| **Cloudflare R2** | S3 API URL + key pair | Account, jurisdiction (default / EU / FedRAMP), region `auto`, path-style addressing, bucket (from the URL, or listed so you can pick one) |
| **Amazon S3** | Key pair | Bucket list and each bucket's region |
| **Other S3-compatible** | Endpoint URL + key pair | Region is optional |

> [!TIP]
> **R2 token scope.** Listing and creating buckets needs an **Admin Read & Write** token. An **Object Read & Write** token scoped to one bucket also works: the Storage tab then asks you for the bucket name.

## How a backup run works

```
s3://<bucket>/<your-domain>/<YYYY-MM-DD_HHMMSS UTC>/
├── database.sql.gz   mysqldump / mariadb-dump  (falls back to a pure-PHP dumper)
├── files.tar.gz      system tar                (falls back to files.zip via ZipArchive)
└── manifest.json     written last: its presence marks the backup complete (sizes + sha256)
```

```mermaid
flowchart LR
    A[Lock<br/><sub>flock, one run at a time</sub>] --> B[Dump DB<br/><sub>gzip</sub>]
    B --> C[Upload DB<br/><sub>then delete locally</sub>]
    C --> D[Archive files<br/><sub>+ media, minus excludes</sub>]
    D --> E[Upload files<br/><sub>64 MB parts</sub>]
    E --> F[Write manifest.json]
    F --> G[Prune old backups]
```

- **Low disk use.** The database is uploaded and deleted locally before the files are archived, so the work folder holds about one archive at a time.
- **Streamed multipart uploads** in 64 MB parts (change it with `S3B_PART_SIZE_MB`).
- **Retries.** Network errors, throttling (429) and 5xx responses are retried with exponential backoff. 4xx errors stop the run at once with a clear message.
- **A backup counts only when complete.** Retention counts only folders that contain a `manifest.json`, so a half-finished upload never pushes out a good backup. Unfinished folders older than a day are removed.
- **Media uploads** are found with `wp_upload_dir()`, so `UPLOADS` and the `upload_path` option are respected. An uploads folder outside the site root is added under its own name.
- **Default excludes:** `.git`, `node_modules`, `wp-content/cache`, `wp-content/upgrade*`, and the backup folders of UpdraftPlus and All-in-One WP Migration. You can edit the list.

## WP-CLI

```bash
wp s3-backup run                 # back up now, in the foreground, with a live log
wp s3-backup run --skip-files    # database only
wp s3-backup run --skip-db       # files only
wp s3-backup test                # write and delete a test object to check access
wp s3-backup list --format=json  # list the backups in the bucket (table, csv, json or yaml)
```

### Large sites: use system cron

WP-Cron runs inside a web request, and PHP-FPM or nginx timeouts can kill a long backup. On larger sites, set the schedule to **Off** and let the server run the backup:

```cron
15 3 * * *  cd /path/to/site && wp s3-backup run --quiet
```

## Configuration

### Lock credentials in `wp-config.php`

Constants override the saved settings, and the matching fields become read-only in the admin page.

```php
define( 'S3B_PROVIDER',   'r2' );          // r2 | aws | other
define( 'S3B_ACCESS_KEY', '...' );
define( 'S3B_SECRET_KEY', '...' );
define( 'S3B_BUCKET',     'my-backups' );
define( 'S3B_ENDPOINT',   'https://<account-id>.r2.cloudflarestorage.com' ); // R2 / other providers
define( 'S3B_REGION',     'auto' );        // R2: auto · AWS: the bucket's region
```

### Optional tuning

| Constant | Default | Purpose |
|---|---|---|
| `S3B_WORK_DIR` | `wp-content/s3-backup-tmp` | Temporary folder. Put it outside the web root if you can. |
| `S3B_PART_SIZE_MB` | `64` | Size of each multipart upload part. |
| `S3B_MYSQLDUMP` | auto-detected | Path to `mysqldump` or `mariadb-dump`. |
| `S3B_TAR` | auto-detected | Path to `tar`. |

### Minimal IAM policy (AWS)

Replace the bucket name and the folder (prefix):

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

> [!IMPORTANT]
> Add a bucket lifecycle rule: **Delete incomplete multipart uploads after 1 day.** The plugin aborts its own failed uploads, but it cannot clean up after a PHP process that was killed.

## Restore

Download `database.sql.gz` and `files.tar.gz` (or `files.zip`) **from the same backup**, using the Backups tab or any S3 client, then run:

```bash
tar -xzf files.tar.gz -C /path/to/site
gunzip -c database.sql.gz | mysql -u USER -p DBNAME
```

## Requirements

- WordPress **5.9+**
- PHP **7.4+** with `curl` (and `sodium`, which PHP includes by default, to encrypt saved secrets)
- Optional: `exec()` with `mysqldump`/`mariadb-dump` and `tar` for faster runs. Without them the plugin uses its PHP fallbacks.

## Uninstall

Deleting the plugin removes its options, schedule and cached data. **Backups already in your bucket are never deleted.**

## License

[GPL-2.0-or-later](LICENSE) © [Digiveljet](https://github.com/digiveljet)
