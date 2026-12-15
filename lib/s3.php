<?php
/**
 * Minimal S3-compatible client (AWS Signature V4) for Cloudflare R2.
 *
 * Pure PHP + curl, no Composer: the zip updater overlays the repo and never
 * installs a vendor/ directory, so an SDK dependency would not survive it.
 * Self-contained on purpose (no globals from index.php) so
 * tools/s3-selftest.php can exercise it alone. Defines classes only; loading
 * it directly over HTTP does nothing.
 *
 * Two kinds of signing:
 *   - presign*(): query-string signatures handed to a browser (GET playback,
 *     part uploads). Local HMAC only, no network.
 *   - the request methods: header signatures for server-side calls.
 */

class S3Exception extends RuntimeException {
    public $status;
    public $s3Code;
    public function __construct($message, $status = 0, $s3Code = '') {
        parent::__construct($message, $status);
        $this->status = $status;
        $this->s3Code = $s3Code;
    }
}

class S3Client {
    const MAX_PRESIGN_SECONDS = 604800; // SigV4 ceiling: 7 days

    private $endpoint;   // scheme://host[:port], no trailing slash
    private $host;       // host[:port], exactly as sent in the Host header
    private $region;
    private $key;
    private $secret;
    private $bucket;
    private $pathStyle;

    /**
     * @param string $endpoint  e.g. https://<account>.r2.cloudflarestorage.com
     * @param string $region    'auto' for R2
     * @param bool   $pathStyle R2 and MinIO use path style (/bucket/key);
     *                          false puts the bucket in the hostname.
     */
    public function __construct($endpoint, $region, $key, $secret, $bucket, $pathStyle = true) {
        $parts = parse_url(rtrim($endpoint, '/'));
        if (empty($parts['scheme']) || empty($parts['host'])) {
            throw new InvalidArgumentException('S3 endpoint must be a full URL');
        }
        $this->pathStyle = (bool)$pathStyle;
        $hostPort = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $this->host = $this->pathStyle ? $hostPort : $bucket . '.' . $hostPort;
        $this->endpoint = $parts['scheme'] . '://' . $this->host;
        $this->region = $region;
        $this->key = $key;
        $this->secret = $secret;
        $this->bucket = $bucket;
    }

    // ------------------------------------------------------------------
    // Presigned URLs
    // ------------------------------------------------------------------

    /**
     * Presigned URL valid for $ttl seconds from $now.
     * $query carries extra signed parameters, e.g. partNumber/uploadId for a
     * multipart part, or response-content-disposition for a download name.
     */
    public function presign($method, $objectKey, $ttl, array $query = [], $now = null) {
        $ttl = max(1, min((int)$ttl, self::MAX_PRESIGN_SECONDS));
        $now = $now === null ? time() : (int)$now;
        $amzDate = gmdate('Ymd\THis\Z', $now);
        $day = substr($amzDate, 0, 8);
        $scope = "$day/{$this->region}/s3/aws4_request";

        $query['X-Amz-Algorithm'] = 'AWS4-HMAC-SHA256';
        $query['X-Amz-Credential'] = $this->key . '/' . $scope;
        $query['X-Amz-Date'] = $amzDate;
        $query['X-Amz-Expires'] = (string)$ttl;
        $query['X-Amz-SignedHeaders'] = 'host';

        $path = $this->canonicalPath($objectKey);
        $canonicalQuery = $this->canonicalQuery($query);
        $canonical = implode("\n", [
            strtoupper($method), $path, $canonicalQuery,
            'host:' . $this->host . "\n", 'host', 'UNSIGNED-PAYLOAD',
        ]);
        $signature = $this->signature($canonical, $amzDate, $scope, $day);
        return $this->endpoint . $path . '?' . $canonicalQuery . '&X-Amz-Signature=' . $signature;
    }

    /**
     * Presigned URL whose text is identical for every call inside the same
     * window, so browsers can cache what it points at. The signing time is
     * snapped down to the window start and the expiry extended by one window,
     * which guarantees at least $minTtl seconds of validity remain.
     */
    public function presignWindowed($method, $objectKey, $minTtl, $window = 3600, array $query = [], $now = null) {
        $now = $now === null ? time() : (int)$now;
        $window = max(1, (int)$window);
        $start = $now - ($now % $window);
        $ttl = min((int)$minTtl + $window, self::MAX_PRESIGN_SECONDS);
        return $this->presign($method, $objectKey, $ttl, $query, $start);
    }

