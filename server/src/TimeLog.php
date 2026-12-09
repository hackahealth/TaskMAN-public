<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 1.7 time log: timers and manual entries per person on a task (time_entries, synced). tasks.time_spent_sec is the
 * server-maintained sum of finished entries. One running timer per person: starting another stops the first.
 */
final class TimeLog
{
    /** Recalculate tasks.time_spent_sec from its finished entries (bumps rev only when it changed). */
    public static function recompute(Actor $a, string $taskId): void
    {
        $st = Db::pdo()->prepare('SELECT COALESCE(SUM(seconds), 0) FROM time_entries
                                   WHERE task_id = ? AND user_id = ? AND deleted = 0 AND ended_at IS NOT NULL');
        $st->execute([$taskId, $a->userId]);
        $sum = (int)$st->fetchColumn();
        $cur = Db::pdo()->prepare('SELECT time_spent_sec FROM tasks WHERE id = ? AND user_id = ?');
        $cur->execute([$taskId, $a->userId]);
        $old = $cur->fetchColumn();
        if ($old !== false && (int)$old !== $sum) {
            Sync::serverUpdate('tasks', $taskId, ['time_spent_sec' => $sum]);
        }
    }

    /** The caller's running timer (any task), or null. */
    public static function running(Actor $a): ?array
    {
        $st = Db::pdo()->prepare('SELECT * FROM time_entries WHERE user_id = ? AND person_id = ? AND ended_at IS NULL AND deleted = 0
                                   ORDER BY started_at DESC LIMIT 1');
        $st->execute([$a->userId, $a->personId()]);
        return $st->fetch() ?: null;
    }

    public static function start(Actor $a, string $taskId, array $in = []): array
    {
        $a->require('write');
        $t = Tasks::get($a, $taskId);
        $a->requireTask($t, 'work');
        return Atomic::run($a->userId, function () use ($a, $t, $in) {
            $stopped = null;
            $run = self::running($a);
            if ($run && $run['task_id'] === $t['id']) {
                return ['ok' => true, 'entry' => self::out($run), 'already_running' => true];
            }
            if ($run) {
                $stopped = self::finish($a, $run, null);
            }
            $id = Sync::uuid();
            $now = Auth::now();
            Sync::serverInsert('time_entries', [
                'id' => $id, 'user_id' => $a->userId, 'task_id' => $t['id'], 'project_id' => $t['project_id'],
                'person_id' => $a->personId(), 'started_at' => $now, 'ended_at' => null, 'seconds' => 0,
                'note' => Util::str($in, 'note', 500),
            ]);
            if ($t['status'] === 'todo') {
                Sync::serverUpdate('tasks', $t['id'], ['status' => 'doing']);
                TaskEvents::status($a, $t, 'doing');
            }
            History::log($a, $t['project_id'], $t['id'], 'timer_started', $t['title']);
            return ['ok' => true, 'entry' => self::out(self::entry($a, $id)), 'stopped' => $stopped];
        });
    }

    /** Stop the caller's running timer (on this task when $taskId is given). */
    public static function stop(Actor $a, ?string $taskId, array $in = []): array
    {
        $a->require('write');
        return Atomic::run($a->userId, function () use ($a, $taskId, $in) {
            $run = self::running($a);
            if (!$run || ($taskId !== null && $run['task_id'] !== $taskId)) {
                throw new HttpError(409, 'no running timer' . ($taskId !== null ? ' on this task' : '') . ' / تایمری در حال اجرا نیست');
            }
            Tasks::get($a, $run['task_id']);
            return ['ok' => true, 'entry' => self::finish($a, $run, Util::str($in, 'note', 500))];
        });
    }

    private static function finish(Actor $a, array $run, ?string $note): array
    {
        $end = max((int)$run['started_at'], Auth::now());
        $f = ['ended_at' => $end, 'seconds' => intdiv($end - (int)$run['started_at'], 1000)];
        if ($note !== null) {
            $f['note'] = $note;
        }
        Sync::serverUpdate('time_entries', $run['id'], $f);
        self::recompute($a, $run['task_id']);
        $t = Tasks::find($a, $run['task_id']);
        History::log($a, $t['project_id'], $t['id'], 'time_logged', $t['title'] . ' · ' . self::human($f['seconds']));
        return self::out(self::entry($a, $run['id']));
    }

    /** Manual entry: {seconds} or {started_at, ended_at}, optional note. */
    public static function add(Actor $a, string $taskId, array $in): array
    {
        $a->require('write');
        $t = Tasks::get($a, $taskId);
        $a->requireTask($t, 'work');
        $start = Util::time($in['started_at'] ?? null);
        $end = Util::time($in['ended_at'] ?? null);
        $secs = (int)($in['seconds'] ?? 0);
        if (isset($in['minutes']) && $secs <= 0) {
            $secs = (int)round((float)$in['minutes'] * 60);
        }
        if ($start !== null && $end !== null) {
            if ($end < $start) {
                throw new HttpError(400, 'ended_at is before started_at');
            }
            $secs = $secs > 0 ? $secs : intdiv($end - $start, 1000);
        } elseif ($secs > 0) {
            $end = $end ?? Auth::now();
            $start = $start ?? $end - $secs * 1000;
        } else {
            throw new HttpError(400, "give 'seconds' (or 'minutes'), or 'started_at' + 'ended_at'");
        }
        if ($secs <= 0 || $secs > 366 * 86400) {
            throw new HttpError(400, 'seconds out of range');
        }
        $id = Sync::uuid();
        Atomic::run($a->userId, function () use ($a, $t, $id, $start, $end, $secs, $in) {
            Sync::serverInsert('time_entries', [
                'id' => $id, 'user_id' => $a->userId, 'task_id' => $t['id'], 'project_id' => $t['project_id'],
                'person_id' => $a->personId(), 'started_at' => $start, 'ended_at' => $end, 'seconds' => $secs,
                'note' => Util::str($in, 'note', 500),
            ]);
            self::recompute($a, $t['id']);
            History::log($a, $t['project_id'], $t['id'], 'time_logged', $t['title'] . ' · ' . self::human($secs));
        });
        return ['ok' => true, 'entry' => self::out(self::entry($a, $id)), 'time_spent_sec' => (int)Tasks::find($a, $t['id'])['time_spent_sec']];
    }

    /** Entries, totals per person and the AI tokens spent on this task (ai_usage.task_id). */
    public static function forTask(Actor $a, string $taskId): array
    {
        $a->require('read');
        $t = Tasks::get($a, $taskId);
        $st = Db::pdo()->prepare('SELECT * FROM time_entries WHERE task_id = ? AND user_id = ? AND deleted = 0 ORDER BY started_at');
        $st->execute([$t['id'], $a->userId]);
        $people = Tasks::people($a->userId);
        $entries = [];
        $byPerson = [];
        $total = 0;
        $running = 0;
        $now = Auth::now();
        foreach ($st->fetchAll() as $r) {
            $e = self::out($r);
            $pid = (int)$r['person_id'];
            $e['person_name'] = $people[$pid]['name'] ?? null;
            $entries[] = $e;
            $secs = $r['ended_at'] === null ? intdiv(max(0, $now - (int)$r['started_at']), 1000) : (int)$r['seconds'];
            if ($r['ended_at'] === null) {
                $running += $secs;
            } else {
                $total += $secs;
            }
            $byPerson[$pid] ??= ['person_id' => $pid, 'name' => $people[$pid]['name'] ?? null, 'seconds' => 0];
            $byPerson[$pid]['seconds'] += $secs;
        }
        $u = Db::pdo()->prepare('SELECT COALESCE(model, agent) AS model, SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens
                                   FROM ai_usage WHERE user_id = ? AND task_id = ? GROUP BY COALESCE(model, agent) ORDER BY 2');
        $u->execute([$a->userId, $t['id']]);
        $models = [];
        $in = 0;
        $outT = 0;
        foreach ($u->fetchAll() as $m) {
            $models[] = ['model' => $m['model'], 'input_tokens' => (int)$m['input_tokens'], 'output_tokens' => (int)$m['output_tokens']];
            $in += (int)$m['input_tokens'];
            $outT += (int)$m['output_tokens'];
        }
        return [
            'task_id' => $t['id'], 'entries' => $entries,
            'totals' => ['seconds' => $total, 'running_seconds' => $running, 'human' => self::human($total + $running),
                'by_person' => array_values($byPerson), 'estimate_min' => $t['estimate_min'] === null ? null : (int)$t['estimate_min']],
            'ai_tokens' => ['input' => $in, 'output' => $outT, 'total' => $in + $outT, 'by_model' => $models],
        ];
    }

    private static function entry(Actor $a, string $id): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM time_entries WHERE id = ? AND user_id = ?');
        $st->execute([$id, $a->userId]);
        return $st->fetch() ?: [];
    }

    private static function out(array $r): array
    {
        return Util::withTime(['id' => $r['id'], 'task_id' => $r['task_id'], 'person_id' => $r['person_id'] === null ? null : (int)$r['person_id'],
            'started_at' => (int)$r['started_at'], 'ended_at' => $r['ended_at'] === null ? null : (int)$r['ended_at'],
            'seconds' => (int)$r['seconds'], 'note' => $r['note'], 'running' => $r['ended_at'] === null]);
    }

    public static function human(int $secs): string
    {
        $h = intdiv($secs, 3600);
        $m = intdiv($secs % 3600, 60);
        return $h > 0 ? sprintf('%d:%02d h', $h, $m) : sprintf('%d min', $m);
    }
}
