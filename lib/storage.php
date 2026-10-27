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
 * Reads UPLOADS_DIR and env() from index.php. Everything here keys off the
 * stored filename, which is what the gallery records already carry.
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
    return $endpoint !== '' && env('R2_KEY') !== '' && env('R2_SECRET') !== '' && env('R2_BUCKET') !== '';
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

function storageKey(string $stored): string {
    return 'uploads/' . basename($stored);
}

function storageLocalPath(string $stored): string {
    return UPLOADS_DIR . '/' . basename($stored);
}

function storageUrlTtl(): int {
    $ttl = (int)env('STORAGE_URL_TTL', STORAGE_URL_TTL_DEFAULT);
    return $ttl > 0 ? $ttl : STORAGE_URL_TTL_DEFAULT;
}

/** True when the original is not on this server's disk but should be in the bucket. */
function storageIsRemoteOnly(string $stored): bool {
    return storageRemote() && !is_file(storageLocalPath($stored));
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
function storageUrl(string $stored, ?string $downloadName = null): ?string {
    if (!storageRemote()) return null;
    $key = storageKey($stored);
    $c = storageClient();
    if ($downloadName !== null && $downloadName !== '') {
        return $c->presignDownload($key, storageUrlTtl(), $downloadName, true);
    }
    return $c->presignWindowed('GET', $key, storageUrlTtl(), STORAGE_URL_WINDOW);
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
function storageOffload(string $stored): bool {
    if (!storageRemote()) return false;
    $path = storageLocalPath($stored);
    if (!is_file($path)) return false;
    $size = (int)filesize($path);
    try {
        $c = storageClient();
        $key = storageKey($stored);
        if ($size <= S3Client::putFileLimit()) {
            $c->putFile($key, $path, storageMime($stored));
        } else {
            storagePutMultipart($c, $key, $path, $size, storageMime($stored));
        }
        $head = $c->head($key);
        if (!$head || $head['size'] !== $size) {
            throw new S3Exception("Size mismatch after upload of $stored (local $size, remote " . ($head['size'] ?? 'missing') . ')');
        }
        @unlink($path);
        return true;
    } catch (Throwable $e) {
        error_log('storageOffload(' . $stored . ') failed, keeping local copy: ' . $e->getMessage());
        return false;
    }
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

/** Remove an original everywhere it might be. Never throws. */
function storageDelete(string $stored): void {
    $path = storageLocalPath($stored);
    if (is_file($path)) @unlink($path);
    if (storageRemote()) {
        try { storageClient()->delete(storageKey($stored)); }
        catch (Throwable $e) { error_log('storageDelete(' . $stored . ') failed: ' . $e->getMessage()); }
    }
}

/**
 * Size and mtime of an original, wherever it lives; null if it exists nowhere.
 * $knownSize is the size recorded on the gallery item, which spares a network
 * round trip per file when a delivery plan walks hundreds of items.
 */
function storageStat(string $stored, ?int $knownSize = null): ?array {
    $path = storageLocalPath($stored);
    if (is_file($path)) return ['size' => (int)filesize($path), 'mtime' => (int)@filemtime($path) ?: time(), 'remote' => false];
    if (!storageRemote()) return null;
    if ($knownSize !== null && $knownSize > 0) {
        $m = preg_match('/^(\d{9,})-/', basename($stored), $mm) ? (int)$mm[1] : time();
        return ['size' => $knownSize, 'mtime' => $m, 'remote' => true];
    }
    try {
        $h = storageClient()->head(storageKey($stored));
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
function storageCrc32(string $stored, int $size): ?int {
    $hit = crcCacheLookup($stored, $size);
    if ($hit !== null) return $hit;
    $path = storageLocalPath($stored);
    if (is_file($path)) return fileCrc32($path);
    if (!storageRemote()) return null;

    $url = storageClient()->presign('GET', storageKey($stored), 3600);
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
function storageStreamTo(string $stored, $out, int $size): int {
    $url = storageClient()->presign('GET', storageKey($stored), 3600);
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
function storageRedirectIfRemote(string $stored, ?string $downloadName = null): void {
    if (!storageIsRemoteOnly($stored)) return;
    $url = storageUrl($stored, $downloadName);
    if ($url === null) return;
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: ' . $url, true, 302);
    exit;
}
