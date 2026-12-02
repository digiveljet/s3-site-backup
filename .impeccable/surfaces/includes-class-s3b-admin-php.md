---
version: 1
slug: "includes-class-s3b-admin-php"
primary_target: "includes/class-s3b-admin.php"
related_targets: []
---

# Surface: S3 Site Backup admin page (Tools → S3 Backup)

Mode: Operate. Audience: agency developers connecting storage on many client sites, then checking status, downloading, diagnosing. Public plugin: every string translatable, generic branding.

## Direction contract

THESIS: Each job gets its own WordPress nav tab (Overview, Backups, Storage, Schedule & contents, Log); connecting storage is "paste three things, watch it detect the rest". Refuses the one-long-settings-form arrangement where status, credentials and history compete in one scroll.

OWN-WORLD: Native wp-admin: #f0f0f1 ground, white panels with #c3c4c7 1px borders, #2271b1 primary, WP state colours (#007017 ok text, #d63638 error, #dba617 warning), system font stack 13px, nav-tab-wrapper tabs, segmented provider control, monospace only for keys, URLs and paths.

STORY: The developer sees connection state in the title pill, picks Cloudflare R2 (default), pastes S3 API URL + key pair, presses Connect, and watches a Detected checklist tick (account, jurisdiction, region, bucket, folder, write test). Then sets what and when, and later lands on Overview to confirm the last run.

FIRST VIEWPORT: Title + status pill; tabs; when not connected the Storage tab opens by default: left 640px form (provider segment, URL, key ID, secret, Connect), right the Detected panel. When connected, Overview opens: last result, next run, Back up now.

FORM: Tabbed sections, position 4 on the ordered list; seed:4847d0ec28edd2f2

FINISH: unreviewed and undocumented is unfinished; this build ends with the finish review, the verdict, DESIGN.md, and every shipping raster carrying its provenance
