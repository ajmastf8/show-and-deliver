# VPS + R2 hosting: what the code needs

## Status
- Done: `lib/s3.php` (SigV4 client), `lib/storage.php` + `index.php` wiring
  under `STORAGE=r2` for client-gallery originals, thumbnails and proxies, and
  for the **portfolio**. Portfolio originals go to `portfolio/<item id>.<ext>`
  and the folder keeps a zero-byte placeholder (same name, same mtime), so the
  folder tree, sidecars, renames, moves, trash and FTP are untouched; only
  reading bytes goes to the bucket. This replaces the "index-backed rewrite" in
  Decision 1: same result for disk space, a fraction of the change. The
  portfolio processor also migrates an existing library (every pass pushes
  whatever is still on disk). Signed redirects for `/uploads/`, `/thumbnails/`,
  `/proxies/` and `/media/` are answered before the normal bootstrap.
  Downloads, zips, exports, watermarked previews, delete, trash purge and the
  duplicate finder all understand bucket objects. Verified end to end against
  MinIO; not yet against real R2.
- Not done: captions/logo (small, stay local), direct-to-R2 browser uploads,
  nginx template, backups, a real-R2 run. Watermarked
  preview copies (`site-data/wm-cache/`) stay on local disk and grow with use.
  Gated-gallery URLs are still derivable from the stored filename (same
  exposure as today); closing that means signing inside the API payloads and
  dropping the redirect.
- Behavior to know: deleting an item moves its portfolio placeholder to the
  trash and keeps the object until the trash is emptied. Anything else that
  leaves a stray object (a failed purge, a crash) is found by
  `php index.php storage:orphans --delete`. FTP is upload-only (see below), so
  clients never rename or delete anything.
- Migrating an existing library: set the `R2_*` and `STORAGE=r2` in `.env`, then
  `php index.php storage:migrate --dry-run`, then without `--dry-run`. It hashes
  each file for the delivery CRC cache, backfills sizes on gallery records,
  pushes originals, thumbnails and proxies, and runs the portfolio pass. A file
  is removed locally only after the object is confirmed at the same size.
  Repeatable; a second run does nothing.
- Rollback caveat: offload deletes the local copy, so `STORAGE=local` only
  works for files still on disk. Rolling back after cutover needs the files
  copied back (`rclone copy`) first.
- Pre-existing, unrelated: `PUT .../items/{iid}/replace` reads `$_FILES`, which
  PHP does not populate for multipart PUT, so replace answers "No file" under
  `php -S`. Its storage hooks are in place but untested.

Gap analysis of the Droplet + R2 hosting plan against the 2.5.1 codebase.
Nothing here is implemented yet.

## The shape of the work

The plan assumes a PHP app with a database and Composer. Show & Deliver is one
`index.php`, JSON files in `site-data/`, no Composer, and it updates itself by
overlaying a GitHub release zip. Three consequences drive most decisions below.

1. **No `vendor/`.** A zip-mode update would overlay the repo and never
   install `aws/aws-sdk-php`. Write a small SigV4 presigner (GET, PUT,
   multipart create/part/complete/abort, HEAD, DELETE, list) in pure PHP
   instead. It is roughly 150 lines and keeps the no-build-step rule.
2. **Filesystem is the data model.** About 68 references to
   `UPLOADS_DIR`/`THUMBS_DIR`/`PROXY_DIR`, plus folder-backed portfolio
   (`site-data/portfolio/...`) and FTP watch folders (`site-data/imports/...`)
   that are discovered by scanning directories.
3. **Delivery zips were built around local disk** (see below).

## Work items

### A. Storage layer (core)
- `storage.php`-style helper behind `STORAGE=local|r2`: `put`, `get`/`stream`,
  `exists`, `size`, `delete`, `presignGet(key, ttl, downloadName)`,
  `presignPut`/multipart. Local driver is today's behavior, unchanged.
- The Droplet disk is small, so **nothing media-sized lives on it**: originals,
  thumbnails, proxies, captions, logo and portfolio media all go to R2. The
  Droplet keeps only `site-data/data/` (JSON, sessions, `crc.json`) plus
  scratch space for in-flight uploads, FTP intake and thumbnail generation.
- **One private bucket, one mechanism.** Every object, including thumbnails,
  proxies, captions, logo and public portfolio media, is read through a
  presigned GET from `client-media`. No public bucket and no custom domain, so a
  leaked URL always expires and nothing is permanently exposed. Gated galleries
  pass the existing password/token check before PHP signs; public pages sign
  for anyone. The only difference is lifetime.