    /** Presigned GET that makes the browser save the file under $filename. */
    public function presignDownload($objectKey, $ttl, $filename, $windowed = false) {
        $query = ['response-content-disposition' => self::contentDisposition($filename)];
        return $windowed
            ? $this->presignWindowed('GET', $objectKey, $ttl, 3600, $query)
            : $this->presign('GET', $objectKey, $ttl, $query);
    }

    public function presignPart($objectKey, $uploadId, $partNumber, $ttl) {
        return $this->presign('PUT', $objectKey, $ttl, ['partNumber' => (string)(int)$partNumber, 'uploadId' => $uploadId]);
    }

    /** attachment; filename="ascii"; filename*=UTF-8''pct-encoded (RFC 6266) */
    public static function contentDisposition($filename) {
        $filename = str_replace(["\r", "\n", "\0"], '', basename((string)$filename));
        $ascii = preg_replace('/[^\x20-\x7e]|["\\\\%]/', '_', $filename);
        return 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
    }

    // ------------------------------------------------------------------
    // Server-side operations
    // ------------------------------------------------------------------

    /** @return array|null  ['size'=>int,'etag'=>string,'type'=>string,'modified'=>int] or null if absent */
    public function head($objectKey) {
        $r = $this->request('HEAD', $objectKey, [], [], null, null, [404]);
        if ($r['status'] === 404) return null;
        return [
            'size' => (int)($r['headers']['content-length'] ?? 0),
            'etag' => trim($r['headers']['etag'] ?? '', '"'),
            'type' => $r['headers']['content-type'] ?? '',
            'modified' => strtotime($r['headers']['last-modified'] ?? '') ?: 0,
        ];
    }

    public function exists($objectKey) {
        return $this->head($objectKey) !== null;
    }

    /** Upload a string. Fine up to a few hundred MB; use putFile for anything large. */
    public function put($objectKey, $body, $contentType = 'application/octet-stream') {
        $this->request('PUT', $objectKey, [], ['content-type' => $contentType], (string)$body);
    }

    /**
     * Stream a local file as one PUT. Single PUT is capped by the provider
     * (R2: about 5 GiB), so callers switch to multipart above putFileLimit().
     */
    public function putFile($objectKey, $path, $contentType = 'application/octet-stream') {
        $size = filesize($path);
        $fh = fopen($path, 'rb');
        if (!$fh || $size === false) throw new S3Exception("Cannot read $path");
        try {
            $this->request('PUT', $objectKey, [], ['content-type' => $contentType], null, [$fh, $size]);
        } finally {
            fclose($fh);
        }
    }

    public static function putFileLimit() {
        return 4 * 1024 * 1024 * 1024; // stay clear of the 5 GiB single-PUT ceiling
    }

    public function delete($objectKey) {
        $this->request('DELETE', $objectKey, [], [], null, null, [404]);
    }

    /** Server-side copy within the bucket. */
    public function copy($fromKey, $toKey) {
        $source = '/' . rawurlencode($this->bucket) . '/' . $this->encodeKey($fromKey);
        $this->request('PUT', $toKey, [], ['x-amz-copy-source' => $source]);
    }

    /** Largest object a single CopyObject can move; bigger ones need copyLarge(). */
    public static function copyLimit() {
        return 4 * 1024 * 1024 * 1024;
    }

    /**
     * Server-side copy of any size: one CopyObject up to copyLimit(), otherwise a
     * multipart copy in $partSize pieces (UploadPartCopy). The bytes never leave
     * the provider.
     */
    public function copyLarge($fromKey, $toKey, $size, $partSize = 512 * 1024 * 1024, $forceMultipart = false, $contentType = 'application/octet-stream') {
        if (!$forceMultipart && $size <= self::copyLimit()) { $this->copy($fromKey, $toKey); return; }
        $source = '/' . rawurlencode($this->bucket) . '/' . $this->encodeKey($fromKey);
        $id = $this->createMultipart($toKey, $contentType);
        try {
            $parts = [];
            for ($n = 1, $offset = 0; $offset < $size; $n++, $offset += $partSize) {
                $end = min($offset + $partSize, $size) - 1;
                $r = $this->request('PUT', $toKey, ['partNumber' => (string)$n, 'uploadId' => $id], [
                    'x-amz-copy-source' => $source,
                    'x-amz-copy-source-range' => "bytes=$offset-$end",
                ]);
                $parts[$n] = trim((string)$this->xml($r['body'])->ETag, '"');
            }
            $this->completeMultipart($toKey, $id, $parts);
        } catch (Throwable $e) {
            try { $this->abortMultipart($toKey, $id); } catch (Throwable $ignored) {}
            throw $e;
        }
    }

