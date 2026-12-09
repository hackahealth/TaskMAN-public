<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 1.7 dependencies (task_links: task_id waits for depends_on_id, plus lag_days) and chained-delay alerts.
 *
 * Projected finish of an open task = max(now, own start, latest upstream finish + lag) + estimate. An upstream task
 * that is done finishes at completed_at; an open one at max(its projected finish, its due date) — the plan holds until
 * the work says otherwise. A downstream task is "at risk" (tasks.delay_risk = projected finish) only when its upstream
 * chain pushes it past its own due date; the people on it are told once, when it becomes at risk.
 */
final class TaskLinks
{
    private const DAY = 86400000;
    private const WATCHED = ['due_at', 'start_at', 'estimate_min', 'status', 'completed_at', 'deleted', 'project_id'];

    // ------------------------------------------------------------ API

    public static function add(Actor $a, string $taskId, array $in): array
    {
        $a->require('write');
        $t = Tasks::get($a, $taskId);
        $a->requireTask($t, 'edit');
        $dep = Tasks::get($a, Util::id($in, 'depends_on_id'));
        $lag = max(-365, min(365, (int)($in['lag_days'] ?? 0)));
        return Atomic::run($a->userId, function () use ($a, $t, $dep, $lag) {
            self::assertNoCycle($a, $t['id'], $dep['id'], null);
            $st = Db::pdo()->prepare('SELECT id FROM task_links WHERE user_id = ? AND task_id = ? AND depends_on_id = ? AND deleted = 0');
            $st->execute([$a->userId, $t['id'], $dep['id']]);
            $id = $st->fetchColumn();
            if ($id) {
                Sync::serverUpdate('task_links', (string)$id, ['lag_days' => $lag]);
            } else {
                $id = Sync::uuid();
                Sync::serverInsert('task_links', ['id' => $id, 'user_id' => $a->userId, 'task_id' => $t['id'],
                    'depends_on_id' => $dep['id'], 'project_id' => $t['project_id'], 'lag_days' => $lag]);
            }
            History::log($a, $t['project_id'], $t['id'], 'task_linked', "{$t['title']} ← {$dep['title']}");
            self::recompute($a, [$t['id']]);
            $delay = Tasks::find($a, $t['id'])['delay_risk'];
            return ['ok' => true, 'link_id' => (string)$id, 'task_id' => $t['id'], 'depends_on_id' => $dep['id'], 'lag_days' => $lag,
                'delay_risk' => $delay === null ? null : (int)$delay];
        });
    }

    public static function remove(Actor $a, string $linkId): array
    {
        $a->require('write');
        $st = Db::pdo()->prepare('SELECT * FROM task_links WHERE id = ? AND user_id = ? AND deleted = 0');
        $st->execute([$linkId, $a->userId]);
        $l = $st->fetch();
        if (!$l) {
            throw new HttpError(404, 'link not found');
        }
        $t = Tasks::get($a, $l['task_id']);
        $a->requireTask($t, 'edit');
        Atomic::run($a->userId, function () use ($a, $l, $t) {
            Sync::serverUpdate('task_links', $l['id'], ['deleted' => 1]);
            History::log($a, $t['project_id'], $t['id'], 'task_unlinked', $t['title']);
            self::recompute($a, [$t['id']]);
        });
        return ['ok' => true];
    }

