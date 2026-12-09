<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * The places a project's files can be kept besides this server: another FTP / FTPS / SFTP server, WebDAV (Nextcloud,
 * ownCloud, a NAS…), S3-compatible object storage (ArvanCloud, MinIO, AWS…), Google Drive, Dropbox — and the user's
 * own computer through the storage app (kind "agent", which pulls its files itself; see StorageAgent).
 *
 * Every stored version is immutable and lives under a readable key: "<project>/<folder>/<name>.v<n>.<ext>".
 * put() returns the key the backend keeps (Google Drive: the file id), get() writes the bytes to a local file.
 */
final class Remote
{
    public const KINDS = ['ftp', 'sftp', 'webdav', 's3', 'gdrive', 'dropbox', 'agent'];
    public const SECRETS = ['pass', 'secret_key', 'client_secret', 'app_secret', 'refresh_token'];

    /** @var array<int, string> access tokens of this request (OAuth backends) */
    private static array $tokens = [];

    /** Which kinds this host can use (PHP extensions). */
    public static function available(): array
    {
        $curl = function_exists('curl_init');
        return ['ftp' => function_exists('ftp_connect'), 'sftp' => function_exists('ssh2_connect'), 'webdav' => $curl,
            's3' => $curl, 'gdrive' => $curl, 'dropbox' => $curl, 'agent' => true];
    }

    /** Required settings of each kind (validated on save). */
    public static function required(string $kind): array
    {
        return match ($kind) {
            'ftp', 'sftp' => ['host', 'user', 'pass'],
            'webdav' => ['url'],
            's3' => ['endpoint', 'bucket', 'access_key', 'secret_key'],
            'gdrive' => ['client_id', 'client_secret'],
            'dropbox' => ['app_key', 'app_secret'],
            default => [],
        };
    }

    public static function put(array $st, string $local, string $key): string
    {
        $c = $st['cfg'];
        return match ($st['kind']) {
            'ftp' => self::ftpPut($c, $local, $key),
            'sftp' => self::sftpPut($c, $local, $key),
            'webdav' => self::davPut($c, $local, $key),
            's3' => self::s3Put($c, $local, $key),
            'gdrive' => self::gdrivePut($st, $local, $key),
            'dropbox' => self::dropboxPut($st, $local, $key),
            default => throw new HttpError(400, 'this storage receives its files itself'),
        };
    }

    public static function get(array $st, string $key, string $local): void
    {
        $c = $st['cfg'];
        match ($st['kind']) {
            'ftp' => self::ftpGet($c, $key, $local),
            'sftp' => self::sftpGet($c, $key, $local),
            'webdav' => self::davGet($c, $key, $local),
            's3' => self::s3Get($c, $key, $local),
            'gdrive' => self::gdriveGet($st, $key, $local),
            'dropbox' => self::dropboxGet($st, $key, $local),
            'agent' => StorageAgent::fetch($st, $key, $local),
            default => throw new HttpError(500, 'unknown storage kind'),
        };
        if (!is_file($local)) {
            throw new HttpError(502, 'storage returned no file');
        }
    }

    /** Write, read back and remove a small file: proves the settings work. */
    public static function test(array $st): string
    {
        if ($st['kind'] === 'agent') {
            $on = StorageAgent::online($st);
            return $on ? 'computer connected' : 'computer not connected (start the storage app on it)';
        }
        if (in_array($st['kind'], ['gdrive', 'dropbox'], true) && empty($st['cfg']['refresh_token'])) {
            throw new HttpError(400, 'not signed in yet: press «اتصال به حساب» and allow access');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'tmt');
        $back = $tmp . '.back';
        file_put_contents($tmp, 'TaskMAN storage test ' . Auth::now());
        try {
            $key = self::put($st, $tmp, '_taskman_test/test-' . bin2hex(random_bytes(4)) . '.txt');
            self::get($st, $key, $back);
            if (hash_file('sha256', $back) !== hash_file('sha256', $tmp)) {
                throw new HttpError(502, 'the file read back is different');
            }
            try {
                self::delete($st, $key);
            } catch (\Throwable) {
                // leaving a tiny test file behind is fine
            }
            return 'ok';
        } finally {
            @unlink($tmp);
            @unlink($back);
        }
    }

