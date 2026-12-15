# Show & Deliver

Self-hosted portfolio and client-proofing site for photographers and
videographers. Distributed publicly, so keep install-specific branding and
credentials out of the code — per-site identity comes from Settings > Header.

## Branching and releases

`main` is the production/default branch and carries the folder-backed portfolio
(the 2.x line). The 1.6.x single-file rewrite is retired; 2.6.0 was the release
that promoted 2.x to `main`.

- Feature work happens on `agent/<slug>` branches/worktrees and is reconciled
  periodically.
- A release is a deliberate act: bump `VERSION` + `CHANGELOG.md`, merge to
  `main`, tag `vX.Y.Z` to match `VERSION`, and publish a GitHub Release (installs
  auto-update from it — see Development below).
- `.release-freeze` is a marker a pre-push hook uses to block pushes to `main`.
  It is not present during normal development; add it only to hold `main` while
  a large rewrite is in flight.

## Stack

- **Backend:** PHP (`index.php`) — single-file API handling all routes
- **Frontend:** Vanilla HTML/CSS/JS in `public/`
- **Server:** Apache/LiteSpeed on cPanel with `.htaccess` rewrite rules
- **No Node.js** — previously had an Express backend but fully migrated to PHP

## Project Structure

```
index.php              # All API routes (auth, galleries, uploads, proofing, collections, settings, header)
.htaccess              # Apache rewrites: /api/* -> index.php, static files from site-data/
public/
  index.html           # Public portfolio page
  admin.html           # Admin dashboard (galleries, settings, header config)
  proofing.html        # Client proofing gallery (token-based access)
  collection.html      # Collection landing page (groups of galleries)
  download.html        # Client delivery download page (/d/{token})
  drop.html            # Drop page (/drop/{token}) — a gallery visitors can add to
  portfolio.html       # Folder-backed portfolio pages (/portfolio/...)
  css/                 # Stylesheets (style.css, proofing.css, collection.css, download.css, drop.css, portfolio.css)
  vendor/              # Vendored MIT libraries, no build step (PhotoSwipe 5)
  js/
    admin.js           # Admin UI logic
    public.js          # Public portfolio page logic
    proofing.js        # Client proofing page logic
    collection.js      # Collection page logic
    download.js        # Delivery download page logic
    drop.js            # Drop page logic (unlock, grid, chunked uploader)
    portfolio.js       # Portfolio page logic (routing, tiles, PhotoSwipe)
    layouts.js         # Gallery layouts: justified, masonry, grid, slideshow
    media-stage.js     # Shared video player (controls strip, caption overlay, caption box)
    header.js          # Dynamic header rendering from /api/header config
    portfolio-admin.js # Admin Portfolio tab (categories, galleries, items)
tools/
  dev-router.php       # php -S router replaying .htaccess (local only; denied on the web)
site-data/             # Runtime data (gitignored)
  data/                # JSON data files (galleries, collections, settings, header, admin config, crc.json)
  uploads/             # Original uploaded files (photos + videos)
  thumbnails/          # 640px thumbnails (auto-generated)
  proxies/             # 2048px web-optimized images for lightbox (auto-generated)
  logo/                # Site logo image
  imports/             # FTP import staging directory
  packages/            # Delivery plans (manifest.json only — zips are streamed, never stored)
  portfolio/           # <Category>/<Gallery>/<files> — the portfolio itself (served at /media/)
  portfolio-trash/     # Portfolio folders and files deleted from the admin
```

## Key Concepts

- **Galleries** have a type: `reels` (portfolio) or `proofing` (client review)
- **Collections** have the same two types and group galleries of their own type
  under one shareable link. `proofing` collections are gated (password, expiry,
  commenting, inherited by member galleries); `reels` collections are public.
  Collections without a `type` are treated as `proofing`.