    /** Links of one task that the caller can see: what it waits for, and what waits for it. */
    public static function forTask(Actor $a, string $taskId): array
    {
        $pdo = Db::pdo();
        $out = [];
        foreach (['depends_on' => ['task_id', 'depends_on_id'], 'blocking' => ['depends_on_id', 'task_id']] as $key => [$mine, $other]) {
            $st = $pdo->prepare("SELECT l.id AS link_id, l.lag_days, t.* FROM task_links l JOIN tasks t ON t.id = l.$other AND t.deleted = 0
                                  WHERE l.user_id = ? AND l.$mine = ? AND l.deleted = 0 ORDER BY t.due_at IS NULL, t.due_at");
            $st->execute([$a->userId, $taskId]);
            $out[$key] = [];
            foreach ($st->fetchAll() as $r) {
                if (!$a->canSeeTask($r)) {
                    continue;
                }
                $out[$key][] = Util::withTime(['link_id' => $r['link_id'], 'task_id' => $r['id'], 'title' => $r['title'],
                    'status' => $r['status'], 'due_at' => $r['due_at'] === null ? null : (int)$r['due_at'],
                    'lag_days' => (int)$r['lag_days'], 'delay_risk' => $r['delay_risk'] === null ? null : (int)$r['delay_risk']]);
            }
        }
        return $out;
    }

    /** Refuse a link that would make a task wait for itself (directly or through a chain). */
    public static function assertNoCycle(Actor $a, string $taskId, string $dependsOn, ?string $ignoreLinkId): void
    {
        if ($taskId === $dependsOn) {
            throw new HttpError(422, 'a task cannot depend on itself / کار نمی‌تواند پیش‌نیاز خودش باشد');
        }
        $st = Db::pdo()->prepare('SELECT id, depends_on_id FROM task_links WHERE user_id = ? AND task_id = ? AND deleted = 0');
        $seen = [];
        $queue = [$dependsOn];
        while ($queue && count($seen) < 5000) {
            $x = array_shift($queue);
            if (isset($seen[$x])) {
                continue;
            }
            $seen[$x] = true;
            $st->execute([$a->userId, $x]);
            foreach ($st->fetchAll() as $l) {
                if ($l['id'] === $ignoreLinkId) {
                    continue;
                }
                if ($l['depends_on_id'] === $taskId) {
                    throw new HttpError(422, 'this dependency would make a loop (the other task already waits for this one) '
                        . '/ این وابستگی حلقه می‌سازد');
                }
                $queue[] = $l['depends_on_id'];
            }
        }
    }

    // ------------------------------------------------------------ TaskEvents listener

    public static function onChanged(Actor $a, array $before, array $after): void
    {
        foreach (self::WATCHED as $k) {
            if ((string)($before[$k] ?? '') !== (string)($after[$k] ?? '')) {
                self::recompute($a, [(string)$after['id']]);
                return;
            }
        }
    }

    public static function onStatus(Actor $a, array $before, string $status): void
    {
        self::recompute($a, [(string)$before['id']]);
    }

    public static function onDeleted(Actor $a, array $task): void
    {
        self::recompute($a, [(string)$task['id']]);
    }

    // ------------------------------------------------------------ delay propagation

    /** Recompute delay_risk for these tasks and everything downstream of them. */
    public static function recompute(Actor $a, array $ids): void
    {
        $pdo = Db::pdo();
        $down = $pdo->prepare('SELECT task_id FROM task_links WHERE user_id = ? AND depends_on_id = ? AND deleted = 0');
        $order = [];
        $queue = array_values($ids);
        while ($queue && count($order) < 1000) {
            $x = array_shift($queue);
            if (isset($order[$x])) {
                continue;
            }
            $order[$x] = true;
            $down->execute([$a->userId, $x]);
            foreach ($down->fetchAll(\PDO::FETCH_COLUMN) as $d) {
                $queue[] = (string)$d;
            }
        }
        $ctx = ['rows' => [], 'finish' => [], 'now' => Auth::now()];
        foreach (array_keys($order) as $id) {
            $t = self::row($a, $ctx, (string)$id);
            if ($t === null) {
                continue;
            }
            [$risk] = self::projected($a, $ctx, $t, []);
            $old = $t['delay_risk'] === null ? null : (int)$t['delay_risk'];
            if ($old === $risk) {
                continue;
            }
            Sync::serverUpdate('tasks', $t['id'], ['delay_risk' => $risk]);
            if ($risk !== null && $old === null) {
                self::warn($a, $t, $risk);
            }
        }
    }

    private static function row(Actor $a, array &$ctx, string $id): ?array
    {
        if (!array_key_exists($id, $ctx['rows'])) {
            $st = Db::pdo()->prepare('SELECT * FROM tasks WHERE id = ? AND user_id = ?');
            $st->execute([$id, $a->userId]);
            $ctx['rows'][$id] = $st->fetch() ?: null;
        }
        return $ctx['rows'][$id];
    }

    /**
     * [delay_risk or null, projected finish] of an open task.
     * @param array<string,bool> $path tasks on the current chain (stops loops in bad data)
     */
    private static function projected(Actor $a, array &$ctx, array $t, array $path): array
    {
        if (!empty($t['deleted']) || in_array($t['status'], ['done', 'cancelled'], true)) {
            return [null, null];
        }
        $path[$t['id']] = true;
        $st = Db::pdo()->prepare('SELECT depends_on_id, lag_days FROM task_links WHERE user_id = ? AND task_id = ? AND deleted = 0');
        $st->execute([$a->userId, $t['id']]);
        $up = null;
        foreach ($st->fetchAll() as $l) {
            if (isset($path[$l['depends_on_id']])) {
                continue;
            }
            $f = self::chainFinish($a, $ctx, (string)$l['depends_on_id'], $path);
            if ($f !== null) {
                $f += (int)$l['lag_days'] * self::DAY;
                $up = $up === null ? $f : max($up, $f);
            }
        }
        $est = (int)($t['estimate_min'] ?? 0) * 60000;
        $finish = max($ctx['now'], (int)($t['start_at'] ?? 0), $up ?? 0) + $est;
        $due = $t['due_at'] === null ? null : (int)$t['due_at'];
        $risk = ($due !== null && $up !== null && $up + $est > $due) ? $finish : null;
        return [$risk, $finish];
    }

    /** When an upstream task is expected to be finished (null = it does not hold anything up). */
    private static function chainFinish(Actor $a, array &$ctx, string $id, array $path): ?int
    {
        if (array_key_exists($id, $ctx['finish'])) {
            return $ctx['finish'][$id];
        }
        $t = self::row($a, $ctx, $id);
        if ($t === null || !empty($t['deleted']) || $t['status'] === 'cancelled') {
            $f = null;
        } elseif ($t['status'] === 'done') {
            $f = (int)($t['completed_at'] ?: $t['updated_at']);
        } else {
            [, $p] = self::projected($a, $ctx, $t, $path);
            $f = max((int)$p, (int)($t['due_at'] ?? 0));
        }
        return $ctx['finish'][$id] = $f;
    }

    private static function warn(Actor $a, array $t, int $risk): void
    {
        $date = fn (int $ms) => date('Y-m-d', intdiv($ms, 1000));
        $text = "⚠️ هشدار تأخیر: «{$t['title']}» به‌خاطر کار پیش‌نیاز احتمالاً تا {$date($risk)} تمام می‌شود؛ "
            . "موعدش {$date((int)$t['due_at'])} است.";
        History::log($a, $t['project_id'], $t['id'], 'delay_risk', $text);
        $people = Actor::ids($t['assignee_ids']);
        if (!$people && $t['created_by_id'] !== null) {
            $people = [(int)$t['created_by_id']];
        }
        if (!$people) {
            $people = [$a->userId];
        }
        if (class_exists(Notify::class) && method_exists(Notify::class, 'toPeople')) {
            try {
                Notify::toPeople($a->userId, $people, $text, (string)$t['id']);
            } catch (\Throwable $e) {
                error_log('TaskLinks warn: ' . $e->getMessage());
            }
        }
    }
}
