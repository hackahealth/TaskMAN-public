<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Task reminders. Fire times: due_at − each offset in `remind_offsets` (minutes; NULL = the person's default from
 * settings, workspace `remind.default`, else [1440, 60]) plus the manual `remind_at`.
 * Cron sends what is due to every assignee (or the creator, else the owner) through Notify and records it in
 * task_reminders_sent. When several fire times passed unsent (server was down, task created late), only the latest
 * one is sent and the older ones are marked as covered. Due reminders are skipped once the task is more than an hour
 * overdue (the morning digest covers overdue work); a manual remind_at is sent up to a day late. Done and cancelled
 * tasks get nothing.
 */
final class Reminders
{
    private const LATE_DUE_MS = 3600000;
    private const LATE_MANUAL_MS = 86400000;
    private const DAY = 86400000;

    /** All fire times (ms) of a task for one person. @return list<int> ascending */
    public static function fireTimes(array $t, int $owner, int $personId): array
    {
        $out = [];
        if (!empty($t['due_at'])) {
            $offs = $t['remind_offsets'] ?? null;
            $offs = $offs === null || $offs === '' ? null : json_decode((string)$offs, true);
            if (!is_array($offs)) {
                $offs = Notify::defaultOffsets($owner, $personId);
            }
            foreach ($offs as $o) {
                if (is_numeric($o)) {
                    $out[] = (int)$t['due_at'] - (int)$o * 60000;
                }
            }
        }
        if (!empty($t['remind_at'])) {
            $out[] = (int)$t['remind_at'];
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    /** Candidate open tasks of a workspace that may have a reminder due now. */
    private static function candidates(int $owner, int $now): array
    {
        $st = Db::pdo()->prepare("SELECT * FROM tasks WHERE user_id = ? AND deleted = 0 AND status NOT IN ('done', 'cancelled')
                                    AND ((due_at IS NOT NULL AND due_at > ? AND due_at < ?) OR (remind_at IS NOT NULL AND remind_at <= ? AND remind_at > ?))
                                  LIMIT 2000");
        $st->execute([$owner, $now - self::LATE_DUE_MS, $now + 61 * self::DAY, $now, $now - self::LATE_MANUAL_MS]);
        return $st->fetchAll();
    }

    /**
     * What should be sent now: [{task, person_id, fire_at, covered:[older fire times]}].
     * @return list<array>
     */
    public static function due(int $owner, ?int $now = null): array
    {
        $now ??= Auth::now();
        $sent = Db::pdo()->prepare('SELECT 1 FROM task_reminders_sent WHERE task_id = ? AND person_id = ? AND fire_at = ? LIMIT 1');
        $out = [];
        foreach (self::candidates($owner, $now) as $t) {
            foreach (Notify::owners($t) as $pid) {
                $passed = [];
                foreach (self::fireTimes($t, $owner, $pid) as $f) {
                    if ($f > $now) {
                        continue;
                    }
                    $manual = !empty($t['remind_at']) && $f === (int)$t['remind_at'];
                    $late = $manual ? $now - $f > self::LATE_MANUAL_MS : (!empty($t['due_at']) && $now - (int)$t['due_at'] > self::LATE_DUE_MS);
                    if (!$late) {
                        $passed[] = $f;
                    }
                }
                if (!$passed) {
                    continue;
                }
                $latest = max($passed);
                $sent->execute([$t['id'], $pid, $latest]);
                if ($sent->fetchColumn()) {
                    continue;
                }
                $out[] = ['task' => $t, 'person_id' => $pid, 'fire_at' => $latest,
                    'covered' => array_values(array_filter($passed, fn ($f) => $f !== $latest))];
            }
        }
        return $out;
    }

    /** Cron: send due reminders. Returns the number of reminders handled. */
    public static function run(int $owner, ?int $now = null): int
    {
        $now ??= Auth::now();
        $rec = Db::pdo()->prepare('INSERT IGNORE INTO task_reminders_sent (task_id, person_id, fire_at, channel, sent_at) VALUES (?, ?, ?, ?, ?)');
        $n = 0;
        foreach (self::due($owner, $now) as $d) {
            $t = $d['task'];
            $text = '⏰ یادآوری: ' . Notify::line($t);
            if (!empty($t['due_at'])) {
                $left = (int)$t['due_at'] - $now;
                $text .= "\n" . ($left <= 0 ? 'موعد رسیده است.' : 'مانده: ' . self::left($left));
            }
            $r = Notify::toPeople($owner, [$d['person_id']], $text, (string)$t['id']);
            $channels = $r['people'][$d['person_id']] ?? [];
            foreach ($channels ?: ['none'] as $ch) {
                $rec->execute([$t['id'], $d['person_id'], $d['fire_at'], $ch, $now]);
            }
            foreach ($d['covered'] as $f) {
                $rec->execute([$t['id'], $d['person_id'], $f, 'covered', $now]);
            }
            $n++;
        }
        // keep the table small
        Db::pdo()->prepare('DELETE FROM task_reminders_sent WHERE sent_at < ? AND task_id IN (SELECT id FROM tasks WHERE user_id = ?)')
            ->execute([$now - 120 * self::DAY, $owner]);
        return $n;
    }

    private static function left(int $ms): string
    {
        $m = intdiv($ms + 59999, 60000);
        if ($m < 60) {
            return Jalali::digits((string)$m) . ' دقیقه';
        }
        if ($m < 1440) {
            return Jalali::digits((string)intdiv($m, 60)) . ' ساعت';
        }
        return Jalali::digits((string)intdiv($m, 1440)) . ' روز';
    }

    /** Upcoming reminders of the caller (next $days days). */
    public static function upcoming(Actor $a, int $days = 7): array
    {
        $now = Auth::now();
        $pid = $a->personId();
        $st = Db::pdo()->prepare("SELECT * FROM tasks WHERE user_id = ? AND deleted = 0 AND status NOT IN ('done', 'cancelled')
                                    AND ((due_at IS NOT NULL AND due_at > ? AND due_at < ?) OR (remind_at IS NOT NULL AND remind_at > ? AND remind_at < ?))
                                  LIMIT 2000");
        $st->execute([$a->userId, $now, $now + ($days + 61) * self::DAY, $now, $now + $days * self::DAY]);
        $out = [];
        foreach ($st->fetchAll() as $t) {
            if (!in_array($pid, Notify::owners($t), true) || !Notify::visible($a, $t)) {
                continue;
            }
            foreach (self::fireTimes($t, $a->userId, $pid) as $f) {
                if ($f > $now && $f < $now + $days * self::DAY) {
                    $out[] = Util::withTime(['task_id' => $t['id'], 'title' => $t['title'], 'project_id' => $t['project_id'],
                        'fire_at' => $f, 'due_at' => $t['due_at'] === null ? null : (int)$t['due_at']]);
                }
            }
        }
        usort($out, fn ($x, $y) => $x['fire_at'] <=> $y['fire_at']);
        return ['reminders' => $out];
    }

    /** Health: reminders that are due but not sent yet. */
    public static function backlog(int $owner): int
    {
        return count(self::due($owner, Auth::now() - 10 * 60000)); // older than one cron tick
    }

    // ------------------------------------------------------------------ writes (access checked by the caller)

    /** set_reminder: remind_offsets (list of minutes, null = person default) and/or remind_at (ms or date, null clears). */
    public static function set(Actor $a, array $in): array
    {
        $t = ScheduleTools::editableTask($a, $in);
        $f = [];
        if (array_key_exists('remind_offsets', $in)) {
            $f['remind_offsets'] = $in['remind_offsets'] === null ? null
                : json_encode(Notify::cleanOffsets((array)$in['remind_offsets']));
        }
        if (array_key_exists('remind_at', $in)) {
            $f['remind_at'] = Util::time($in['remind_at']);
        }
        if (!$f) {
            throw new HttpError(400, 'give remind_offsets and/or remind_at');
        }
        Sync::serverUpdate('tasks', $t['id'], $f);
        History::log($a, $t['project_id'], $t['id'], 'task_updated', 'یادآوری: ' . $t['title']);
        $after = Tasks::get($a, $t['id']);
        TaskEvents::changed($a, $t, $after);
        return ['ok' => true, 'task_id' => $t['id'], 'remind_offsets' => json_decode((string)$after['remind_offsets'], true),
            'remind_at' => $after['remind_at'] === null ? null : (int)$after['remind_at'],
            'fire_times' => self::fireTimes($after, $a->userId, Notify::owners($after)[0])];
    }

    /** snooze_task: move due_at by N days (default 1), or set remind_at to a given time. */
    public static function snooze(Actor $a, array $in): array
    {
        $t = ScheduleTools::editableTask($a, $in);
        $f = [];
        if (isset($in['remind_at']) && $in['remind_at'] !== '') {
            $f['remind_at'] = Util::time($in['remind_at']);
        } else {
            $days = (int)($in['days'] ?? 1);
            if ($days < 1 || $days > 365) {
                throw new HttpError(400, 'days must be 1..365');
            }
            $now = Auth::now();
            if (!empty($t['due_at'])) {
                // a late task moves to N days from today, keeping its time of day
                $base = (int)$t['due_at'];
                while ($base + self::DAY <= $now) {
                    $base += self::DAY;
                }
                $f['due_at'] = $base + $days * self::DAY;
                if (!empty($t['start_at'])) {
                    $f['start_at'] = (int)$t['start_at'] + ($f['due_at'] - (int)$t['due_at']);
                }
            } else {
                $f['remind_at'] = $now + $days * self::DAY;
            }
        }
        Sync::serverUpdate('tasks', $t['id'], $f);
        History::log($a, $t['project_id'], $t['id'], 'task_updated', 'تعویق: ' . $t['title']);
        $after = Tasks::get($a, $t['id']);
        TaskEvents::changed($a, $t, $after);
        return ['ok' => true, 'task_id' => $t['id'], 'due_at' => $after['due_at'] === null ? null : (int)$after['due_at'],
            'remind_at' => $after['remind_at'] === null ? null : (int)$after['remind_at']];
    }
}
