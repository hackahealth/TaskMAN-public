<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * The bytes of file versions. They are always written to this server first; when the project keeps its files somewhere
 * else (Storages) they are moved there in the background and this server keeps a copy only as a cache of recently used
 * files (Settings storage.cache_mb). Reading a version that is not cached fetches it back (from the user's computer only
 * while the storage app runs on it).
 *
 * file_versions: store_id/store_key = where it is kept besides here (NULL = only here), move_to = waiting to be moved
 * (0 = back to this server), cached = the copy here exists.
 */
final class Blobs
{
    public const DEFAULT_CACHE_MB = 2048;
    private const MAX_TRIES = 12;
    /** The only thing a caller learns when a file cannot be fetched right now. */
    public const UNAVAILABLE = 'this file cannot be read right now; try again in a few minutes';

    public static function dir(int $uid): string
    {
        $base = rtrim((string)Config::get('storage_dir'), '/');
        Storage::privateDir($base);
        Storage::privateDir($base . '/files');
        return Storage::privateDir($base . '/files/' . $uid);
    }

    public static function local(int $uid, array $v): string
    {
        return self::dir($uid) . '/' . $v['stored_path'];
    }

    /** Path of the version's bytes on this server: fetched from where it is kept when not cached. */
    public static function path(int $uid, array $v): string
    {
        $p = self::local($uid, $v);
        $now = Auth::now();
        if (is_file($p)) {
            if ((int)($v['last_access'] ?? 0) < $now - 600000) {
                Db::pdo()->prepare('UPDATE file_versions SET last_access = ?, cached = 1 WHERE id = ?')->execute([$now, $v['id']]);
            }
            return $p;
        }
        if (empty($v['store_id']) || ($v['store_key'] ?? '') === '') {
            error_log('TaskMAN blobs: version ' . ($v['id'] ?? '?') . ' has no stored copy');
            throw new HttpError(503, self::UNAVAILABLE);
        }
        // Relay: the server fetches the bytes with its own credentials. Whoever asked (an AI, the app, the portal) only
        // gets the file — never where it is kept or why that place failed (that goes to the storage status for the owner).
        try {
            $st = Storages::row((int)$v['store_id']);
            Remote::get($st, (string)$v['store_key'], $p);
            if (!empty($v['sha256']) && hash_file('sha256', $p) !== $v['sha256']) {
                @unlink($p);
                throw new HttpError(502, 'the copy in «' . $st['name'] . '» is different from what was stored (changed outside TaskMAN?)');
            }
        } catch (\Throwable $e) {
            @unlink($p);
            error_log('TaskMAN blobs: fetch of version ' . ($v['id'] ?? '?') . ' failed: ' . $e->getMessage());
            if (isset($st) && $st['kind'] !== 'agent') {
                try {
                    Storages::mark($st['id'], $e->getMessage());
                } catch (\Throwable) {
                }
            }
            throw new HttpError(503, self::UNAVAILABLE);
        }
        Db::pdo()->prepare('UPDATE file_versions SET cached = 1, last_access = ? WHERE id = ?')->execute([$now, $v['id']]);
        return $p;
    }

    /** A new version was written here: when its project keeps files elsewhere, it waits to be moved there. */
    public static function onNewVersion(string $projectId, int $versionId): void
    {
        $st = Db::pdo()->prepare('SELECT storage_id FROM projects WHERE id = ?');
        $st->execute([$projectId]);
        $sid = (int)($st->fetchColumn() ?: 0);
        Db::pdo()->prepare('UPDATE file_versions SET last_access = ?, cached = 1, move_to = ? WHERE id = ?')
            ->execute([Auth::now(), $sid > 0 ? $sid : null, $versionId]);
    }

