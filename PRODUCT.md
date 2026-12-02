# Product

<!-- impeccable:product-schema 1 -->

## Platform

web

## Users

Primary: agency developers who install the plugin on WordPress sites they manage, connect it to object storage once, and return only to confirm backups are running, fetch a backup, or diagnose a failure. They are technical (comfortable with S3 terms, WP-CLI, cron) and set it up on many sites, so setup speed and at-a-glance status matter more than explanation. Site owners rarely open the page.

## Product Purpose

Back up a whole WordPress site (database plus every file) to Cloudflare R2, Amazon S3 or any S3-compatible storage, on a schedule, manually or from WP-CLI. Success: a developer connects storage in under a minute from credentials alone, and can tell in one glance whether the last backup succeeded and where it is.

## Positioning

Cloudflare R2 first: connecting needs only the S3 API URL Cloudflare shows plus the token's Access Key ID and Secret; everything else (region, addressing, bucket, folder) is detected. No SDK dependency; streamed multipart uploads with per-part integrity; a pure-PHP fallback for hosts without exec.

## Operating Context

WordPress admin (Tools → S3 Backup), alongside WP-CLI (`wp s3-backup run|test|list`) and system cron on larger sites. Credentials may be locked in wp-config.php constants. Developers copy credentials from the Cloudflare dashboard (R2 → Manage API tokens; a bucket's Settings page shows its S3 API URL).

## Capabilities and Constraints

- Providers: Cloudflare R2 (default), Amazon S3, other S3-compatible endpoints.
- R2 facts (Cloudflare docs): endpoint `https://<ACCOUNT_ID>[.eu|.fedramp].r2.cloudflarestorage.com`; region is always `auto`; storage classes STANDARD and STANDARD_IA only; ListBuckets/CreateBucket need an Admin token, Object tokens can be scoped to specific buckets.
- Access keys alone cannot reveal an R2 account ID; the S3 API URL supplies it.
- Distributed publicly: generic branding, every string translatable, no agency-specific copy.

## Product Principles

1. Ask for the minimum; detect the rest, and show what was detected.
2. Status first: the last result and next run are the page's headline.
3. Failures name the cause and the fix in the user's terms, not just the S3 error code.
4. Stay native to WordPress admin; an agency developer should feel at home instantly.
