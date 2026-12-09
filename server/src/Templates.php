<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Task templates (synced table task_templates). body:
 *  {"title","description","priority","tags","checklist":[{"t":"…"}],"subtasks":[{"title","offset_days","assignee_ids"}],
 *   "due_offset_days","remind_offsets","recurrence","assignee_ids","assign_mode","visibility"}
 * Applying creates the task (+ sub-tasks + checklist, unchecked). Dates: the task's start is `start_at` (default now) and
 * its due is `due_at`, else start + due_offset_days. A sub-task's due is the main task's due + offset_days (negative =
 * before it), or start + offset_days when the main task has no due. A template with a recurrence makes a recurring task
 * whose checklist starts unchecked on every instance (a recurring checklist).
 */
final class Templates
{
    private const DAY = 86400000;

    private static function decode(array $r): array
    {
        $b = json_decode((string)$r['body'], true);
        return ['id' => $r['id'], 'project_id' => $r['project_id'], 'name' => $r['name'], 'body' => is_array($b) ? $b : [],
            'created_at' => (int)$r['created_at'], 'updated_at' => (int)$r['updated_at']];
    }

    public static function list(Actor $a, array $in = []): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id', false);
        $st = Db::pdo()->prepare('SELECT * FROM task_templates WHERE user_id = ? AND deleted = 0' . ($pid ? ' AND (project_id = ? OR project_id IS NULL)' : '')
            . ' ORDER BY name');
        $st->execute($pid ? [$a->userId, $pid] : [$a->userId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            if ($r['project_id'] === null ? ($a->isAgent() && $a->projectIds !== null) : !$a->canProject($r['project_id'])) {
                continue;
            }
            $out[] = self::decode($r);
        }
        return ['templates' => $out];
    }

