<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * The storage app on the user's computer (TaskMAN-Storage.exe). It has no public address, so it always calls in:
 *   POST /api/storage-agent/pair        {code, name}            → {key}   (code from the app, 30 minutes)
 *   GET  /api/storage-agent/poll?wait=20                         → {jobs}  (waits up to `wait` seconds for work)
 *   GET  /api/storage-agent/blob/{version}                       → bytes to keep (job "store")
 *   POST /api/storage-agent/stored/{version} {key, sha256}       → the computer has it
 *   PUT  /api/storage-agent/fetch/{request}  (bytes)             → a file this server asked for (job "fetch")
 *   POST /api/storage-agent/fail/{request}   {error}
 * Requests carry the header X-Storage-Key. While the app polls, the computer counts as online.
 */
final class StorageAgent
{
    private const ONLINE_MS = 60000;
    private const FETCH_WAIT_S = 45;

    public static function online(array $st): bool
    {
        return $st['agent_key'] !== null && (int)($st['agent_seen'] ?? 0) > Auth::now() - self::ONLINE_MS;
    }

    private static function auth(): array
    {
        $key = (string)($_SERVER['HTTP_X_STORAGE_KEY'] ?? '');
        if (strlen($key) < 32) {
            throw new HttpError(401, 'storage key required');
        }
        $st = Db::pdo()->prepare("SELECT * FROM storages WHERE agent_key = ? AND deleted = 0 AND kind = 'agent'");
        $st->execute([hash('sha256', $key)]);
        $r = $st->fetch();
        if (!$r) {
            throw new HttpError(401, 'this computer is not paired (or was removed); pair it again');
        }
        $r['id'] = (int)$r['id'];
        self::seen($r['id']);
        return $r;
    }

    private static function seen(int $id): void
    {
        Db::pdo()->prepare("UPDATE storages SET agent_seen = ?, status = 'ok', last_error = NULL WHERE id = ?")->execute([Auth::now(), $id]);
    }

