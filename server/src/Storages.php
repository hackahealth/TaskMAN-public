<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Storage places (owner/admin): add, test, sign in (Google Drive / Dropbox), pair the user's computer, remove; and which
 * place each project keeps its files in. Passwords and keys are kept encrypted and never shown again.
 */
final class Storages
{
    private const MASK = '••••••';

    // ------------------------------------------------------------------ settings encryption

    private static function key(): string
    {
        return hash('sha256', 'storage|' . Migrate::secret(), true);
    }

    public static function seal(array $cfg): string
    {
        $plain = json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (function_exists('sodium_crypto_secretbox')) {
            $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return 's1:' . base64_encode($n . sodium_crypto_secretbox($plain, $n, self::key()));
        }
        $iv = random_bytes(12);
        $c = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return 'o1:' . base64_encode($iv . $tag . $c);
    }

    public static function open(?string $sealed): array
    {
        if ($sealed === null || $sealed === '') {
            return [];
        }
        $raw = base64_decode(substr($sealed, 3), true) ?: '';
        $plain = false;
        if (str_starts_with($sealed, 's1:') && function_exists('sodium_crypto_secretbox_open')) {
            $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0,
                SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::key());
        } elseif (str_starts_with($sealed, 'o1:')) {
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        }
        return $plain === false ? [] : (json_decode($plain, true) ?: []);
    }

    /** A storage with its decrypted settings (for Remote). */
    public static function row(int $id, ?int $uid = null): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM storages WHERE id = ?' . ($uid !== null ? ' AND user_id = ?' : ''));
        $st->execute($uid !== null ? [$id, $uid] : [$id]);
        $r = $st->fetch();
        if (!$r) {
            throw new HttpError(404, 'storage not found');
        }
        $r['id'] = (int)$r['id'];
        $r['cfg'] = self::open($r['config']);
        return $r;
    }

    public static function cfg(int $id): array
    {
        return self::row($id)['cfg'];
    }

    /** Merge into the stored settings (arrays one level deep, e.g. the Drive folder cache). */
    public static function patchCfg(int $id, array $patch): void
    {
        $c = self::cfg($id);
        foreach ($patch as $k => $v) {
            $c[$k] = is_array($v) && is_array($c[$k] ?? null) ? $v + $c[$k] : $v;
        }
        Db::pdo()->prepare('UPDATE storages SET config = ? WHERE id = ?')->execute([self::seal($c), $id]);
    }

    public static function mark(int $id, ?string $error): void
    {
        if ($error === null) {
            Db::pdo()->prepare("UPDATE storages SET status = 'ok', last_ok = ?, last_error = NULL WHERE id = ?")->execute([Auth::now(), $id]);
        } else {
            Db::pdo()->prepare("UPDATE storages SET status = 'error', last_error = ? WHERE id = ?")->execute([mb_substr($error, 0, 500), $id]);
        }
    }

    private static function human(Actor $a): void
    {
        $a->requireAdmin();
        if ($a->isAgent()) {
            throw new HttpError(403, 'only the user does this (passwords and where the files are kept)');
        }
    }

    // ------------------------------------------------------------------ list / save / test / delete

    public static function list(Actor $a): array
    {
        $a->require('read');
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT * FROM storages WHERE user_id = ? AND deleted = 0 ORDER BY id');
        $st->execute([$a->userId]);
        $rows = $st->fetchAll();
        $cnt = $pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(v.size),0) AS bytes FROM file_versions v JOIN files f ON f.id = v.file_id
                               WHERE f.user_id = ? AND v.store_id = ? AND v.move_to IS NULL');
        $pend = $pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(v.size),0) AS bytes, MAX(v.move_error) AS err FROM file_versions v
                                JOIN files f ON f.id = v.file_id WHERE f.user_id = ? AND v.move_to = ?');
        $proj = $pdo->prepare('SELECT id, name FROM projects WHERE user_id = ? AND deleted = 0 AND storage_id = ?');
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $cnt->execute([$a->userId, $id]);
            $c = $cnt->fetch();
            $pend->execute([$a->userId, $id]);
            $p = $pend->fetch();
            $proj->execute([$a->userId, $id]);
            $cfg = self::open($r['config']);
            $out[] = Util::withTime([
                'id' => $id, 'name' => $r['name'], 'kind' => $r['kind'], 'status' => $r['status'],
                'last_ok_at' => $r['last_ok'] === null ? null : (int)$r['last_ok'], 'last_error' => $r['last_error'],
                'config' => $a->isAgent() ? null : self::masked($cfg),
                'signed_in' => in_array($r['kind'], ['gdrive', 'dropbox'], true) ? !empty($cfg['refresh_token']) : null,
                'online' => $r['kind'] === 'agent' ? StorageAgent::online($r) : null,
                'paired' => $r['kind'] === 'agent' ? $r['agent_key'] !== null : null,
                'computer' => $r['agent_info'], 'seen_at' => $r['agent_seen'] === null ? null : (int)$r['agent_seen'],
                'stored_versions' => (int)$c['n'], 'stored_bytes' => (int)$c['bytes'],
                'waiting_versions' => (int)$p['n'], 'waiting_bytes' => (int)$p['bytes'], 'waiting_error' => $p['err'],
                'projects' => $proj->fetchAll(),
            ]);
        }
        $pend->execute([$a->userId, 0]);
        $back = $pend->fetch();
        $cache = Blobs::cacheUse($a->userId);
        return ['storages' => $out, 'kinds' => Remote::KINDS, 'available' => Remote::available(),
            'cache_mb' => Blobs::cacheMb($a->userId), 'cache_bytes' => $cache, 'returning_to_server' => (int)$back['n'],
            'oauth_redirect' => Http::$baseUrl . '/api/storage/oauth',
            'agent_download' => Http::$baseUrl . '/downloads/TaskMAN-Storage.exe',
            'server' => Http::$baseUrl];
    }

    private static function masked(array $cfg): array
    {
        unset($cfg['folders']);
        foreach (Remote::SECRETS as $k) {
            if (($cfg[$k] ?? '') !== '') {
                $cfg[$k] = self::MASK;
            }
        }
        return $cfg;
    }

    public static function save(Actor $a, array $in): array
    {
        self::human($a);
        $pdo = Db::pdo();
        $name = trim((string)($in['name'] ?? ''));
        $given = is_array($in['config'] ?? null) ? $in['config'] : [];
        if (!empty($in['id'])) {
            $r = self::row((int)$in['id'], $a->userId);
            $kind = $r['kind'];
            $cfg = $r['cfg'];
        } else {
            $kind = (string)($in['kind'] ?? '');
            if (!in_array($kind, Remote::KINDS, true)) {
                throw new HttpError(400, 'kind must be one of ' . implode(', ', Remote::KINDS));
            }
            $cfg = [];
        }
        $allowed = ['host', 'port', 'user', 'pass', 'secure', 'passive', 'root', 'url', 'endpoint', 'region', 'bucket', 'access_key',
            'secret_key', 'prefix', 'path_style', 'client_id', 'client_secret', 'app_key', 'app_secret', 'api_base', 'content_base',
            'token_url', 'note'];
        foreach ($given as $k => $v) {
            if (!in_array($k, $allowed, true) || (in_array($k, Remote::SECRETS, true) && $v === self::MASK)) {
                continue;
            }
            $cfg[$k] = is_bool($v) || is_int($v) ? $v : mb_substr(trim((string)$v), 0, 1000);
        }
        if (isset($cfg['secure']) && !in_array($cfg['secure'], ['none', 'ftps'], true)) {
            throw new HttpError(400, "secure must be none or ftps");
        }
        foreach (Remote::required($kind) as $k) {
            if (($cfg[$k] ?? '') === '') {
                throw new HttpError(400, "give $k");
            }
        }
        foreach (['url', 'endpoint'] as $k) {
            if (isset($cfg[$k]) && $k === 'url' && !preg_match('#^https?://#i', (string)$cfg[$k])) {
                throw new HttpError(400, 'url must start with https:// (or http://)');
            }
        }
        if ($name === '' && empty($in['id'])) {
            $name = match ($kind) {
                'ftp' => 'FTP ' . ($cfg['host'] ?? ''), 'sftp' => 'SFTP ' . ($cfg['host'] ?? ''), 'webdav' => 'WebDAV',
                's3' => 'S3 ' . ($cfg['bucket'] ?? ''), 'gdrive' => 'Google Drive', 'dropbox' => 'Dropbox', default => 'رایانهٔ من',
            };
        }
        if (!empty($in['id'])) {
            $pdo->prepare('UPDATE storages SET config = ?' . ($name !== '' ? ', name = ?' : '') . ' WHERE id = ?')
                ->execute($name !== '' ? [self::seal($cfg), mb_substr($name, 0, 128), $r['id']] : [self::seal($cfg), $r['id']]);
            $id = $r['id'];
        } else {
            $pdo->prepare('INSERT INTO storages (user_id, name, kind, config, created_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$a->userId, mb_substr($name, 0, 128), $kind, self::seal($cfg), Auth::now()]);
            $id = (int)$pdo->lastInsertId();
        }
        History::log($a, null, null, 'storage_saved', "$name ($kind)");
        $out = ['ok' => true, 'id' => $id];
        if ($kind === 'agent' && empty($in['id'])) {
            $out += self::pairCode($a, ['id' => $id]);
        }
        if (in_array($kind, ['gdrive', 'dropbox'], true)) {
            $out['oauth_url'] = self::oauthUrl(self::row($id));
        }
        return $out;
    }

    public static function test(Actor $a, array $in): array
    {
        $a->requireAdmin();
        $r = self::row((int)($in['id'] ?? 0), $a->userId);
        try {
            $msg = Remote::test($r);
            if ($r['kind'] !== 'agent') {
                self::mark($r['id'], null);
            }
            return ['ok' => $r['kind'] !== 'agent' || StorageAgent::online($r), 'result' => $msg];
        } catch (HttpError $e) {
            self::mark($r['id'], $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function delete(Actor $a, array $in): array
    {
        self::human($a);
        $r = self::row((int)($in['id'] ?? 0), $a->userId);
        $st = Db::pdo()->prepare('SELECT COUNT(*) FROM file_versions WHERE store_id = ? OR move_to = ?');
        $st->execute([$r['id'], $r['id']]);
        if ((int)$st->fetchColumn() > 0) {
            throw new HttpError(409, 'files are kept there: first move those projects to another place (or this server) and wait '
                . 'until the move is done');
        }
        $st = Db::pdo()->prepare('SELECT COUNT(*) FROM projects WHERE storage_id = ? AND deleted = 0');
        $st->execute([$r['id']]);
        if ((int)$st->fetchColumn() > 0) {
            throw new HttpError(409, 'projects still use it: choose another place for them first');
        }
        Db::pdo()->prepare('UPDATE storages SET deleted = 1, agent_key = NULL WHERE id = ?')->execute([$r['id']]);
        History::log($a, null, null, 'storage_deleted', $r['name']);
        return ['ok' => true];
    }

    // ------------------------------------------------------------------ the user's computer (storage app)

    public static function pairCode(Actor $a, array $in): array
    {
        self::human($a);
        $r = self::row((int)($in['id'] ?? 0), $a->userId);
        if ($r['kind'] !== 'agent') {
            throw new HttpError(400, 'only a computer storage is paired');
        }
        $alpha = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alpha[random_int(0, strlen($alpha) - 1)];
        }
        $code = substr($code, 0, 4) . '-' . substr($code, 4);
        Db::pdo()->prepare('UPDATE storages SET pair_code = ?, pair_expires = ? WHERE id = ?')
            ->execute([hash('sha256', $code), Auth::now() + 30 * 60000, $r['id']]);
        return ['pair_code' => $code, 'expires_in_minutes' => 30, 'server' => Http::$baseUrl,
            'download' => Http::$baseUrl . '/downloads/TaskMAN-Storage.exe'];
    }

    // ------------------------------------------------------------------ Google Drive / Dropbox sign-in

    private static function state(int $id): string
    {
        $t = (string)(Auth::now() + 30 * 60000);
        return $id . '.' . $t . '.' . substr(hash_hmac('sha256', "storage-oauth:$id:$t", Migrate::secret()), 0, 32);
    }

    public static function oauthUrl(array $r): string
    {
        $c = $r['cfg'];
        $redirect = Http::$baseUrl . '/api/storage/oauth';
        if ($r['kind'] === 'gdrive') {
            return (string)($c['auth_url'] ?? 'https://accounts.google.com/o/oauth2/v2/auth') . '?' . http_build_query([
                'client_id' => $c['client_id'], 'redirect_uri' => $redirect, 'response_type' => 'code', 'access_type' => 'offline',
                'prompt' => 'consent', 'scope' => 'https://www.googleapis.com/auth/drive.file', 'state' => self::state($r['id'])]);
        }
        return (string)($c['auth_url'] ?? 'https://www.dropbox.com/oauth2/authorize') . '?' . http_build_query([
            'client_id' => $c['app_key'], 'redirect_uri' => $redirect, 'response_type' => 'code', 'token_access_type' => 'offline',
            'state' => self::state($r['id'])]);
    }

    public static function oauthLink(Actor $a, array $in): array
    {
        self::human($a);
        $r = self::row((int)($in['id'] ?? 0), $a->userId);
        if (!in_array($r['kind'], ['gdrive', 'dropbox'], true)) {
            throw new HttpError(400, 'only Google Drive and Dropbox need signing in');
        }
        return ['url' => self::oauthUrl($r), 'redirect_uri' => Http::$baseUrl . '/api/storage/oauth'];
    }

    /** GET /api/storage/oauth?code=…&state=… (the provider sends the browser back here). */
    public static function oauthCallback(): never
    {
        $page = function (string $msg, bool $ok): never {
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
                . '<body style="font-family:Tahoma,sans-serif;padding:32px;text-align:center"><h2 style="color:' . ($ok ? '#1b7f3a' : '#b00020')
                . '">' . htmlspecialchars($msg) . '</h2><p>این پنجره را ببندید و به برنامه برگردید.</p></body></html>';
            exit;
        };
        $parts = explode('.', (string)($_GET['state'] ?? ''));
        if (count($parts) !== 3 || (int)$parts[1] < Auth::now()
            || !hash_equals(substr(hash_hmac('sha256', "storage-oauth:{$parts[0]}:{$parts[1]}", Migrate::secret()), 0, 32), $parts[2])) {
            $page('پیوند منقضی یا نامعتبر است؛ دوباره «اتصال به حساب» را بزنید.', false);
        }
        if (isset($_GET['error']) || empty($_GET['code'])) {
            $page('اجازهٔ دسترسی داده نشد.', false);
        }
        $r = self::row((int)$parts[0]);
        $c = $r['cfg'];
        $redirect = Http::$baseUrl . '/api/storage/oauth';
        $url = $r['kind'] === 'gdrive' ? (string)($c['token_url'] ?? 'https://oauth2.googleapis.com/token')
            : rtrim((string)($c['api_base'] ?? 'https://api.dropboxapi.com'), '/') . '/oauth2/token';
        $body = http_build_query(['code' => (string)$_GET['code'], 'grant_type' => 'authorization_code', 'redirect_uri' => $redirect,
            'client_id' => $r['kind'] === 'gdrive' ? $c['client_id'] : $c['app_key'],
            'client_secret' => $r['kind'] === 'gdrive' ? $c['client_secret'] : $c['app_secret']]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded']]);
        $res = curl_exec($ch);
        $j = json_decode((string)$res, true);
        curl_close($ch);
        if (empty($j['refresh_token'])) {
            self::mark($r['id'], 'sign-in failed: ' . mb_substr((string)$res, 0, 300));
            $page('اتصال انجام نشد: ' . mb_substr((string)($j['error_description'] ?? $j['error'] ?? 'پاسخ نامعتبر'), 0, 200), false);
        }
        self::patchCfg($r['id'], ['refresh_token' => (string)$j['refresh_token']]);
        self::mark($r['id'], null);
        $page('حساب وصل شد.', true);
    }

    // ------------------------------------------------------------------ projects

    public static function forProject(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT storage_id FROM projects WHERE id = ?');
        $st->execute([$pid]);
        $sid = $st->fetchColumn();
        $sid = $sid === null || $sid === false ? null : (int)$sid;
        $c = $pdo->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(v.size),0) AS bytes,
                                   COALESCE(SUM(v.move_to IS NOT NULL),0) AS waiting, COALESCE(SUM(v.cached = 1),0) AS on_server,
                                   COALESCE(SUM(v.store_id IS NOT NULL AND v.move_to IS NULL),0) AS elsewhere, MAX(v.move_error) AS err
                              FROM file_versions v JOIN files f ON f.id = v.file_id WHERE f.project_id = ?');
        $c->execute([$pid]);
        $n = $c->fetch();
        $s = $sid ? self::row($sid) : null;
        return ['project_id' => $pid, 'storage_id' => $sid, 'storage' => $s ? ['id' => $s['id'], 'name' => $s['name'],
            'kind' => $s['kind'], 'online' => $s['kind'] === 'agent' ? StorageAgent::online($s) : null] : null,
            'versions' => (int)$n['n'], 'bytes' => (int)$n['bytes'], 'waiting' => (int)$n['waiting'],
            'cached_on_server' => (int)$n['on_server'], 'kept_elsewhere' => (int)$n['elsewhere'], 'last_error' => $n['err']];
    }

    /** set_project_storage: where this project's files are kept from now on; its existing files are moved there in the background. */
    public static function setProject(Actor $a, array $in): array
    {
        self::human($a);
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $a->requireLevel($pid, 'manager');
        $sid = (int)($in['storage_id'] ?? 0);
        if ($sid > 0) {
            $r = self::row($sid, $a->userId);
            if ((int)$r['deleted'] === 1) {
                throw new HttpError(404, 'storage not found');
            }
        }
        $pdo = Db::pdo();
        $pdo->prepare('UPDATE projects SET storage_id = ? WHERE id = ?')->execute([$sid ?: null, $pid]);
        $moved = 0;
        if (!array_key_exists('move_existing', $in) || !empty($in['move_existing'])) {
            $st = $pdo->prepare('UPDATE file_versions v JOIN files f ON f.id = v.file_id
                                    SET v.move_to = ?, v.move_tries = 0, v.move_error = NULL
                                  WHERE f.project_id = ? AND COALESCE(v.store_id, 0) <> ?');
            $st->execute([$sid, $pid, $sid]);
            $moved = $st->rowCount();
            $pdo->prepare('UPDATE file_versions v JOIN files f ON f.id = v.file_id SET v.move_to = NULL
                            WHERE f.project_id = ? AND COALESCE(v.store_id, 0) = ?')->execute([$pid, $sid]);
        }
        History::log($a, $pid, null, 'storage_changed', ($sid ? self::row($sid)['name'] : 'this server') . " ($moved versions to move)");
        return ['ok' => true, 'storage_id' => $sid ?: null, 'versions_to_move' => $moved,
            'note' => 'files move in the background (every few minutes, or press sync now); until then they stay on this server'];
    }

    public static function syncNow(Actor $a, array $in): array
    {
        $a->requireAdmin();
        return Blobs::pump($a->userId, 45.0);
    }
}