    /** Readable, unique name of a version where it is kept: "<project>/<folder>/<name>.v<n>.<ext>". */
    public static function keyFor(array $v): string
    {
        $st = Db::pdo()->prepare('SELECT f.path, p.id AS pid, p.name, p.code FROM files f JOIN projects p ON p.id = f.project_id
                                   WHERE f.id = ?');
        $st->execute([$v['file_id']]);
        $r = $st->fetch() ?: ['path' => $v['file_id'], 'pid' => 'x', 'name' => 'project', 'code' => null];
        $clean = fn(string $s) => trim(preg_replace('/[<>:"|?*\\\\\x00-\x1f]+/u', '_', $s) ?? '_', " .") ?: '_';
        $project = $clean(mb_substr((string)(($r['code'] ?? '') ?: $r['name']), 0, 60)) . ' ~' . substr((string)$r['pid'], 0, 6);
        $parts = array_map($clean, explode('/', (string)$r['path']));
        $file = array_pop($parts);
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        $base = $ext === '' ? $file : substr($file, 0, -strlen($ext) - 1);
        $name = $base . '.v' . (int)$v['version_no'] . ($ext === '' ? '' : '.' . $ext);
        return implode('/', [$project, ...$parts, $name]);
    }

    public static function cacheMb(int $uid): int
    {
        $s = Settings::get($uid, 'storage');
        return max(0, (int)(is_array($s) ? ($s['cache_mb'] ?? self::DEFAULT_CACHE_MB) : self::DEFAULT_CACHE_MB));
    }

    /** Bytes of cached copies of files that are kept elsewhere (the part the cache limit applies to). */
    public static function cacheUse(int $uid): int
    {
        $st = Db::pdo()->prepare('SELECT COALESCE(SUM(v.size),0) FROM file_versions v JOIN files f ON f.id = v.file_id
                                   WHERE f.user_id = ? AND v.cached = 1 AND v.store_id IS NOT NULL AND v.move_to IS NULL');
        $st->execute([$uid]);
        return (int)$st->fetchColumn();
    }

    /**
     * Move waiting versions (upload to their place, or bring them back here), then trim the cache. Runs from the timed
     * work, "sync now", and in small steps after uploads. Returns what it did.
     */
    public static function pump(int $uid, float $budget = 20.0): array
    {
        @set_time_limit((int)$budget + 60);
        $end = microtime(true) + $budget;
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT v.* FROM file_versions v JOIN files f ON f.id = v.file_id
                              WHERE f.user_id = ? AND v.move_to IS NOT NULL AND v.move_tries < ? ORDER BY v.id LIMIT 300');
        $st->execute([$uid, self::MAX_TRIES]);
        $done = 0;
        $failed = 0;
        $waiting = 0;
        $broken = [];
        foreach ($st->fetchAll() as $v) {
            if (microtime(true) > $end) {
                break;
            }
            $to = (int)$v['move_to'];
            if ($to > 0 && isset($broken[$to])) {
                continue;
            }
            try {
                if ($to === (int)($v['store_id'] ?? 0)) {
                    $pdo->prepare('UPDATE file_versions SET move_to = NULL, move_error = NULL WHERE id = ?')->execute([$v['id']]);
                    continue;
                }
                $target = $to > 0 ? Storages::row($to) : null;
                if ($target !== null && (int)$target['deleted'] === 1) {
                    throw new HttpError(404, 'storage was removed');
                }
                $local = self::path($uid, $v); // fetched from the old place when needed
                if ($target === null) {
                    $pdo->prepare('UPDATE file_versions SET store_id = NULL, store_key = NULL, move_to = NULL, move_error = NULL,
                                   cached = 1, move_tries = 0 WHERE id = ?')->execute([$v['id']]);
                    $done++;
                    continue;
                }
                if ($target['kind'] === 'agent') {
                    $waiting++; // the computer takes it itself while the storage app runs
                    continue;
                }
                $key = Remote::put($target, $local, self::keyFor($v));
                $pdo->prepare('UPDATE file_versions SET store_id = ?, store_key = ?, move_to = NULL, move_error = NULL, move_tries = 0
                                WHERE id = ?')->execute([$target['id'], $key, $v['id']]);
                Storages::mark($target['id'], null);
                $done++;
            } catch (\Throwable $e) {
                $failed++;
                $msg = $e->getMessage();
                $pdo->prepare('UPDATE file_versions SET move_tries = move_tries + 1, move_error = ? WHERE id = ?')
                    ->execute([mb_substr($msg, 0, 255), $v['id']]);
                if ($to > 0) {
                    $broken[$to] = true; // one failure per place per run: it is probably down
                    try {
                        Storages::mark($to, $msg);
                    } catch (\Throwable) {
                    }
                }
            }
        }
        return ['moved' => $done, 'failed' => $failed, 'waiting_for_computer' => $waiting, 'evicted' => self::evict($uid)];
    }

    /** Remove the least recently used cached copies of files kept elsewhere until the cache fits its limit. */
    public static function evict(int $uid): int
    {
        $limit = self::cacheMb($uid) * 1024 * 1024;
        $use = self::cacheUse($uid);
        if ($use <= $limit) {
            return 0;
        }
        $st = Db::pdo()->prepare('SELECT v.id, v.size, v.stored_path FROM file_versions v JOIN files f ON f.id = v.file_id
                                   WHERE f.user_id = ? AND v.cached = 1 AND v.store_id IS NOT NULL AND v.move_to IS NULL
                                   ORDER BY COALESCE(v.last_access, v.created_at) ASC LIMIT 2000');
        $st->execute([$uid]);
        $n = 0;
        $upd = Db::pdo()->prepare('UPDATE file_versions SET cached = 0 WHERE id = ?');
        foreach ($st->fetchAll() as $v) {
            if ($use <= $limit) {
                break;
            }
            @unlink(self::local($uid, $v));
            $upd->execute([$v['id']]);
            $use -= (int)$v['size'];
            $n++;
        }
        return $n;
    }
}