    public static function delete(array $st, string $key): void
    {
        $c = $st['cfg'];
        switch ($st['kind']) {
            case 'ftp':
                $conn = self::ftp($c);
                @ftp_delete($conn, self::join($c['root'] ?? '', $key));
                ftp_close($conn);
                break;
            case 'sftp':
                $sftp = self::sftp($c);
                @ssh2_sftp_unlink($sftp, self::join($c['root'] ?? '', $key));
                break;
            case 'webdav':
                self::curl('DELETE', self::davUrl($c, $key), self::davAuth($c));
                break;
            case 's3':
                self::s3Request($c, 'DELETE', $key);
                break;
            case 'gdrive':
                self::curl('DELETE', self::gApi($st) . '/drive/v3/files/' . rawurlencode(self::gid($key)),
                    ['Authorization: Bearer ' . self::gToken($st)]);
                break;
            case 'dropbox':
                self::curl('POST', self::dbApi($st) . '/2/files/delete_v2', ['Authorization: Bearer ' . self::dbToken($st),
                    'Content-Type: application/json'], json_encode(['path' => self::dbPath($st['cfg'], $key)]));
                break;
        }
    }

    // ------------------------------------------------------------------ helpers

    private static function join(string $root, string $key): string
    {
        $root = '/' . trim($root, '/');
        return ($root === '/' ? '' : $root) . '/' . ltrim($key, '/');
    }

