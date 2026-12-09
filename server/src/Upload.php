<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Chunked uploads: large files in small pieces (fits any host's upload limit, survives bad connections).
 *   1. POST /api/upload/chunk   multipart: upload_id, index (0-based), chunk=<file part>   (repeat; any order; retry freely)
 *   2. POST /api/upload/finish  JSON: {upload_id, total, name, sha256?, target: "file"|"attachment", ...}
 *        target=file:       project_id, path (folder/ or full path; default = name), message?
 *        target=attachment: task_id?, attachment_id?, phone?, recorded_at?
 * The finished file is verified (size, optional SHA-256) before it is stored.
 */
final class Upload
{
    private const MAX_PARTS = 5000;

    private static function dir(Actor $a, string $uploadId): string
    {
        if (!preg_match('/^[a-f0-9]{16,64}$/', $uploadId)) {
            throw new HttpError(400, 'upload_id must be 16-64 hex characters');
        }
        $base = rtrim((string)Config::get('storage_dir'), '/');
        Storage::privateDir($base);
        Storage::privateDir($base . '/tmp');
        $userDir = Storage::privateDir($base . '/tmp/' . $a->userId);
        self::cleanup($userDir);
        return Storage::privateDir($userDir . '/' . $uploadId);
    }

    /** Private temp folder of one upload (created if needed). */
    public static function workDir(Actor $a, string $uploadId): string
    {
        return self::dir($a, $uploadId);
    }

    /** Remove unfinished uploads older than a day. */
    private static function cleanup(string $userDir): void
    {
        foreach (glob($userDir . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (filemtime($d) < time() - 86400) {
                array_map('unlink', glob($d . '/*') ?: []);
                @unlink($d . '/.htaccess');
                @rmdir($d);
            }
        }
    }

    public static function chunk(Actor $a): array
    {
        $a->require('write');
        $f = $_FILES['chunk'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpError(400, 'chunk upload failed (code ' . ($f['error'] ?? 'none') . ') — use smaller chunks');
        }
        return self::storePart($a, (string)($_POST['upload_id'] ?? ''), (int)($_POST['index'] ?? -1),
            (string)$f['tmp_name'], true);
    }

    /** Max decoded size of one base64 chunk sent through a tool call (web AI connectors have no disk access). */
    public const MAX_B64_CHUNK = 2 * 1024 * 1024;

    /** Tool upload_chunk: one piece of a file as base64 (for AIs that run in a browser / via the relay). */
    public static function chunkBase64(Actor $a, array $i): array
    {
        Settings::requireBase64($a);
        $a->require('write');
        $data = (string)($i['data_base64'] ?? '');
        if ($data === '') {
            throw new HttpError(400, "'data_base64' is required");
        }
        if (strlen($data) > (int)ceil(self::MAX_B64_CHUNK / 3) * 4 + 1024) {
            throw new HttpError(413, 'chunk too large: max ' . (self::MAX_B64_CHUNK / 1024 / 1024) . ' MB per chunk (decoded)');
        }
        $bytes = base64_decode(preg_replace('/\s+/', '', $data) ?? '', true);
        if ($bytes === false || $bytes === '') {
            throw new HttpError(400, 'data_base64 is not valid base64');
        }
        $uploadId = (string)($i['upload_id'] ?? '');
        $tmp = self::dir($a, $uploadId) . '/incoming';
        file_put_contents($tmp, $bytes);
        return self::storePart($a, $uploadId, (int)($i['index'] ?? -1), $tmp, false);
    }

    public static function storePart(Actor $a, string $uploadId, int $index, string $src, bool $httpUpload): array
    {
        if ($index < 0 || $index >= self::MAX_PARTS) {
            throw new HttpError(400, 'bad chunk index');
        }
        $dir = self::dir($a, $uploadId);
        $size = (int)filesize($src);
        $used = 0;
        foreach (glob($dir . '/part_*') ?: [] as $p) {
            if ($p !== sprintf('%s/part_%05d', $dir, $index)) {
                $used += filesize($p);
            }
        }
        if ($used + $size > (int)Config::get('max_upload_mb') * 1024 * 1024) {
            @unlink($src);
            throw new HttpError(413, 'file too large (max ' . Config::get('max_upload_mb') . ' MB)');
        }
        $dest = sprintf('%s/part_%05d', $dir, $index);
        $ok = $httpUpload ? move_uploaded_file($src, $dest) : rename($src, $dest);
        if (!$ok) {
            throw new HttpError(500, 'cannot store chunk');
        }
        return ['ok' => true, 'index' => $index, 'size' => $size];
    }

    public static function finish(Actor $a, array $b): array
    {
        $a->require('write');
        $uploadId = (string)($b['upload_id'] ?? '');
        $dir = self::dir($a, $uploadId);
        $total = (int)($b['total'] ?? 0);
        if ($total < 1 || $total > self::MAX_PARTS) {
            throw new HttpError(400, 'bad total');
        }
        $missing = [];
        for ($i = 0; $i < $total; $i++) {
            if (!is_file(sprintf('%s/part_%05d', $dir, $i))) {
                $missing[] = $i;
            }
        }
        if ($missing) {
            throw new HttpError(409, 'missing chunks: ' . implode(',', array_slice($missing, 0, 20)));
        }
        $name = basename(str_replace('\\', '/', (string)($b['name'] ?? '')));
        if ($name === '') {
            throw new HttpError(400, "'name' is required");
        }
        $assembled = $dir . '/assembled';
        $out = fopen($assembled, 'wb');
        for ($i = 0; $i < $total; $i++) {
            $in = fopen(sprintf('%s/part_%05d', $dir, $i), 'rb');
            stream_copy_to_stream($in, $out);
            fclose($in);
        }
        fclose($out);
        try {
            if (isset($b['size']) && (int)$b['size'] !== filesize($assembled)) {
                throw new HttpError(422, 'size mismatch: file is corrupted, upload again');
            }
            if (!empty($b['sha256']) && !hash_equals(strtolower((string)$b['sha256']), hash_file('sha256', $assembled))) {
                throw new HttpError(422, 'checksum mismatch: file is corrupted, upload again');
            }
            $result = self::deliver($a, $assembled, $name, $b);
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @unlink($dir . '/.htaccess');
            @rmdir($dir);
        }
        return $result;
    }

    /** Store a finished file as a project file (target=file, default) or a task attachment (target=attachment). */
    private static function deliver(Actor $a, string $file, string $name, array $b): array
    {
        if (($b['target'] ?? 'file') === 'attachment') {
            return Attachments::saveFile($a, $file, $name, $b, (string)($b['mime'] ?? ''));
        }
        $path = trim((string)($b['path'] ?? ''));
        if ($path === '' || str_ends_with($path, '/')) {
            $path .= $name;
        }
        $hints = array_filter(['doc_code' => is_string($b['doc_code'] ?? null) ? trim($b['doc_code']) : null,
            'revision' => is_string($b['revision'] ?? null) ? trim($b['revision']) : null]);
        $res = FileStore::storeFile($a, Util::id($b, 'project_id'), $path, $file, null, Util::str($b, 'message', 500), null,
            ['route' => true, 'dedupe' => true, 'place' => $b['place'] ?? null] + $hints);
        // Optional document data in the same call (e.g. a new revision of a coded document).
        $doc = array_intersect_key($b, array_flip(['category', 'doc_code', 'client_doc_code', 'doc_title', 'revision', 'doc_status']));
        if (isset($res['doc_code']) || isset($res['merged_into']) || isset($res['part_of']) || isset($res['duplicate_of'])) {
            // the document rules already placed the file: its code (and the revision read from the name) are set
            unset($doc['doc_code']);
            if (isset($res['part_of'])) {
                $doc = array_intersect_key($doc, array_flip(['revision']));
            }
            if (isset($res['duplicate_of'])) {
                $doc = [];
            }
        }
        if ($doc) {
            $res['document'] = Documents::setInfo($a, $doc + ['file_id' => $res['file_id']]);
        }
        return $res;
    }

    /**
     * Tool upload_from_url: the server downloads a public http(s) file and stores it.
     * Private, loopback and reserved addresses are refused (the resolved IP is pinned for the request).
     */
    public static function fromUrl(Actor $a, array $b): array
    {
        $a->require('write');
        if (!function_exists('curl_init')) {
            throw new HttpError(501, 'the PHP curl extension is not enabled on this host');
        }
        $url = trim((string)($b['url'] ?? ''));
        $max = (int)Config::get('max_upload_mb') * 1024 * 1024;
        $dir = self::dir($a, bin2hex(random_bytes(16)));
        $tmp = $dir . '/download';
        $name = basename(str_replace('\\', '/', (string)($b['name'] ?? '')));
        try {
            for ($hop = 0; ; $hop++) {
                if ($hop > 5) {
                    throw new HttpError(422, 'too many redirects');
                }
                [$host, $port, $ip] = self::checkUrl($url);
                $out = fopen($tmp, 'wb');
                $headers = [];
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_FILE => $out,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_RESOLVE => ["$host:$port:$ip"],
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_CONNECTTIMEOUT => 15,
                    CURLOPT_TIMEOUT => 300,
                    CURLOPT_USERAGENT => 'TaskMAN/1 (+upload_from_url)',
                    CURLOPT_NOPROGRESS => false,
                    CURLOPT_PROGRESSFUNCTION => fn($c, $dlTotal, $dl) => ($dlTotal > $max || $dl > $max) ? 1 : 0,
                    CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$headers) {
                        $p = strpos($line, ':');
                        if ($p !== false) {
                            $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                        }
                        return strlen($line);
                    },
                ]);
                $ok = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $err = curl_error($ch);
                $errno = curl_errno($ch);
                curl_close($ch);
                fclose($out);
                if ($ok === false && filesize($tmp) <= $max && in_array($errno, [7, 28, 52, 56], true) && empty($retried)) {
                    $retried = true; // one retry with back-off for a dropped / timed-out connection
                    sleep(1);
                    $hop--;
                    continue;
                }
                if ($ok === false) {
                    if (filesize($tmp) > $max) {
                        throw new HttpError(413, 'file too large (max ' . Config::get('max_upload_mb') . ' MB)');
                    }
                    throw TransferError::curl($errno, $err, $host, 'server-fetch');
                }
                if ($code >= 300 && $code < 400 && !empty($headers['location'])) {
                    $url = self::resolveUrl($url, $headers['location']);
                    continue;
                }
                if ($code !== 200) {
                    throw TransferError::http($code, $host, 'server-fetch');
                }
                break;
            }
            if ($name === '' && !empty($headers['content-disposition'])
                && preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', $headers['content-disposition'], $m)) {
                $name = basename(rawurldecode($m[1]));
            }
            if ($name === '') {
                $name = basename(rawurldecode((string)parse_url($url, PHP_URL_PATH))) ?: 'download';
            }
            if (!empty($b['sha256']) && !hash_equals(strtolower((string)$b['sha256']), hash_file('sha256', $tmp))) {
                throw new HttpError(422, 'checksum mismatch');
            }
            return self::deliver($a, $tmp, $name, $b) + ['source_url' => $url];
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @unlink($dir . '/.htaccess');
            @rmdir($dir);
        }
    }

    /** @return array{0:string,1:int,2:string} host, port, public IP */
    private static function checkUrl(string $url): array
    {
        $u = parse_url($url);
        $scheme = strtolower((string)($u['scheme'] ?? ''));
        $host = (string)($u['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($u['user'])) {
            throw new HttpError(400, 'url must be a public http(s) address');
        }
        $port = (int)($u['port'] ?? ($scheme === 'https' ? 443 : 80));
        $h = trim($host, '[]');
        $ips = filter_var($h, FILTER_VALIDATE_IP) ? [$h] : array_merge(
            array_column(@dns_get_record($h, DNS_A) ?: [], 'ip'),
            array_column(@dns_get_record($h, DNS_AAAA) ?: [], 'ipv6'));
        if (!$ips) {
            throw TransferError::make(422, "dns", (string)$host, "server-fetch", "cannot resolve host");
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new HttpError(403, 'private or local addresses are not allowed');
            }
        }
        $ip = $ips[0];
        return [$host, $port, str_contains($ip, ':') ? "[$ip]" : $ip];
    }

    private static function resolveUrl(string $base, string $loc): string
    {
        if (preg_match('#^https?://#i', $loc)) {
            return $loc;
        }
        $u = parse_url($base);
        $root = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        if (str_starts_with($loc, '//')) {
            return $u['scheme'] . ':' . $loc;
        }
        if (str_starts_with($loc, '/')) {
            return $root . $loc;
        }
        $path = (string)($u['path'] ?? '/');
        return $root . substr($path, 0, (int)strrpos($path, '/') + 1) . $loc;
    }
}
