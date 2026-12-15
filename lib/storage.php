<?php
/**
 * Where uploaded originals live: local disk (the default, and the only mode on
 * cPanel installs) or an R2/S3 bucket.
 *
 *   STORAGE=local   originals stay in site-data/uploads/ (unchanged behavior)
 *   STORAGE=r2      originals are pushed to the bucket once an upload has been
 *                   fully processed, then removed from disk. A file still on
 *                   disk is served from disk, so a half-migrated library keeps
 *                   working (the migration fallback).
 *
 * Bucket settings, in .env: R2_ACCOUNT_ID (or R2_ENDPOINT for MinIO and other
 * S3 hosts), R2_KEY, R2_SECRET, R2_BUCKET, optional R2_REGION (default "auto").
 *
 * Several installs may share one bucket: give each its own R2_PREFIX (for
 * example "studio-b") and every key it reads, writes, lists or deletes sits
 * under "studio-b/". Empty means the bucket root. Records store bare filenames,
 * so changing the prefix of an install that already has files in the bucket
 * means moving those objects too. An ownership marker stops two installs from
 * using the same prefix by mistake.
 *
 * The "areas" in the bucket each have their own folder, mirroring one under
 * site-data/: uploads (originals), thumbnails, proxies and portfolio. Every
 * function takes the stored filename plus an area (default uploads). Generators
 * still write to local disk first; storageOffload() then moves the finished file
 * to the bucket.
 *
 * Reads SITE_DATA, DATA_DIR, UPLOADS_DIR and env() from index.php.
 */

require_once __DIR__ . '/s3.php';

// Playback and download links stay valid at least this long (decision: 4 h),
// and are re-signed on a window boundary so the URL text, and so the browser
// cache, is stable within the window.
const STORAGE_URL_TTL_DEFAULT = 14400;
const STORAGE_URL_WINDOW = 3600;

function storageMode(): string {
    return strtolower(trim((string)env('STORAGE', 'local'))) === 'r2' ? 'r2' : 'local';
}

/** True when the bucket settings are all present. */
function storageConfigured(): bool {
    $endpoint = env('R2_ENDPOINT') ?: (env('R2_ACCOUNT_ID') ? 'x' : '');
    return $endpoint !== '' && env('R2_KEY') !== '' && env('R2_SECRET') !== '' && env('R2_BUCKET') !== ''
        && storagePrefix() !== null;
}

/**
 * This install's folder in the bucket: "" (the root) or "name/". Null when
 * R2_PREFIX is unusable, which leaves storage off rather than writing into
 * somewhere unintended. A prefix may not start with an area name, or one
 * install would sit inside another's files.
 */
function storagePrefix(): ?string {
    return storageNormalizePrefix((string)env('R2_PREFIX', ''));
}

function storageNormalizePrefix(string $raw): ?string {
    $raw = trim(trim($raw), '/');
    if ($raw === '') return '';
    $parts = explode('/', $raw);
    foreach ($parts as $p) {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $p)) return null;
    }
    if (in_array($parts[0], array_merge(STORAGE_AREAS, ['imports']), true)) return null;
    return $raw . '/';
}

/**
 * True when this install owns its prefix, claiming it on first use. The id
 * lives in site-data/data/, so it travels with the install when it is moved.
 * Throws if the bucket cannot be asked.
 */
function storageOwnsPrefix(?string $prefix = null): bool {
    static $owns = [];
    $prefix = $prefix ?? storagePrefix();
    if (isset($owns[$prefix])) return $owns[$prefix];
    $idFile = DATA_DIR . '/storage-id';
    $id = trim((string)@file_get_contents($idFile));
    if ($id === '') {
        // 'x' so that concurrent first uploads agree on one id.
        $fh = @fopen($idFile, 'x');
        if ($fh) { fwrite($fh, bin2hex(random_bytes(16))); fclose($fh); }
        $id = trim((string)@file_get_contents($idFile));
        if ($id === '') throw new S3Exception("Cannot write $idFile");
    }
    $c = storageClient();
    $key = $prefix . STORAGE_OWNER_MARKER;
    if (!$c->head($key)) $c->put($key, $id, 'text/plain');
    $tmp = tempnam(sys_get_temp_dir(), 'sdo');
    try {
        $c->download($key, $tmp);
        $owner = trim((string)file_get_contents($tmp));
    } finally {
        @unlink($tmp);
    }
    return $owns[$prefix] = hash_equals($owner, $id);
}

