<?php

declare(strict_types=1);

namespace TaskMan;

final class Tasks
{
    public const STATUSES = TaskSchema::STATUSES;
    /** Statuses that still need work. */
    public const OPEN = ['todo', 'doing', 'blocked', 'review'];

    /** The row without an access check (404 when missing). */
    public static function find(Actor $a, string $id): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM tasks WHERE id = ? AND user_id = ? AND deleted = 0');
        $st->execute([$id, $a->userId]);
        $t = $st->fetch();
        if (!$t) {
            throw new HttpError(404, 'task not found');
        }
        return $t;
    }

    public static function get(Actor $a, string $id): array
    {
        $t = self::find($a, $id);
        $a->requireTask($t, 'view');
        return $t;
    }

    public static function brief(array $t): array
    {
        $o = [
            'id' => $t['id'], 'title' => $t['title'], 'status' => $t['status'], 'priority' => (int)$t['priority'],
            'source' => $t['source'],
        ];
        foreach (['description', 'due_at', 'assignee_name', 'claimed_until', 'result', 'source_ref', 'created_by',
            'start_at', 'estimate_min', 'blocked_reason', 'delay_risk'] as $k) {
            if (($t[$k] ?? null) !== null && $t[$k] !== '') {
                $o[$k] = $t[$k];
            }
        }
        $o += self::extras($t);
        $o['created_at'] = $t['created_at'];
        return Util::withTime($o);
    }

    /** 1.7 fields in API form (only what is set, so 1.6 outputs stay small). */
    public static function extras(array $t): array
    {
        $o = [];
        if (isset($t['kind']) && $t['kind'] !== 'project') {
            $o['kind'] = $t['kind'];
        }
        if (($t['kind'] ?? '') === 'general') {
            $o['visibility'] = $t['visibility'];
        }
        foreach (['assignee_ids', 'done_ids', 'watcher_ids'] as $k) {
            if ($ids = Actor::ids($t[$k] ?? null)) {
                $o[$k] = $ids;
            }
        }
        if (count($o['assignee_ids'] ?? []) > 1) {
            $o['assign_mode'] = $t['assign_mode'];
        }
        if (!empty($t['starred'])) {
            $o['starred'] = true;
        }
        if ($cl = self::checklistOf($t)) {
            $o['checklist'] = $cl;
        }
        if ($tags = self::tagList($t['tags'] ?? null)) {
            $o['tags'] = $tags;
        }
        if ((int)($t['time_spent_sec'] ?? 0) > 0) {
            $o['time_spent_sec'] = (int)$t['time_spent_sec'];
        }
        return $o;
    }

    /** @return list<array{id:string,t:string,d:bool}> */
    public static function checklistOf(array $t): array
    {
        $v = json_decode((string)($t['checklist'] ?? ''), true);
        return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    }

    /** @return list<string> */
    public static function tagList(mixed $v): array
    {
        if (is_string($v)) {
            $v = explode(',', $v);
        }
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $tag) {
            $tag = trim(str_replace(',', ' ', (string)$tag));
            if ($tag !== '') {
                $out[mb_strtolower($tag)] ??= mb_substr($tag, 0, 64);
            }
        }
        return array_values($out);
    }

    /**
     * Task tree of a project (or of the Inbox when $projectId is null).
     * @return list<array>
     */
    public static function tree(Actor $a, ?string $projectId, bool $includeDone, int $max = 500, ?string $kind = null): array
    {
        $a->require('read');
        if ($projectId !== null || $a->restricted) {
            $a->requireProject($projectId);
        }
        $args = [$a->userId];
        $sql = 'SELECT * FROM tasks WHERE user_id = ? AND deleted = 0 AND ' . ($projectId === null ? 'project_id IS NULL' : 'project_id = ?');
        if ($projectId !== null) {
            $args[] = $projectId;
        } elseif ($kind !== null && in_array($kind, ['inbox', 'general'], true)) {
            $sql .= ' AND kind = ?';
            $args[] = $kind;
        }
        $st = Db::pdo()->prepare($sql . ' ORDER BY sort_order, created_at LIMIT ' . max(1, min(2000, $max)));
        $st->execute($args);
        $rows = array_values(array_filter($st->fetchAll(), fn ($r) => $a->canSeeTask($r)));
        $byParent = [];
        $ids = [];
        foreach ($rows as $r) {
            $ids[$r['id']] = true;
        }
        foreach ($rows as $r) {
            $parent = ($r['parent_id'] && isset($ids[$r['parent_id']])) ? $r['parent_id'] : '';
            $byParent[$parent][] = $r;
        }
        $build = function (string $parent) use (&$build, $byParent, $includeDone): array {
            $out = [];
            foreach ($byParent[$parent] ?? [] as $r) {
                $children = $build($r['id']);
                if (!$includeDone && in_array($r['status'], ['done', 'cancelled'], true) && !$children) {
                    continue;
                }
                $node = self::brief($r);
                if ($children) {
                    $node['subtasks'] = $children;
                }
                $out[] = $node;
            }
            return $out;
        };
        return $build('');
    }

    public static function create(Actor $a, array $in): array
    {
        $a->require('write');
        $parentId = Util::id($in, 'parent_id', false);
        $projectId = Util::id($in, 'project_id', false);
        $parent = null;
        if ($parentId !== null) {
            $parent = self::get($a, $parentId);
            $a->requireTask($parent, 'edit');
            $projectId = $parent['project_id'];
        } elseif ($projectId !== null) {
            Projects::get($a, $projectId);
        } elseif ($a->restricted) {
            $a->requireProject(null);
        }
        if ($projectId !== null && $a->levels !== null) {
            $a->requireLevel($projectId, 'editor');
        }
        $id = Sync::uuid();
        $desc = Util::str($in, 'description', 60000);
        $now = Auth::now();
        $status = (string)($in['status'] ?? 'todo');
        if (!in_array($status, self::STATUSES, true) || ($a->isAgent() && $status === 'done')) {
            $status = 'todo';
        }
        $row = [
            'id' => $id, 'user_id' => $a->userId, 'project_id' => $projectId, 'parent_id' => $parentId,
            'title' => Util::str($in, 'title', 500, true), 'description' => $desc,
            'status' => $status, 'completed_at' => $status === 'done' ? $now : null,
            'priority' => self::priority($in['priority'] ?? 1), 'due_at' => Util::time($in['due_at'] ?? null),
            'source' => $a->isAgent() ? 'agent' : 'manual', 'sort_order' => self::nextOrder($a, $projectId, $parentId),
            'created_by' => $a->name, 'desc_changed_at' => $desc ? $now : null,
            // Tasks an agent creates are already "processed" by that agent.
            'processed_at' => $a->isAgent() ? $now : null,
            'created_by_id' => $a->personId(),
        ];
        $row += self::fields($a, $in);
        // kind: inside a project → project; sub-tasks follow their parent; otherwise inbox unless general was asked
        // (or other people were assigned: inbox items are private to their creator, so assigning makes it general).
        if ($projectId !== null) {
            $row['kind'] = 'project';
        } elseif ($parent !== null) {
            $row['kind'] = $parent['kind'] === 'general' ? 'general' : 'inbox';
            $row['visibility'] ??= $parent['visibility'];
        } elseif (($row['kind'] ?? '') !== 'general') {
            $others = array_diff(Actor::ids($row['assignee_ids'] ?? null), [$a->personId()]);
            $row['kind'] = $others ? 'general' : 'inbox';
        }
        if ($status === 'blocked' && trim((string)($row['blocked_reason'] ?? '')) === '') {
            throw new HttpError(422, "status blocked needs 'blocked_reason' (دلیل توقف را بنویسید)");
        }
        self::checkPeople($a, $row);
        if (Actor::ids($row['assignee_ids'] ?? null)) {
            $row['assigned_by_id'] = $a->personId();
        }
        Sync::serverInsert('tasks', $row);
        History::log($a, $projectId, $id, 'task_created', (string)$in['title']);
        Ai::applyDefault($a->userId, $id, $a);
        $t = self::find($a, $id);
        TaskEvents::created($a, $t);
        TaskEvents::assigned($a, $t, Actor::ids($t['assignee_ids']));
        return ['task_id' => $id, 'kind' => $t['kind']];
    }

    /**
     * 2.1 create_task (REST tool + MCP only; sync push, bot, mail keep using create()): an open task with a near-identical
     * title in the same project (or the same inbox / general scope) is returned instead of creating a second one,
     * unless allow_duplicate is true. Same answer for people and AIs; the app confirms with allow_duplicate.
     */
    public static function createUnique(Actor $a, array $in): array
    {
        if (empty($in['allow_duplicate'])) {
            $a->require('write');
            $projectId = Util::id($in, 'project_id', false);
            if (($parentId = Util::id($in, 'parent_id', false)) !== null) {
                $projectId = self::get($a, $parentId)['project_id'];
            } elseif ($projectId !== null) {
                Projects::get($a, $projectId);
            }
            $dup = self::findDuplicate($a, $projectId, (string)($in['title'] ?? ''));
            if ($dup !== null) {
                return ['created' => false, 'duplicate_of' => $dup['id'], 'title' => $dup['title'], 'status' => $dup['status'],
                    'project_id' => $projectId,
                    'hint' => 'تسک باز مشابهی وجود دارد؛ همان را به‌روز کنید (update_task / add_task_comment). '
                        . 'اگر واقعاً تسک جداگانه‌ای لازم است، دوباره با allow_duplicate:true بفرستید.'];
            }
        }
        unset($in['allow_duplicate']);
        return self::create($a, $in) + ['created' => true];
    }

    /** Title for duplicate comparison: Persian/Arabic letters, digits and ZWNJ unified; punctuation, spaces and case dropped. */
    public static function dupKey(string $t): string
    {
        $t = strtr(Search::normalize($t), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ؤ' => 'و', 'ئ' => 'ی', "\u{064B}" => '', "\u{064C}" => '',
            "\u{064D}" => '', "\u{064E}" => '', "\u{064F}" => '', "\u{0650}" => '', "\u{0651}" => '', "\u{0652}" => '']);
        return mb_strtolower(preg_replace('/[\s\p{P}\p{S}]+/u', '', $t) ?? '');
    }

    /** Equal after normalization, or one contains the other and the shorter is at least 80% of the longer. */
    public static function nearSame(string $k1, string $k2): bool
    {
        if ($k1 === '' || $k2 === '') {
            return false;
        }
        if ($k1 === $k2) {
            return true;
        }
        [$s, $l] = mb_strlen($k1) <= mb_strlen($k2) ? [$k1, $k2] : [$k2, $k1];
        return mb_strlen($s) >= 4 && str_contains($l, $s) && mb_strlen($s) / mb_strlen($l) >= 0.8;
    }

    /** An open task the actor can see, in the same project (or without a project), whose title is near-identical. */
    public static function findDuplicate(Actor $a, ?string $projectId, string $title, array $skipIds = []): ?array
    {
        $key = self::dupKey($title);
        if ($key === '') {
            return null;
        }
        $open = "'" . implode("','", self::OPEN) . "'";
        $sql = "SELECT * FROM tasks WHERE user_id = ? AND deleted = 0 AND status IN ($open) AND "
            . ($projectId === null ? 'project_id IS NULL' : 'project_id = ?') . ' ORDER BY created_at, id LIMIT 3000';
        $st = Db::pdo()->prepare($sql);
        $st->execute($projectId === null ? [$a->userId] : [$a->userId, $projectId]);
        foreach ($st->fetchAll() as $t) {
            if (!in_array($t['id'], $skipIds, true) && self::nearSame($key, self::dupKey((string)$t['title'])) && $a->canSeeTask($t)) {
                return ['id' => $t['id'], 'title' => $t['title'], 'status' => $t['status']];
            }
        }
        return null;
    }

    public static function priority(mixed $v): int
    {
        return max(0, min(TaskSchema::PRIORITY_MAX, (int)$v));
    }

    /**
     * 1.7 fields from an API/tool input → column values (only keys present in $in). Validates shapes; who may be
     * assigned and the private-task limit are checked by checkPeople() on the merged row.
     */
    public static function fields(Actor $a, array $in): array
    {
        $f = [];
        foreach (['kind' => TaskSchema::KINDS, 'visibility' => TaskSchema::VISIBILITY, 'assign_mode' => TaskSchema::ASSIGN_MODES] as $k => $allowed) {
            if (array_key_exists($k, $in) && $in[$k] !== null && $in[$k] !== '') {
                if (!in_array($in[$k], $allowed, true)) {
                    throw new HttpError(400, "$k must be one of: " . implode(', ', $allowed));
                }
                $f[$k] = $in[$k];
            }
        }
        foreach (['assignee_ids', 'watcher_ids'] as $k) {
            if (array_key_exists($k, $in)) {
                if ($in[$k] !== null && !is_array($in[$k]) && !is_string($in[$k])) {
                    throw new HttpError(400, "'$k' must be a list of user ids");
                }
                $ids = Actor::ids($in[$k]);
                $f[$k] = $ids ? json_encode($ids) : null;
            }
        }
        if (array_key_exists('start_at', $in)) {
            $f['start_at'] = Util::time($in['start_at']);
        }
        if (array_key_exists('estimate_min', $in)) {
            $f['estimate_min'] = $in['estimate_min'] === null || $in['estimate_min'] === '' ? null
                : max(0, min(1000000, (int)$in['estimate_min']));
        }
        if (array_key_exists('starred', $in)) {
            $f['starred'] = !empty($in['starred']) ? 1 : 0;
        }
        if (array_key_exists('blocked_reason', $in)) {
            $f['blocked_reason'] = Util::str($in, 'blocked_reason', 500);
        }
        if (array_key_exists('checklist', $in)) {
            $f['checklist'] = self::checklistJson($in['checklist']);
        }
        if (array_key_exists('tags', $in)) {
            $tags = self::tagList($in['tags']);
            $f['tags'] = $tags ? mb_substr(implode(',', $tags), 0, 500) : null;
        }
        return $f;
    }

    /** Validates a checklist (list or JSON text) → JSON text or null. Items without an id get a short one. */
    public static function checklistJson(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_string($v)) {
            $v = json_decode($v, true);
            if (!is_array($v)) {
                throw new HttpError(400, 'checklist must be a JSON list of {id, t, d}');
            }
        }
        if (!is_array($v) || !array_is_list($v)) {
            throw new HttpError(400, 'checklist must be a list of {id, t, d}');
        }
        if (count($v) > 200) {
            throw new HttpError(400, 'checklist: at most 200 items');
        }
        $out = [];
        $seen = [];
        foreach ($v as $item) {
            if (is_string($item)) {
                $item = ['t' => $item];
            }
            if (!is_array($item) || !is_scalar($item['t'] ?? null) || trim((string)$item['t']) === '') {
                throw new HttpError(400, 'checklist: every item needs a text (t)');
            }
            $cid = substr(preg_replace('/[^A-Za-z0-9_-]/', '', (string)($item['id'] ?? '')) ?? '', 0, 36);
            if ($cid === '' || isset($seen[$cid])) {
                $cid = bin2hex(random_bytes(4));
            }
            $seen[$cid] = true;
            $out[] = ['id' => $cid, 't' => mb_substr(trim((string)$item['t']), 0, 500), 'd' => !empty($item['d'])];
        }
        return $out ? json_encode($out, JSON_UNESCAPED_UNICODE) : null;
    }

    /**
     * Assignees and watchers must be people of this workspace who can see the task (project tasks: people with access
     * to the project; general tasks: anyone in the workspace). A private general task has at most one assignee.
     */
    public static function checkPeople(Actor $a, array $row): void
    {
        $assignees = Actor::ids($row['assignee_ids'] ?? null);
        $all = array_unique([...$assignees, ...Actor::ids($row['watcher_ids'] ?? null)]);
        if (($row['kind'] ?? '') === 'general' && ($row['visibility'] ?? 'private') === 'private' && count($assignees) > 1) {
            throw new HttpError(422, 'a private task can have only one assignee; make it a team task (visibility team) to '
                . 'assign several people / کار خصوصی فقط یک مسئول می‌تواند داشته باشد');
        }
        if (!$all) {
            return;
        }
        $people = self::people($a->userId, $row['project_id'] ?? null);
        foreach ($all as $pid) {
            if (!isset($people[$pid])) {
                throw new HttpError(422, ($row['project_id'] ?? null) !== null
                    ? "user $pid cannot see this project, so they cannot be assigned / این فرد به پروژه دسترسی ندارد"
                    : "user $pid is not a person of this workspace / این فرد عضو این فضای کاری نیست");
            }
        }
    }

    /**
     * People of the workspace (owner + enabled members). With a project: only those who can see it (owner, admins,
     * members with a grant).
     * @return array<int,array{id:int,name:string,initials:string,role:string}>
     */
    public static function people(int $owner, ?string $projectId = null): array
    {
        $st = Db::pdo()->prepare('SELECT id, owner_id, role, username, display_name, first_name, last_name, initials FROM users
                                   WHERE (id = ? OR owner_id = ?) AND disabled = 0 ORDER BY owner_id IS NOT NULL, id');
        $st->execute([$owner, $owner]);
        $granted = null;
        if ($projectId !== null) {
            $g = Db::pdo()->prepare('SELECT member_id FROM project_members WHERE project_id = ?');
            $g->execute([$projectId]);
            $granted = array_flip(array_map('intval', $g->fetchAll(\PDO::FETCH_COLUMN)));
        }
        $out = [];
        foreach ($st->fetchAll() as $u) {
            $role = $u['owner_id'] === null ? 'owner' : ($u['role'] === 'admin' ? 'admin' : 'member');
            if ($granted !== null && $role === 'member' && !isset($granted[(int)$u['id']])) {
                continue;
            }
            $full = trim(((string)$u['first_name']) . ' ' . ((string)$u['last_name']));
            $name = (string)($u['display_name'] ?: ($full !== '' ? $full : $u['username']));
            $ini = (string)($u['initials'] ?? '');
            if ($ini === '') {
                $parts = preg_split('/\s+/u', $name) ?: [$name];
                $ini = mb_strtoupper(mb_substr($parts[0], 0, 1) . (isset($parts[1]) ? mb_substr($parts[1], 0, 1) : ''));
            }
            $out[(int)$u['id']] = ['id' => (int)$u['id'], 'name' => $name, 'initials' => $ini, 'role' => $role];
        }
        return $out;
    }

    private static function nextOrder(Actor $a, ?string $projectId, ?string $parentId): int
    {
        $st = Db::pdo()->prepare('SELECT COALESCE(MAX(sort_order) + 1, 0) FROM tasks WHERE user_id = ? AND deleted = 0 AND '
            . ($parentId ? 'parent_id = ?' : 'parent_id IS NULL AND ' . ($projectId ? 'project_id = ?' : 'project_id IS NULL')));
        $args = [$a->userId];
        if ($parentId) {
            $args[] = $parentId;
        } elseif ($projectId) {
            $args[] = $projectId;
        }
        $st->execute($args);
        return (int)$st->fetchColumn();
    }

    /** @param list<string|array> $items */
    public static function createSubtasks(Actor $a, array $in): array
    {
        $a->require('write');
        $parentId = Util::id($in, 'parent_id');
        $parent = self::get($a, $parentId);
        $items = $in['subtasks'] ?? null;
        if (!is_array($items) || !$items) {
            throw new HttpError(400, "'subtasks' must be a non-empty array");
        }
        // Skip sub-tasks that already exist under this parent (same title after normalization).
        $st = Db::pdo()->prepare('SELECT id, title FROM tasks WHERE parent_id = ? AND user_id = ? AND deleted = 0');
        $st->execute([$parentId, $a->userId]);
        $existing = [];
        foreach ($st->fetchAll() as $r) {
            $existing[self::titleKey($r['title'])] = $r['id'];
        }
        $ids = [];
        $skipped = [];
        $byIndex = [];
        foreach (array_values(array_slice($items, 0, 50)) as $n => $item) {
            $item = is_array($item) ? $item : ['title' => (string)$item];
            $key = self::titleKey((string)($item['title'] ?? ''));
            if ($key !== '' && isset($existing[$key])) {
                $skipped[] = ['title' => $item['title'], 'existing_task_id' => $existing[$key], 'duplicate_of' => $existing[$key]];
                $byIndex[$n] = $existing[$key];
                continue;
            }
            // 2.1: also skip an item that repeats an open task of the project (or of the inbox / general scope).
            if (empty($in['allow_duplicate']) && empty($item['allow_duplicate'])
                && ($dup = self::findDuplicate($a, $parent['project_id'], (string)($item['title'] ?? ''), [$parentId])) !== null) {
                $skipped[] = ['title' => $item['title'], 'existing_task_id' => $dup['id'], 'duplicate_of' => $dup['id'],
                    'duplicate_title' => $dup['title'], 'status' => $dup['status']];
                $byIndex[$n] = $dup['id'];
                continue;
            }
            unset($item['allow_duplicate']);
            // Dependencies (indexes of earlier items in this list) and missing information go into the description.
            $extra = [];
            $deps = array_filter(array_map('intval', (array)($item['depends_on'] ?? [])), fn ($d) => $d >= 0 && $d < $n);
            if ($deps) {
                $names = array_map(fn ($d) => '«' . trim((string)($items[$d]['title'] ?? $items[$d] ?? '')) . '»', $deps);
                $extra[] = '**پیش‌نیاز:** ' . implode('، ', $names);
            }
            $missing = trim((string)Util::str($item, 'missing_info', 4000));
            if ($missing !== '') {
                $extra[] = '**اطلاعات ناقص / نیاز به پرسش:** ' . $missing;
            }
            if ($extra) {
                $item['description'] = trim(((string)($item['description'] ?? '')) . "\n\n" . implode("\n", $extra));
            }
            unset($item['depends_on'], $item['missing_info']);
            $id = self::create($a, $item + ['parent_id' => $parentId])['task_id'];
            $ids[] = $id;
            $byIndex[$n] = $id;
            $existing[$key] = $id;
        }
        if (!empty($in['mark_parent_processed'])) {
            self::markProcessed($a, ['task_id' => $parentId]);
        }
        return ['task_ids' => $ids, 'skipped_duplicates' => $skipped, 'project_id' => $parent['project_id']];
    }

    public static function update(Actor $a, array $in): array
    {
        $a->require('write');
        $id = Util::id($in, 'task_id');
        $t = self::get($a, $id);
        $f = [];
        // what the change needs: status/checklist = work (assignees may, even as project viewers), the rest = edit
        $nf = self::fields($a, $in);
        $need = isset($in['status']) ? 'work' : 'view';
        foreach (array_keys($nf) as $k) {
            $need = in_array($k, ['checklist', 'blocked_reason'], true) && $need !== 'edit' ? 'work' : 'edit';
        }
        foreach (['title', 'description', 'priority', 'due_at'] as $k) {
            if (array_key_exists($k, $in)) {
                $need = 'edit';
            }
        }
        if ($need !== 'view') {
            $a->requireTask($t, $need);
        }
        if (isset($nf['kind'])) {
            if (($t['project_id'] === null) === ($nf['kind'] === 'project')) {
                throw new HttpError(400, $t['project_id'] === null
                    ? 'move the task into a project with assign_project' : 'a project task keeps kind project');
            }
        }
        $merged = array_merge($t, $nf);
        if (array_intersect(array_keys($nf), ['assignee_ids', 'watcher_ids', 'kind', 'visibility'])) {
            self::checkPeople($a, $merged);
        }
        $newAssignees = [];
        if (array_key_exists('assignee_ids', $nf)) {
            $ids = Actor::ids($nf['assignee_ids']);
            $newAssignees = array_values(array_diff($ids, Actor::ids($t['assignee_ids'])));
            if ($newAssignees) {
                $nf['assigned_by_id'] = $a->personId();
            }
            $done = array_values(array_intersect(Actor::ids($t['done_ids']), $ids));
            $nf['done_ids'] = $done ? json_encode($done) : null;
        }
        $f = $nf;
        if (array_key_exists('title', $in)) {
            $f['title'] = Util::str($in, 'title', 500, true);
        }
        if (array_key_exists('description', $in)) {
            $f['description'] = Util::str($in, 'description', 60000);
            if (trim((string)$f['description']) !== trim((string)$t['description'])) {
                $f['desc_changed_at'] = Auth::now();
                if ($a->isAgent()) {
                    $f['processed_at'] = $f['desc_changed_at'];
                }
            }
        }
        if (array_key_exists('priority', $in)) {
            $f['priority'] = self::priority($in['priority']);
        }
        if (array_key_exists('due_at', $in)) {
            $f['due_at'] = Util::time($in['due_at']);
        }
        if (isset($in['status'])) {
            if (!in_array($in['status'], self::STATUSES, true)) {
                throw new HttpError(400, 'status must be one of: ' . implode(', ', self::STATUSES));
            }
            if ($a->isAgent() && $in['status'] === 'done' && $t['status'] !== 'done') {
                throw new HttpError(409, 'AIs close tasks with complete_task (a result is required, then a second model reviews it)');
            }
        }
        if ($f) {
            Sync::serverUpdate('tasks', $id, $f);
            if (isset($f['title']) || array_key_exists('description', $f)) {
                Ai::applyDefault($a->userId, $id, $a);
            }
        }
        $out = ['ok' => true];
        if (isset($in['status'])) {
            $cur = array_merge($t, $f);
            $sc = self::statusChange($a, $cur, (string)$in['status'], true);
            self::setStatus($a, $cur, $sc['status'], null, $sc['extra']);
            $out['status'] = $sc['status'];
            if ($sc['part_done']) {
                $out['done_ids'] = Actor::ids($sc['extra']['done_ids']);
                $out['note'] = 'your part is done; the task closes when every assignee has finished';
            }
        }
        History::log($a, $t['project_id'], $id, 'task_updated', $f['title'] ?? $t['title']);
        if ($f) {
            TaskEvents::changed($a, $t, self::find($a, $id));
            TaskEvents::assigned($a, self::find($a, $id), $newAssignees);
        }
        return $out;
    }

    /** POST /api/tasks/{id}/assign and assign_task: people, mode and watchers in one call. */
    public static function assign(Actor $a, string $id, array $in): array
    {
        $args = ['task_id' => $id];
        foreach (['assignee_ids', 'assign_mode', 'watcher_ids', 'visibility'] as $k) {
            if (array_key_exists($k, $in)) {
                $args[$k] = $in[$k];
            }
        }
        if (!array_key_exists('assignee_ids', $args)) {
            throw new HttpError(400, "'assignee_ids' is required (an empty list unassigns everyone)");
        }
        $t = self::get($a, $id);
        if ($t['project_id'] === null && $t['kind'] === 'inbox' && Actor::ids($args['assignee_ids'])) {
            $args['kind'] = 'general'; // inbox items are private to their creator: an assigned one becomes a general task
        }
        self::update($a, $args);
        $t = self::find($a, $id);
        return ['ok' => true, 'task_id' => $id, 'kind' => $t['kind'], 'assignee_ids' => Actor::ids($t['assignee_ids']),
            'assign_mode' => $t['assign_mode'], 'watcher_ids' => Actor::ids($t['watcher_ids'])];
    }

    /**
     * What a status request really does. done by an assignee of an "all" task with others still working only records
     * their part (done_ids); the first assignee closes a "first" task. Reopening clears done_ids. blocked needs a reason
     * ($strict; sync accepts it without one so offline edits are never lost).
     * @return array{status:string, extra:array, part_done:bool}
     */
    public static function statusChange(Actor $a, array $t, string $status, bool $strict): array
    {
        $me = $a->personId();
        $assignees = Actor::ids($t['assignee_ids'] ?? null);
        $done = Actor::ids($t['done_ids'] ?? null);
        $final = $status;
        $extra = [];
        if ($status === 'done') {
            $mine = in_array($me, $assignees, true);
            if ($mine && !in_array($me, $done, true)) {
                $done[] = $me;
            }
            if (($t['assign_mode'] ?? 'first') === 'all' && $mine && array_diff($assignees, $done)) {
                $final = in_array($t['status'], ['todo', 'done', 'cancelled'], true) ? 'doing' : $t['status'];
            }
        } else {
            $done = in_array($t['status'], ['done', 'cancelled'], true) ? [] : array_values(array_diff($done, [$me]));
            if ($status === 'blocked' && $strict && trim((string)($t['blocked_reason'] ?? '')) === '') {
                throw new HttpError(422, "status blocked needs 'blocked_reason' (دلیل توقف را بنویسید)");
            }
        }
        if ($final !== 'blocked' && ($t['status'] ?? '') === 'blocked') {
            $extra['blocked_reason'] = null;
        }
        $extra['done_ids'] = $done ? json_encode(array_values($done)) : null;
        return ['status' => $final, 'extra' => $extra, 'part_done' => $final !== $status];
    }

    private static function setStatus(Actor $a, array $t, string $status, ?string $result = null, array $extra = []): void
    {
        $now = Auth::now();
        $f = ['status' => $status, 'completed_at' => $status === 'done' ? ($t['status'] === 'done' ? $t['completed_at'] : $now) : null] + $extra;
        if ($result !== null) {
            $f['result'] = $result;
        }
        Sync::serverUpdate('tasks', $t['id'], $f);
        if ($status === 'done') {
            foreach (self::descendantIds($a, $t['id']) as $d) {
                if (!in_array(self::find($a, $d)['status'], ['done', 'cancelled'], true)) {
                    Sync::serverUpdate('tasks', $d, ['status' => 'done', 'completed_at' => $now]);
                }
            }
        } elseif ($status !== 'cancelled') {
            // re-open done ancestors
            $pid = $t['parent_id'];
            while ($pid) {
                $p = self::find($a, $pid);
                if ($p['status'] === 'done') {
                    Sync::serverUpdate('tasks', $pid, ['status' => 'todo', 'completed_at' => null, 'done_ids' => null]);
                }
                $pid = $p['parent_id'];
            }
        }
        History::log($a, $t['project_id'], $t['id'], 'status', $t['title'] . ' ← ' . $status);
        if ($status !== $t['status']) {
            TaskEvents::status($a, $t, $status);
        }
    }

    /** @return list<string> */
    private static function descendantIds(Actor $a, string $id): array
    {
        $out = [];
        $queue = [$id];
        $st = Db::pdo()->prepare('SELECT id FROM tasks WHERE parent_id = ? AND user_id = ? AND deleted = 0');
        while ($queue && count($out) < 5000) {
            $st->execute([array_shift($queue), $a->userId]);
            foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $c) {
                $out[] = $c;
                $queue[] = $c;
            }
        }
        return $out;
    }

    public static function delete(Actor $a, array $in): array
    {
        $a->require('write');
        $t = self::get($a, Util::id($in, 'task_id'));
        $a->requireTask($t, 'manage');
        foreach ([$t['id'], ...self::descendantIds($a, $t['id'])] as $id) {
            Sync::serverUpdate('tasks', $id, ['deleted' => 1]);
        }
        History::log($a, $t['project_id'], $t['id'], 'task_deleted', $t['title']);
        TaskEvents::deleted($a, $t);
        return ['ok' => true];
    }

    /** Claim a task for this agent/user for a limited time (lease). */
    public static function claim(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $a->require('write');
            $t = self::get($a, Util::id($in, 'task_id'));
            $now = Auth::now();
            if ($t['status'] === 'done') {
                throw new HttpError(409, 'task is already done');
            }
            if ($t['status'] === 'review' && $a->isAgent()) {
                throw new HttpError(409, 'task is waiting for review; use review_task instead');
            }
            if ((int)$t['claimed_until'] > $now && $t['assignee_name'] !== $a->name) {
                throw new HttpError(409, "task is claimed by {$t['assignee_name']} until " . date('Y-m-d H:i', intdiv((int)$t['claimed_until'], 1000)));
            }
            Ai::requirePermitFor($a, $t);
            $minutes = max(5, min(24 * 60, (int)($in['lease_minutes'] ?? 60)));
            $until = $now + $minutes * 60000;
            $model = Util::str($in, 'model', 64);
            $note = Util::str($in, 'doing', 255);
            Sync::serverUpdate('tasks', $t['id'], [
                'assignee_type' => $a->type(), 'assignee_name' => $a->name, 'claimed_until' => $until, 'status' => 'doing',
                'work_model' => $model, 'work_note' => $note,
            ]);
            Ai::recordModel($a, $model);
            History::log($a, $t['project_id'], $t['id'], 'task_claimed', "{$t['title']} ($minutes دقیقه)"
                . ($model ? " · $model" : '') . ($note ? " — $note" : ''));
            return ['ok' => true, 'claimed_until' => date('Y-m-d H:i', intdiv($until, 1000))];

        });
    }

    public static function complete(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $a->require('write');
            $t = self::get($a, Util::id($in, 'task_id'));
            $a->requireTask($t, 'work');
            $now = Auth::now();
            if ((int)$t['claimed_until'] > $now && $t['assignee_name'] !== $a->name) {
                throw new HttpError(409, "task is claimed by {$t['assignee_name']}");
            }
            Ai::requirePermitFor($a, $t);
            if ($a->isAgent()) {
                $pending = Db::pdo()->prepare("SELECT COUNT(*) FROM tasks WHERE parent_id=? AND user_id=? AND deleted=0 AND status<>'done'");
                $pending->execute([$t['id'],$a->userId]);
                if ((int)$pending->fetchColumn() > 0) {
                    throw new HttpError(409, 'complete and report child tasks before closing their parent');
                }
            }
            $result = self::composeResult($in);
            if ($a->type() === 'agent' && mb_strlen(trim((string)$result)) < 10) {
                throw new HttpError(422, "AIs must report what they did: give 'result' (at least a sentence), and when relevant "
                    . "'changes' (what was created/changed), 'remaining' and 'blockers'. The task was not closed.");
            }
            if ($a->isAgent() && $t['project_id']) {
                // 2.3: what the AI changed must be in TaskMAN before the task counts as done
                $c = Db::pdo()->prepare("SELECT MAX(created_at) FROM history WHERE user_id=? AND task_id=? AND actor_name=? AND action='task_claimed'");
                $c->execute([$a->userId, $t['id'], $a->name]);
                WriteBack::guardFinish($a, $t['project_id'], (string)$result, (int)($c->fetchColumn() ?: $t['created_at']), $in);
            }
            $completion = WorkflowV2::completion($a, $t, $in, $result);
            if ($completion['review']) {
                // A second model (or the user) checks AI work before it counts as done.
                Sync::serverUpdate('tasks', $t['id'], ['status' => 'review', 'result' => $result, 'claimed_until' => null,
                    'done_by' => $a->name, 'review_state' => 'pending', 'review_by' => null, 'review_note' => null]);
                History::log($a, $t['project_id'], $t['id'], 'task_review', "«{$a->name}» تمام کرد؛ در انتظار بازبینی: {$t['title']}");
                return ['ok' => true, 'status' => 'review', 'result_sha256' => $completion['result_sha256'],
                    'note' => 'Sent for review: another AI (or the user) approves it with review_task before it is done.'];
            }
            // a person on an "all" task finishes only their part (done_ids) until everyone has finished
            $sc = $a->isAgent() ? ['status' => 'done', 'extra' => [], 'part_done' => false] : self::statusChange($a, $t, 'done', true);
            self::setStatus($a, $t, $sc['status'], $result, $sc['extra']);
            Sync::serverUpdate('tasks', $t['id'], ['claimed_until' => null] + ($a->isAgent() ? ['done_by' => $a->name] : []));
            return ['ok' => true, 'status' => $sc['status'], 'result_sha256' => $completion['result_sha256']] + ($sc['part_done'] ? ['done_ids' => Actor::ids($sc['extra']['done_ids'])] : []);

        });
    }

    /**
     * Approve or send back AI work that waits for review. An AI may not review its own work; when a default reviewer is
     * set (Settings → review), only that AI or the user may review.
     */
    public static function review(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $a->require('write');
            $t = self::get($a, Util::id($in, 'task_id'));
            $a->requireTask($t, 'work');
            if ($t['status'] !== 'review') {
                throw new HttpError(409, 'this task is not waiting for review');
            }
            $verdict = (string)($in['verdict'] ?? '');
            if (!in_array($verdict, ['approve', 'reject'], true)) {
                throw new HttpError(400, 'verdict must be approve or reject');
            }
            if ($a->isAgent()) {
                if ($t['done_by'] === $a->name) {
                    throw new HttpError(409, 'an AI cannot review its own work; leave it to another model');
                }
                $rule = Ai::ruleFor($a->userId, 'review');
                if ($rule && $rule['agent'] && $rule['agent'] !== $a->name) {
                    throw new HttpError(409, "reviews are reserved for {$rule['agent']}");
                }
            }
            $note = Util::str($in, 'note', 1000);
            if ($verdict === 'reject' && ($note === null || mb_strlen($note) < 5)) {
                throw new HttpError(422, "say what is wrong in 'note' so the work can be fixed");
            }
            if ($verdict === 'approve') {
                self::setStatus($a, $t, 'done');
                Sync::serverUpdate('tasks', $t['id'], ['review_state' => 'approved', 'review_by' => $a->name, 'review_note' => $note]);
                History::log($a, $t['project_id'], $t['id'], 'review_approved', "کار «{$t['done_by']}» تأیید شد: {$t['title']}"
                    . ($note ? " — $note" : ''));
            } else {
                $result = trim((string)$t['result'] . "\n\n**بازبینی ({$a->name}):** $note");
                Sync::serverUpdate('tasks', $t['id'], ['status' => 'todo', 'review_state' => 'rejected', 'review_by' => $a->name,
                    'review_note' => $note, 'result' => $result, 'assignee_name' => null, 'assignee_type' => null, 'claimed_until' => null]);
                History::log($a, $t['project_id'], $t['id'], 'review_rejected', "کار «{$t['done_by']}» برگشت خورد: {$t['title']} — $note");
            }
            return ['ok' => true, 'status' => $verdict === 'approve' ? 'done' : 'todo'];

        });
    }

    /** Tasks waiting for review that this caller may review. */
    public static function toReview(Actor $a, int $limit = 30): array
    {
        $st = Db::pdo()->prepare("SELECT t.id, t.project_id, p.name AS project_name, t.title, t.result, t.done_by, t.updated_at,
                                         t.kind, t.visibility, t.created_by_id, t.assignee_ids, t.watcher_ids
                                    FROM tasks t LEFT JOIN projects p ON p.id = t.project_id
                                   WHERE t.user_id = ? AND t.deleted = 0 AND t.status = 'review' ORDER BY t.updated_at LIMIT $limit");
        $st->execute([$a->userId]);
        $rule = Ai::ruleFor($a->userId, 'review');
        $out = [];
        foreach ($st->fetchAll() as $r) {
            if (!$a->canSeeTask($r)) {
                continue;
            }
            unset($r['kind'], $r['visibility'], $r['created_by_id'], $r['assignee_ids'], $r['watcher_ids']);
            if ($a->isAgent() && ($r['done_by'] === $a->name || ($rule && $rule['agent'] && $rule['agent'] !== $a->name))) {
                continue;
            }
            $r['result'] = mb_substr((string)$r['result'], 0, 1500);
            $out[] = Util::withTime($r);
        }
        return $out;
    }

    private static function titleKey(string $t): string
    {
        return mb_strtolower(preg_replace('/[\s\p{P}]+/u', '', Search::normalize($t)) ?? '');
    }

    /** result + optional structured parts (changes / remaining / blockers) as one Markdown text. */
    private static function composeResult(array $in): ?string
    {
        $parts = [];
        $main = trim((string)Util::str($in, 'result', 60000));
        if ($main !== '') {
            $parts[] = $main;
        }
        foreach (['changes' => 'تغییرات', 'remaining' => 'باقی‌مانده', 'blockers' => 'موانع'] as $k => $label) {
            $v = trim((string)Util::str($in, $k, 20000));
            if ($v !== '') {
                $parts[] = "**$label:** $v";
            }
        }
        return $parts ? implode("\n\n", $parts) : null;
    }

    /** Move a task (and its sub-tree) into a project; optionally make its phone number a project contact. */
    public static function assignProject(Actor $a, array $in): array
    {
        $a->require('write');
        $t = self::get($a, Util::id($in, 'task_id'));
        $a->requireTask($t, 'edit');
        $pid = Util::id($in, 'project_id');
        $p = Projects::get($a, $pid);
        if ($a->levels !== null) {
            $a->requireLevel($pid, 'editor');
        }
        Sync::serverUpdate('tasks', $t['id'], ['project_id' => $pid, 'parent_id' => null, 'kind' => 'project',
            'sort_order' => self::nextOrder($a, $pid, null)]);
        foreach (self::descendantIds($a, $t['id']) as $d) {
            Sync::serverUpdate('tasks', $d, ['project_id' => $pid, 'kind' => 'project']);
        }
        TaskEvents::changed($a, $t, self::find($a, $t['id']));
        History::log($a, $pid, $t['id'], 'task_moved', "{$t['title']} → {$p['name']}");
        $out = ['ok' => true];
        if (!empty($in['add_contact']) && is_array($in['add_contact'])) {
            $c = $in['add_contact'];
            if (empty($c['phone']) && in_array($t['source'], ['call', 'sms'], true)) {
                $c['phone'] = $t['source_ref'];
            }
            $out['contact'] = Projects::addContact($a, $c + ['project_id' => $pid]);
        }
        return $out;
    }

    public static function markProcessed(Actor $a, array $in): array
    {
        $a->require('write');
        $t = self::get($a, Util::id($in, 'task_id'));
        Sync::serverUpdate('tasks', $t['id'], ['processed_at' => Auth::now()]);
        return ['ok' => true];
    }

    public static function detail(Actor $a, string $id): array
    {
        $a->require('read');
        $t = self::get($a, $id);
        $o = self::brief($t);
        $o['project_id'] = $t['project_id'];
        $o['parent_id'] = $t['parent_id'];
        // 1.7: the full task-manager view (always present here, unlike the compact brief)
        $people = self::people($a->userId);
        $named = fn (array $ids) => array_map(fn ($pid) => ['id' => $pid, 'name' => $people[$pid]['name'] ?? ('#' . $pid)], $ids);
        $o += [
            'kind' => $t['kind'], 'visibility' => $t['visibility'], 'assign_mode' => $t['assign_mode'],
            'assignee_ids' => Actor::ids($t['assignee_ids']), 'done_ids' => Actor::ids($t['done_ids']),
            'watcher_ids' => Actor::ids($t['watcher_ids']), 'starred' => !empty($t['starred']),
            'checklist' => self::checklistOf($t), 'tags' => self::tagList($t['tags']),
            'time_spent_sec' => (int)$t['time_spent_sec'],
        ];
        $o['assignees'] = $named($o['assignee_ids']);
        $o['watchers'] = $named($o['watcher_ids']);
        foreach (['created_by_id', 'assigned_by_id', 'recur_from_id', 'template_id', 'remind_at', 'gcal_event_id'] as $k) {
            if ($t[$k] !== null) {
                $o[$k] = is_numeric($t[$k]) ? (int)$t[$k] : $t[$k];
            }
        }
        foreach (['recurrence', 'remind_offsets'] as $k) {
            if ($t[$k] !== null) {
                $o[$k] = json_decode((string)$t[$k], true);
            }
        }
        $o['my_access'] = $a->taskRight($t);
        $st = Db::pdo()->prepare('SELECT id, title, status FROM tasks WHERE parent_id = ? AND user_id = ? AND deleted = 0 ORDER BY sort_order');
        $st->execute([$id, $a->userId]);
        $o['subtasks'] = $st->fetchAll();
        if (class_exists(TaskLinks::class)) {
            $o['links'] = TaskLinks::forTask($a, $id);
        }
        $cm = Db::pdo()->prepare('SELECT id, body, kind, attachment_id, author_id, author_name, created_at FROM task_comments
                                   WHERE task_id = ? AND user_id = ? AND deleted = 0 ORDER BY created_at DESC LIMIT 30');
        $cm->execute([$id, $a->userId]);
        $o['comments'] = array_map([Util::class, 'withTime'], array_reverse($cm->fetchAll()));
        $at = Db::pdo()->prepare('SELECT id, kind, file_name, size, phone, created_at FROM attachments WHERE task_id = ? AND deleted = 0');
        $at->execute([$id]);
        $o['attachments'] = array_map([Util::class, 'withTime'], $at->fetchAll());
        $o['output_approval'] = Settings::get($a->userId, 'task_output:'.$id);
        $o['history'] = in_array('reports', Policy::permissions($a)['modules'], true) ? History::list($a, null, $id, 30) : [];
        return $o;
    }
}
