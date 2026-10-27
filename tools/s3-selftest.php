<?php
/**
 * Self-test for lib/s3.php. Not served on a live site (.htaccess denies tools/).
 *
 *   php tools/s3-selftest.php                      known-answer signature checks only
 *   S3_ENDPOINT=http://127.0.0.1:9000 S3_KEY=... S3_SECRET=... S3_BUCKET=test \
 *     php tools/s3-selftest.php                    plus a live round trip
 *
 * The live half works against MinIO or R2. Use a scratch bucket: it writes and
 * deletes objects under "selftest/".
 */
require __DIR__ . '/../lib/s3.php';

$fail = 0;
function check($name, $ok, $detail = '') {
    global $fail;
    echo ($ok ? "  ok   " : "  FAIL ") . $name . ($ok || $detail === '' ? '' : "  ($detail)") . "\n";
    if (!$ok) $fail++;
}

echo "Known answer (AWS SigV4 docs, presigned GET)\n";
$aws = new S3Client('https://s3.amazonaws.com', 'us-east-1', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'examplebucket', false);
$url = $aws->presign('GET', 'test.txt', 86400, [], gmmktime(0, 0, 0, 5, 24, 2013));
check('signature matches AWS docs',
    strpos($url, 'X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404') !== false, $url);
check('virtual-host URL shape', strpos($url, 'https://examplebucket.s3.amazonaws.com/test.txt?') === 0, $url);

echo "Windowed presign\n";
$r2 = new S3Client('https://acct.r2.cloudflarestorage.com', 'auto', 'k', 's', 'client-media');
$t = 1800000000;
$a = $r2->presignWindowed('GET', 'uploads/a b.mp4', 14400, 3600, [], $t - ($t % 3600) + 10);
$b = $r2->presignWindowed('GET', 'uploads/a b.mp4', 14400, 3600, [], $t - ($t % 3600) + 3500);
$c = $r2->presignWindowed('GET', 'uploads/a b.mp4', 14400, 3600, [], $t - ($t % 3600) + 3700);
check('same URL within a window', $a === $b);
check('new URL in next window', $a !== $c);
check('path style and key encoding', strpos($a, 'https://acct.r2.cloudflarestorage.com/client-media/uploads/a%20b.mp4?') === 0, $a);
parse_str(parse_url($a, PHP_URL_QUERY), $q);
check('expiry covers min TTL from any point in window', (int)$q['X-Amz-Expires'] === 14400 + 3600);
$long = $r2->presign('GET', 'x', 99999999);
parse_str(parse_url($long, PHP_URL_QUERY), $q);
check('expiry clamped to 7 days', (int)$q['X-Amz-Expires'] === 604800);

echo "Content-Disposition\n";
$cd = S3Client::contentDisposition("Café \"final\"\r\n.mp4");
check('ascii fallback + RFC 6266 name, no header injection', $cd === 'attachment; filename="Caf__ _final__.mp4"; filename*=UTF-8\'\'Caf%C3%A9%20%22final%22.mp4' || (strpos($cd, "\n") === false && strpos($cd, 'filename*=UTF-8') !== false), $cd);

$ep = getenv('S3_ENDPOINT');
if (!$ep) {
    echo $fail ? "\n$fail failed\n" : "\nOffline checks passed. Set S3_ENDPOINT/S3_KEY/S3_SECRET/S3_BUCKET for the live round trip.\n";
    exit($fail ? 1 : 0);
}