/** Remote storage is on and usable. A bad config falls back to local rather than breaking uploads. */
function storageRemote(): bool {
    return storageMode() === 'r2' && storageConfigured();
}

function storageClient(): S3Client {
    static $client = null;
    if ($client === null) {
        $endpoint = env('R2_ENDPOINT') ?: 'https://' . env('R2_ACCOUNT_ID') . '.r2.cloudflarestorage.com';
        $client = new S3Client($endpoint, env('R2_REGION', 'auto'), env('R2_KEY'), env('R2_SECRET'), env('R2_BUCKET'));
    }
    return $client;
}

// 'portfolio' holds portfolio originals, keyed by item id ("p_x.jpg"), never by
// folder path: renaming or moving a gallery in the folder tree then needs no
// change in the bucket. Their folder keeps a zero-byte placeholder of the file.
const STORAGE_AREAS = ['uploads', 'thumbnails', 'proxies', 'portfolio'];
const STORAGE_OWNER_MARKER = '.sd-owner';

function storageArea(string $area): string {
    if (!in_array($area, STORAGE_AREAS, true)) throw new InvalidArgumentException("Unknown storage area: $area");
    return $area;
}

function storageKey(string $stored, string $area = 'uploads'): string {
    return storagePrefix() . storageArea($area) . '/' . basename($stored);
}

function storageLocalPath(string $stored, string $area = 'uploads'): string {
    return SITE_DATA . '/' . storageArea($area) . '/' . basename($stored);
}

function storageUrlTtl(): int {
    $ttl = (int)env('STORAGE_URL_TTL', STORAGE_URL_TTL_DEFAULT);
    return $ttl > 0 ? $ttl : STORAGE_URL_TTL_DEFAULT;
}

/** True when the original is not on this server's disk but should be in the bucket. */
function storageIsRemoteOnly(string $stored, string $area = 'uploads'): bool {
    return storageRemote() && !is_file(storageLocalPath($stored, $area));
}

function storageMime(string $name): string {
    static $types = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        'gif' => 'image/gif', 'heic' => 'image/heic', 'tif' => 'image/tiff', 'tiff' => 'image/tiff',
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm',
        'mkv' => 'video/x-matroska', 'avi' => 'video/x-msvideo', 'mxf' => 'application/mxf',
    ];
    return $types[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
}

/**
 * Presigned GET for an original that lives in the bucket; null when storage is
 * local. $downloadName makes the browser save it under that name.
 */
function storageUrl(string $stored, ?string $downloadName = null, string $area = 'uploads', ?string $cacheControl = null): ?string {
    if (!storageRemote()) return null;
    $key = storageKey($stored, $area);
    $c = storageClient();
    if ($downloadName !== null && $downloadName !== '') {
        return $c->presignDownload($key, storageUrlTtl(), $downloadName, true);
    }
    // response-cache-control makes the bucket send that Cache-Control with the
    // bytes (it is signed, so it cannot be changed by the visitor). Without it
    // the bucket sends none and the browser re-downloads on every visit.
    $query = $cacheControl !== null && $cacheControl !== '' ? ['response-cache-control' => $cacheControl] : [];
    return $c->presignWindowed('GET', $key, storageUrlTtl(), STORAGE_URL_WINDOW, $query);
}

/** Seconds until the current signing window rolls over; how long a redirect may be cached. */
function storageWindowRemaining(): int {
    return STORAGE_URL_WINDOW - (time() % STORAGE_URL_WINDOW);
}

/**
 * Push a finished local original to the bucket and drop the local copy.
 * Call only after everything that needs the file on disk (probe, thumbnail,
 * proxy, poster frame, CRC) has run. Never throws: on any failure the local
 * file stays and keeps serving, and the failure is logged.
 */