- **Delivery packages** hand a gallery or collection to a client as one link
  (`/d/{token}`, expires after 7 days). Creating one writes only a *plan* to
  `site-data/packages/{id}/manifest.json` — no zip is ever built on disk. The
  archive is streamed as the client downloads, STOREd (never deflated), which
  keeps the total size predictable enough to send a real `Content-Length`.
  **Every entry's CRC32 comes from the cache in `site-data/data/crc.json`,
  written at upload time.** This is the single most important thing about
  delivery performance: hashing bytes in PHP is CPU-bound, and CloudLinux caps
  CPU per account, so computing CRCs during a download collapsed throughput to
  12 MB/s on a live host while the same bytes without hashing moved at 102 MB/s
  (locally, removing the hash made the copy loop 47x faster). With CRCs known up
  front, local headers carry them, no data descriptors are needed, and entry
  bodies go disk-to-socket via `stream_copy_to_stream()` with no PHP loop.
  Never reintroduce per-byte work into that path. Files predating the cache are
  hashed by `POST /api/admin/client/crc-warm` with a `packageId`, which the delivery
  modal drives in the background — scoped to the delivery, never the library.
  Always Zip64, so there is one code path exercised by every download rather
  than a 64-bit path that only runs on rare large transfers.
  **The size limit that matters is LiteSpeed's `Max Dynamic Response Body Size`
  (1 GiB by default), not the zip format's.** Exceed it and LiteSpeed truncates
  the response and appends an HTML error, producing a zip with no
  end-of-central-directory that no unarchiver will open — and PHP cannot detect
  this mid-stream. Hence `PACKAGE_PART_MB` defaults to 900. Files that exist on
  disk go through `sendStaticFile()`. **Keep `SENDFILE=off`.** Both handoffs were
  measured on a live cPanel/LiteSpeed host on 2026-08-15 and neither is usable
  there: `X-LiteSpeed-Send-File` is ignored outright (0-byte downloads, and it
  discloses the server's absolute path), and `X-LiteSpeed-Location` delivers the
  bytes but drops `Content-Disposition`, so downloads open inline under the
  stored filename. Streaming measures ~102 MB/s on that host anyway. The working fast path is the file's
  ordinary static URL (`staticUploadUrl()`, exposed as `staticUrl` in the package
  payload and used by download.js): `/uploads/` is served straight off disk and
  measured ~100 MB/s on the same host where PHP streaming crawls. See the block comment above `PACKAGES_DIR` in
  `index.php` before changing any of this. The per-entry byte arithmetic lives
  in `zipEntryOverhead()`, used by both `zipStreamedSize()` and the part
  planner so they cannot drift; if it stops matching what the streaming route
  emits, `Content-Length` lies and every download truncates.
- **Portfolio** is folder-backed: `site-data/portfolio/<Category>/<Gallery>/`
  on disk is the source of truth, so a folder dropped in by FTP appears with no
  import. Metadata lives in dot-named sidecars (`.portfolio.json`,
  `.category.json`, `.gallery.json`) that the dotfile rule keeps off the web;
  they move with their folder, so an FTP rename keeps the slug and metadata.
  `portfolioTree()` reconciles disk with sidecars on every read; GD work never
  happens there. Thumbnails and proxies are built by `portfolioProcess()` in ~8s
  slices under a non-blocking lock (admin-driven via
  `POST /api/admin/portfolio/process`, or `php index.php portfolio:process` from
  cron), and a photo stays out of public payloads until it has a thumbnail.
  Files younger than `PORTFOLIO_SETTLE_SECONDS` are treated as still uploading.
  **Migration:** installs that predate folders keep their portfolio in `reels`
  galleries. `POST /api/admin/portfolio/migrate` moves one gallery per call
  (resumable via `portfolio-migration.json`), mapping each reels collection to a
  category and ungrouped galleries to "Portfolio". Files move out of `uploads/`
  renamed to their titles, keeping item ids so thumbnails and proxies still
  match, with captions renamed to the sidecar convention and section headers
  preserved. The old record stays, archived with `migratedTo`, so
  `/api/client/galleries/{token}` can answer `{redirect}` and old links keep working.
  It refuses to run while a live delivery package points at a reels gallery, and
  backs up the JSON first. Creating new `reels` galleries or collections is gone,
  and so is the old public feed (`GET /api/videos`) and the homepage's
  `renderReelsGrid()` fallback: an install that never migrated shows an empty
  home page until it does. The migration itself is the only code left that reads
  `reels` data.
  `<video>.poster.jpg` and `<video>.<lang>.vtt` beside a video are its poster
  and captions. Each gallery picks one of four layouts (`justified`, `masonry`,
  `grid`, `slideshow`, `horizontal`, `fullscreen`, `featured`) rendered by
  `layouts.js`, plus per-gallery options (spacing, image size, titles, crop,
  autoplay and interval) stored as words rather than pixels so one setting
  reads sensibly on any screen; `featured` also takes a per-item `tile` size
  (`normal|wide|tall|big` — named `tile` because an item's `size` is its bytes); photos open in PhotoSwipe and
  videos in the shared `media-stage.js` player, which `public.js` uses too, so
  the caption overlay and caption box behave the same everywhere. A
  `{type:'portfolio'}` header nav entry is expanded server-side into the current
  categories, so the menu follows the folders. The admin splits into a
  **Portfolio** tab (`portfolio-admin.js`, folders and their contents) and a
  **Client delivery** tab (the existing library screen); the two share helpers
  through the `window.SDAdmin` bridge that `admin.js` exposes. Deleting anything
  in the portfolio moves it to `site-data/portfolio-trash/` — never `unlink`,
  since these are the owner's master files. Video posters are captured in the
  browser while the Portfolio tab is open, the same trick delivery uploads use.
- **The home page** is its own gallery in the reserved folder
  `site-data/portfolio/_home/`: it picks a layout like any gallery but has no
  category, no URL of its own and never appears in listings or the menu. `/`
  renders it, falling back to the reels grid (`renderReelsGrid()` in
  `public.js`) while it is empty, so an install that hasn't migrated keeps its
  old homepage.
- **Picks** let one file appear in several galleries: a gallery's sidecar
  `refs` map points at `{gallery, file}` elsewhere, and `portfolioResolveKey()`
  resolves each order entry to a header, a file of its own, or a pick. There is
  one file on disk and one thumbnail, so edits to the original show everywhere,
  while each pick keeps its own position, visibility and optional title and
  caption. A pick whose file is gone is flagged in the admin and skipped
  publicly.
- **Pages** (`site-data/data/pages.json`, rendered by `page.js` at `/p/<slug>`)
  cover what isn't a gallery: an About page, and a Contact page whose form posts
  to `/api/contact` and emails the address in Settings > Email, guarded by a
  honeypot field and a per-IP rate limit. Page pictures live in the reserved
  portfolio folder `_pages/`, so `/media/` serves them with no new rewrite rules
  — like `_home/`, it is skipped by the category scan.
- **Gallery access** is one of `public` (listed and open), `unlisted` (off the
  menus, the link works), `password` (the link works once the visitor types it,
  hashed with `password_hash`, unlocked per session — and the signed-in admin
  always passes) or `hidden` (not served at all). Galleries from before this
  carry only `visible`, which reconcile maps to `public`/`hidden`. Items and
  picks have their own `visible` flag. **The password gates the page, not the
  files**: `/media/` serves anything in the portfolio folders by direct URL,
  exactly as `/uploads/` does for client galleries.
- **Drops** let a client gallery be added to by others: one URL (`/drop/{token}`),
  one shared password, and an **invite list**. The owner invites people by email
  (the **Create drop link** button in the gallery toolbar opens the modal); each
  invited address is the credential that person signs in with, and it is what
  their uploads are credited to (by invite name if one was set, otherwise the
  address). It is a normal `proofing` gallery in `galleries.json` with a `drop`
  object beside its own password (`enabled`, `password` hash,
  `allowPhotos`/`allowVideos`, `maxFileMb`, `dailyCap`, `invites`); items land in
  `uploads/` through `registerGalleryItem()`, so thumbnails, proxies and CRCs are
  identical to an admin upload — they just also carry `source: "drop"`, the
  uploader label and `uploaderEmail`. The public routes (`/api/drop/{token}...`,
  see `docs/API.md`) mirror the admin chunked-upload trio, with `requireAuth()`
  swapped for "the session's email is still on the invite list, the drop is
  enabled and unexpired" and no `target`/`galleryId` — the drop token is the
  destination, so a visitor can only ever upload into that one drop. Because the
  unlock is tied to the invite, **removing an invite invalidates that person's
  session immediately** on its next request. The page is `public/drop.html` +
  `js/drop.js` (`SD_PAGE=drop`), styled as a client gallery with an upload zone
  above the grid. **The email is a credential only against the owner's invite
  list** — never verified — and the password gates the page and adding, not the
  files. A drop cannot be enabled without a password; the admin never sees the
  hash, only `hasPassword`.
- **The home cover** is the home gallery's `hero`: one of its own entries shown
  full-bleed (a video plays muted and looping) with a title and subtitle over
  it, and the gallery below the fold — or, with `only` set, the cover alone with
  nothing under it and nothing to scroll to. A full-height cover fills what is
  left under the header (`--pf-header-h`, measured in `portfolio.js`), so it is
  exactly one screen. The hero saves **merge**, field by field, so an editor
  left open with older values can't undo the rest. For large pictures without a
  cover, the home gallery can simply use the `fullscreen` or `slideshow`
  layout. Video size and duration come from the MP4 header in pure PHP
  (`mp4VideoDimensions()`, `mp4DurationSeconds()`). The portfolio folders only
  serve media and `.vtt` — `.htaccess` refuses everything else there, since
  anything can arrive over FTP. Being replaced by this: `reels` galleries.
- **Share tokens** (`token` on a gallery or collection) are generated on
  creation but can be regenerated *or* set by hand from the admin — the manual
  path exists so a link regenerated by accident can be restored to the one a
  client already holds. `normalizeShareToken()` in `index.php` is the single
  gate: 6-64 chars of `[A-Za-z0-9_-]`, and the PUT routes reject a token already
  in use by another gallery/collection of the same kind. Galleries and
  collections are separate namespaces (`/gallery/{t}` vs `/collection/{t}`), so
  the same string in both is allowed and harmless.
- **FTP watch folders.** A gallery may carry an `importFolder` (a single
  directory name under `site-data/imports/`, validated by
  `normalizeImportFolder()`, unique per gallery, created when set). Files FTP'd
  there are *moved* into the library by `syncImportFolder()`, which funnels through
  `importMediaFile()` -> `registerGalleryItem()` — the same path the manual
  "Import from server" route uses, so CRC priming and thumbnails stay identical.
  There is no cron: the sync runs when asked — `POST /api/proofing/{token}/sync`
  from an open client page (on load, then every 30s while visible) and
  `POST /api/admin/galleries/{gid}/import-sync` from the open admin gallery. It is
  throttled, `flock`ed per gallery, and capped per call. A file is only imported
  once its size matches the previous scan *and* it has been idle ~15s, because FTP
  writes under the final name mid-transfer. Unreadable images go to
  `<folder>/_failed/`. The client page shows a "Gallery updated — Refresh" banner
  when the `version` marker (`galleryVersion()`) changes; the folder name itself
  is never sent to clients, only `live: true`.
- **Storage** (`lib/storage.php`, `lib/s3.php`, `.env` `STORAGE=local|r2`).
  Local is the default and the only mode on cPanel; `r2` keeps media in an
  S3-compatible bucket (Cloudflare R2) for hosts with small disks. Pure-PHP SigV4,
  no Composer: the zip updater never installs a `vendor/`. Four key areas in one
  private bucket: `uploads/` (client originals), `thumbnails/`, `proxies/`, and
  `portfolio/<item id>.<ext>`. Generators still write to local disk; a finished
  file is then offloaded (`storageOffload`) and the local copy removed. Code that
  needs the bytes calls `storageLocalCopy()`; code that only needs "is it there"
  calls `storageHas()`, which trusts the record rather than asking the bucket.
  Everything is read through signed URLs: `/uploads/`, `/thumbnails/`,
  `/proxies/` and `/media/` miss on disk, fall to `index.php`, and are answered
  with a 302 *before the normal bootstrap* (a page asks for hundreds at once —
  keep that block cheap). Signed URLs use a windowed expiry so the URL text is
  stable for a window and browsers can cache it.
  **Portfolio keeps its folder tree.** A processed file is replaced by a
  zero-byte placeholder with the same name and mtime; the sidecar item records
  `remote`, the real `size` and a `sha256`. Renames, moves, trash and FTP act on
  placeholders, and nothing in the bucket is keyed by path. Never treat a
  zero-byte portfolio file as empty without checking `portfolioItemIsRemote()`
  (the duplicate finder and exports once would have). A trashed item's object is
  deleted only when the trash is emptied (`portfolioPurgeRemote`).
  FTP intake under `r2`: the FTP server is separate and upload-only and writes to
  `imports/<folder>/` in the bucket (a gallery's FTP folder is that prefix);
  `syncImportFolder` imports from it (small files on page polls, anything via
  `php index.php import:sync`). Constants the CLI needs live at the top of
  `index.php`, because the CLI branch runs before the routes are reached.
  CLI: `storage:migrate [--dry-run]` (moves an existing library), `storage:orphans
  [--delete]`. Test the client with `php tools/s3-selftest.php` (MinIO or R2).
  Design notes and open items: `docs/VPS-NEEDS.md`.
- **Items** in galleries can be videos or photos, plus section headers. A
  portfolio item may carry a `description` — the caption box rendered under the
  player by `caption-box.js`. It is a portfolio-only feature: the admin exposes
  the editor on `reels` galleries only, and the shared gallery page checks
  `gallery.type` before rendering it, so client proofing galleries are
  unaffected. Not to be confused with **captions**, which everywhere else in
  this codebase means WebVTT subtitle tracks in `site-data/captions/`.
- **Proxy images** (2048px JPEG) are generated alongside thumbnails for fast lightbox loading
- **Header config** is stored in `site-data/data/header.json` (logo, nav, contact
  fields, social links) and rendered by `header.js`. `PUT /api/settings/header`
  **merges**, because two panels write it: Settings > Header and the Portfolio
  tab's Site design.
- **Site design** (`site-data/data/theme.json`, returned inside `/api/header`)
  holds a colour preset (light/dark/warm), one accent, the header arrangement
  (bar/stacked/sidebar), the contact line, and how gallery listings are
  presented (`index`: layout grid/fullwidth/columns/fullscreen, a category
  filter bar, and an optional category sidebar). The index settings ride along
  with `GET /api/portfolio` and the category route so those pages still make
  one request. `theme.js` loads in `<head>` on
  every public page and paints the saved palette before the first frame by
  setting the `--color-*` custom properties inline on `<html>`, so the whole
  site — portfolio, proofing, collection and download — follows one theme.
  `--color-white` is the surface role and themes repaint it; text on an accent
  button uses `--color-on-accent`, which never changes.
- **Admin credentials** are set via first-run setup wizard, stored in `site-data/data/admin.json`
- **SESSION_SECRET** is auto-generated on first run if not in `.env`

## API Routes

All routes are in `index.php`; the full reference is `docs/API.md`. The API is
split by system, and the prefix says which one a route belongs to:

- **Portfolio** (folder-backed): public `GET /api/portfolio`, `/api/portfolio/home`,
  `/api/portfolio/c/{cat}`, `/api/portfolio/g/{cat}/{gal}...`; admin
  `/api/admin/portfolio/*` — categories, galleries, items, posters, captions,
  headers, picks (`refs`), the home gallery, ordering, and `process` (derivative
  slices).
- **Client delivery** (JSON-backed): public `/api/client/galleries/{token}...`,
  `/api/client/collections/{token}...`, `/api/client/packages/{token}...`; admin
  `/api/admin/client/*` — galleries, collections, items, headers, packages,
  `crc-warm`, `sendfile-test`, FTP `import/files`.
- **Shared:** `/api/admin/uploads/*` (chunked; finalize takes
  `{target: "client"|"portfolio", galleryId}`), `/api/auth/*` (login, logout,
  setup, check, change-password, forgot, reset), `/api/settings/*` (email,
  header, theme, deploy, api-token), `/api/header`, `/api/pages`, `/api/contact`,
  `/api/admin/export|import/*`.

The pre-2.3.0 client paths (`/api/galleries`, `/api/collections`,
`/api/admin/galleries/{gid}/videos`, `/api/proofing/…`, `/api/packages/…`, and so
on) are still accepted: `legacyClientRoute()` translates them to the new paths
and flags the response with `X-API-Deprecated`, because Deadline Editor still
calls them. Don't add new routes there; remove the function once the app has moved.

Both systems use the same verbs for the same things — `…/items[/{id}]`,
`…/items/{id}/poster`, `…/items/{id}/captions`, `…/headers`, `…/order` — and the
multipart upload field is `file` on both. Keep it that way when adding routes:
a new operation on one side should have the same name on the other if it makes
sense there.

## Development

No build step. Edit files directly. The site runs on cPanel with PHP — no local dev server needed unless testing locally with
`php -S localhost:8080 tools/dev-router.php`. The router replays `.htaccess`, which
`php -S` ignores; **keep the two in sync** when changing either. The public pages
are one of the things they share: `.htaccess` routes each page to `index.php` with
`E=SD_PAGE:<name>`, and the router sets `$_SERVER['SD_PAGE']` the same way, so
both go through `servePublicPage()`.

**Asset versions are automatic — do not hand-edit `?v=`.** The page HTML keeps a
`?v=0` placeholder, and `servePublicPage()` / `stampAssetVersions()` in `index.php`
replace it with each CSS/JS file's mtime as the page is served. That means a
browser always fetches a changed asset, with nothing to remember at release time.
Editing a `?v=` number by hand does nothing; leave the placeholder alone. This is
why the pages are served by PHP instead of by the web server directly — serving
`public/*.html` statically (as it was before 2.5.10) froze the numbers and was the
cause of a release whose client changes appeared not to work.

Deploy via admin Settings > Update tab. Two auto-detected modes (`deployMode()` in
`index.php`): git installs fetch + hard-reset from GitHub; zip installs (no `.git`
dir or no shell access) download the latest GitHub Release zipball and overlay it —
no git binary or credentials required, but the repo must be public and versions
must be published as GitHub Releases (tag `vX.Y.Z`, matching the `VERSION` file).