    public static function get(Actor $a, string $id): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM task_templates WHERE id = ? AND user_id = ? AND deleted = 0');
        $st->execute([$id, $a->userId]);
        $r = $st->fetch();
        if (!$r || ($r['project_id'] !== null && !$a->canProject($r['project_id'])) || ($r['project_id'] === null && $a->isAgent() && $a->projectIds !== null)) {
            throw new HttpError(404, 'template not found');
        }
        return self::decode($r);
    }

    /** Clean a template body. */
    public static function cleanBody(mixed $b): array
    {
        if (is_string($b)) {
            $b = json_decode($b, true);
        }
        if (!is_array($b)) {
            throw new HttpError(400, 'body must be an object');
        }
        $s = fn ($k, $max) => isset($b[$k]) && is_scalar($b[$k]) && trim((string)$b[$k]) !== '' ? mb_substr(trim((string)$b[$k]), 0, $max) : null;
        $out = ['title' => $s('title', 500), 'description' => $s('description', 60000)];
        if (isset($b['priority'])) {
            $out['priority'] = max(0, min(TaskSchema::PRIORITY_MAX, (int)$b['priority']));
        }
        if (isset($b['tags'])) {
            $out['tags'] = self::tags($b['tags']);
        }
        $out['checklist'] = [];
        foreach ((array)($b['checklist'] ?? []) as $c) {
            $t = is_array($c) ? (string)($c['t'] ?? $c['text'] ?? '') : (string)$c;
            if (trim($t) !== '') {
                $out['checklist'][] = ['t' => mb_substr(trim($t), 0, 500)];
            }
        }
        $out['subtasks'] = [];
        foreach ((array)($b['subtasks'] ?? []) as $c) {
            $t = is_array($c) ? trim((string)($c['title'] ?? '')) : trim((string)$c);
            if ($t === '') {
                continue;
            }
            $sub = ['title' => mb_substr($t, 0, 500)];
            if (is_array($c) && isset($c['offset_days']) && is_numeric($c['offset_days'])) {
                $sub['offset_days'] = (int)$c['offset_days'];
            }
            if (is_array($c) && isset($c['assignee_ids'])) {
                $sub['assignee_ids'] = Notify::ids($c['assignee_ids']);
            }
            $out['subtasks'][] = $sub;
        }
        if (count($out['subtasks']) > 100 || count($out['checklist']) > 200) {
            throw new HttpError(400, 'too many sub-tasks or checklist items');
        }
        if (isset($b['due_offset_days']) && is_numeric($b['due_offset_days'])) {
            $out['due_offset_days'] = (int)$b['due_offset_days'];
        }
        if (isset($b['remind_offsets'])) {
            $out['remind_offsets'] = Notify::cleanOffsets((array)$b['remind_offsets']);
        }
        if (!empty($b['recurrence'])) {
            $out['recurrence'] = Recurrence::validate($b['recurrence']);
        }
        if (isset($b['assignee_ids'])) {
            $out['assignee_ids'] = Notify::ids($b['assignee_ids']);
        }
        if (isset($b['assign_mode']) && in_array($b['assign_mode'], TaskSchema::ASSIGN_MODES, true)) {
            $out['assign_mode'] = $b['assign_mode'];
        }
        if (isset($b['visibility']) && in_array($b['visibility'], TaskSchema::VISIBILITY, true)) {
            $out['visibility'] = $b['visibility'];
        }
        return array_filter($out, fn ($v) => $v !== null);
    }

    private static function tags(mixed $v): ?string
    {
        $list = is_array($v) ? $v : explode(',', (string)$v);
        $list = array_values(array_unique(array_filter(array_map(fn ($x) => trim((string)$x), $list), fn ($x) => $x !== '')));
        return $list ? mb_substr(implode(',', $list), 0, 500) : null;
    }

    /** save_template: create (no template_id) or update; delete=true removes it. */
    public static function save(Actor $a, array $in): array
    {
        $a->require('write');
        $id = Util::id($in, 'template_id', false) ?? Util::id($in, 'id', false);
        $cur = $id ? self::get($a, $id) : null;
        if (!empty($in['delete'])) {
            if (!$cur) {
                throw new HttpError(400, 'template_id is required to delete');
            }
            self::requireWrite($a, $cur['project_id']);
            Sync::serverUpdate('task_templates', $id, ['deleted' => 1]);
            return ['ok' => true, 'template_id' => $id, 'deleted' => true];
        }
        $pid = array_key_exists('project_id', $in) ? Util::id($in, 'project_id', false) : ($cur['project_id'] ?? null);
        if ($pid !== null) {
            Projects::get($a, $pid);
        }
        self::requireWrite($a, $pid);
        if ($cur) {
            self::requireWrite($a, $cur['project_id']);
        }
        $name = Util::str($in, 'name', 255) ?? ($cur['name'] ?? null);
        $body = array_key_exists('body', $in) ? self::cleanBody($in['body']) : ($cur['body'] ?? null);
        if ($name === null || $body === null) {
            throw new HttpError(400, "'name' and 'body' are required");
        }
        $f = ['project_id' => $pid, 'name' => $name, 'body' => json_encode($body, JSON_UNESCAPED_UNICODE)];
        if ($cur) {
            Sync::serverUpdate('task_templates', $id, $f);
        } else {
            $id = Sync::uuid();
            Sync::serverInsert('task_templates', ['id' => $id, 'user_id' => $a->userId] + $f);
        }
        return ['ok' => true, 'template_id' => $id, 'template' => self::get($a, $id)];
    }

    private static function requireWrite(Actor $a, ?string $pid): void
    {
        $a->require('write');
        if ($pid !== null) {
            $a->requireLevel($pid, 'editor');
        } elseif ($a->isAgent() && $a->projectIds !== null) {
            throw new HttpError(403, 'no access to project-less templates');
        }
    }

    /** apply_template → the created task ids (main task first). */
    public static function apply(Actor $a, array $in): array
    {
        $a->require('write');
        $tpl = self::get($a, Util::id($in, 'template_id'));
        $b = $tpl['body'];
        $pid = array_key_exists('project_id', $in) ? Util::id($in, 'project_id', false) : $tpl['project_id'];
        if ($pid !== null) {
            Projects::get($a, $pid);
            $a->requireLevel($pid, 'editor');
        } elseif ($a->isAgent() && $a->projectIds !== null) {
            throw new HttpError(403, 'no access to project-less tasks');
        }
        $now = Auth::now();
        $start = isset($in['start_at']) && $in['start_at'] !== '' ? Util::time($in['start_at']) : null;
        $due = isset($in['due_at']) && $in['due_at'] !== '' ? Util::time($in['due_at']) : null;
        if ($due === null && isset($b['due_offset_days'])) {
            $due = Jalali::ms(Jalali::at(($start ?? $now) + $b['due_offset_days'] * self::DAY)->setTime(17, 0));
        }
        $assignees = array_key_exists('assignee_ids', $in) ? Notify::ids($in['assignee_ids']) : ($b['assignee_ids'] ?? []);
        $assignees = self::allowedAssignees($a, $pid, $assignees);
        $visibility = $b['visibility'] ?? 'private';
        if ($pid === null && $visibility === 'private' && count($assignees) > 1) {
            $assignees = array_slice($assignees, 0, 1);
        }
        $me = $a->isAgent() ? null : $a->personId();
        $title = Util::str($in, 'title', 500) ?? ($b['title'] ?? $tpl['name']);
        $checklist = array_map(fn ($c) => ['id' => substr(bin2hex(random_bytes(4)), 0, 8), 't' => $c['t'], 'd' => false], $b['checklist'] ?? []);
        $rec = isset($b['recurrence']) ? Recurrence::validate($b['recurrence'], $due) : null;
        $common = ['user_id' => $a->userId, 'project_id' => $pid, 'kind' => $pid ? 'project' : 'general', 'visibility' => $visibility,
            'created_by' => $a->name, 'created_by_id' => $me, 'template_id' => $tpl['id'], 'source' => $a->isAgent() ? 'agent' : 'manual',
            'processed_at' => $now, 'status' => 'todo'];
        $mainId = Sync::uuid();
        $main = $common + ['id' => $mainId, 'parent_id' => null, 'title' => $title, 'description' => $b['description'] ?? null,
            'priority' => $b['priority'] ?? 1, 'tags' => $b['tags'] ?? null, 'due_at' => $due, 'start_at' => $start,
            'checklist' => $checklist ? json_encode($checklist, JSON_UNESCAPED_UNICODE) : null,
            'remind_offsets' => isset($b['remind_offsets']) ? json_encode($b['remind_offsets']) : null,
            'recurrence' => $rec ? json_encode($rec, JSON_UNESCAPED_UNICODE) : null,
            'assignee_ids' => $assignees ? json_encode($assignees) : null, 'assign_mode' => $b['assign_mode'] ?? 'first',
            'assigned_by_id' => $assignees ? $me : null, 'sort_order' => self::nextOrder($a->userId, $pid, null)];
        $rows = [$main];
        $i = 0;
        foreach ($b['subtasks'] ?? [] as $s) {
            $sDue = isset($s['offset_days']) ? ($due ?? ($start ?? $now)) + $s['offset_days'] * self::DAY : null;
            $sAs = self::allowedAssignees($a, $pid, $s['assignee_ids'] ?? $assignees);
            if ($pid === null && $visibility === 'private' && count($sAs) > 1) {
                $sAs = array_slice($sAs, 0, 1);
            }
            $rows[] = $common + ['id' => Sync::uuid(), 'parent_id' => $mainId, 'title' => $s['title'], 'priority' => $b['priority'] ?? 1,
                'due_at' => $sDue, 'assignee_ids' => $sAs ? json_encode($sAs) : null, 'assigned_by_id' => $sAs ? $me : null,
                'assign_mode' => 'first', 'sort_order' => ++$i];
        }
        $ids = [];
        Atomic::run($a->userId, function () use ($rows, &$ids) {
            foreach ($rows as $r) {
                Sync::serverInsert('tasks', $r);
                $ids[] = $r['id'];
            }
        });
        History::log($a, $pid, $mainId, 'task_created', 'از الگو «' . $tpl['name'] . '»: ' . $title);
        $st = Db::pdo()->prepare('SELECT * FROM tasks WHERE id = ?');
        foreach ($rows as $r) {
            $st->execute([$r['id']]);
            if ($t = $st->fetch()) {
                TaskEvents::created($a, $t);
                TaskEvents::assigned($a, $t, Notify::ids($t['assignee_ids']));
            }
        }
        return ['ok' => true, 'task_id' => $mainId, 'task_ids' => $ids, 'project_id' => $pid];
    }

    /** Only people who can see the project (any workspace person for project-less tasks). @return list<int> */
    private static function allowedAssignees(Actor $a, ?string $pid, array $ids): array
    {
        $out = [];
        foreach (Notify::ids($ids) as $id) {
            $st = Db::pdo()->prepare('SELECT id, owner_id, role FROM users WHERE id = ? AND (id = ? OR owner_id = ?) AND disabled = 0');
            $st->execute([$id, $a->userId, $a->userId]);
            $u = $st->fetch();
            if (!$u) {
                throw new HttpError(400, "person $id is not in this workspace");
            }
            if ($pid !== null && $u['owner_id'] !== null && $u['role'] !== 'admin' && !isset(Members::levels($id)[$pid])) {
                throw new HttpError(400, "person $id cannot see this project");
            }
            $out[] = $id;
        }
        return $out;
    }

    private static function nextOrder(int $uid, ?string $pid, ?string $parent): int
    {
        $st = Db::pdo()->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM tasks WHERE user_id = ? AND project_id <=> ? AND parent_id <=> ?');
        $st->execute([$uid, $pid, $parent]);
        return (int)$st->fetchColumn();
    }
}