function storageOffload(string $stored, string $area = 'uploads'): bool {
    return storageOffloadFile(storageLocalPath($stored, $area), $stored, $area, 'delete');
}

/**
 * Same, for a file at any path. $after says what becomes of the local file once
 * the upload is verified: 'delete' removes it; 'stub' empties it in place,
 * keeping its name and modification time (portfolio folders are the portfolio's
 * structure, so the entry has to stay where it is); 'keep' leaves it for the
 * caller to deal with after recording the object somewhere.
 */
function storageOffloadFile(string $path, string $stored, string $area, string $after): bool {
    if (!storageRemote()) return false;
    if (!is_file($path)) return false;
    $size = (int)filesize($path);
    if ($size === 0) return false;
    try {
        if (!storageOwnsPrefix()) {
            throw new S3Exception('Another install already uses this bucket prefix; set a different R2_PREFIX');
        }
        $c = storageClient();
        $key = storageKey($stored, $area);
        if ($size <= S3Client::putFileLimit()) {
            $c->putFile($key, $path, storageMime($stored));
        } else {
            storagePutMultipart($c, $key, $path, $size, storageMime($stored));
        }
        $head = $c->head($key);
        if (!$head || $head['size'] !== $size) {
            throw new S3Exception("Size mismatch after upload of $stored (local $size, remote " . ($head['size'] ?? 'missing') . ')');
        }
        if ($after === 'stub') storageMakeStub($path);
        elseif ($after === 'delete') @unlink($path);
        return true;
    } catch (Throwable $e) {
        error_log('storageOffload(' . $stored . ') failed, keeping local copy: ' . $e->getMessage());
        return false;
    }
}

/** Empty a file in place, keeping its name, mode and modification time. */
function storageMakeStub(string $path): void {
    $mtime = (int)@filemtime($path);
    $fh = @fopen($path, 'wb');
    if ($fh) fclose($fh);
    if ($mtime) @touch($path, $mtime);
}

/** Server-side multipart for files past the single-PUT ceiling, 64 MiB parts. */
function storagePutMultipart(S3Client $c, string $key, string $path, int $size, string $type): void {
    $partSize = 64 * 1024 * 1024;
    $id = $c->createMultipart($key, $type);
    $fh = fopen($path, 'rb');
    if (!$fh) { $c->abortMultipart($key, $id); throw new S3Exception("Cannot read $path"); }
    try {
        $etags = [];
        for ($n = 1, $offset = 0; $offset < $size; $n++, $offset += $partSize) {
            $len = min($partSize, $size - $offset);
            // Each part is read through a bounded window of the file and PUT
            // with a presigned URL, so no part is buffered in PHP memory.
            $etags[$n] = storagePutPart($c->presignPart($key, $id, $n, 3600), $fh, $offset, $len);
        }
        $c->completeMultipart($key, $id, $etags);
    } catch (Throwable $e) {
        try { $c->abortMultipart($key, $id); } catch (Throwable $ignored) {}
        throw $e;
    } finally {
        fclose($fh);
    }
}

function storagePutPart(string $url, $fh, int $offset, int $len): string {
    fseek($fh, $offset);
    $etag = '';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_UPLOAD => true,
        CURLOPT_CUSTOMREQUEST => 'PUT',
        // Hand curl a read callback that stops after $len bytes of the shared handle.
        CURLOPT_INFILESIZE => $len,
        CURLOPT_READFUNCTION => function ($ch, $in, $max) use ($fh, &$len) {
            $take = min($max, $len);
            if ($take <= 0) return '';
            $data = fread($fh, $take);
            $len -= strlen($data);
            return $data === false ? '' : $data;
        },
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$etag) {
            if (stripos($line, 'etag:') === 0) $etag = trim(substr($line, 5), " \t\r\n\"");
            return strlen($line);
        },
        CURLOPT_TIMEOUT => 0,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    if (PHP_VERSION_ID < 80000) curl_close($ch);
    if ($status < 200 || $status >= 300 || $etag === '') {
        throw new S3Exception('Part upload failed: ' . ($err ?: "HTTP $status"), $status);
    }
    return $etag;
}

