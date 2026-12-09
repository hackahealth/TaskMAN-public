<?php

declare(strict_types=1);

namespace TaskMan;

final class Attachments
{
    private const ALLOWED_EXT = ['mp3', 'm4a', 'aac', 'amr', 'wav', 'ogg', 'oga', 'opus', '3gp', '3gpp', 'mp4',
        'webm', 'flac', 'mov', 'mkv', 'avi', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'pdf', 'txt', 'md', 'csv', 'json',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'dxf', 'dwg', 'rvt', 'ifc', 'skp', 'zip', 'rar', '7z'];
    public const AUDIO_EXT = ['mp3', 'm4a', 'aac', 'amr', 'wav', 'ogg', 'oga', 'opus', '3gp', '3gpp', 'mp4', 'webm', 'flac'];

    /**
     * multipart/form-data:
     *   file           (required)
     *   attachment_id  client UUID (optional; generated if absent)
     *   task_id        attach to this task (optional)
     *   phone          caller/callee number for call recordings (optional)
     *   recorded_at    ms timestamp (optional)
     */
    public static function upload(Actor $a): array
    {
        $f = $_FILES['file'] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new HttpError(400, ($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE || ($f['error'] ?? 0) === UPLOAD_ERR_FORM_SIZE
                ? 'file is larger than this host accepts in one request; use the chunked upload (/api/upload/chunk + /api/upload/finish)'
                : 'file upload failed (code ' . ($f['error'] ?? 'none') . ')');
        }
        return self::saveFile($a, $f['tmp_name'], basename((string)$f['name']), $_POST, (string)($f['type'] ?? ''));
    }

