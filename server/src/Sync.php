<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Offline-first sync.
 *  - push: client sends changed rows; each row is accepted when its updated_at is
 *    newer-or-equal to the stored one (last-write-wins). Accepted rows get a new server rev.
 *  - pull: client sends its last cursor (rev); server returns every row with rev > cursor.
 * 1.7: tasks and everything hanging off a task (attachments, comments, time entries, dependencies) are authorized per
 * row through the task (Actor::taskRight), so general/private tasks and assignees work for members.
 */
final class Sync
{
    /** table => columns the client may write via sync (besides id, updated_at, deleted). */
    public const TABLES = [
        'project_folders' => ['parent_id', 'name', 'color', 'sort_order', 'created_at'],
        'projects' => ['name', 'description', 'type', 'color', 'status', 'code', 'client_code', 'client_name', 'profile',
            'created_at','file_view', 'folder_id', 'sort_order', 'pinned'],
        'tasks' => ['project_id', 'parent_id', 'title', 'description', 'status', 'priority', 'due_at',
            'source', 'source_ref', 'sort_order', 'assignee_type', 'assignee_name', 'result', 'created_by',
            'completed_at', 'created_at',
            'kind', 'visibility', 'assignee_ids', 'assign_mode', 'watcher_ids', 'start_at', 'estimate_min', 'starred',
            'blocked_reason', 'recurrence', 'recur_from_id', 'remind_offsets', 'remind_at', 'checklist', 'tags', 'template_id'],
        'contacts' => ['project_id', 'name', 'phone', 'role', 'created_at'],
        'history' => ['project_id', 'task_id', 'action', 'details', 'created_at'],
        'memories' => ['project_id', 'kind', 'content', 'tags', 'source', 'pinned', 'created_at'],
        'attachments' => ['task_id', 'kind', 'file_name', 'mime', 'size', 'phone', 'created_at'],
        'task_comments' => ['task_id', 'body', 'kind', 'attachment_id', 'created_at'],
        'time_entries' => ['task_id', 'started_at', 'ended_at', 'seconds', 'note', 'created_at'],
        'task_links' => ['task_id', 'depends_on_id', 'lag_days', 'created_at'],
        'task_templates' => ['project_id', 'name', 'body', 'created_at'],
    ];

    /** Pulled but never written by sync (server-managed). */
    private const READ_ONLY_TABLES = [
        'files' => ['project_id', 'path', 'version_no', 'size', 'mime', 'sha256', 'locked_by', 'locked_until',
            'category', 'doc_code', 'client_doc_code', 'doc_title', 'revision', 'doc_status', 'needs_review', 'needs_review_reason',
            'created_at'],
    ];

    /** Server-managed columns returned on pull. */
    private const EXTRA_OUT = [
        'projects' => ['brief', 'brief_updated_at', 'brief_author','date_basis','timezone'],
        'tasks' => ['claimed_until', 'processed_at', 'desc_changed_at', 'review_state', 'review_by', 'review_note', 'ai_kind',
            'done_by', 'done_ids', 'created_by_id', 'assigned_by_id', 'time_spent_sec', 'gcal_event_id', 'delay_risk'],
        'history' => ['actor_type', 'actor_name'],
        'memories' => ['author'],
        'attachments' => ['stored_path'],
        'task_comments' => ['project_id', 'author_id', 'author_name'],
        'time_entries' => ['project_id', 'person_id'],
        'task_links' => ['project_id'],
    ];

    /** Tables whose rows belong to a task and are authorized through it. */
    private const TASK_CHILDREN = ['attachments', 'task_comments', 'time_entries', 'task_links'];

    /** Task columns an assignee (or anyone with "work" right) may change; anything else needs "edit". */
    private const WORK_COLUMNS = ['status', 'checklist', 'blocked_reason', 'completed_at'];