- **Windowed expiry:** round each expiry up to a fixed boundary (e.g. next
  hour) so the URL is identical for every request in the window and browsers
  can cache images. Suggested lifetimes: gated galleries 1 hour, public
  portfolio up to the 7-day presign maximum. Revocation after a password
  change takes up to one window; a Cloudflare Worker with per-gallery epochs
  is the upgrade path if that is too slow.
- Costs of this choice: no Cloudflare edge caching of images (every view is an
  R2 read, covered by the free tier at this traffic), `og:image` URLs must be
  signed at request time, and any API response caching must not outlive the
  signing window (see `agent/api-cache-timing`).
- Watermarks must be baked into the proxy, not applied client-side. Check how
  2.5.0 does it.
- Key = the existing stored filename under a prefix (e.g. `uploads/<stored>`).
  The plan's `clients/<client>/<project>/<version>/<file>` layout does not
  match how the app stores files (flat, random stored names, metadata in JSON).
  Mapping to a human layout would need a rename migration. **Decision 8.**
- Fallback read from local when the key is missing in R2 (cutover only).

### B. Playback and download URLs
- Replace `/uploads/<file>` URLs in the public/proofing/collection/download
  payloads with presigned GETs when `STORAGE=r2`.
- The 2.5.1 per-item Download button depends on `Content-Disposition`; sign
  with `response-content-disposition=attachment; filename=...` so it keeps working.
- Presigned URLs are bearer tokens and outlive a password change or gallery
  expiry. Use 1 hour for playback, refreshed by the client, not the plan's
  4 hours, unless long review sessions matter more. **Decision 2.**
- Needs R2 CORS: GET, HEAD, PUT, expose `ETag`, allow `Range`.

### C. Uploads
- Today: browser -> chunked PUT to the Droplet (`/api/admin/uploads`, 50 MB
  chunks), reassembled in `.tmp`, then finalized into `UPLOADS_DIR`.
- Direct-to-R2 needs a new flow: server creates the multipart upload and signs
  each part, browser PUTs parts, server completes. Keep create/complete on the
  server so CORS does not need POST.
- Everything the finalize step does with a local file then has no file: poster
  frame, duration, dimensions, embedded-caption extraction, thumbnails, proxies,
  CRC. After complete, the server must read the object back (ranged GET or
  full temp download) to derive these. The API upload path (`Bearer API_TOKEN`)
  and the FTP importer need the same hook.
- Simplest first step: keep the existing chunk endpoint writing to local temp,
  then push to R2 in finalize. Zero client changes, large files still cross the
  Droplet once. Direct-to-R2 can follow. **Decision 3.**
- Cloudflare proxied (orange cloud) hostnames cap request bodies at 100 MB on
  free plans. 50 MB chunks fit.

### D. Delivery packages (the hard one)
`CLAUDE.md` calls CRC-from-cache and "no per-byte work in PHP" the most
important property. With R2 the bytes are no longer on local disk.
- **LiteSpeed constraints go away on nginx.** No 1 GiB dynamic response cap,
  so `PACKAGE_PART_MB` can be 0. No CloudLinux CPU cap, so hashing is no longer
  the hazard it was. `SENDFILE` becomes `X-Accel-Redirect` for local files.
- **Zip of R2 objects through PHP** sends every byte through the Droplet,
  contradicting "large files never pass through it". CRCs still come from
  `crc.json`; computed once at upload finalize (we read the object back anyway).
- Options: (a) PHP streams from R2 per entry (works, uses Droplet bandwidth and
  PHP-FPM workers); (b) nginx `mod_zip`: PHP emits a manifest of
  `crc size url name`, nginx assembles the zip from R2 subrequests (best fit,
  but it needs a module build and must be verified on the target Ubuntu);
  (c) skip zips for video and give per-file presigned downloads. **Decision 4.**
- `zipEntryOverhead()` must keep matching whichever path emits the zip.

### E. Portfolio and FTP intake
- Portfolio: done, see Status (placeholders in the folder tree, objects keyed by
  item id).
- **FTP is a separate, upload-only server** (decided: it writes straight into the
  bucket). Clients drop files into folders that the client-gallery interface
  creates: a gallery's "FTP folder" is the prefix `imports/<folder>/`. Nobody
  renames or deletes over FTP. Done in the app: creating the folder writes a
  marker object; `syncImportFolder` lists the prefix, waits for a file to be
  unchanged across two scans, downloads it to scratch space (probe, thumbnails and
  CRC need the bytes), registers it, gives the object its final `uploads/` key with
  a server-side copy (no re-upload), and deletes the inbox object. Unusable files
  go to `imports/<folder>/_failed/`. Page polls only take files up to 100 MB; the
  background worker `php index.php import:sync` (run it every minute from cron or
  a systemd timer) takes anything, with no time limit, and skips a file until
  the disk has room for it. Multipart server-side copy covers objects over 4 GiB.