    /**
     * Read a byte range into memory. Used to derive metadata (MP4 header,
     * EXIF) from an object without downloading all of it.
     */
    public function getRange($objectKey, $start, $length) {
        $end = $start + $length - 1;
        $r = $this->request('GET', $objectKey, [], ['range' => "bytes=$start-$end"]);
        return $r['body'];
    }

    /** Download an object to a local file (streamed, not buffered). */
    public function download($objectKey, $destPath) {
        $fh = fopen($destPath, 'wb');
        if (!$fh) throw new S3Exception("Cannot write $destPath");
        try {
            $this->request('GET', $objectKey, [], [], null, null, [], $fh);
        } finally {
            fclose($fh);
        }
    }

    /** @return array[] each ['key'=>string,'size'=>int,'etag'=>string,'modified'=>int] (follows pagination) */
    public function listObjects($prefix = '', $max = 100000) {
        $out = [];
        $token = null;
        do {
            $q = ['list-type' => '2', 'prefix' => $prefix];
            if ($token !== null) $q['continuation-token'] = $token;
            $xml = $this->xml($this->request('GET', '', $q)['body']);
            foreach ($xml->Contents ?? [] as $c) {
                $out[] = ['key' => (string)$c->Key, 'size' => (int)$c->Size, 'etag' => trim((string)$c->ETag, '"'), 'modified' => strtotime((string)$c->LastModified) ?: 0];
                if (count($out) >= $max) return $out;
            }
            $token = ((string)$xml->IsTruncated === 'true') ? (string)$xml->NextContinuationToken : null;
        } while ($token !== null);
        return $out;
    }

    // Multipart: the server creates and completes, the browser only PUTs parts.
    // That keeps CORS to GET/PUT/HEAD; no POST needed from the page.

    public function createMultipart($objectKey, $contentType = 'application/octet-stream') {
        $r = $this->request('POST', $objectKey, ['uploads' => ''], ['content-type' => $contentType]);
        $id = (string)$this->xml($r['body'])->UploadId;
        if ($id === '') throw new S3Exception('Multipart create returned no UploadId');
        return $id;
    }

    /** @param array $parts partNumber => etag */
    public function completeMultipart($objectKey, $uploadId, array $parts) {
        ksort($parts);
        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as $n => $etag) {
            $xml .= '<Part><PartNumber>' . (int)$n . '</PartNumber><ETag>"' . htmlspecialchars(trim($etag, '"'), ENT_XML1) . '"</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $r = $this->request('POST', $objectKey, ['uploadId' => $uploadId], ['content-type' => 'application/xml'], $xml);
        // S3 can answer 200 with an <Error> body when completion fails late.
        if (stripos($r['body'], '<Error>') !== false) {
            $e = $this->xml($r['body']);
            throw new S3Exception('Multipart complete failed: ' . (string)$e->Message, 200, (string)$e->Code);
        }
    }

    public function abortMultipart($objectKey, $uploadId) {
        $this->request('DELETE', $objectKey, ['uploadId' => $uploadId], [], null, null, [404]);
    }

    /** @return array partNumber => ['etag'=>string,'size'=>int] for an in-flight upload */
    public function listParts($objectKey, $uploadId) {
        $out = [];
        $marker = null;
        do {
            $q = ['uploadId' => $uploadId];
            if ($marker !== null) $q['part-number-marker'] = (string)$marker;
            $xml = $this->xml($this->request('GET', $objectKey, $q)['body']);
            foreach ($xml->Part ?? [] as $p) {
                $out[(int)$p->PartNumber] = ['etag' => trim((string)$p->ETag, '"'), 'size' => (int)$p->Size];
            }
            $marker = ((string)$xml->IsTruncated === 'true') ? (int)$xml->NextPartNumberMarker : null;
        } while ($marker !== null);
        return $out;
    }

    // ------------------------------------------------------------------
    // Signing internals
    // ------------------------------------------------------------------