/** True if an original with this stored name already exists in the bucket. Never throws (a failed check counts as "not there"). */
function storageObjectExists(string $stored, string $area = 'uploads'): bool {
    if (!storageRemote()) return false;
    try { return (bool)storageClient()->exists(storageKey($stored, $area)); }
    catch (Throwable $e) { error_log('storageObjectExists(' . $stored . ') failed: ' . $e->getMessage()); return false; }
}

/** Remove a stored file everywhere it might be. Never throws. */
function storageDelete(string $stored, string $area = 'uploads'): void {
    $path = storageLocalPath($stored, $area);
    if (is_file($path)) @unlink($path);
    if (storageRemote()) {
        try { storageClient()->delete(storageKey($stored, $area)); }
        catch (Throwable $e) { error_log('storageDelete(' . $stored . ') failed: ' . $e->getMessage()); }
    }
}

/**
 * Size and mtime of an original, wherever it lives; null if it exists nowhere.
 * $knownSize is the size recorded on the gallery item, which spares a network
 * round trip per file when a delivery plan walks hundreds of items.
 */
function storageStat(string $stored, ?int $knownSize = null, string $area = 'uploads'): ?array {
    $path = storageLocalPath($stored, $area);
    if (is_file($path)) return ['size' => (int)filesize($path), 'mtime' => (int)@filemtime($path) ?: time(), 'remote' => false];
    if (!storageRemote()) return null;
    if ($knownSize !== null && $knownSize > 0) {
        $m = preg_match('/^(\d{9,})-/', basename($stored), $mm) ? (int)$mm[1] : time();
        return ['size' => $knownSize, 'mtime' => $m, 'remote' => true];
    }
    try {
        $h = storageClient()->head(storageKey($stored, $area));
    } catch (Throwable $e) {
        error_log('storageStat(' . $stored . ') failed: ' . $e->getMessage());
        return null;
    }
    return $h ? ['size' => $h['size'], 'mtime' => $h['modified'] ?: time(), 'remote' => true] : null;
}

/**
 * CRC32 of an original, from the cache written at upload time. For a bucket
 * object that is not cached yet it is hashed once by streaming the object,
 * then cached like any other. Needs crcCacheLookup/Store from index.php.
 */
function storageCrc32(string $stored, int $size, string $area = 'uploads'): ?int {
    $hit = crcCacheLookup($stored, $size);
    if ($hit !== null) return $hit;
    $path = storageLocalPath($stored, $area);
    if (is_file($path)) return fileCrc32($path);
    if (!storageRemote()) return null;

    $url = storageClient()->presign('GET', storageKey($stored, $area), 3600);
    $fh = @fopen($url, 'rb');
    if (!$fh) return null;
    $ctx = hash_init('crc32b');
    while (!feof($fh)) {
        $buf = fread($fh, 1 << 20);
        if ($buf === false) { fclose($fh); return null; }
        hash_update($ctx, $buf);
    }
    fclose($fh);
    $crc = (int)hexdec(hash_final($ctx));
    crcCacheStore($stored, $crc, $size);
    return $crc;
}

/**
 * Copy an original's bytes to $out (a stream) from the bucket, with curl
 * writing straight into the stream so no PHP loop touches the body.
 */
function storageStreamTo(string $stored, $out, int $size, string $area = 'uploads'): int {
    $url = storageClient()->presign('GET', storageKey($stored, $area), 3600);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_FILE => $out, CURLOPT_FAILONERROR => true, CURLOPT_TIMEOUT => 0, CURLOPT_CONNECTTIMEOUT => 10]);
    $ok = curl_exec($ch);
    $got = (int)curl_getinfo($ch, CURLINFO_SIZE_DOWNLOAD);
    if (PHP_VERSION_ID < 80000) curl_close($ch);
    return $ok ? $got : 0;
}

/**
 * Send the browser to a signed bucket URL and exit, when this original lives
 * in the bucket. Returns (does nothing) when it is on local disk or storage is
 * local, so a caller can place it ahead of its normal local-file path.
 */
