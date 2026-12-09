<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 1.7 dashboard and task query (server side of the app's home screen, the AI tools and the bots).
 * Only tasks the caller can see are counted. "Mine" = I am an assignee, or nobody is assigned and I created it (1.6 tasks
 * without a creator belong to the owner). Important order: overdue → priority desc → due asc → starred.
 * Eisenhower: urgent = due within 2 days (or overdue) or priority 3; important = priority ≥ 2 or starred.
 */
final class Dashboard
{
    private const DAY = 86400000;

    /** @return array{now:int, sod:int, eod:int, tz:\DateTimeZone} */
    private static function clock(array $q): array
    {
        $now = isset($q['now']) && is_numeric($q['now']) ? (int)$q['now'] : Auth::now();
        try {
            $tz = new \DateTimeZone((string)($q['tz'] ?? '') ?: 'Asia/Tehran');
        } catch (\Throwable) {
            $tz = new \DateTimeZone('Asia/Tehran');
        }
        $d = (new \DateTimeImmutable('@' . intdiv($now, 1000)))->setTimezone($tz)->setTime(0, 0);
        $sod = $d->getTimestamp() * 1000;
        return ['now' => $now, 'sod' => $sod, 'eod' => $d->modify('+1 day')->getTimestamp() * 1000, 'tz' => $tz];
    }

    /** Visible, not deleted tasks (optionally only open ones) with their project name/order. */
    private static function visible(Actor $a, bool $openOnly): array
    {
        $a->require('read');
        Policy::module($a, 'tasks');
        $st = Db::pdo()->prepare('SELECT t.*, p.name AS project_name, p.pinned AS project_pinned, p.sort_order AS project_sort
                                    FROM tasks t LEFT JOIN projects p ON p.id = t.project_id
                                   WHERE t.user_id = ? AND t.deleted = 0 AND (t.project_id IS NULL OR p.deleted = 0)'
            . ($openOnly ? " AND t.status IN ('todo','doing','blocked','review')" : '')
            . ' ORDER BY t.created_at LIMIT 20000');
        $st->execute([$a->userId]);
        return array_values(array_filter($st->fetchAll(), fn ($t) => $a->canSeeTask($t)));
    }

    private static function isMine(array $t, int $me, int $owner): bool
    {
        $as = Actor::ids($t['assignee_ids']);
        if ($as) {
            return in_array($me, $as, true);
        }
        $by = $t['created_by_id'] === null ? null : (int)$t['created_by_id'];
        return $by === $me || ($by === null && $me === $owner);
    }

    private static function importance(array $t, int $sod): array
    {
        $due = $t['due_at'] === null ? PHP_INT_MAX : (int)$t['due_at'];
        return [$due < $sod ? 0 : 1, -(int)$t['priority'], $due, empty($t['starred']) ? 1 : 0, (int)$t['created_at']];
    }

    private static function sortImportant(array &$rows, int $sod): void
    {
        usort($rows, fn ($x, $y) => self::importance($x, $sod) <=> self::importance($y, $sod));
    }

    /** @return array<string,int> task id => AI tokens */
    private static function tokens(Actor $a, array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
            $st = Db::pdo()->prepare('SELECT task_id, SUM(input_tokens + output_tokens) FROM ai_usage WHERE user_id = ? AND task_id IN ('
                . implode(',', array_fill(0, count($chunk), '?')) . ') GROUP BY task_id');
            $st->execute([$a->userId, ...$chunk]);
            foreach ($st->fetchAll(\PDO::FETCH_NUM) as [$id, $n]) {
                $out[$id] = (int)$n;
            }
        }
        return $out;
    }

    /** Task item shared by the dashboard, query and plan. */
    private static function item(array $t, array $people, array $tokens, int $sod): array
    {
        $as = Actor::ids($t['assignee_ids']);
        $cl = Tasks::checklistOf($t);
        $o = [
            'id' => $t['id'], 'title' => $t['title'], 'status' => $t['status'], 'priority' => (int)$t['priority'],
            'starred' => !empty($t['starred']), 'kind' => $t['kind'], 'project_id' => $t['project_id'],
            'project_name' => $t['project_name'] ?? null, 'parent_id' => $t['parent_id'],
            'assignee_ids' => $as, 'assignees' => array_map(fn ($id) => ['id' => $id, 'name' => $people[$id]['name'] ?? ('#' . $id),
                'initials' => $people[$id]['initials'] ?? ''], $as),
            'assign_mode' => $t['assign_mode'], 'done_ids' => Actor::ids($t['done_ids']),
            'due_at' => $t['due_at'] === null ? null : (int)$t['due_at'], 'start_at' => $t['start_at'] === null ? null : (int)$t['start_at'],
            'estimate_min' => $t['estimate_min'] === null ? null : (int)$t['estimate_min'],
            'delay_risk' => $t['delay_risk'] === null ? null : (int)$t['delay_risk'],
            'time_spent_sec' => (int)$t['time_spent_sec'], 'tokens' => $tokens[$t['id']] ?? 0,
            'overdue' => $t['due_at'] !== null && (int)$t['due_at'] < $sod && in_array($t['status'], Tasks::OPEN, true),
        ];
        if ($t['kind'] === 'general') {
            $o['visibility'] = $t['visibility'];
        }
        if ($t['assignee_name']) {
            $o['assignee_name'] = $t['assignee_name']; // an AI working on it
        }
        if ($t['blocked_reason']) {
            $o['blocked_reason'] = $t['blocked_reason'];
        }
        if ($tags = Tasks::tagList($t['tags'])) {
            $o['tags'] = $tags;
        }
        if ($cl) {
            $o['checklist'] = ['done' => count(array_filter($cl, fn ($i) => !empty($i['d']))), 'total' => count($cl)];
        }
        return Util::withTime($o);
    }

    private static function person(Actor $a, array $q): int
    {
        $pid = isset($q['person_id']) && is_numeric($q['person_id']) ? (int)$q['person_id'] : null;
        if ($pid !== null && $pid !== $a->personId()) {
            if (!$a->isWorkspaceAdmin()) {
                throw new HttpError(403, 'only the owner or an admin can look at another person\'s tasks');
            }
            return $pid;
        }
        return $a->personId();
    }

    public static function dashboard(Actor $a, array $q): array
    {
        $c = self::clock($q);
        ['now' => $now, 'sod' => $sod, 'eod' => $eod] = $c;
        $scope = ($q['scope'] ?? 'me') === 'all' ? 'all' : 'me';
        $me = self::person($a, $q);
        $limit = max(1, min(500, (int)($q['limit'] ?? 50)));
        $perProject = max(1, min(50, (int)($q['per_project'] ?? 5)));
        $open = self::visible($a, true);
        $people = Tasks::people($a->userId);
        $tokens = self::tokens($a, array_column($open, 'id'));
        $mine = array_values(array_filter($open, fn ($t) => self::isMine($t, $me, $a->userId)));
        $set = $scope === 'all' ? $open : $mine;
        self::sortImportant($set, $sod);
        $pick = fn (callable $f, ?array $rows = null) => array_values(array_filter($rows ?? $set, $f));
        $due = fn ($t) => $t['due_at'] === null ? null : (int)$t['due_at'];
        $b = [
            'today' => $pick(fn ($t) => ($due($t) !== null && $due($t) >= $sod && $due($t) < $eod)
                || ($due($t) === null && $t['start_at'] !== null && (int)$t['start_at'] >= $sod && (int)$t['start_at'] < $eod)),
            'overdue' => $pick(fn ($t) => $due($t) !== null && $due($t) < $sod),
            'week' => $pick(fn ($t) => $due($t) !== null && $due($t) >= $eod && $due($t) < $sod + 7 * self::DAY),
            'general' => $pick(fn ($t) => $t['kind'] === 'general'),
            'review' => $pick(fn ($t) => $t['status'] === 'review'),
            'blocked' => $pick(fn ($t) => $t['status'] === 'blocked'),
        ];
        $delegated = array_values(array_filter($open, function ($t) use ($me) {
            $as = Actor::ids($t['assignee_ids']);
            return $as && !in_array($me, $as, true)
                && ((int)$t['assigned_by_id'] === $me || ($t['assigned_by_id'] === null && (int)$t['created_by_id'] === $me));
        }));
        self::sortImportant($delegated, $sod);
        $b['delegated'] = $delegated;
        $eis = ['do' => [], 'plan' => [], 'delegate' => [], 'drop' => []];
        foreach ($set as $t) {
            if ($t['status'] === 'review') {
                continue; // waiting for someone's approval, not work to schedule
            }
            $urgent = ($due($t) !== null && $due($t) <= $now + 2 * self::DAY) || (int)$t['priority'] >= 3;
            $important = (int)$t['priority'] >= 2 || !empty($t['starred']);
            $eis[$urgent ? ($important ? 'do' : 'delegate') : ($important ? 'plan' : 'drop')][] = $t;
        }
        // important per project: the top tasks of every project in the caller's project order
        $byProject = [];
        foreach ($set as $t) {
            if ($t['project_id'] !== null && $t['status'] !== 'review') {
                $byProject[$t['project_id']] ??= ['project_id' => $t['project_id'], 'name' => $t['project_name'],
                    '_o' => [-(int)$t['project_pinned'], (int)$t['project_sort']], 'tasks' => []];
                if (count($byProject[$t['project_id']]['tasks']) < $perProject) {
                    $byProject[$t['project_id']]['tasks'][] = $t;
                }
            }
        }
        usort($byProject, fn ($x, $y) => $x['_o'] <=> $y['_o']);
        $workload = [];
        foreach ($people as $pid => $p) {
            $w = ['person_id' => $pid, 'name' => $p['name'], 'initials' => $p['initials'], 'open' => 0, 'overdue' => 0];
            foreach ($open as $t) {
                if (in_array($pid, Actor::ids($t['assignee_ids']), true)) {
                    $w['open']++;
                    if ($due($t) !== null && $due($t) < $sod) {
                        $w['overdue']++;
                    }
                }
            }
            $workload[] = $w;
        }
        $fmt = fn (array $rows) => array_map(fn ($t) => self::item($t, $people, $tokens, $sod), array_slice($rows, 0, $limit));
        $counts = ['open' => count($set)];
        $out = ['scope' => $scope, 'person_id' => $me, 'now' => $now, 'day_start' => $sod];
        foreach ($b as $k => $rows) {
            $out[$k] = $fmt($rows);
            $counts[$k] = count($rows);
        }
        $out['important_by_project'] = array_map(fn ($g) => ['project_id' => $g['project_id'], 'name' => $g['name'],
            'tasks' => $fmt($g['tasks'])], $byProject);
        $out['workload'] = $workload;
        $out['eisenhower'] = [];
        foreach ($eis as $k => $rows) {
            $out['eisenhower'][$k] = $fmt($rows);
            $counts[$k] = count($rows);
        }
        $out['counts'] = $counts;
        return $out;
    }

    /**
     * GET /api/tasks/query: status (comma list, or "open"), project_id ("none" = no project), kind, assignee
     * (me | id | none), priority_min, due_from, due_to, tag, q, starred, sort (important | due | priority | updated),
     * limit, offset.
     */
    public static function query(Actor $a, array $q): array
    {
        $c = self::clock($q);
        $where = [];
        $args = [];
        if (!empty($q['status'])) {
            $sts = $q['status'] === 'open' ? Tasks::OPEN : array_values(array_intersect(Tasks::STATUSES, explode(',', (string)$q['status'])));
            if (!$sts) {
                throw new HttpError(400, 'unknown status');
            }
            $where[] = 't.status IN (' . implode(',', array_fill(0, count($sts), '?')) . ')';
            array_push($args, ...$sts);
        }
        if (!empty($q['project_id'])) {
            if ($q['project_id'] === 'none') {
                $where[] = 't.project_id IS NULL';
            } else {
                $where[] = 't.project_id = ?';
                $args[] = Util::id($q, 'project_id');
            }
        }
        if (!empty($q['kind'])) {
            if (!in_array($q['kind'], TaskSchema::KINDS, true)) {
                throw new HttpError(400, 'kind must be inbox, general or project');
            }
            $where[] = 't.kind = ?';
            $args[] = $q['kind'];
        }
        if (isset($q['priority_min']) && $q['priority_min'] !== '') {
            $where[] = 't.priority >= ?';
            $args[] = (int)$q['priority_min'];
        }
        foreach (['due_from' => '>=', 'due_to' => '<='] as $k => $op) {
            if (!empty($q[$k])) {
                $where[] = "t.due_at IS NOT NULL AND t.due_at $op ?";
                $args[] = Util::time($q[$k]);
            }
        }
        if (isset($q['starred']) && $q['starred'] !== '') {
            $where[] = 't.starred = ?';
            $args[] = in_array((string)$q['starred'], ['1', 'true'], true) ? 1 : 0;
        }
        if (!empty($q['q'])) {
            $where[] = '(t.title LIKE ? OR t.description LIKE ?)';
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], (string)$q['q']) . '%';
            array_push($args, $like, $like);
        }
        if (!empty($q['tag'])) {
            $where[] = 't.tags LIKE ?';
            $args[] = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], (string)$q['tag']) . '%';
        }
        $a->require('read');
        Policy::module($a, 'tasks');
        $st = Db::pdo()->prepare('SELECT t.*, p.name AS project_name FROM tasks t LEFT JOIN projects p ON p.id = t.project_id
                                   WHERE t.user_id = ? AND t.deleted = 0 AND (t.project_id IS NULL OR p.deleted = 0)'
            . ($where ? ' AND ' . implode(' AND ', $where) : '') . ' LIMIT 20000');
        $st->execute([$a->userId, ...$args]);
        $tag = !empty($q['tag']) ? mb_strtolower(trim((string)$q['tag'])) : null;
        $assignee = (string)($q['assignee'] ?? '');
        $me = $a->personId();
        $rows = array_values(array_filter($st->fetchAll(), function ($t) use ($a, $tag, $assignee, $me) {
            if (!$a->canSeeTask($t)) {
                return false;
            }
            if ($tag !== null && !in_array($tag, array_map('mb_strtolower', Tasks::tagList($t['tags'])), true)) {
                return false;
            }
            if ($assignee !== '') {
                $as = Actor::ids($t['assignee_ids']);
                return match (true) {
                    $assignee === 'me' => in_array($me, $as, true),
                    $assignee === 'none' => !$as,
                    is_numeric($assignee) => in_array((int)$assignee, $as, true),
                    default => true,
                };
            }
            return true;
        }));
        $sod = $c['sod'];
        match ((string)($q['sort'] ?? 'important')) {
            'due' => usort($rows, fn ($x, $y) => [$x['due_at'] === null, (int)$x['due_at']] <=> [$y['due_at'] === null, (int)$y['due_at']]),
            'priority' => usort($rows, fn ($x, $y) => [-(int)$x['priority'], $x['due_at'] === null, (int)$x['due_at']] <=> [-(int)$y['priority'], $y['due_at'] === null, (int)$y['due_at']]),
            'updated' => usort($rows, fn ($x, $y) => (int)$y['updated_at'] <=> (int)$x['updated_at']),
            default => self::sortImportant($rows, $sod),
        };
        $total = count($rows);
        $limit = max(1, min(500, (int)($q['limit'] ?? 100)));
        $rows = array_slice($rows, max(0, (int)($q['offset'] ?? 0)), $limit);
        $people = Tasks::people($a->userId);
        $tokens = self::tokens($a, array_column($rows, 'id'));
        return ['tasks' => array_map(fn ($t) => self::item($t, $people, $tokens, $sod), $rows), 'total' => $total];
    }

    /**
     * plan_my_day: an ordered suggestion from the dashboard data (no AI call). Overdue and today's work first, then the
     * Eisenhower "do" and "plan" quadrants; in-progress tasks before new ones; filled up to the available hours using
     * each task's estimate (60 min when none) minus time already spent.
     */
    public static function planDay(Actor $a, array $in): array
    {
        $d = self::dashboard($a, ['scope' => 'me', 'limit' => 500] + $in);
        $hours = max(0.5, min(16.0, (float)($in['hours'] ?? 8)));
        $budget = (int)round($hours * 60);
        $seen = [];
        $plan = [];
        $later = [];
        $used = 0;
        $groups = [
            ['overdue', 'عقب‌افتاده'], ['today', 'موعد امروز'], ['do', 'فوری و مهم'], ['plan', 'مهم، برای پیشرفت'],
            ['week', 'موعد همین هفته'], ['delegate', 'فوری ولی کم‌اهمیت'],
        ];
        foreach ($groups as [$key, $why]) {
            $rows = $d[$key] ?? $d['eisenhower'][$key] ?? [];
            usort($rows, fn ($x, $y) => ($y['status'] === 'doing') <=> ($x['status'] === 'doing'));
            foreach ($rows as $t) {
                if (isset($seen[$t['id']]) || $t['status'] === 'blocked') {
                    continue;
                }
                $seen[$t['id']] = true;
                $left = max(15, (int)($t['estimate_min'] ?? 60) - intdiv((int)$t['time_spent_sec'], 60));
                $entry = ['task_id' => $t['id'], 'title' => $t['title'], 'project_name' => $t['project_name'], 'reason' => $why,
                    'minutes' => $left, 'priority' => $t['priority'], 'due_at' => $t['due_at'], 'status' => $t['status']];
                if ($used + $left <= $budget || !$plan) {
                    $used += $left;
                    $plan[] = $entry;
                } else {
                    $later[] = $entry;
                }
            }
        }
        return ['person_id' => $d['person_id'], 'hours' => $hours, 'planned_minutes' => $used, 'plan' => $plan,
            'later' => array_slice($later, 0, 20), 'blocked' => array_map(fn ($t) => ['task_id' => $t['id'], 'title' => $t['title'],
                'blocked_reason' => $t['blocked_reason'] ?? null], $d['blocked']),
            'note' => 'Suggested order for today. Overdue and due-today work first, then important work; blocked tasks are listed separately.'];
    }
}
