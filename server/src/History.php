<?php

declare(strict_types=1);

namespace TaskMan;

final class History
{
    public static function log(Actor $a, ?string $projectId, ?string $taskId, string $action, ?string $details = null): void
    {
        Db::pdo()->prepare('INSERT INTO workspace_events (user_id,project_id,task_id,actor,action,details,created_at) VALUES (?,?,?,?,?,?,?)')->execute([$a->userId,$projectId,$taskId,$a->name,$action,$details,Auth::now()]);
        Sync::serverInsert('history', [
            'id' => Sync::uuid(), 'user_id' => $a->userId, 'project_id' => $projectId, 'task_id' => $taskId,
            'action' => substr($action, 0, 32), 'details' => $details === null ? null : mb_substr($details, 0, 2000),
            'actor_type' => $a->type(), 'actor_name' => $a->name,
        ]);
    }

    public static function list(
        Actor $a,
        ?string $projectId,
        ?string $taskId,
        int $limit = 50,
        ?int $since = null,
        int $offset = 0
    ): array {
        $where = ['user_id = ?', 'deleted = 0'];
        $args = [$a->userId];
        if ($taskId !== null) {
            Tasks::get($a, $taskId);
            $where[] = 'task_id = ?';
            $args[] = $taskId;
        } elseif ($projectId !== null) {
            $a->requireProject($projectId);
            $where[] = 'project_id = ?';
            $args[] = $projectId;
        } elseif ($a->projectIds !== null) {
            if (!$a->projectIds) {
                return [];
            }
            $where[] = 'project_id IN (' . implode(',', array_fill(0, count($a->projectIds), '?')) . ')';
            array_push($args, ...$a->projectIds);
        }
        if ($since !== null) {
            $where[] = 'created_at > ?';
            $args[] = $since;
        }
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $st = Db::pdo()->prepare('SELECT id, project_id, task_id, action, details, actor_type, actor_name, created_at
                                    FROM history WHERE ' . implode(' AND ', $where)
            . " ORDER BY created_at DESC, id DESC LIMIT $limit OFFSET $offset");
        $st->execute($args);
        return array_map([Util::class, 'withTime'], $st->fetchAll());
    }
}
