<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Recurring tasks. A task's `recurrence` JSON (see docs/upgrades/plan-1.7-contract.md):
 *   {"freq":"daily|weekly|monthly|interval","every":1,"weekdays":[0..6],"month_day":1..31,
 *    "mode":"calendar|completion","until":ms|null,"count":n|null}
 * weekdays: 0 = Saturday … 6 = Friday. month_day = Jalali day of month (clamped to the month's length).
 *
 * When a recurring task becomes done, the next instance is created (once — its id is derived from the finished
 * instance's id, so a second call, a retry or a parallel request can never create two).
 *
 * Next due date (local time Asia/Tehran, keeping the time of day of the previous due date; 09:00 when it had none):
 *  - calendar:   the first slot of the schedule that is strictly after the previous due date AND after now — slots
 *                missed while the task was late are skipped, so the new instance is not born overdue. The schedule is
 *                anchored on the previous due date (every N days / every N weeks counted from its week / every N
 *                Jalali months counted from its month). Without a previous due date the completion time is the anchor.
 *  - completion: counted from the completion day: daily/interval → +every days; weekly → +every weeks then the first
 *                chosen weekday on or after that day; monthly → +every Jalali months on month_day.
 *  - until: no instance whose due date would be after it. count: total number of instances including the first.
 * start_at moves by the same amount as due_at.
 */
final class Recurrence
{
    public const FREQS = ['daily', 'weekly', 'monthly', 'interval'];
    public const MODES = ['calendar', 'completion'];
    private const DAY = 86400000;

    /** Validated + normalised rule, or null to clear. $due helps pick defaults (weekday / month day). */
    public static function validate(mixed $r, ?int $due = null): ?array
    {
        if ($r === null || $r === '' || $r === []) {
            return null;
        }
        if (is_string($r)) {
            $r = json_decode($r, true);
        }
        if (!is_array($r)) {
            throw new HttpError(400, 'recurrence must be an object');
        }
        $freq = (string)($r['freq'] ?? '');
        if (!in_array($freq, self::FREQS, true)) {
            throw new HttpError(400, 'recurrence.freq must be daily, weekly, monthly or interval');
        }
        $every = (int)($r['every'] ?? 1);
        if ($every < 1 || $every > 366) {
            throw new HttpError(400, 'recurrence.every must be 1..366');
        }
        $mode = (string)($r['mode'] ?? 'calendar');
        if (!in_array($mode, self::MODES, true)) {
            throw new HttpError(400, 'recurrence.mode must be calendar or completion');
        }
        $out = ['freq' => $freq, 'every' => $every, 'mode' => $mode];
        $ref = Jalali::at($due ?? Auth::now());
        if ($freq === 'weekly') {
            $wd = $r['weekdays'] ?? null;
            if ($wd === null || $wd === []) {
                $wd = [Jalali::weekday($ref)];
            }
            if (!is_array($wd)) {
                throw new HttpError(400, 'recurrence.weekdays must be a list of 0..6 (0 = Saturday)');
            }
            $days = [];
            foreach ($wd as $d) {
                if (!is_numeric($d) || (int)$d < 0 || (int)$d > 6) {
                    throw new HttpError(400, 'recurrence.weekdays must be a list of 0..6 (0 = Saturday)');
                }
                $days[(int)$d] = true;
            }
            ksort($days);
            $out['weekdays'] = array_keys($days);
        }
        if ($freq === 'monthly') {
            $md = $r['month_day'] ?? null;
            if ($md === null) {
                $md = Jalali::ofMs(self::ms($ref))[2];
            }
            if (!is_numeric($md) || (int)$md < 1 || (int)$md > 31) {
                throw new HttpError(400, 'recurrence.month_day must be 1..31 (Jalali day of month)');
            }
            $out['month_day'] = (int)$md;
        }
        $until = $r['until'] ?? null;
        $out['until'] = $until === null || $until === '' ? null : Util::time($until);
        $count = $r['count'] ?? null;
        if ($count !== null && $count !== '') {
            if (!is_numeric($count) || (int)$count < 1) {
                throw new HttpError(400, 'recurrence.count must be a positive number');
            }
            $out['count'] = (int)$count;
        } else {
            $out['count'] = null;
        }
        return $out;
    }

    private static function ms(\DateTimeInterface $d): int
    {
        return $d->getTimestamp() * 1000;
    }

    /**
     * Next due date (ms) for a rule, or null when the series is over (until). Pure: give it the times.
     * @param int|null $prevDue the finished instance's due_at
     * @param int $doneAt completion time
     */
    public static function next(array $rule, ?int $prevDue, int $doneAt, ?int $now = null, ?string $tz = null): ?int
    {
        $now ??= Auth::now();
        $rule = self::validate($rule, $prevDue ?? $doneAt);
        $every = $rule['every'];
        // time of day from the previous due date (else 09:00)
        if ($prevDue !== null) {
            $t = Jalali::at($prevDue, $tz);
            [$h, $i, $sec] = [(int)$t->format('G'), (int)$t->format('i'), (int)$t->format('s')];
        } else {
            [$h, $i, $sec] = [9, 0, 0];
        }
        $atTime = fn (\DateTimeImmutable $d) => $d->setTime($h, $i, $sec);
        if ($rule['mode'] === 'completion') {
            $base = $atTime(Jalali::at($doneAt, $tz));
            switch ($rule['freq']) {
                case 'daily':
                case 'interval':
                    $next = $base->modify("+$every day");
                    break;
                case 'weekly':
                    $d = $base->modify('+' . (7 * $every) . ' day');
                    for ($k = 0; $k < 7 && !in_array(Jalali::weekday($d), $rule['weekdays'], true); $k++) {
                        $d = $d->modify('+1 day');
                    }
                    $next = $d;
                    break;
                default: // monthly
                    [$jy, $jm] = Jalali::ofMs(self::ms($base), $tz);
                    [$jy, $jm] = Jalali::addMonths($jy, $jm, $every);
                    $next = Jalali::make($jy, $jm, min($rule['month_day'], Jalali::monthLength($jy, $jm)), $h, $i, $tz)->setTime($h, $i, $sec);
            }
            $n = self::ms($next);
        } else {
            $anchor = $prevDue ?? self::ms($atTime(Jalali::at($doneAt, $tz)));
            $after = max($anchor, $now);
            $n = null;
            foreach (self::slots($rule, $anchor, $h, $i, $sec, $tz) as $slot) {
                if ($slot > $after) {
                    $n = $slot;
                    break;
                }
            }
            if ($n === null) {
                return null;
            }
        }
        $n += $prevDue !== null ? $prevDue % 1000 : 0; // keep the exact time of day, milliseconds included
        if ($rule['until'] !== null && $n > $rule['until']) {
            return null;
        }
        return $n;
    }

    /** Schedule slots (ms) after the anchor, in order. Bounded. @return \Generator<int> */
    private static function slots(array $r, int $anchor, int $h, int $i, int $sec, ?string $tz): \Generator
    {
        $every = $r['every'];
        $a = Jalali::at($anchor, $tz)->setTime($h, $i, $sec);
        switch ($r['freq']) {
            case 'daily':
            case 'interval':
                for ($k = 1; $k <= 20000; $k++) {
                    yield self::ms($a->modify('+' . ($k * $every) . ' day'));
                }
                return;
            case 'weekly':
                $weekStart = $a->modify('-' . Jalali::weekday($a) . ' day'); // Saturday of the anchor's week
                for ($w = 0; $w <= 5000; $w += $every) {
                    foreach ($r['weekdays'] as $wd) {
                        $d = $weekStart->modify('+' . ($w * 7 + $wd) . ' day');
                        if (self::ms($d) > $anchor) {
                            yield self::ms($d);
                        }
                    }
                }
                return;
            default: // monthly
                [$jy, $jm] = Jalali::ofMs($anchor, $tz);
                for ($k = 0; $k <= 2400; $k += $every) {
                    [$y, $m] = Jalali::addMonths($jy, $jm, $k);
                    $d = Jalali::make($y, $m, min($r['month_day'], Jalali::monthLength($y, $m)), $h, $i, $tz)->setTime($h, $i, $sec);
                    if (self::ms($d) > $anchor) {
                        yield self::ms($d);
                    }
                }
        }
    }

    // ------------------------------------------------------------------ instances

    /** Deterministic id of the instance that follows $taskId (makes creation idempotent). */
    public static function nextId(string $taskId): string
    {
        $h = substr(hash('sha256', 'recur-next:' . $taskId), 0, 32);
        $h[12] = '5';
        $h[16] = dechex((hexdec($h[16]) & 0x3) | 0x8);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($h, 4));
    }

    /** TaskEvents listener: a recurring task became done → create the next instance. */
    public static function onStatus(Actor $a, array $before, string $status): void
    {
        if ($status === 'done' && ($before['status'] ?? '') !== 'done' && !empty($before['recurrence'])) {
            self::spawn($a->userId, (string)$before['id'], $a);
        }
    }

    /**
     * Create the next instance of a finished recurring task. Returns the new task id, or null (not recurring, not done,
     * series over, or already created).
     */
    public static function spawn(int $owner, string $taskId, ?Actor $a = null): ?string
    {
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT * FROM tasks WHERE id = ? AND user_id = ?');
        $st->execute([$taskId, $owner]);
        $t = $st->fetch();
        if (!$t || (int)$t['deleted'] === 1 || $t['status'] !== 'done' || empty($t['recurrence'])) {
            return null;
        }
        $newId = self::nextId($taskId);
        $ex = $pdo->prepare('SELECT 1 FROM tasks WHERE id = ?');
        $ex->execute([$newId]);
        if ($ex->fetchColumn()) {
            return null;
        }
        try {
            $rule = self::validate($t['recurrence'], $t['due_at'] === null ? null : (int)$t['due_at']);
        } catch (HttpError) {
            return null;
        }
        if ($rule === null) {
            return null;
        }
        $root = $t['recur_from_id'] ?: $t['id'];
        if ($rule['count'] !== null) {
            $c = $pdo->prepare('SELECT COUNT(*) FROM tasks WHERE user_id = ? AND (id = ? OR recur_from_id = ?)');
            $c->execute([$owner, $root, $root]);
            if ((int)$c->fetchColumn() >= $rule['count']) {
                return null;
            }
        }
        $prevDue = $t['due_at'] === null ? null : (int)$t['due_at'];
        $doneAt = (int)($t['completed_at'] ?: Auth::now());
        $due = self::next($rule, $prevDue, $doneAt);
        if ($due === null) {
            return null;
        }
        $start = null;
        if ($t['start_at'] !== null) {
            $start = $prevDue !== null ? (int)$t['start_at'] + ($due - $prevDue) : $due - max(0, $doneAt - (int)$t['start_at']);
        }
        $checklist = null;
        $cl = json_decode((string)$t['checklist'], true);
        if (is_array($cl)) {
            $checklist = json_encode(array_map(fn ($x) => is_array($x) ? array_merge($x, ['d' => false]) : $x, $cl),
                JSON_UNESCAPED_UNICODE);
        }
        $copy = ['user_id', 'project_id', 'parent_id', 'title', 'description', 'priority', 'kind', 'visibility', 'assignee_ids',
            'assign_mode', 'watcher_ids', 'created_by_id', 'assigned_by_id', 'estimate_min', 'starred', 'tags', 'remind_offsets',
            'template_id', 'assignee_type', 'assignee_name', 'created_by', 'sort_order'];
        $row = ['id' => $newId];
        foreach ($copy as $k) {
            if (array_key_exists($k, $t)) {
                $row[$k] = $t[$k];
            }
        }
        if ($t['project_id'] !== null) {
            $row['kind'] = 'project';
        }
        $row += ['status' => 'todo', 'due_at' => $due, 'start_at' => $start, 'checklist' => $checklist,
            'recurrence' => json_encode($rule, JSON_UNESCAPED_UNICODE), 'recur_from_id' => $root, 'source' => 'recurrence',
            'source_ref' => $taskId, 'processed_at' => Auth::now()];
        try {
            Sync::serverInsert('tasks', $row);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? 0) === 1062) {
                return null; // created by a parallel call
            }
            throw $e;
        }
        $a ??= Auth::forPerson($owner, 'تکرار');
        History::log($a, $t['project_id'], $newId, 'task_created', 'تکرار: ' . $t['title']);
        $st->execute([$newId, $owner]);
        if ($new = $st->fetch()) {
            TaskEvents::created($a, $new);
        }
        return $newId;
    }

    /** Cron safety net: finished recurring tasks of the last 30 days whose next instance is missing (e.g. old app clients). */
    public static function sweep(int $owner): int
    {
        $st = Db::pdo()->prepare("SELECT id FROM tasks WHERE user_id = ? AND deleted = 0 AND status = 'done' AND recurrence IS NOT NULL
                                    AND recurrence <> '' AND (completed_at IS NULL OR completed_at > ?) LIMIT 300");
        $st->execute([$owner, Auth::now() - 30 * self::DAY]);
        $n = 0;
        foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            try {
                if (self::spawn($owner, (string)$id) !== null) {
                    $n++;
                }
            } catch (\Throwable $e) {
                error_log('TaskMAN recurrence: ' . $e->getMessage());
            }
        }
        return $n;
    }

    /** Persian one-line description of a rule ("هر ۲ هفته، شنبه و دوشنبه"). */
    public static function describe(?array $r): string
    {
        if (!$r) {
            return '';
        }
        $e = (int)($r['every'] ?? 1);
        $n = Jalali::digits((string)$e);
        $s = match ($r['freq']) {
            'daily' => $e === 1 ? 'هر روز' : "هر $n روز",
            'interval' => "هر $n روز",
            'weekly' => ($e === 1 ? 'هر هفته' : "هر $n هفته") . '، '
                . implode(' و ', array_map(fn ($d) => Jalali::WEEKDAYS[$d], (array)($r['weekdays'] ?? []))),
            default => ($e === 1 ? 'هر ماه' : "هر $n ماه") . '، روز ' . Jalali::digits((string)($r['month_day'] ?? 1)),
        };
        return $s . (($r['mode'] ?? 'calendar') === 'completion' ? ' (پس از انجام)' : '');
    }
}
