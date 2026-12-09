<?php

declare(strict_types=1);

namespace TaskMan;

/** 1.7 comments on a task (task_comments, synced). Anyone who may comment on the task (Actor::taskRight ≥ comment). */
final class TaskComments
{
    public const KINDS = ['text', 'voice', 'photo'];

    public static function add(Actor $a, string $taskId, array $in): array
    {
        $a->require('write');
        $t = Tasks::get($a, $taskId);
        $a->requireTask($t, 'comment');
        $kind = in_array($in['kind'] ?? 'text', self::KINDS, true) ? (string)($in['kind'] ?? 'text') : 'text';
        $body = Util::str($in, 'body', 20000);
        $att = Util::id($in, 'attachment_id', false);
        if (($body === null || $body === '') && $att === null) {
            throw new HttpError(400, "'body' is required");
        }
        if ($att !== null) {
            $st = Db::pdo()->prepare('SELECT task_id FROM attachments WHERE id = ? AND user_id = ? AND deleted = 0');
            $st->execute([$att, $a->userId]);
            $at = $st->fetchColumn();
            if ($at === false || ($at !== null && $at !== $t['id'])) {
                throw new HttpError(404, 'attachment not found on this task');
            }
        }
        $id = Sync::uuid();
        Atomic::run($a->userId, function () use ($a, $t, $id, $body, $kind, $att) {
            Sync::serverInsert('task_comments', [
                'id' => $id, 'user_id' => $a->userId, 'task_id' => $t['id'], 'project_id' => $t['project_id'],
                'body' => $body, 'kind' => $kind, 'attachment_id' => $att, 'author_id' => $a->personId(),
                'author_name' => mb_substr($a->name, 0, 64),
            ]);
            History::log($a, $t['project_id'], $t['id'], 'task_comment', mb_substr((string)$body, 0, 200));
        });
        self::mentions($a, $t['id'], (string)$body);
        return ['ok' => true, 'comment_id' => $id, 'task_id' => $t['id']];
    }

    /** @mentions in a new comment are sent by the scheduling group's Notify (when installed); never breaks the write. */
    public static function mentions(Actor $a, string $taskId, string $body): void
    {
        if ($body === '' || !class_exists(Notify::class) || !method_exists(Notify::class, 'mentions')) {
            return;
        }
        try {
            Notify::mentions($a->userId, $taskId, $body, $a->personId());
        } catch (\Throwable $e) {
            error_log('TaskComments mentions: ' . $e->getMessage());
        }
    }

    public static function list(Actor $a, string $taskId, array $in = []): array
    {
        $a->require('read');
        $t = Tasks::get($a, $taskId);
        $limit = max(1, min(500, (int)($in['limit'] ?? 100)));
        $st = Db::pdo()->prepare("SELECT id, body, kind, attachment_id, author_id, author_name, created_at, updated_at FROM task_comments
                                   WHERE task_id = ? AND user_id = ? AND deleted = 0 ORDER BY created_at DESC LIMIT $limit");
        $st->execute([$t['id'], $a->userId]);
        return ['task_id' => $t['id'], 'comments' => array_map([Util::class, 'withTime'], array_reverse($st->fetchAll()))];
    }
}