    /** @return array{0:int,1:string,2:array} status, body, headers */
    private static function curl(string $method, string $url, array $headers = [], ?string $body = null, ?string $inFile = null,
                                 ?string $outFile = null, int $timeout = 600): array
    {
        $ch = curl_init($url);
        $rh = [];
        $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_FOLLOWLOCATION => $method === 'GET',
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$rh) {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $rh[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            }];
        $out = null;
        if ($inFile !== null) {
            $in = fopen($inFile, 'rb');
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_INFILE] = $in;
            $opts[CURLOPT_INFILESIZE] = filesize($inFile);
        } elseif ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        if ($outFile !== null) {
            $out = fopen($outFile . '.part', 'wb');
            $opts[CURLOPT_FILE] = $out;
        } else {
            $opts[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($ch, $opts);
        $res = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if (isset($in)) {
            fclose($in);
        }
        if ($out !== null) {
            fclose($out);
        }
        if ($res === false) {
            if ($outFile !== null) {
                @unlink($outFile . '.part');
            }
            throw new HttpError(502, 'storage connection failed: ' . $err);
        }
        $text = '';
        if ($outFile !== null) {
            if ($status >= 200 && $status < 300) {
                rename($outFile . '.part', $outFile);
            } else {
                $text = (string)@file_get_contents($outFile . '.part', false, null, 0, 2000);
                @unlink($outFile . '.part');
            }
        } else {
            $text = (string)$res;
        }
        return [$status, $text, $rh];
    }

    private static function fail(string $what, int $status, string $body): never
    {
        $msg = trim(strip_tags($body));
        throw new HttpError(502, "$what failed (HTTP $status)" . ($msg !== '' ? ': ' . mb_substr($msg, 0, 300) : ''));
    }

    // ------------------------------------------------------------------ FTP / FTPS

    /** @return \FTP\Connection|resource */
    private static function ftp(array $c)
    {
        if (!function_exists('ftp_connect')) {
            throw new HttpError(500, 'this host has no PHP FTP extension');
        }
        $port = (int)($c['port'] ?? 21) ?: 21;
        $conn = ($c['secure'] ?? 'none') === 'ftps' ? @ftp_ssl_connect((string)$c['host'], $port, 30)
            : @ftp_connect((string)$c['host'], $port, 30);
        if (!$conn) {
            throw new HttpError(502, 'cannot connect to the FTP server');
        }
        if (!@ftp_login($conn, (string)$c['user'], (string)$c['pass'])) {
            ftp_close($conn);
            throw new HttpError(502, 'FTP login failed (user or password)');
        }
        ftp_pasv($conn, ($c['passive'] ?? true) !== false);
        return $conn;
    }

    private static function ftpPut(array $c, string $local, string $key): string
    {
        $conn = self::ftp($c);
        try {
            $path = self::join($c['root'] ?? '', $key);
            $dir = '';
            foreach (array_slice(explode('/', trim($path, '/')), 0, -1) as $part) {
                $dir .= '/' . $part;
                if (!@ftp_chdir($conn, $dir)) {
                    @ftp_mkdir($conn, $dir);
                }
            }
            if (!@ftp_put($conn, $path, $local, FTP_BINARY)) {
                throw new HttpError(502, 'FTP upload failed: ' . $path);
            }
            return $key;
        } finally {
            ftp_close($conn);
        }
    }

    private static function ftpGet(array $c, string $key, string $local): void
    {
        $conn = self::ftp($c);
        try {
            if (!@ftp_get($conn, $local . '.part', self::join($c['root'] ?? '', $key), FTP_BINARY)) {
                @unlink($local . '.part');
                throw new HttpError(502, 'FTP download failed: ' . $key);
            }
            rename($local . '.part', $local);
        } finally {
            ftp_close($conn);
        }
    }

    // ------------------------------------------------------------------ SFTP (needs the ssh2 extension)

    /** @return resource */
    private static function sftp(array $c)
    {
        if (!function_exists('ssh2_connect')) {
            throw new HttpError(500, 'this host has no PHP ssh2 extension; use FTP/FTPS or WebDAV');
        }
        $s = @ssh2_connect((string)$c['host'], (int)($c['port'] ?? 22) ?: 22);
        if (!$s || !@ssh2_auth_password($s, (string)$c['user'], (string)$c['pass'])) {
            throw new HttpError(502, 'SFTP connection or login failed');
        }
        return ssh2_sftp($s);
    }

    private static function sftpPut(array $c, string $local, string $key): string
    {
        $sftp = self::sftp($c);
        $path = self::join($c['root'] ?? '', $key);
        @ssh2_sftp_mkdir($sftp, dirname($path), 0750, true);
        if (!@copy($local, 'ssh2.sftp://' . (int)$sftp . $path)) {
            throw new HttpError(502, 'SFTP upload failed');
        }
        return $key;
    }

    private static function sftpGet(array $c, string $key, string $local): void
    {
        $sftp = self::sftp($c);
        if (!@copy('ssh2.sftp://' . (int)$sftp . self::join($c['root'] ?? '', $key), $local . '.part')) {
            @unlink($local . '.part');
            throw new HttpError(502, 'SFTP download failed');
        }
        rename($local . '.part', $local);
    }

    // ------------------------------------------------------------------ WebDAV

    private static function davAuth(array $c): array
    {
        return ($c['user'] ?? '') !== '' ? ['Authorization: Basic ' . base64_encode($c['user'] . ':' . ($c['pass'] ?? ''))] : [];
    }

    private static function davUrl(array $c, string $key): string
    {
        return rtrim((string)$c['url'], '/') . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
    }

    private static function davPut(array $c, string $local, string $key): string
    {
        $parts = explode('/', ltrim($key, '/'));
        $dir = '';
        foreach (array_slice($parts, 0, -1) as $p) {
            $dir .= ($dir === '' ? '' : '/') . $p;
            self::curl('MKCOL', self::davUrl($c, $dir), self::davAuth($c)); // 405 = exists
        }
        [$s, $b] = self::curl('PUT', self::davUrl($c, $key), [...self::davAuth($c), 'Content-Type: application/octet-stream'], null, $local);
        if ($s < 200 || $s >= 300) {
            self::fail('WebDAV upload', $s, $b);
        }
        return $key;
    }

    private static function davGet(array $c, string $key, string $local): void
    {
        [$s, $b] = self::curl('GET', self::davUrl($c, $key), self::davAuth($c), null, null, $local);
        if ($s < 200 || $s >= 300) {
            self::fail('WebDAV download', $s, $b);
        }
    }

    // ------------------------------------------------------------------ S3-compatible (signature v4)

    private static function s3Request(array $c, string $method, string $key, ?string $inFile = null, ?string $outFile = null): array
    {
        $endpoint = rtrim((string)$c['endpoint'], '/');
        if (!preg_match('#^https?://#', $endpoint)) {
            $endpoint = 'https://' . $endpoint;
        }
        $u = parse_url($endpoint);
        $bucket = (string)$c['bucket'];
        $objKey = ltrim(trim((string)($c['prefix'] ?? ''), '/') . '/' . ltrim($key, '/'), '/');
        $encKey = implode('/', array_map('rawurlencode', explode('/', $objKey)));
        $pathStyle = ($c['path_style'] ?? true) !== false;
        $host = $pathStyle ? $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '') : $bucket . '.' . $u['host'];
        $base = rtrim((string)($u['path'] ?? ''), '/');
        $path = $base . ($pathStyle ? '/' . $bucket : '') . '/' . $encKey;
        $url = $u['scheme'] . '://' . $host . $path;
        $region = (string)(($c['region'] ?? '') ?: 'us-east-1');
        $time = gmdate('Ymd\THis\Z');
        $date = substr($time, 0, 8);
        $payload = 'UNSIGNED-PAYLOAD';
        $hdr = ['host' => $host, 'x-amz-content-sha256' => $payload, 'x-amz-date' => $time];
        ksort($hdr);
        $canonHeaders = '';
        foreach ($hdr as $k => $v) {
            $canonHeaders .= "$k:$v\n";
        }
        $signed = implode(';', array_keys($hdr));
        $canon = "$method\n$path\n\n$canonHeaders\n$signed\n$payload";
        $scope = "$date/$region/s3/aws4_request";
        $toSign = "AWS4-HMAC-SHA256\n$time\n$scope\n" . hash('sha256', $canon);
        $k = hash_hmac('sha256', $date, 'AWS4' . $c['secret_key'], true);
        $k = hash_hmac('sha256', $region, $k, true);
        $k = hash_hmac('sha256', 's3', $k, true);
        $k = hash_hmac('sha256', 'aws4_request', $k, true);
        $sig = hash_hmac('sha256', $toSign, $k);
        $headers = ['Authorization: AWS4-HMAC-SHA256 Credential=' . $c['access_key'] . "/$scope, SignedHeaders=$signed, Signature=$sig",
            "x-amz-content-sha256: $payload", "x-amz-date: $time"];
        return self::curl($method, $url, $headers, null, $inFile, $outFile);
    }

    private static function s3Put(array $c, string $local, string $key): string
    {
        [$s, $b] = self::s3Request($c, 'PUT', $key, $local);
        if ($s < 200 || $s >= 300) {
            self::fail('S3 upload', $s, $b);
        }
        return $key;
    }

    private static function s3Get(array $c, string $key, string $local): void
    {
        [$s, $b] = self::s3Request($c, 'GET', $key, null, $local);
        if ($s < 200 || $s >= 300) {
            self::fail('S3 download', $s, $b);
        }
    }

    // ------------------------------------------------------------------ Google Drive

    private static function gApi(array $st): string
    {
        return rtrim((string)($st['cfg']['api_base'] ?? 'https://www.googleapis.com'), '/');
    }

    private static function gid(string $key): string
    {
        return str_starts_with($key, 'gd:') ? substr($key, 3) : $key;
    }

    private static function gToken(array $st): string
    {
        if (isset(self::$tokens[$st['id']])) {
            return self::$tokens[$st['id']];
        }
        $c = $st['cfg'];
        [$s, $b] = self::curl('POST', (string)($c['token_url'] ?? 'https://oauth2.googleapis.com/token'),
            ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['client_id' => $c['client_id'],
                'client_secret' => $c['client_secret'], 'refresh_token' => $c['refresh_token'] ?? '', 'grant_type' => 'refresh_token']));
        $j = json_decode($b, true);
        if ($s !== 200 || empty($j['access_token'])) {
            self::fail('Google sign-in (sign in again)', $s, $b);
        }
        return self::$tokens[$st['id']] = (string)$j['access_token'];
    }

    /** Folder id of a name under a parent (created when missing); cached in the storage settings. */
    private static function gFolder(array $st, string $name, ?string $parent): string
    {
        $cacheKey = ($parent ?? 'root') . '/' . $name;
        $folders = Storages::cfg((int)$st['id'])['folders'] ?? [];
        if (isset($folders[$cacheKey])) {
            return $folders[$cacheKey];
        }
        $auth = ['Authorization: Bearer ' . self::gToken($st)];
        $q = "mimeType='application/vnd.google-apps.folder' and trashed=false and name='" . str_replace("'", "\\'", $name) . "'"
            . ($parent ? " and '$parent' in parents" : " and 'root' in parents");
        [$s, $b] = self::curl('GET', self::gApi($st) . '/drive/v3/files?fields=files(id)&q=' . rawurlencode($q), $auth);
        $id = $s === 200 ? (json_decode($b, true)['files'][0]['id'] ?? null) : null;
        if ($id === null) {
            $meta = ['name' => $name, 'mimeType' => 'application/vnd.google-apps.folder'] + ($parent ? ['parents' => [$parent]] : []);
            [$s, $b] = self::curl('POST', self::gApi($st) . '/drive/v3/files?fields=id', [...$auth, 'Content-Type: application/json'],
                json_encode($meta));
            $id = json_decode($b, true)['id'] ?? null;
            if ($s !== 200 || !$id) {
                self::fail('Google Drive folder', $s, $b);
            }
        }
        Storages::patchCfg((int)$st['id'], ['folders' => [$cacheKey => $id]]);
        return $id;
    }

    /** Drive keeps one folder per project inside «TaskMAN»; sub folders are part of the file name. */
    private static function gdrivePut(array $st, string $local, string $key): string
    {
        $parts = explode('/', ltrim($key, '/'));
        $root = self::gFolder($st, (string)(($st['cfg']['root'] ?? '') ?: 'TaskMAN'), null);
        $folder = count($parts) > 1 ? self::gFolder($st, array_shift($parts), $root) : $root;
        $name = implode(' ∕ ', $parts);
        $auth = 'Authorization: Bearer ' . self::gToken($st);
        [$s, $b, $h] = self::curl('POST', self::gApi($st) . '/upload/drive/v3/files?uploadType=resumable&fields=id',
            [$auth, 'Content-Type: application/json; charset=UTF-8', 'X-Upload-Content-Type: application/octet-stream',
                'X-Upload-Content-Length: ' . filesize($local)], json_encode(['name' => $name, 'parents' => [$folder]]));
        if ($s !== 200 || empty($h['location'])) {
            self::fail('Google Drive upload', $s, $b);
        }
        [$s, $b] = self::curl('PUT', $h['location'], [$auth, 'Content-Type: application/octet-stream'], null, $local);
        $id = json_decode($b, true)['id'] ?? null;
        if (($s !== 200 && $s !== 201) || !$id) {
            self::fail('Google Drive upload', $s, $b);
        }
        return 'gd:' . $id;
    }

    private static function gdriveGet(array $st, string $key, string $local): void
    {
        [$s, $b] = self::curl('GET', self::gApi($st) . '/drive/v3/files/' . rawurlencode(self::gid($key)) . '?alt=media',
            ['Authorization: Bearer ' . self::gToken($st)], null, null, $local);
        if ($s !== 200) {
            self::fail('Google Drive download', $s, $b);
        }
    }

    // ------------------------------------------------------------------ Dropbox

    private static function dbApi(array $st): string
    {
        return rtrim((string)($st['cfg']['api_base'] ?? 'https://api.dropboxapi.com'), '/');
    }

    private static function dbContent(array $st): string
    {
        return rtrim((string)($st['cfg']['content_base'] ?? 'https://content.dropboxapi.com'), '/');
    }

    private static function dbPath(array $c, string $key): string
    {
        return self::join((string)(($c['root'] ?? '') ?: '/TaskMAN'), $key);
    }

    private static function dbToken(array $st): string
    {
        if (isset(self::$tokens[$st['id']])) {
            return self::$tokens[$st['id']];
        }
        $c = $st['cfg'];
        [$s, $b] = self::curl('POST', self::dbApi($st) . '/oauth2/token', ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $c['refresh_token'] ?? '',
                'client_id' => $c['app_key'], 'client_secret' => $c['app_secret']]));
        $j = json_decode($b, true);
        if ($s !== 200 || empty($j['access_token'])) {
            self::fail('Dropbox sign-in (sign in again)', $s, $b);
        }
        return self::$tokens[$st['id']] = (string)$j['access_token'];
    }

    /** Dropbox-API-Arg must be ASCII: non-ASCII characters as \uXXXX. */
    private static function dbArg(array $a): string
    {
        return 'Dropbox-API-Arg: ' . json_encode($a, JSON_UNESCAPED_SLASHES);
    }

    private static function dropboxPut(array $st, string $local, string $key): string
    {
        $auth = 'Authorization: Bearer ' . self::dbToken($st);
        $path = self::dbPath($st['cfg'], $key);
        $size = filesize($local);
        $chunk = 64 * 1024 * 1024;
        if ($size <= 140 * 1024 * 1024) {
            [$s, $b] = self::curl('POST', self::dbContent($st) . '/2/files/upload', [$auth, 'Content-Type: application/octet-stream',
                self::dbArg(['path' => $path, 'mode' => 'overwrite', 'mute' => true])], null, $local);
            if ($s !== 200) {
                self::fail('Dropbox upload', $s, $b);
            }
            return $key;
        }
        $in = fopen($local, 'rb');
        $session = null;
        $offset = 0;
        try {
            while (!feof($in)) {
                $part = (string)fread($in, $chunk);
                if ($part === '') {
                    break;
                }
                $tmp = tempnam(sys_get_temp_dir(), 'tmd');
                file_put_contents($tmp, $part);
                try {
                    if ($session === null) {
                        [$s, $b] = self::curl('POST', self::dbContent($st) . '/2/files/upload_session/start',
                            [$auth, 'Content-Type: application/octet-stream', self::dbArg(['close' => false])], null, $tmp);
                        $session = json_decode($b, true)['session_id'] ?? null;
                        if ($s !== 200 || !$session) {
                            self::fail('Dropbox upload', $s, $b);
                        }
                    } else {
                        [$s, $b] = self::curl('POST', self::dbContent($st) . '/2/files/upload_session/append_v2',
                            [$auth, 'Content-Type: application/octet-stream',
                                self::dbArg(['cursor' => ['session_id' => $session, 'offset' => $offset], 'close' => false])], null, $tmp);
                        if ($s !== 200) {
                            self::fail('Dropbox upload', $s, $b);
                        }
                    }
                } finally {
                    @unlink($tmp);
                }
                $offset += strlen($part);
            }
        } finally {
            fclose($in);
        }
        [$s, $b] = self::curl('POST', self::dbContent($st) . '/2/files/upload_session/finish', [$auth,
            'Content-Type: application/octet-stream', self::dbArg(['cursor' => ['session_id' => $session, 'offset' => $offset],
                'commit' => ['path' => $path, 'mode' => 'overwrite', 'mute' => true]])], '');
        if ($s !== 200) {
            self::fail('Dropbox upload', $s, $b);
        }
        return $key;
    }

    private static function dropboxGet(array $st, string $key, string $local): void
    {
        [$s, $b] = self::curl('POST', self::dbContent($st) . '/2/files/download', ['Authorization: Bearer ' . self::dbToken($st),
            self::dbArg(['path' => self::dbPath($st['cfg'], $key)])], '', null, $local);
        if ($s !== 200) {
            self::fail('Dropbox download', $s, $b);
        }
    }
}