    /**
     * Store a file from disk as a task attachment.
     * $p: attachment_id?, task_id?, phone?, recorded_at?
     */
    public static function saveFile(Actor $a, string $src, string $name, array $p, string $mime = ''): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $uid = $a->userId;
        $size = (int)filesize($src);
        $max = (int)Config::get('max_upload_mb') * 1024 * 1024;
        if ($size > $max) {
            throw new HttpError(413, 'file too large (max ' . Config::get('max_upload_mb') . ' MB)');
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXT, true)) {
            throw new HttpError(415, 'file type not allowed: ' . $ext);
        }
        $id = (string)($p['attachment_id'] ?? '');
        if (!Sync::validId($id)) {
            $id = Sync::uuid();
        }
        $taskId = (string)($p['task_id'] ?? '');
        $taskId = Sync::validId($taskId) ? strtolower($taskId) : null;
        if ($taskId !== null) {
            // 1.7: through the task — assignees may attach even with view-only project access
            $a->requireTask(Tasks::get($a, $taskId), 'work');
        } elseif ($a->levels !== null) {
            throw new HttpError(403, 'attach the file to a task of a project you can edit');
        }
        $st = Db::pdo()->prepare('SELECT user_id FROM attachments WHERE id = ?');
        $st->execute([$id]);
        $owner = $st->fetchColumn();
        if ($owner !== false && (int)$owner !== $uid) {
            throw new HttpError(403, 'not yours');
        }

        Storage::privateDir(rtrim((string)Config::get('storage_dir'), '/'));
        $dir = Storage::privateDir(rtrim((string)Config::get('storage_dir'), '/') . '/' . $uid);
        $stored = $uid . '/' . $id . '.' . $ext;
        $dest = $dir . '/' . $id . '.' . $ext;
        if (!(is_uploaded_file($src) ? move_uploaded_file($src, $dest) : (@rename($src, $dest) || @copy($src, $dest)))) {
            throw new HttpError(500, 'cannot store file');
        }

        $kind = in_array($ext, self::AUDIO_EXT, true) ? (($p['kind'] ?? '') === 'voice' ? 'voice' : 'audio') : 'file';
        if (($p['kind'] ?? '') === 'photo' && in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic'], true)) {
            $kind = 'photo'; // 1.7: camera/gallery photo on a task or comment
        }
        $createdAt = (int)($p['recorded_at'] ?? 0) ?: Auth::now();
        $phone = isset($p['phone']) && $p['phone'] !== '' ? substr((string)$p['phone'], 0, 32) : null;
        $fields = ['task_id' => $taskId, 'kind' => $kind, 'file_name' => mb_substr($name, 0, 255), 'mime' => mb_substr($mime, 0, 128),
            'size' => $size, 'stored_path' => $stored, 'phone' => $phone, 'deleted' => 0];
        if ($owner === false) {
            Sync::serverInsert('attachments', $fields + ['id' => $id, 'user_id' => $uid, 'created_at' => $createdAt]);
        } else {
            Sync::serverUpdate('attachments', $id, $fields);
        }
        if ($taskId !== null) {
            $task = Tasks::get($a, $taskId);
            History::log($a, $task['project_id'], $taskId, 'task_updated', ($kind === 'voice' ? 'ویس: ' : 'پیوست: ') . $name);
            if ($kind === 'voice' && $owner === false && empty($p['transcribed'])) { // 2.1: a bot voice already transcribed needs no AI task
                Insights::onVoice($a, $task, $id, $name);
            }
        }
        return ['attachment_id' => $id, 'kind' => $kind, 'size' => $size, 'sha256' => hash_file('sha256', $dest)];
    }

    /** For AIs: an attachment's bytes as base64 (voice notes, photos; max 8 MB). */
    public static function readBase64(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $id = Util::id($in, 'attachment_id');
        $st = Db::pdo()->prepare('SELECT a.stored_path, a.file_name, a.mime, a.size, a.kind, a.task_id, t.project_id
                                    FROM attachments a LEFT JOIN tasks t ON t.id = a.task_id WHERE a.id = ? AND a.user_id = ? AND a.deleted = 0');
        $st->execute([$id, $a->userId]);
        $r = $st->fetch();
        if (!$r || !$r['stored_path']) {
            throw new HttpError(404, 'attachment not found');
        }
        self::requireAccess($a, $r['task_id']);
        if ((int)$r['size'] > 8 * 1024 * 1024) {
            throw new HttpError(413, 'larger than 8 MB; download it with GET /api/attachments/' . $id);
        }
        $path = rtrim((string)Config::get('storage_dir'), '/') . '/' . $r['stored_path'];
        $mime = (string)$r['mime'];
        if ($mime === '' || $mime === 'application/octet-stream') {
            $mime = match (strtolower(pathinfo((string)$r['file_name'], PATHINFO_EXTENSION))) {
                'm4a', 'mp4', 'aac' => 'audio/mp4', 'mp3' => 'audio/mpeg', 'ogg', 'oga', 'opus' => 'audio/ogg', 'wav' => 'audio/wav',
                'webm' => 'audio/webm', 'amr' => 'audio/amr', 'jpg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf',
                default => 'application/octet-stream',
            };
        }
        return ['attachment_id' => $id, 'file_name' => $r['file_name'], 'kind' => $r['kind'], 'mime' => $mime,
            'size' => (int)$r['size'], 'task_id' => $r['task_id'], 'content_base64' => base64_encode((string)file_get_contents($path))];
    }

    public static function download(Actor $a, string $id): never
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $uid = $a->userId;
        if (!Sync::validId($id)) {
            throw new HttpError(400, 'bad id');
        }
        $st = Db::pdo()->prepare('SELECT stored_path, file_name, mime, task_id FROM attachments WHERE id = ? AND user_id = ?');
        $st->execute([$id, $uid]);
        $r = $st->fetch();
        if (!$r || !$r['stored_path']) {
            throw new HttpError(404, 'not found');
        }
        self::requireAccess($a, $r['task_id']);
        $path = rtrim((string)Config::get('storage_dir'), '/') . '/' . $r['stored_path'];
        if (!is_file($path)) {
            throw new HttpError(404, 'file missing');
        }
        Http::sendFile($path, (string)$r['file_name'], (string)$r['mime']);
    }

    /** Attachments are authorized through their task; ones without a task belong to the inbox of the owner/admins. */
    private static function requireAccess(Actor $a, ?string $taskId): void
    {
        if ($taskId !== null) {
            $st = Db::pdo()->prepare('SELECT * FROM tasks WHERE id = ? AND user_id = ?');
            $st->execute([$taskId, $a->userId]);
            $t = $st->fetch();
            if ($t) {
                $a->requireTask($t, 'view');
                return;
            }
        }
        if (!$a->isWorkspaceAdmin()) {
            throw new HttpError(403, 'no access to this attachment');
        }
    }
}