function storageRedirectIfRemote(string $stored, ?string $downloadName = null, string $area = 'uploads'): void {
    if (!storageIsRemoteOnly($stored, $area)) return;
    $url = storageUrl($stored, $downloadName, $area);
    if ($url === null) return;
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: ' . $url, true, 302);
    exit;
}

/**
 * Is this file there? On disk, or (with remote storage) trusted to be in the
 * bucket. Gallery and portfolio records only name a thumbnail or proxy once it
 * was generated, so listing pages use this instead of a bucket round trip per
 * item. Use storageStat() when the answer must be certain.
 */
function storageHas(string $stored, string $area = 'uploads'): bool {
    if ($stored === '') return false;
    return is_file(storageLocalPath($stored, $area)) || storageRemote();
}

/**
 * A readable local path for a stored file, for the few jobs that need real
 * bytes on disk (stamping a watermark, re-encoding). A file already on disk is
 * returned as is; one in the bucket is downloaded to a temp file.
 * Returns [path, isTemp]; the caller deletes the path when isTemp is true.
 * Null when the file exists nowhere.
 */
function storageLocalCopy(string $stored, string $area = 'uploads'): ?array {
    $path = storageLocalPath($stored, $area);
    if (is_file($path)) return [$path, false];
    if (!storageRemote()) return null;
    $tmp = tempnam(sys_get_temp_dir(), 'sdl');
    try {
        storageClient()->download(storageKey($stored, $area), $tmp);
    } catch (Throwable $e) {
        @unlink($tmp);
        return null;
    }
    return [$tmp, true];
}

/**
 * Push every thumbnail/proxy of an item that is still on disk. Generators
 * write locally; this is the one call that follows them.
 */
function storageOffloadDerivatives(?string $thumb, ?string $proxy): void {
    if ($thumb) storageOffload($thumb, 'thumbnails');
    if ($proxy) storageOffload($proxy, 'proxies');
}

// ---------------------------------------------------------------------------
// Import inbox. The FTP/SFTP server is a separate, upload-only machine that
// writes into imports/<folder>/ in the bucket; a gallery's "FTP folder" is that
// prefix. The app lists it, imports what has settled, then removes the object.
// ---------------------------------------------------------------------------

function storageInboxKey(string $folder, string $name = ''): string {
    return storagePrefix() . 'imports/' . $folder . '/' . $name;
}

/** Make the folder exist for S3-backed file servers that show prefixes as directories. */
function storageInboxEnsure(string $folder): void {
    storageClient()->put(storageInboxKey($folder), '', 'application/x-directory');
}

/**
 * Files waiting directly inside a folder: name => ['size' => int, 'age' => seconds].
 * Dot files, the folder marker and subfolders (such as _failed/) are skipped.
 */
function storageInboxList(string $folder): array {
    $prefix = storageInboxKey($folder);
    $out = [];
    foreach (storageClient()->listObjects($prefix) as $o) {
        $name = substr($o['key'], strlen($prefix));
        if ($name === '' || strpos($name, '/') !== false || $name[0] === '.') continue;
        $out[$name] = ['size' => $o['size'], 'age' => max(0, time() - $o['modified'])];
    }
    return $out;
}

/** Move a file the importer could not use into _failed/ so it is not retried. */
function storageInboxPark(string $folder, string $name): void {
    try {
        $c = storageClient();
        $c->copy(storageInboxKey($folder, $name), storageInboxKey($folder, '_failed/' . $name));
        $c->delete(storageInboxKey($folder, $name));
    } catch (Throwable $e) {
        error_log('storageInboxPark(' . $folder . '/' . $name . ') failed: ' . $e->getMessage());
    }
}

/**
 * The bucket already holds this file under its final key (copied server-side),
 * so once the local copy is confirmed identical in size it can simply go.
 */
function storageAdoptRemote(string $stored, string $area = 'uploads'): bool {
    $path = storageLocalPath($stored, $area);
    if (!is_file($path)) return false;
    try {
        $head = storageClient()->head(storageKey($stored, $area));
    } catch (Throwable $e) {
        return false;
    }
    if (!$head || $head['size'] !== (int)filesize($path)) return false;
    @unlink($path);
    return true;
}
