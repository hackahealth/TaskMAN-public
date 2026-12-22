<?php

declare(strict_types=1);

namespace TaskMan;

/** Versioned project files with locks. Every write creates a new version; any version can be restored. */
final class FileStore
{
    private const BLOCKED_EXT = ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phar', 'cgi', 'pl', 'htaccess'];
    private const MAX_TEXT_READ = 1024 * 1024;
    private const MAX_BASE64_READ = 4 * 1024 * 1024;
    private const DEFAULT_BASE64_READ = 2 * 1024 * 1024;
    private const MAX_EXTRACT_CHARS = 200000;

    private static function dir(Actor $a): string
    {
        return Blobs::dir($a->userId);
    }

    public static function cleanPath(string $path): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $p) {
            $p = trim($p);
            if ($p === '..') {
                throw new HttpError(400, "'..' is not allowed in paths");
            }
            if ($p === '' || $p === '.') {
                continue;
            }
            $parts[] = $p;
        }
        if (!$parts) {
            throw new HttpError(400, 'invalid path');
        }
        $clean = implode('/', $parts);
        $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));
        if (in_array($ext, self::BLOCKED_EXT, true) || str_starts_with(basename($clean), '.ht')) {
            throw new HttpError(415, 'file type not allowed');
        }
        return mb_substr($clean, 0, 500);
    }

    private static function find(Actor $a, string $projectId, string $path): ?array
    {
        $st = Db::pdo()->prepare('SELECT * FROM files WHERE user_id = ? AND project_id = ? AND path = ? AND deleted = 0');
        $st->execute([$a->userId, $projectId, $path]);
        return $st->fetch() ?: null;
    }

    private static function byId(Actor $a, string $id): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM files WHERE user_id = ? AND id = ? AND deleted = 0');
        $st->execute([$a->userId, $id]);
        $f = $st->fetch();
        if (!$f) {
            throw new HttpError(404, 'file not found');
        }
        $a->requireProject($f['project_id']);
        return $f;
    }

    /** Resolve by file_id, or by project_id + path. */
    public static function resolve(Actor $a, array $in): array
    {
        if (!empty($in['file_id'])) {
            return self::byId($a, Util::id($in, 'file_id'));
        }
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $f = self::find($a, $pid, self::cleanPath((string)($in['path'] ?? '')));
        if (!$f) {
            throw new HttpError(404, 'file not found');
        }
        return $f;
    }

    private static function lockedByOther(Actor $a, array $f): ?string
    {
        if ($f['locked_by'] && (int)$f['locked_until'] > Auth::now() && $f['locked_by'] !== $a->name) {
            return $f['locked_by'];
        }
        return null;
    }

    public static function list(Actor $a, string $projectId, ?string $prefix = null, int $limit = 1000, int $offset = 0): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        WorkRuns::limits($a, false);
        Projects::get($a, $projectId);
        $sql = 'SELECT id, path, category, version_no, size, mime, locked_by, locked_until, updated_at FROM files
                 WHERE user_id = ? AND project_id = ? AND deleted = 0 AND version_no > 0';
        $args = [$a->userId, $projectId];
        if ($prefix) {
            $sql .= ' AND path LIKE ?';
            $args[] = addcslashes(trim($prefix, '/'), '%_\\') . '%';
        }
        $limit = max(1, min(1000, $limit));
        $offset = max(0, $offset);
        $st = Db::pdo()->prepare($sql . " ORDER BY path LIMIT $limit OFFSET $offset");
        $st->execute($args);
        $now = Auth::now();
        return array_map(function ($f) use ($now) {
            if ((int)$f['locked_until'] <= $now) {
                $f['locked_by'] = null;
                $f['locked_until'] = null;
            }
            return Util::withTime($f);
        }, $st->fetchAll());
    }

    /** Store new content (bytes) as the next version, creating the file if needed. */
    public static function store(Actor $a, string $projectId, string $path, string $bytes, ?string $mime, ?string $message, ?string $workRunId = null, array $opts = []): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'tm');
        file_put_contents($tmp, $bytes);
        try {
            return self::storeFile($a, $projectId, $path, $tmp, $mime, $message, $workRunId, $opts);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Store a file from disk as the next version (moved into storage; never loaded into memory).
     * $opts (2.1): route => apply the project's document rules to an upload to a path that holds no file yet
     * (DocIdentity::route: workspace for helper files, new version / part of an existing document, server-chosen folder),
     * dedupe => identical bytes already in the project are not stored again, place => auto|as_given (as_given: people
     * only when paths are enforced), doc_code / revision => hints when the name holds no code. Without route the file
     * is stored exactly at $path (internal callers, existing paths).
     */
    public static function storeFile(Actor $a, string $projectId, string $path, string $src, ?string $mime, ?string $message, ?string $workRunId = null, array $opts = []): array
    {
        return Atomic::run($a->userId, function () use ($a, $projectId, $path, $src, $mime, $message, $workRunId, $opts) {
            $a->require('write');
            Policy::module($a, 'documents');
            Projects::get($a, $projectId);
            $a->requireLevel($projectId, 'editor');
            $path = self::cleanPath($path);
            $requested = $path;
            $size = (int)filesize($src);
            $max = (int)Config::get('max_upload_mb') * 1024 * 1024;
            if ($size > $max) {
                throw new HttpError(413, 'file too large (max ' . Config::get('max_upload_mb') . ' MB)');
            }
            $place = DocIdentity::place($opts);
            $f = self::find($a, $projectId, $path);
            $sha = hash_file('sha256', $src);
            $plan = ['kind' => 'plain'];
            if (!$f && !empty($opts['route'])) {
                $plan = DocIdentity::route($a, $projectId, $path, $sha, $place, !empty($opts['dedupe']),
                    array_intersect_key($opts, array_flip(['doc_code', 'revision'])));
                if ($plan['kind'] === 'duplicate') {
                    $d = $plan['file'];
                    History::log($a, $projectId, null, 'file_routed', "$requested → {$d['path']} — " . $plan['reason']);
                    return ['file_id' => $d['id'], 'path' => $d['path'], 'version' => $plan['version'], 'latest_version' => (int)$d['version_no'],
                        'size' => $size, 'sha256' => $sha, 'unchanged' => true, 'duplicate_of' => $d['id'], 'requested_path' => $requested, 'reason' => $plan['reason']];
                }
                if ($plan['kind'] !== 'plain') {
                    $f = DocIdentity::target($a, $projectId, $plan, $requested);
                    $path = $f['path'] ?? ($plan['path'] ?? $requested);
                }
            }
            if ($f && ($who = self::lockedByOther($a, $f))) {
                throw new HttpError(423, "file is locked by $who");
            }
            if ($f && $f['sha256'] === $sha) {
                WriteBack::written($a, 'file', $f['id'], (int)$f['version_no']);
                $res = ['file_id' => $f['id'], 'path' => $f['path'], 'version' => (int)$f['version_no'], 'size' => $size, 'sha256' => $sha, 'unchanged' => true];
                if ($plan['kind'] !== 'plain') {
                    $res += ['requested_path' => $requested, 'reason' => $plan['reason']];
                }
                return $res;
            }
            // Preserve distinct logical documents; surface matching bytes instead of merging identities.
            $dq = Db::pdo()->prepare('SELECT id, path, version_no FROM files WHERE user_id=? AND project_id=? AND deleted=0 AND sha256=? AND path<>? LIMIT 20');
            $dq->execute([$a->userId,$projectId,$sha,$path]);
            $duplicates = $dq->fetchAll();
            $id = $f['id'] ?? Sync::uuid();
            $ver = (int)($f['version_no'] ?? 0) + 1;
            $rel = $id . '_v' . $ver . '_' . bin2hex(random_bytes(8)) . '.bin';
            $dest = self::dir($a) . '/' . $rel;
            if (!@rename($src, $dest) && !@copy($src, $dest)) {
                throw new HttpError(500, 'cannot write file');
            }
            Atomic::onRollback(static fn () => @unlink($dest));
            $mime = $mime ?: self::guessMime($path, (string)file_get_contents($dest, false, null, 0, 4096));
            $now = Auth::now();
            Db::pdo()->prepare('INSERT INTO file_versions (file_id, version_no, size, mime, sha256, stored_path, author, message, created_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$id, $ver, $size, $mime, $sha, $rel, $a->name, $message === null ? null : mb_substr($message, 0, 500), $now]);
            $versionId = (int)Db::pdo()->lastInsertId();
            $fields = ['version_no' => $ver, 'size' => $size, 'mime' => $mime, 'sha256' => $sha];
            if ($f) {
                Sync::serverUpdate('files', $id, $fields);
            } else {
                $extra = DocIdentity::insertFields($plan, $id);
                $category = $extra['_category'] ?? null;
                unset($extra['_category']);
                if ($category === null || (!empty($extra['doc_code']) && in_array($category, ['other', 'photo'], true))) {
                    $category = Documents::guessCategory($path, $mime);
                    if (!empty($extra['doc_code']) && in_array($category, ['other', 'photo'], true)) {
                        $category = 'document';
                    }
                }
                Sync::serverInsert('files', $fields + ['id' => $id, 'user_id' => $a->userId, 'project_id' => $projectId, 'path' => $path,
                    'category' => $category] + array_filter($extra, fn ($v) => $v !== null));
            }
            WriteBack::written($a, 'file', $id, $ver);
            $routed = $plan['kind'] === 'plain' ? [] : DocIdentity::after($a, $projectId, $plan, $id, $ver, $requested, $path);
            $path = $routed['routed_to'] ?? $path;
            Blobs::onNewVersion($projectId, $versionId); // after the file row exists: the storage app may pick it up at once
            History::log($a, $projectId, null, $f ? 'file_updated' : 'file_created', "$path v$ver" . ($message ? " — $message" : ''));
            try {
                TextIndex::index($a, $id, $projectId, $ver, $dest, $path, $mime);
                Revisions::onNewVersion($a, $id, $ver);
            } catch (\Throwable $e) {
                error_log('TaskMAN index: ' . $e->getMessage()); // indexing never blocks an upload
            }
            if ($a->isAgent()) {
                WorkRuns::record($a, 'file_uploaded', ['project_id' => $projectId,'path' => $path,...($workRunId ? ['work_run_id' => $workRunId] : [])], ['file_id' => $id,'version' => $ver], $projectId);
            }
            return ['file_id' => $id, 'path' => $path, 'version' => $ver, 'size' => $size, 'sha256' => $sha,
                'duplicate_content' => $duplicates, 'duplicate_policy' => 'preserve_document_identity'] + $routed;

        });
    }

    public static function write(Actor $a, array $in): array
    {
        $pid = Util::id($in, 'project_id');
        if (isset($in['content_base64'])) {
            Settings::requireBase64($a);
            $bytes = base64_decode((string)$in['content_base64'], true);
            if ($bytes === false) {
                throw new HttpError(400, 'invalid base64');
            }
        } elseif (array_key_exists('content', $in) && is_string($in['content'])) {
            $bytes = $in['content'];
        } else {
            throw new HttpError(400, "'content' (text) or 'content_base64' is required");
        }
        // 2.3: an AI writing over an existing file must name the version it edited, and may not damage the text.
        if ($a->isAgent()) {
            Projects::get($a, $pid);
            $existing = self::find($a, $pid, self::cleanPath((string)($in['path'] ?? '')));
            if ($existing) {
                WriteBack::requireBase($a, $existing, $in);
                $kind = TextGuard::kindForPath($existing['path']);
                if ($kind !== null && !isset($in['content_base64']) && (int)$existing['size'] <= 2000000) {
                    try {
                        $old = @file_get_contents(Blobs::path($a->userId, self::versionRow($existing, null)));
                    } catch (\Throwable) {
                        $old = null; // stored elsewhere and not reachable now: the version check above still holds
                    }
                    if (is_string($old) && mb_check_encoding($old, 'UTF-8')) {
                        TextGuard::enforce($a, $pid, 'file', $existing['id'], $old, $bytes, $in, $kind);
                    }
                }
            }
        }
        return self::store($a, $pid, (string)($in['path'] ?? ''), $bytes, null, Util::str($in, 'message', 500), Util::id($in, 'work_run_id', false),
            ['route' => true, 'place' => $in['place'] ?? null]);
    }

    /** multipart upload: file, project_id, path (optional; folder ending with / or full path), message */
    public static function upload(Actor $a): array
    {
        $f = $_FILES['file'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpError(400, ($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($f['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE
                ? 'file is larger than this host accepts in one request; use the chunked upload (/api/upload/chunk + /api/upload/finish)'
                : 'file upload failed');
        }
        $path = trim((string)($_POST['path'] ?? ''));
        $name = basename((string)$f['name']);
        if ($path === '' || str_ends_with($path, '/')) {
            $path .= $name;
        }
        return self::storeFile($a, Util::id($_POST, 'project_id'), $path, $f['tmp_name'], null, Util::str($_POST, 'message', 500), Util::id($_POST, 'work_run_id', false),
            ['route' => true, 'dedupe' => true, 'place' => $_POST['place'] ?? null]);
    }

    public static function versionRow(array $f, ?int $version): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM file_versions WHERE file_id = ? AND version_no = ?');
        $st->execute([$f['id'], $version ?? (int)$f['version_no']]);
        $v = $st->fetch();
        if (!$v) {
            throw new HttpError(404, 'version not found');
        }
        return $v;
    }

    /**
     * read_file. The server is the relay: wherever the project keeps its files (this server, Google Drive, Dropbox,
     * FTP/SFTP, WebDAV, S3, the user's computer), the bytes are fetched here with the server's own credentials and
     * handed to the caller. The answer never says where the file is kept.
     *   text files: content (pieces of 1 MB: offset / next_offset);
     *   other files: text extracted from them (pdf, docx, xlsx, eml …) when there is any, a download_url that needs no
     *   Authorization header, and the bytes themselves with encoding "base64" (pieces of up to 4 MB).
     */
    public static function read(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $f = self::resolve($a, $in);
        $v = self::versionRow($f, isset($in['version']) ? (int)$in['version'] : null);
        $size = (int)$v['size'];
        $ver = (int)$v['version_no'];
        $out = ['file_id' => $f['id'], 'path' => $f['path'], 'version' => $ver,
            'latest_version' => (int)$f['version_no'], 'size' => $size, 'mime' => $v['mime'],
            'author' => $v['author'], 'modified_time' => date('Y-m-d H:i', intdiv((int)$v['created_at'], 1000))];
        $enc = strtolower((string)($in['encoding'] ?? 'auto'));
        if (!in_array($enc, ['auto', 'text', 'base64'], true)) {
            throw new HttpError(400, 'encoding must be auto, text or base64');
        }
        $offset = max(0, (int)($in['offset'] ?? 0));
        if ($offset > $size) {
            throw new HttpError(400, "offset is past the end of the file ($size bytes)");
        }
        $link = DownloadLink::forVersion($a, $f, $v);
        $isText = $enc === 'text' || ($enc === 'auto' && self::looksText($f['path'], (string)$v['mime']));
        if ($enc === 'base64') {
            Settings::requireBase64($a);
            $len = (int)($in['length'] ?? self::DEFAULT_BASE64_READ);
            $len = max(1, min(self::MAX_BASE64_READ, $len));
            $bytes = self::slice(Blobs::path($a->userId, $v), $offset, $len);
            $next = $offset + strlen($bytes);
            return $out + ['encoding' => 'base64', 'offset' => $offset, 'length' => strlen($bytes),
                'content_base64' => base64_encode($bytes), 'has_more' => $next < $size, 'next_offset' => $next < $size ? $next : null,
                'sha256' => (string)$v['sha256'], 'download_url' => $link['download_url']];
        }
        if ($isText) {
            $len = max(1, min(self::MAX_TEXT_READ, (int)($in['length'] ?? self::MAX_TEXT_READ)));
            $bytes = self::slice(Blobs::path($a->userId, $v), $offset, $len);
            $next = $offset + strlen($bytes);
            if ($next < $size) {
                // do not cut a UTF-8 character: end before a trailing incomplete sequence
                $n = strlen($bytes);
                for ($i = $n - 1; $i >= max(0, $n - 4); $i--) {
                    $c = ord($bytes[$i]);
                    if (($c & 0xC0) === 0x80) {
                        continue;
                    }
                    $need = $c >= 0xF0 ? 4 : ($c >= 0xE0 ? 3 : ($c >= 0xC0 ? 2 : 1));
                    if ($i > 0 && $i + $need > $n) {
                        $bytes = substr($bytes, 0, $i);
                    }
                    break;
                }
                $next = $offset + strlen($bytes);
            }
            if ($enc === 'text' || (mb_check_encoding($bytes, 'UTF-8') && !str_contains($bytes, "\0"))) {
                $out['content'] = mb_scrub($bytes, 'UTF-8');
                if ($offset > 0 || $next < $size) {
                    $out += ['offset' => $offset, 'has_more' => $next < $size, 'next_offset' => $next < $size ? $next : null];
                }
                return $out;
            }
        }
        // binary (pdf, docx, xlsx, dwg, images, zip, audio …)
        $out['content'] = null;
        $text = TextIndex::text($f['id'], $ver);
        if ($text === null && $size <= 50 * 1024 * 1024) {
            try {
                $text = TextIndex::extract(Blobs::path($a->userId, $v), $f['path'], (string)$v['mime']);
                if ($text !== null && trim($text) !== '') {
                    TextIndex::index($a, $f['id'], $f['project_id'], $ver, Blobs::path($a->userId, $v), $f['path'], $v['mime']);
                }
            } catch (\Throwable $e) {
                error_log('TaskMAN read_file extract: ' . $e->getMessage());
                $text = null;
            }
        }
        if ($text !== null && trim($text) !== '') {
            $out['text'] = mb_substr($text, 0, self::MAX_EXTRACT_CHARS);
            if (mb_strlen($text) > self::MAX_EXTRACT_CHARS) {
                $out['text_truncated'] = true;
            }
        } elseif (in_array(strtolower(pathinfo($f['path'], PATHINFO_EXTENSION)), ['pdf', 'png', 'jpg', 'jpeg', 'tif', 'tiff'], true)) {
            // say it plainly instead of returning nothing: a scan or a PDF without a readable text layer
            $out['text_status'] = 'no_readable_text';
            $out['text_hint'] = 'No readable text layer (scan or embedded glyphs). Run ocr_document on this file to get its text.';
        }
        $out['download_url'] = $link['download_url'];
        $out['download_expires_in_minutes'] = $link['expires_in_minutes'];
        $out['sha256'] = (string)$v['sha256'];
        $out['download_api'] = '/api/files/' . $f['id'] . '/download' . ($ver !== (int)$f['version_no'] ? '?version=' . $ver : '');
        $out['note'] = 'binary file' . (isset($out['text']) ? ' (its text is in "text")' : '') . '. To get the bytes (default): '
            . 'get_api_token once, then from your code sandbox GET {base_url}' . $out['download_api'] . ' with '
            . '"Authorization: Bearer <token>". Or fetch download_url (no header needed).';
        return $out;
    }

    private static function looksText(string $path, string $mime): bool
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ['pdf', 'docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'zip', 'rar', '7z', 'dwg', 'dxf', 'png', 'jpg',
            'jpeg', 'gif', 'webp', 'mp3', 'm4a', 'ogg', 'wav', 'mp4', 'eml', 'msg'], true)) {
            return in_array($ext, ['dxf'], true); // dxf is text
        }
        return true; // decided by the bytes themselves
    }

    private static function slice(string $path, int $offset, int $len): string
    {
        $bytes = @file_get_contents($path, false, null, $offset, $len);
        if ($bytes === false) {
            throw new HttpError(503, Blobs::UNAVAILABLE);
        }
        return $bytes;
    }

    public static function download(Actor $a, string $id, ?int $version): never
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $f = self::byId($a, $id);
        $v = self::versionRow($f, $version);
        Http::sendFile(Blobs::path($a->userId, $v), basename($f['path']), (string)$v['mime']);
    }

    public static function history(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $f = self::resolve($a, $in);
        $st = Db::pdo()->prepare('SELECT version_no AS version, size, author, message, created_at FROM file_versions
                                   WHERE file_id = ? ORDER BY version_no DESC LIMIT 200');
        $st->execute([$f['id']]);
        return ['file_id' => $f['id'], 'path' => $f['path'], 'versions' => array_map([Util::class, 'withTime'], $st->fetchAll())];
    }

    public static function restore(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $f = self::resolve($a, $in);
        $v = self::versionRow($f, (int)($in['version'] ?? 0));
        $bytes = file_get_contents(Blobs::path($a->userId, $v));
        if ($bytes === false) {
            throw new HttpError(500, 'stored version missing');
        }
        return self::store($a, $f['project_id'], $f['path'], $bytes, $v['mime'], "restore v{$v['version_no']}");
    }

    public static function lock(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $a->require('write');
            Policy::module($a, 'documents');
            $f = self::resolve($a, $in);
            if ($who = self::lockedByOther($a, $f)) {
                throw new HttpError(423, "file is locked by $who until " . date('Y-m-d H:i', intdiv((int)$f['locked_until'], 1000)));
            }
            $minutes = max(1, min(24 * 60, (int)($in['minutes'] ?? 60)));
            $until = Auth::now() + $minutes * 60000;
            Sync::serverUpdate('files', $f['id'], ['locked_by' => $a->name, 'locked_until' => $until]);
            History::log($a, $f['project_id'], null, 'file_locked', "{$f['path']} ($minutes دقیقه)");
            $checkout = WriteBack::openForLock($a, $f, $minutes, $in);
            return ['ok' => true, 'locked_until' => date('Y-m-d H:i', intdiv($until, 1000)), 'base_version' => (int)$f['version_no']]
                + ($checkout ? ['checkout_id' => $checkout, 'writeback' => 'Save your edit with write_file(base_version='
                    . $f['version_no'] . ') — unlock_file without a new version needs no_change_reason.'] : []);

        });
    }

    public static function unlock(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $f = self::resolve($a, $in);
        // Owner of the lock or the human user (admin) may unlock.
        if (($who = self::lockedByOther($a, $f)) && !$a->can('admin')) {
            throw new HttpError(423, "file is locked by $who");
        }
        if ($a->isAgent() && WriteBack::current($a, 'file', $f['id'])) {
            // locked to edit, nothing saved yet: either save the edit or say why not
            if (mb_strlen(trim((string)($in['no_change_reason'] ?? ''))) < 10) {
                throw new HttpError(409, "you locked {$f['path']} to edit it but saved no new version. Save your edited version "
                    . "first (write_file with base_version={$f['version_no']}, or the upload API for binary files), or pass "
                    . 'no_change_reason if nothing needed to change.');
            }
            WriteBack::release($a, ['file_id' => $f['id'], 'reason' => (string)$in['no_change_reason']]);
        }
        Sync::serverUpdate('files', $f['id'], ['locked_by' => null, 'locked_until' => null]);
        History::log($a, $f['project_id'], null, 'file_unlocked', $f['path']);
        return ['ok' => true];
    }

    public static function delete(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $f = self::resolve($a, $in);
        if ($who = self::lockedByOther($a, $f)) {
            throw new HttpError(423, "file is locked by $who");
        }
        return Atomic::run($a->userId, function () use ($a, $f, $in) {
            $parts = empty($f['doc_parent_id']) ? DocIdentity::parts($a, $f['id']) : [];
            if ($parts && empty($in['with_parts'])) {
                throw new HttpError(409, 'this document has ' . count($parts) . ' part(s) (native files / sheets): pass with_parts:true to delete them too, or move them first (document_parts lists them)');
            }
            foreach ($parts as $p) {
                Sync::serverUpdate('files', $p['id'], ['deleted' => 1]);
                History::log($a, $f['project_id'], null, 'file_deleted', $p['path'] . ' (part of ' . $f['path'] . ')');
            }
            Sync::serverUpdate('files', $f['id'], ['deleted' => 1]);
            History::log($a, $f['project_id'], null, 'file_deleted', $f['path']);
            return ['ok' => true] + ($parts ? ['deleted_parts' => array_column($parts, 'id')] : []);
        });
    }

    public static function guessMime(string $path, string $bytes): string
    {
        $map = ['md' => 'text/markdown', 'txt' => 'text/plain', 'json' => 'application/json', 'csv' => 'text/csv',
            'html' => 'text/html', 'js' => 'text/javascript', 'css' => 'text/css', 'py' => 'text/x-python',
            'dart' => 'text/plain', 'yaml' => 'text/yaml', 'yml' => 'text/yaml', 'xml' => 'application/xml',
            'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'dwg' => 'image/vnd.dwg', 'zip' => 'application/zip'];
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (isset($map[$ext])) {
            return $map[$ext];
        }
        return mb_check_encoding($bytes, 'UTF-8') ? 'text/plain' : 'application/octet-stream';
    }
}