    /**
     * One signed HTTP call.
     * @param array|null $file [resource, size] to stream as the body
     * @param int[]      $okStatuses extra statuses to return instead of throwing
     * @param resource|null $sink  write the response body here instead of buffering
     */
    private function request($method, $objectKey, array $query = [], array $headers = [], $body = null, $file = null, array $okStatuses = [], $sink = null) {
        $now = time();
        $amzDate = gmdate('Ymd\THis\Z', $now);
        $day = substr($amzDate, 0, 8);
        $scope = "$day/{$this->region}/s3/aws4_request";

        $path = $objectKey === '' ? $this->canonicalPath('') : $this->canonicalPath($objectKey);
        $signed = array_change_key_case($headers, CASE_LOWER);
        $signed['host'] = $this->host;
        $signed['x-amz-content-sha256'] = 'UNSIGNED-PAYLOAD';
        $signed['x-amz-date'] = $amzDate;
        ksort($signed);

        $canonicalHeaders = '';
        foreach ($signed as $k => $v) $canonicalHeaders .= $k . ':' . trim(preg_replace('/\s+/', ' ', $v)) . "\n";
        $signedList = implode(';', array_keys($signed));
        $canonicalQuery = $this->canonicalQuery($query);
        $canonical = implode("\n", [strtoupper($method), $path, $canonicalQuery, $canonicalHeaders, $signedList, 'UNSIGNED-PAYLOAD']);
        $signature = $this->signature($canonical, $amzDate, $scope, $day);

        $auth = "AWS4-HMAC-SHA256 Credential={$this->key}/$scope, SignedHeaders=$signedList, Signature=$signature";
        $send = ['Authorization: ' . $auth];
        foreach ($signed as $k => $v) if ($k !== 'host') $send[] = "$k: $v";

        $url = $this->endpoint . $path . ($canonicalQuery !== '' ? '?' . $canonicalQuery : '');
        $ch = curl_init($url);
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $send,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
                $p = strpos($line, ':');
                if ($p > 0) $respHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                return strlen($line);
            },
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $file ? 0 : 120,
        ]);
        if (strtoupper($method) === 'HEAD') curl_setopt($ch, CURLOPT_NOBODY, true);
        if ($file) {
            curl_setopt_array($ch, [CURLOPT_UPLOAD => true, CURLOPT_INFILE => $file[0], CURLOPT_INFILESIZE => $file[1]]);
        } elseif ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        } elseif (in_array(strtoupper($method), ['POST', 'PUT'], true)) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, '');
        }
        if ($sink) {
            curl_setopt($ch, CURLOPT_FILE, $sink);
        } else {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        }

        $resp = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        if (PHP_VERSION_ID < 80000) curl_close($ch); // no-op since 8.0, deprecated in 8.5
        if ($resp === false && $err !== '') throw new S3Exception("S3 request failed: $err");

        $text = is_string($resp) ? $resp : '';
        if ($status >= 200 && $status < 300 || in_array($status, $okStatuses, true)) {
            return ['status' => $status, 'headers' => $respHeaders, 'body' => $text];
        }
        $code = '';
        $msg = "HTTP $status";
        if ($text !== '' && strpos($text, '<Error') !== false) {
            $x = @simplexml_load_string($text);
            if ($x) { $code = (string)$x->Code; $msg = $code . ': ' . (string)$x->Message; }
        }
        throw new S3Exception("S3 $method failed: $msg", $status, $code);
    }

    private function signature($canonicalRequest, $amzDate, $scope, $day) {
        $toSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);
        $k = hash_hmac('sha256', $day, 'AWS4' . $this->secret, true);
        $k = hash_hmac('sha256', $this->region, $k, true);
        $k = hash_hmac('sha256', 's3', $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        return hash_hmac('sha256', $toSign, $k);
    }

    /** Path-style: /bucket/key. Virtual-host: /key. Each segment RFC 3986 encoded, slashes kept. */
    private function canonicalPath($objectKey) {
        $key = $this->encodeKey($objectKey);
        if ($this->pathStyle) {
            return '/' . rawurlencode($this->bucket) . ($key !== '' ? '/' . $key : '');
        }
        return '/' . $key;
    }

    private function encodeKey($objectKey) {
        return implode('/', array_map('rawurlencode', explode('/', ltrim((string)$objectKey, '/'))));
    }

    private function canonicalQuery(array $query) {
        $pairs = [];
        foreach ($query as $k => $v) $pairs[rawurlencode($k)] = rawurlencode((string)$v);
        ksort($pairs, SORT_STRING);
        $out = [];
        foreach ($pairs as $k => $v) $out[] = $k . '=' . $v;
        return implode('&', $out);
    }

    private function xml($body) {
        $x = @simplexml_load_string($body);
        if (!$x) throw new S3Exception('Unreadable S3 response');
        return $x;
    }
}