    public static function pair(array $in): array
    {
        $code = strtoupper(trim((string)($in['code'] ?? '')));
        Auth::throttle('storage-pair');
        $st = Db::pdo()->prepare("SELECT * FROM storages WHERE pair_code = ? AND pair_expires > ? AND deleted = 0 AND kind = 'agent'");
        $st->execute([hash('sha256', $code), Auth::now()]);
        $r = $st->fetch();
        if (!$r) {
            Auth::failed('storage-pair');
            throw new HttpError(403, 'wrong or expired code: make a new one in TaskMAN (Settings → storage → this computer)');
        }
        $key = bin2hex(random_bytes(32));
        $info = mb_substr(trim((string)($in['name'] ?? '')) ?: 'computer', 0, 255);
        Db::pdo()->prepare('UPDATE storages SET agent_key = ?, pair_code = NULL, pair_expires = NULL, agent_info = ?, agent_seen = ?
                            WHERE id = ?')->execute([hash('sha256', $key), $info, Auth::now(), $r['id']]);
        return ['key' => $key, 'storage_id' => (int)$r['id'], 'name' => $r['name']];
    }

    private static function jobs(array $st): array
    {
        $pdo = Db::pdo();
        $jobs = [];
        $q = $pdo->prepare("SELECT r.id, r.version_id, v.store_key FROM storage_requests r JOIN file_versions v ON v.id = r.version_id
                             WHERE r.storage_id = ? AND r.status = 'waiting' ORDER BY r.id LIMIT 5");
        $q->execute([$st['id']]);
        foreach ($q->fetchAll() as $r) {
            $jobs[] = ['op' => 'fetch', 'request' => (int)$r['id'], 'key' => $r['store_key']];
        }
        $q = $pdo->prepare('SELECT * FROM file_versions WHERE move_to = ? AND move_tries < 12 ORDER BY id LIMIT 20');
        $q->execute([$st['id']]);
        foreach ($q->fetchAll() as $v) {
            if (!(int)$v['cached'] || !is_file(Blobs::local(self::owner($st), $v))) {
                continue; // brought back to this server first by the background move
            }
            $jobs[] = ['op' => 'store', 'version' => (int)$v['id'], 'key' => Blobs::keyFor($v), 'size' => (int)$v['size'],
                'sha256' => $v['sha256']];
        }
        return $jobs;
    }

    private static function owner(array $st): int
    {
        return (int)$st['user_id'];
    }

    public static function poll(int $wait): array
    {
        $st = self::auth();
        $wait = max(0, min(25, $wait));
        @set_time_limit($wait + 30);
        $end = microtime(true) + $wait;
        do {
            $jobs = self::jobs($st);
            if ($jobs || microtime(true) >= $end) {
                break;
            }
            usleep(700000);
            self::seen($st['id']);
        } while (true);
        return ['jobs' => $jobs, 'name' => $st['name'], 'time' => Auth::now()] + self::app();
    }

    /** 2.4: sha256 of the Windows app in this server package; an app with another hash replaces itself with it. */
    private static function app(): array
    {
        $dir = dirname(__DIR__) . '/public/downloads';
        $v = is_file("$dir/version.json") ? json_decode((string)file_get_contents("$dir/version.json"), true) : null;
        $sha = is_array($v) ? (string)($v['storage_sha256'] ?? '') : '';
        return $sha !== '' && is_file("$dir/TaskMAN-Storage.exe") ? ['app_sha256' => $sha] : [];
    }

    private static function version(array $st, int $vid): array
    {
        $q = Db::pdo()->prepare('SELECT v.* FROM file_versions v JOIN files f ON f.id = v.file_id WHERE v.id = ? AND f.user_id = ?');
        $q->execute([$vid, self::owner($st)]);
        $v = $q->fetch();
        if (!$v) {
            throw new HttpError(404, 'version not found');
        }
        return $v;
    }

    public static function blob(int $vid): never
    {
        $st = self::auth();
        $v = self::version($st, $vid);
        if ((int)($v['move_to'] ?? 0) !== $st['id']) {
            throw new HttpError(409, 'this version is not waiting for this computer');
        }
        Http::sendFile(Blobs::local(self::owner($st), $v), 'blob.bin', 'application/octet-stream');
    }

    public static function stored(int $vid, array $in): array
    {
        $st = self::auth();
        $v = self::version($st, $vid);
        if ((int)($v['move_to'] ?? 0) !== $st['id']) {
            return ['ok' => true, 'note' => 'not waiting any more'];
        }
        if (!hash_equals((string)$v['sha256'], strtolower((string)($in['sha256'] ?? '')))) {
            throw new HttpError(400, 'sha256 does not match; download it again');
        }
        $key = (string)($in['key'] ?? '');
        if ($key === '' || str_contains($key, '..') || strlen($key) > 500) {
            throw new HttpError(400, 'bad key');
        }
        Db::pdo()->prepare('UPDATE file_versions SET store_id = ?, store_key = ?, move_to = NULL, move_error = NULL, move_tries = 0
                            WHERE id = ?')->execute([$st['id'], $key, $vid]);
        return ['ok' => true];
    }

    /** PUT /api/storage-agent/fetch/{id}: the bytes this server asked for. */
    public static function fetched(int $rid): array
    {
        $st = self::auth();
        $q = Db::pdo()->prepare("SELECT * FROM storage_requests WHERE id = ? AND storage_id = ? AND status = 'waiting'");
        $q->execute([$rid, $st['id']]);
        $r = $q->fetch();
        if (!$r) {
            return ['ok' => true, 'note' => 'no longer needed'];
        }
        $v = self::version($st, (int)$r['version_id']);
        $dest = Blobs::local(self::owner($st), $v);
        $tmp = $dest . '.in' . bin2hex(random_bytes(3));
        $in = fopen('php://input', 'rb');
        $out = fopen($tmp, 'wb');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        if (hash_file('sha256', $tmp) !== $v['sha256']) {
            @unlink($tmp);
            Db::pdo()->prepare("UPDATE storage_requests SET status = 'failed', error = ?, done_at = ? WHERE id = ?")
                ->execute(['the file on the computer was changed', Auth::now(), $rid]);
            throw new HttpError(400, 'sha256 does not match');
        }
        rename($tmp, $dest);
        Db::pdo()->prepare('UPDATE file_versions SET cached = 1, last_access = ? WHERE id = ?')->execute([Auth::now(), $v['id']]);
        Db::pdo()->prepare("UPDATE storage_requests SET status = 'done', done_at = ? WHERE id = ?")->execute([Auth::now(), $rid]);
        return ['ok' => true];
    }

    public static function failed(int $rid, array $in): array
    {
        $st = self::auth();
        Db::pdo()->prepare("UPDATE storage_requests SET status = 'failed', error = ?, done_at = ? WHERE id = ? AND storage_id = ?")
            ->execute([mb_substr((string)($in['error'] ?? 'failed'), 0, 255), Auth::now(), $rid, $st['id']]);
        return ['ok' => true];
    }

    /** Remote::get for a computer: ask the storage app for the file and wait while it sends it. */
    public static function fetch(array $st, string $key, string $local): void
    {
        if (!self::online($st)) {
            throw new HttpError(503, 'این فایل روی رایانهٔ «' . $st['name'] . '» نگه‌داری می‌شود و آن رایانه الان روشن یا وصل نیست. '
                . 'برنامهٔ ذخیره‌ساز را روی آن اجرا کنید.');
        }
        $pdo = Db::pdo();
        $q = $pdo->prepare('SELECT id FROM file_versions WHERE store_id = ? AND store_key = ?');
        $q->execute([$st['id'], $key]);
        $vid = $q->fetchColumn();
        if ($vid === false) {
            throw new HttpError(404, 'version not found');
        }
        $q = $pdo->prepare("SELECT id FROM storage_requests WHERE storage_id = ? AND version_id = ? AND status = 'waiting'");
        $q->execute([$st['id'], $vid]);
        $rid = $q->fetchColumn();
        if ($rid === false) {
            $pdo->prepare('INSERT INTO storage_requests (storage_id, version_id, created_at) VALUES (?, ?, ?)')
                ->execute([$st['id'], $vid, Auth::now()]);
            $rid = $pdo->lastInsertId();
        }
        @set_time_limit(self::FETCH_WAIT_S + 30);
        $end = microtime(true) + self::FETCH_WAIT_S;
        $q = $pdo->prepare('SELECT status, error FROM storage_requests WHERE id = ?');
        while (microtime(true) < $end) {
            usleep(400000);
            $q->execute([$rid]);
            $r = $q->fetch();
            if ($r['status'] === 'done' && is_file($local)) {
                return;
            }
            if ($r['status'] === 'failed') {
                throw new HttpError(502, 'رایانهٔ «' . $st['name'] . '» فایل را نفرستاد: ' . $r['error']);
            }
        }
        throw new HttpError(504, 'رایانهٔ «' . $st['name'] . '» به‌موقع پاسخ نداد؛ دوباره امتحان کنید.');
    }
}