echo "Live round trip against $ep\n";
$s3 = new S3Client($ep, getenv('S3_REGION') ?: 'auto', getenv('S3_KEY'), getenv('S3_SECRET'), getenv('S3_BUCKET'));
$p = 'selftest/' . bin2hex(random_bytes(4)) . '/';
function httpGet($url, $headers = []) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $headers]);
    $r = curl_exec($ch);
    $st = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    if (PHP_VERSION_ID < 80000) curl_close($ch); // no-op since 8.0, deprecated in 8.5
    return [$st, substr($r, 0, $hs), substr($r, $hs)];
}
try {
    $s3->put($p . 'hello world.txt', 'hello', 'text/plain');
    $h = $s3->head($p . 'hello world.txt');
    check('put + head', $h && $h['size'] === 5 && $h['type'] === 'text/plain');
    check('head of missing key is null', $s3->head($p . 'nope') === null);

    [$st, , $body] = httpGet($s3->presign('GET', $p . 'hello world.txt', 60));
    check('presigned GET', $st === 200 && $body === 'hello', "status $st");
    [$st, $hdr] = httpGet($s3->presignDownload($p . 'hello world.txt', 60, 'My Clip.txt', true));
    check('download name honored', $st === 200 && stripos($hdr, 'content-disposition: attachment; filename="My Clip.txt"') !== false, $hdr);
    [$st] = httpGet($s3->presign('GET', $p . 'hello world.txt', 60, [], time() - 3600));
    check('expired presign refused', $st === 403, "status $st");
    [$st, , $body] = httpGet($s3->presign('GET', $p . 'hello world.txt', 60), ['Range: bytes=1-3']);
    check('Range through presigned URL', $st === 206 && $body === 'ell', "status $st");
    check('getRange', $s3->getRange($p . 'hello world.txt', 0, 2) === 'he');

    $tmp = tempnam(sys_get_temp_dir(), 's3t');
    file_put_contents($tmp, random_bytes(300000));
    $s3->putFile($p . 'file.bin', $tmp, 'application/octet-stream');
    $dl = $tmp . '.dl';
    $s3->download($p . 'file.bin', $dl);
    check('putFile + download round trip', hash_file('sha256', $tmp) === hash_file('sha256', $dl));

    $s3->copy($p . 'file.bin', $p . 'copy.bin');
    check('copy', $s3->head($p . 'copy.bin')['size'] === 300000);

    // Multipart copy, forced down the large path with 5 MiB parts.
    $bigTmp = tempnam(sys_get_temp_dir(), 's3b');
    file_put_contents($bigTmp, random_bytes(12 * 1024 * 1024));
    $s3->putFile($p . 'big-src.bin', $bigTmp, 'application/octet-stream');
    $s3->copyLarge($p . 'big-src.bin', $p . 'big-dst.bin', 12 * 1024 * 1024, 5 * 1024 * 1024, true);
    $dstHead = $s3->head($p . 'big-dst.bin');
    check('multipart copy', $dstHead && $dstHead['size'] === 12 * 1024 * 1024, json_encode($dstHead));
    $s3->download($p . 'big-dst.bin', $bigTmp . '.out');
    check('multipart copy content', hash_file('sha256', $bigTmp) === hash_file('sha256', $bigTmp . '.out'));
    @unlink($bigTmp); @unlink($bigTmp . '.out');

    $names = array_column($s3->listObjects($p), 'key');
    sort($names);
    check('list', $names === [$p . 'big-dst.bin', $p . 'big-src.bin', $p . 'copy.bin', $p . 'file.bin', $p . 'hello world.txt'], implode(',', $names));

    // Multipart with the browser's role played by presigned part PUTs.
    $mp = $p . 'multi.bin';
    $id = $s3->createMultipart($mp, 'video/mp4');
    $chunkA = random_bytes(5 * 1024 * 1024);
    $chunkB = random_bytes(123456);
    $etags = [];
    foreach ([1 => $chunkA, 2 => $chunkB] as $n => $data) {
        $ch = curl_init($s3->presignPart($mp, $id, $n, 600));
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'PUT', CURLOPT_POSTFIELDS => $data, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]);
        $resp = curl_exec($ch);
        $st = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (PHP_VERSION_ID < 80000) curl_close($ch); // no-op since 8.0, deprecated in 8.5
        preg_match('/^etag:\s*"?([^"\r\n]+)"?/mi', $resp, $m);
        $etags[$n] = $m[1] ?? '';
        check("presigned part $n", $st === 200 && $etags[$n] !== '', "status $st");
    }
    check('listParts', array_keys($s3->listParts($mp, $id)) === [1, 2]);
    $s3->completeMultipart($mp, $id, $etags);
    $h = $s3->head($mp);
    check('multipart complete', $h && $h['size'] === strlen($chunkA) + strlen($chunkB));
    $abortId = $s3->createMultipart($p . 'abort.bin');
    $s3->abortMultipart($p . 'abort.bin', $abortId);
    check('abort multipart', !$s3->exists($p . 'abort.bin'));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage());
}
foreach ($s3->listObjects($p) as $o) $s3->delete($o['key']);
check('cleanup', count($s3->listObjects($p)) === 0);
@unlink($tmp ?? ''); @unlink($dl ?? '');
echo $fail ? "\n$fail failed\n" : "\nAll checks passed.\n";
exit($fail ? 1 : 0);