- Still to do on the infra side: the FTP/SFTP server itself. An S3-backed server
  such as SFTPGo (verify it fits) with one chrooted user per client pointed at the
  right prefix, writing to the bucket with a key scoped to `imports/` only. The
  Droplet needs no FTP server, vsftpd, passive ports or FTP firewall rules from
  the original plan. The legacy manual staging list/import routes still read the
  local `site-data/imports/` root and do not see the bucket inbox.

### F. Web server and PHP
- Translate `.htaccess` to nginx: page rewrites, the `site-data/` allowlist,
  dotfile and `*.md` denies, portfolio extension allowlist, no directory
  listings, `/api/*` -> `index.php`. `tools/dev-router.php` is an existing
  executable spec of the rewrites to test against.
- `client_max_body_size`, `fastcgi_read_timeout`, `upload_max_filesize`,
  `post_max_size`, `max_execution_time`, PHP-FPM pool per site.
- Ubuntu LTS ships PHP 8.3. Install GD (with WebP), exif, curl, mbstring, and
  **ffmpeg/ffprobe from apt**. Production had no ffmpeg; the Droplet can, which
  allows real probing, but keep the pure-PHP fallbacks.
- `deployMode()`: on a Droplet either keep the admin updater (web root owned by
  the PHP user) or disable it and deploy from the Mac over SSH, matching "all
  management from your Mac". **Decision 6.**
- Update `CLAUDE.md` guidance: SENDFILE/LiteSpeed notes become host-specific.

### G. Infrastructure repo (outside `index.php`)
- cloud-init, nginx server blocks, firewall, fail2ban, SFTP chroot + vsftpd
  config, backup and watch scripts, `doctl` wrappers. This repo is public and
  must stay free of install-specific values, so use a separate private infra
  repo or an `infra/` directory containing only templates. **Decision 7.**

### H. Gaps in the plan itself
- **Backups omit the app's own state.** The nightly job covers MariaDB and
  `wp-content`, but not `site-data/data/` (galleries, tokens, `admin.json`,
  `.env`, `crc.json`), `captions/`, `logo/`, or `portfolio/` (if local).
  Thumbnails and proxies are regenerable; the rest is not.
- Disk: add alerting for `site-data/` scratch growth. Failed uploads or
  stalled FTP files can fill a small disk; add a cleanup for `.tmp` and an
  upload size ceiling relative to free space.
- Rebuild drill should include restoring `site-data/data/` and regenerating
  thumbnails.
- R2 multipart/limits (single PUT ceiling, part size and count) should be
  confirmed in current R2 docs before coding part sizing.
- Sessions and rate limits are files in `site-data/data/`; fine on one
  Droplet, a blocker for ever running two.
- The plan's `rclone check --size-only` migration is fine for the stored
  originals, but a migration also needs to produce `crc.json` entries.

## Suggested order
1. SigV4 presigner + `STORAGE` abstraction + tests against a real R2 bucket.
2. Presigned playback/download (B), local fallback.
3. Upload finalize pushing to R2 and deriving metadata/CRC (C).
4. Delivery package path (D), after Decision 4.
5. Derivatives (thumbnails/proxies) written to R2; importer push to R2 (E).
5b. Index-backed portfolio (E).
6. nginx config + cloud-init + backups (F, G), staging Droplet.
7. Migration script (copy, verify, backfill `crc.json`).

## Decisions
1. Portfolio on R2, index-backed rewrite. **Decided: yes.**
2. Gated-gallery presigned lifetime. **Decided: 4 hours.**
3. Uploads: server-relay first, direct-to-R2 later. **Decided (default).**
   Image caching comes from windowed expiry; an edge-cache Worker is the
   upgrade path.
4. Delivery: per-file presigned downloads are the fast path (the existing
   `staticUrl` mechanism); "download all" is a PHP-streamed zip from R2 with
   CRCs from `crc.json`; `mod_zip` is the upgrade. **Decided (delegated).**
5. One private bucket, presigned everywhere. **Decided.**
6. Keep the admin Update tab. **Decided.** Consequence: this is a distributed
   product, so `STORAGE=local` stays the default, R2 is opt-in, cPanel/zip
   installs keep working unchanged, and there is still no Composer.
7. Infra: install-specific code (cloud-init, firewall, hostnames, backup
   scripts) in a private repo; this repo carries only a generic nginx
   template and a self-host-on-a-VPS doc. **Decided (delegated).**
8. R2 key layout: flat `uploads/<stored>`. **Decided (delegated).**