    public static function push(Actor $a, array $body): array
    {
        return Atomic::run($a->userId, function () use ($a, $body) {
            $a->require('write');
            WorkRuns::limits($a, false);
            $pdo = Db::pdo();
            $accepted = 0;
            $rejected = 0;
            $results = [];

            try {
                foreach (self::TABLES as $table => $cols) {
                    foreach (($body[$table] ?? []) as $row) {
                        if (!is_array($row) || !self::validId($row['id'] ?? null)) {
                            $rejected++;
                            continue;
                        }
                        $pdo->exec('SAVEPOINT taskman_sync_row');
                        try {
                            $ok = self::upsert($a, $table, $cols, $row);
                            $reason = $ok ? null : 'conflict_or_permission';
                        } catch (HttpError $e) {
                            $ok = false;
                            $reason = $e->getMessage();
                        }
                        if (!$ok) {
                            $pdo->exec('ROLLBACK TO SAVEPOINT taskman_sync_row');
                        }
                        $pdo->exec('RELEASE SAVEPOINT taskman_sync_row');
                        $results[$table][] = ['id' => $row['id'],'accepted' => $ok,'reason' => $reason];
                        if ($ok) {
                            $accepted++;
                        } else {
                            $rejected++;
                        }
                    }
                }

            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            return ['accepted' => $accepted, 'skipped' => $rejected, 'results' => $results];

        });
    }

    private static function upsert(Actor $a, string $table, array $cols, array $row): bool
    {
        $uid = $a->userId;
        $pdo = Db::pdo();
        $st = $pdo->prepare("SELECT * FROM `$table` WHERE id = ? FOR UPDATE");
        $st->execute([$row['id']]);
        $cur = $st->fetch();
        Policy::module($a, Policy::tableModule($table));
        if ($cur && (int)$cur['user_id'] !== $uid) {
            return false;
        }
        if ($cur && $table === 'history') {
            return $a->canProject($cur['project_id']);
        } // append-only activity
        $v17 = $table === 'tasks' || $table === 'project_folders' || $table === 'task_templates' || in_array($table, self::TASK_CHILDREN, true);
        if ($cur && !$v17) {
            $a->requireProject($table === 'projects' ? $row['id'] : ($cur['project_id'] ?? null));
        }
        if ($cur && (!isset($row['base_rev']) || (int)$row['base_rev'] !== (int)$cur['rev'])) {
            return false;
        }
        $updatedAt = (int)($row['updated_at'] ?? 0);
        if ($table === 'tasks' && $a->isAgent() && ($row['status'] ?? '') === 'done') {
            throw new HttpError(422, 'use complete_task with a report');
        }
        $set = [];    // server-managed values written with the row
        $after = [];  // work to do once the row is stored
        if ($v17) {
            $r = self::authorizeV17($a, $table, $cur ?: null, $row, $cols);
            if ($r === false) {
                return false;
            }
            [$set, $after, $projectId] = $r;
        } else {
            if ($table === 'projects' && !$cur) {
                Policy::createProject($a);
            }
            if (!empty($row['file_view']) && !in_array($row['file_view'], FileBrowser::VIEWS, true)) {
                throw new HttpError(400, 'invalid document view');
            }
            $projectId = $table === 'projects' ? $row['id'] : ($row['project_id'] ?? null);
            if (!($table === 'projects' && !$cur) && !$a->canProject($projectId)) {
                return false;
            }
            if ($a->levels !== null) {
                // Members: editors may change project content, only managers the project itself; none may create projects.
                $lvl = $a->level($projectId);
                if (!empty($row['deleted']) && $lvl !== 'manager' && $table !== 'history') {
                    return false;
                }
                if (!(($table === 'projects' && !$cur) && Policy::permissions($a)['create_project']) && ($lvl === null || ($table === 'projects' ? $lvl !== 'manager' && $cur : $lvl === 'viewer'))) {
                    return false;
                }
            }
            if ($table !== 'projects' && $projectId !== null) {
                Projects::get($a, $projectId);
            }
        }
        $rev = Db::nextRev();
        $values = ['id' => $row['id'], 'user_id' => $uid, 'updated_at' => Auth::now(),
            'deleted' => !empty($row['deleted']) ? 1 : 0, 'rev' => $rev];
        foreach ($cols as $c) {
            if (array_key_exists($c, $row)) {
                $values[$c] = is_bool($row[$c]) ? (int)$row[$c] : $row[$c];
            }
        }
        foreach ($set as $k => $v) {
            $values[$k] = $v;
        }
        if (!isset($values['created_at'])) {
            $values['created_at'] = $updatedAt;
        }
        if ($table === 'projects' && isset($values['file_view'])) {
            $values['file_view_confirmed'] = 1;
        }
        if ($table === 'projects' && array_key_exists('profile', $values)) {
            try {
                $values['profile'] = Projects::profileJson($values['profile']);
            } catch (HttpError) {
                unset($values['profile']); // a malformed profile never blocks the rest of the sync
            }
        }
        if ($table === 'projects') {
            foreach (['sort_order', 'pinned'] as $k) {
                if (array_key_exists($k, $values)) {
                    $values[$k] = (int)$values[$k];
                }
            }
        }
        if ($table === 'history') {
            $values['actor_type'] = $a->type();
            $values['actor_name'] = $a->name;
        }
        if ($table === 'memories') {
            $values['author'] = $a->name;
        }
        if ($table === 'tasks' && array_key_exists('description', $values)
            && trim((string)$values['description']) !== trim((string)($cur['description'] ?? ''))) {
            $values['desc_changed_at'] = $updatedAt;
        }
        if ($table === 'memories' && $cur) {
            MemoryLedger::snapshot($cur);
        }
        if ($cur) {
            // an update may carry only the changed columns (1.7 clients); NOT NULL columns keep their stored values
            unset($values['id'], $values['user_id']);
            if (!array_key_exists('created_at', $row)) {
                unset($values['created_at']);
            }
            $pdo->prepare(sprintf('UPDATE `%s` SET %s WHERE id = ? AND user_id = ?', $table,
                implode(',', array_map(fn ($n) => "`$n` = ?", array_keys($values)))))
                ->execute([...array_values($values), $row['id'], $uid]);
        } else {
            $names = array_keys($values);
            $pdo->prepare(sprintf(
                'INSERT INTO `%s` (%s) VALUES (%s)',
                $table,
                implode(',', array_map(fn ($n) => "`$n`", $names)),
                implode(',', array_fill(0, count($names), '?'))
            ))->execute(array_values($values));
        }
        if ($table === 'memories') {
            $pdo->prepare('UPDATE memories SET version_no=?,state=? WHERE id=?')->execute([$cur ? (int)$cur['version_no'] + 1 : 1,$a->isAgent() ? 'proposed' : 'confirmed',$row['id']]);
        }
        if ($table === 'projects' && !$cur && $a->memberId !== null) {
            $pdo->prepare("REPLACE INTO project_members (project_id,member_id,level,created_at) VALUES (?,?,'manager',?)")->execute([$row['id'],$a->memberId,Auth::now()]);
        }
        if ($table === 'tasks' && (!$cur || array_key_exists('title', $values) || array_key_exists('description', $values))) {
            Ai::applyDefault($uid, (string)$row['id'], $a);
        }
        if ($table === 'memories' && !$cur && ($values['kind'] ?? '') === 'decision' && empty($values['deleted'])) {
            Insights::onDecision($a, (string)$row['id'], $projectId, (string)($values['content'] ?? ''));
        }
        if ($table !== 'history') {
            History::log($a, $projectId, $table === 'tasks' ? $row['id'] : null, 'sync_'.$table, (string)$row['id']);
        }
        if ($a->isAgent() && $table !== 'history') {
            WorkRuns::record($a, 'sync_'.$table, ['project_id' => $projectId,...($table === 'tasks' ? ['task_id' => $row['id']] : []),...(!empty($row['work_run_id']) ? ['work_run_id' => $row['work_run_id']] : [])], [], $projectId);
        }
        foreach ($after as $fn) {
            $fn();
        }
        return true;
    }

    /**
     * Access and server-managed values for tasks, folders, templates and task children.
     * @return false|array{0:array,1:list<callable>,2:?string} [values to force, after-write callbacks, project id]
     */
    private static function authorizeV17(Actor $a, string $table, ?array $cur, array $row, array $cols): false|array
    {
        $deleting = !empty($row['deleted']) && (!$cur || empty($cur['deleted']));
        $set = [];
        $after = [];
        switch ($table) {
            case 'tasks':
                return self::authorizeTask($a, $cur, $row, $cols);

            case 'project_folders':
                if (!$a->isWorkspaceAdmin()) {
                    return false; // folders and project order are shared by the workspace: owner/admin arrange them
                }
                if (!$cur && trim((string)($row['name'] ?? '')) === '') {
                    throw new HttpError(400, 'folder name is required');
                }
                if (array_key_exists('parent_id', $row) && $row['parent_id'] !== null) {
                    ProjectOrder::checkParent($a, (string)$row['id'], (string)$row['parent_id']);
                }
                return [$set, $after, null];

            case 'task_templates':
                $pids = array_unique(array_filter([$cur['project_id'] ?? null, array_key_exists('project_id', $row) ? $row['project_id'] : ($cur['project_id'] ?? null)], fn ($p) => $p !== null));
                if (!$pids && $a->restricted) {
                    return false;
                }
                foreach ($pids as $pid) {
                    if (!$a->canProject($pid)) {
                        return false;
                    }
                    if ($a->levels !== null) {
                        $a->requireLevel($pid, 'editor');
                    }
                    Projects::get($a, $pid);
                }
                if (!$cur && trim((string)($row['name'] ?? '')) === '') {
                    throw new HttpError(400, 'template name is required');
                }
                if (array_key_exists('body', $row)) {
                    $body = is_string($row['body']) ? json_decode($row['body'], true) : $row['body'];
                    if (!is_array($body)) {
                        throw new HttpError(400, 'template body must be a JSON object');
                    }
                    $set['body'] = json_encode($body, JSON_UNESCAPED_UNICODE);
                } elseif (!$cur) {
                    $set['body'] = '{}';
                }
                return [$set, $after, $pids ? end($pids) : null];
        }

        // ---- task children: authorized through their task
        $taskId = (string)($row['task_id'] ?? ($cur['task_id'] ?? ''));
        if ($cur && array_key_exists('task_id', $row) && $row['task_id'] !== $cur['task_id']) {
            if ($table !== 'attachments') {
                return false; // comments, time and links stay with their task
            }
            $a->requireTask(Tasks::get($a, (string)$cur['task_id']), 'work');
        }
        if (!self::validId($taskId)) {
            throw new HttpError(400, 'task_id is required');
        }
        $t = Tasks::get($a, strtolower($taskId));
        $set['project_id'] = $t['project_id'];
        $me = $a->personId();
        switch ($table) {
            case 'attachments':
                unset($set['project_id']);
                $a->requireTask($t, $deleting ? 'edit' : 'work');
                break;
            case 'task_comments':
                $own = $cur && (int)$cur['author_id'] === $me;
                $a->requireTask($t, !$cur || $own ? 'comment' : 'manage');
                if (!$cur) {
                    $set['author_id'] = $me;
                    $set['author_name'] = mb_substr($a->name, 0, 64);
                    if (empty($row['deleted'])) {
                        $tid = $t['id'];
                        $body = (string)($row['body'] ?? '');
                        $after[] = fn () => TaskComments::mentions($a, $tid, $body);
                    }
                }
                if (array_key_exists('kind', $row) && !in_array($row['kind'], ['text', 'voice', 'photo'], true)) {
                    $set['kind'] = 'text';
                }
                break;
            case 'time_entries':
                $own = !$cur || (int)$cur['person_id'] === $me;
                $a->requireTask($t, $own ? 'work' : 'manage');
                if (!$cur) {
                    $set['person_id'] = $me;
                }
                // sync carries ms epoch values as they are
                $ms = fn ($v) => $v === null || $v === '' ? null : (is_numeric($v) ? (int)$v : Util::time($v));
                $start = $ms($row['started_at'] ?? ($cur['started_at'] ?? null));
                if ($start === null) {
                    throw new HttpError(400, 'started_at is required');
                }
                $end = array_key_exists('ended_at', $row) ? $ms($row['ended_at']) : (isset($cur['ended_at']) ? (int)$cur['ended_at'] : null);
                $set['started_at'] = $start;
                $set['ended_at'] = $end;
                $secs = (int)($row['seconds'] ?? 0);
                $set['seconds'] = $end === null ? 0 : max(0, min(366 * 86400, $secs > 0 ? $secs : intdiv($end - $start, 1000)));
                $ids = array_unique(array_filter([$t['id'], $cur['task_id'] ?? null]));
                $after[] = function () use ($a, $ids) {
                    foreach ($ids as $id) {
                        TimeLog::recompute($a, (string)$id);
                    }
                };
                break;
            case 'task_links':
                $a->requireTask($t, 'edit');
                $dep = (string)($row['depends_on_id'] ?? ($cur['depends_on_id'] ?? ''));
                if (!self::validId($dep)) {
                    throw new HttpError(400, 'depends_on_id is required');
                }
                Tasks::get($a, strtolower($dep));
                if (!$deleting && empty($row['deleted'])) {
                    TaskLinks::assertNoCycle($a, $t['id'], strtolower($dep), (string)$row['id']);
                }
                $set['lag_days'] = max(-365, min(365, (int)($row['lag_days'] ?? ($cur['lag_days'] ?? 0))));
                $tid = $t['id'];
                $after[] = fn () => TaskLinks::recompute($a, [$tid]);
                break;
        }
        return [$set, $after, $t['project_id']];
    }

    /** @return false|array{0:array,1:list<callable>,2:?string} */
    private static function authorizeTask(Actor $a, ?array $cur, array $row, array $cols): false|array
    {
        $set = [];
        $after = [];
        $pushed = array_intersect_key($row, array_flip($cols));
        $projectId = array_key_exists('project_id', $row) ? ($row['project_id'] ?: null) : ($cur['project_id'] ?? null);
        if ($projectId !== null && !self::validId($projectId)) {
            throw new HttpError(400, 'invalid project_id');
        }
        if ($cur) {
            $right = $a->taskRight($cur);
            if ($right === null) {
                throw new HttpError(403, $cur['project_id'] !== null ? 'no access to this project' : 'no access to this task');
            }
            if (!empty($row['deleted']) && empty($cur['deleted'])) {
                $need = 'manage';
            } else {
                $changed = [];
                foreach ($pushed as $c => $v) {
                    if (!self::same($v, $cur[$c] ?? null)) {
                        $changed[] = $c;
                    }
                }
                $need = $changed && !array_diff($changed, self::WORK_COLUMNS) ? 'work' : ($changed ? 'edit' : 'work');
            }
            if (!$a->canTask($cur, $need)) {
                return false;
            }
            if ($cur['project_id'] !== $projectId) {
                // moving between projects / out of the inbox
                if ($cur['project_id'] !== null) {
                    $a->requireLevel($cur['project_id'], 'manager');
                } else {
                    $a->requireTask($cur, 'manage');
                }
            }
        }
        if (!$cur || ($cur['project_id'] !== $projectId)) {
            if ($projectId !== null) {
                if (!$a->canProject($projectId)) {
                    return false;
                }
                $lvl = $a->level($projectId);
                if ($lvl === null || $lvl === 'viewer') {
                    return false;
                }
            } elseif ($a->restricted) {
                return false;
            }
        }
        if ($projectId !== null) {
            Projects::get($a, $projectId);
        }
        $parentId = array_key_exists('parent_id', $row) ? ($row['parent_id'] ?: null) : ($cur['parent_id'] ?? null);
        if (!empty($row['parent_id'])) {
            $parent = Tasks::get($a, (string)$row['parent_id']);
            if ($parent['project_id'] !== $projectId) {
                return false;
            }
        }
        $merged = array_merge($cur ?: ['status' => 'todo', 'assign_mode' => 'first', 'visibility' => 'private', 'kind' => 'inbox',
            'created_by_id' => $a->personId()], $pushed, ['project_id' => $projectId, 'parent_id' => $parentId]);
        // kind follows the project; a project-less task is inbox unless it is general
        if ($projectId !== null) {
            $set['kind'] = 'project';
        } elseif (!in_array($merged['kind'], ['inbox', 'general'], true)) {
            $set['kind'] = 'inbox';
        }
        $merged['kind'] = $set['kind'] ?? $merged['kind'];
        foreach (['visibility' => TaskSchema::VISIBILITY, 'assign_mode' => TaskSchema::ASSIGN_MODES] as $k => $allowed) {
            if (array_key_exists($k, $pushed) && !in_array($pushed[$k], $allowed, true)) {
                throw new HttpError(400, "$k must be one of: " . implode(', ', $allowed));
            }
        }
        if (array_key_exists('status', $pushed) && !in_array($pushed['status'], Tasks::STATUSES, true)) {
            throw new HttpError(400, 'unknown status: ' . (string)$pushed['status']);
        }
        if (array_key_exists('priority', $pushed)) {
            $set['priority'] = Tasks::priority($pushed['priority']);
        }
        if (array_key_exists('starred', $pushed)) {
            $set['starred'] = !empty($pushed['starred']) ? 1 : 0;
        }
        if (array_key_exists('estimate_min', $pushed) && $pushed['estimate_min'] !== null) {
            $set['estimate_min'] = max(0, (int)$pushed['estimate_min']);
        }
        if (array_key_exists('checklist', $pushed)) {
            $set['checklist'] = Tasks::checklistJson($pushed['checklist']);
        }
        if (array_key_exists('tags', $pushed)) {
            $tags = Tasks::tagList($pushed['tags']);
            $set['tags'] = $tags ? mb_substr(implode(',', $tags), 0, 500) : null;
        }
        foreach (['recurrence', 'remind_offsets'] as $k) {
            if (array_key_exists($k, $pushed) && $pushed[$k] !== null && $pushed[$k] !== '') {
                $j = is_string($pushed[$k]) ? json_decode($pushed[$k], true) : $pushed[$k];
                if (!is_array($j)) {
                    throw new HttpError(400, "$k must be JSON");
                }
                $set[$k] = json_encode($j, JSON_UNESCAPED_UNICODE);
            }
        }
        $peopleChanged = !$cur;
        foreach (['assignee_ids', 'watcher_ids'] as $k) {
            if (array_key_exists($k, $pushed)) {
                $ids = Actor::ids($pushed[$k]);
                $set[$k] = $ids ? json_encode($ids) : null;
                $merged[$k] = $set[$k];
                $peopleChanged = $peopleChanged || !self::same($set[$k], $cur[$k] ?? null);
            }
        }
        foreach (['kind', 'visibility', 'project_id'] as $k) {
            $peopleChanged = $peopleChanged || ($cur && !self::same($merged[$k] ?? null, $cur[$k] ?? null));
        }
        if ($peopleChanged) {
            Tasks::checkPeople($a, $merged);
        }
        $oldAssignees = Actor::ids($cur['assignee_ids'] ?? null);
        $newAssignees = array_values(array_diff(Actor::ids($merged['assignee_ids'] ?? null), $oldAssignees));
        if ($newAssignees) {
            $set['assigned_by_id'] = $a->personId();
            if ($cur) {
                $keep = array_values(array_intersect(Actor::ids($cur['done_ids']), Actor::ids($merged['assignee_ids'])));
                $set['done_ids'] = $keep ? json_encode($keep) : null;
            }
        }
        if (!$cur) {
            $set['created_by_id'] = $a->personId();
        }
        // status: an assignee of an "all" task finishing records their part; reopening clears done_ids
        $status = $pushed['status'] ?? null;
        $oldStatus = $cur['status'] ?? 'todo';
        if ($status !== null && ($status !== $oldStatus || ($status === 'done' && !$cur))) {
            $base = array_merge($merged, ['status' => $oldStatus, 'done_ids' => $set['done_ids'] ?? ($cur['done_ids'] ?? null)]);
            $sc = Tasks::statusChange($a, $base, $status, false);
            $set['status'] = $sc['status'];
            $set['done_ids'] = $sc['extra']['done_ids'];
            if (array_key_exists('blocked_reason', $sc['extra']) && !array_key_exists('blocked_reason', $pushed)) {
                $set['blocked_reason'] = null;
            }
            if ($sc['status'] === 'done') {
                $set['completed_at'] = (int)($pushed['completed_at'] ?? 0) ?: Auth::now();
            } else {
                $set['completed_at'] = null;
            }
        }
        $id = (string)$row['id'];
        $after[] = function () use ($a, $cur, $id, $newAssignees) {
            $t = Db::pdo()->prepare('SELECT * FROM tasks WHERE id = ?');
            $t->execute([$id]);
            $now = $t->fetch();
            if (!$now) {
                return;
            }
            if (!$cur) {
                TaskEvents::created($a, $now);
            } elseif (!empty($now['deleted']) && empty($cur['deleted'])) {
                TaskEvents::deleted($a, $cur);
                return;
            } else {
                TaskEvents::changed($a, $cur, $now);
                if ($now['status'] !== $cur['status']) {
                    TaskEvents::status($a, $cur, (string)$now['status']);
                }
            }
            TaskEvents::assigned($a, $now, $newAssignees);
        };
        return [$set, $after, $projectId];
    }

    /** Loose equality for change detection (client values arrive as JSON: numbers, bools, strings, null). */
    private static function same(mixed $a, mixed $b): bool
    {
        if (is_bool($a)) {
            $a = (int)$a;
        }
        if (is_array($a)) {
            $a = json_encode($a, JSON_UNESCAPED_UNICODE);
        }
        if ($a === null || $b === null) {
            return ($a === null || $a === '') && ($b === null || $b === '');
        }
        return (string)$a === (string)$b;
    }

    public static function pull(Actor $a, int $since, int $limit = 2000): array
    {
        $a->require('read');
        $uid = $a->userId;
        $pdo = Db::pdo();
        $out = [];
        $maxRev = $since;
        $more = false;
        $cutAt = [];
        $maxSeen = $since;
        $modules = Policy::permissions($a)['modules'];
        $seeAll = $a->isWorkspaceAdmin() && $a->projectIds === null;
        foreach (self::TABLES + self::READ_ONLY_TABLES as $table => $cols) {
            $all = array_merge(['id', 'updated_at', 'deleted', 'rev'], $cols, self::EXTRA_OUT[$table] ?? []);
            $sel = implode(',', array_map(fn ($n) => "`$n`", array_unique($all)));
            $st = $pdo->prepare("SELECT $sel FROM `$table` WHERE user_id = ? AND rev > ? ORDER BY rev LIMIT " . ($limit + 1));
            $st->execute([$uid, $since]);
            $rows = $st->fetchAll();
            if (count($rows) > $limit) {
                $more = true;
                array_pop($rows);
                $cutAt[$table] = (int)end($rows)['rev'];
            }
            if ($rows) {
                $maxSeen = max($maxSeen, (int)end($rows)['rev']);
            }
            if (!$seeAll) {
                $rows = self::visibleRows($a, $table, $rows);
            }
            if (!in_array(Policy::tableModule($table), $modules, true) && !($table === 'projects' && Policy::projectSelector($a))) {
                $rows = [];
            }
            $out[$table] = $rows;
        }
        // If any table was truncated, the cursor must not pass the smallest truncation point.
        if ($more) {
            $maxRev = min($cutAt);
            foreach ($out as $t => $rows) {
                $out[$t] = array_values(array_filter($rows, fn ($r) => (int)$r['rev'] <= $maxRev));
            }
        } else {
            $maxRev = $maxSeen;
        }
        return ['access_stamp' => Policy::accessStamp($a), 'cursor' => $maxRev, 'more' => $more, 'changes' => $out];
    }

    /** Per-row filter for callers that do not see everything (members, project-restricted tokens). */
    private static function visibleRows(Actor $a, string $table, array $rows): array
    {
        if (!$rows) {
            return $rows;
        }
        if ($table === 'tasks') {
            return array_values(array_filter($rows, fn ($r) => $a->canSeeTask($r)));
        }
        if (in_array($table, self::TASK_CHILDREN, true)) {
            $ids = array_values(array_unique(array_filter(array_column($rows, 'task_id'))));
            $seen = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                $q = Db::pdo()->prepare('SELECT id, project_id, kind, visibility, created_by_id, assignee_ids, watcher_ids FROM tasks
                                          WHERE user_id = ? AND id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
                $q->execute([$a->userId, ...$chunk]);
                foreach ($q->fetchAll() as $t) {
                    $seen[$t['id']] = $a->canSeeTask($t);
                }
            }
            return array_values(array_filter($rows, fn ($r) => !empty($seen[$r['task_id'] ?? ''])));
        }
        if ($table === 'project_folders') {
            return $rows;
        }
        if ($table === 'task_templates') {
            return array_values(array_filter($rows, fn ($r) => $r['project_id'] === null ? !$a->restricted : $a->canProject($r['project_id'])));
        }
        if ($a->projectIds === null) {
            return $rows;
        }
        return array_values(array_filter($rows, fn ($r) => in_array(
            $table === 'projects' ? $r['id'] : ($r['project_id'] ?? null),
            $a->projectIds,
            true
        )));
    }

    public static function row(Actor $a, string $table, string $id): array
    {
        $a->require('read');
        if (!isset(self::TABLES[$table]) && !isset(self::READ_ONLY_TABLES[$table])) {
            throw new HttpError(404, 'unknown resource');
        }
        Policy::module($a, Policy::tableModule($table));
        $q = Db::pdo()->prepare("SELECT * FROM `$table` WHERE id=? AND user_id=?");
        $q->execute([$id,$a->userId]);
        $row = $q->fetch();
        if (!$row) {
            throw new HttpError(404, 'row not found');
        }
        if ($table === 'tasks') {
            $a->requireTask($row, 'view');
        } elseif (in_array($table, self::TASK_CHILDREN, true)) {
            Tasks::get($a, (string)$row['task_id']);
        } elseif ($table === 'task_templates') {
            if ($row['project_id'] === null ? $a->restricted : !$a->canProject($row['project_id'])) {
                throw new HttpError(403, 'no access to this project');
            }
        } elseif ($table !== 'project_folders') {
            $a->requireProject($table === 'projects' ? $id : ($row['project_id'] ?? null));
        }
        unset($row['user_id']);
        return $row;
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1;
    }

    /** Server-side write, bumps rev. */
    public static function serverUpdate(string $table, string $id, array $fields): void
    {
        $fields['rev'] = Db::nextRev();
        $fields['updated_at'] = Auth::now();
        $set = implode(',', array_map(fn ($n) => "`$n` = ?", array_keys($fields)));
        Db::pdo()->prepare("UPDATE `$table` SET $set WHERE id = ?")
            ->execute([...array_values($fields), $id]);
    }

    public static function serverInsert(string $table, array $fields): void
    {
        $fields['rev'] = Db::nextRev();
        $fields['updated_at'] ??= Auth::now();
        $fields['created_at'] ??= $fields['updated_at'];
        $names = array_keys($fields);
        Db::pdo()->prepare(sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s)',
            $table,
            implode(',', array_map(fn ($n) => "`$n`", $names)),
            implode(',', array_fill(0, count($names), '?'))
        ))->execute(array_values($fields));
    }

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
