<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Scheduled AI work. The user defines jobs (what, which project or all, how often) in the app; a runner on the
 * user's PC (LM Studio + Windows Task Scheduler, see integrations/local-runner) asks for due jobs, runs them with
 * the local model through the normal tools, and reports the result. A claim stops two runners doing the same job.
 */
final class AgentJobs
{
    public const KINDS = ['process_all', 'triage_inbox', 'extract_subtasks', 'refresh_briefs', 'custom'];
    private const CLAIM_MS = 30 * 60 * 1000;

    public static function list(Actor $a): array
    {
        $a->require('read');
        $st = Db::pdo()->prepare('SELECT * FROM agent_jobs WHERE user_id = ? ORDER BY name');
        $st->execute([$a->userId]);
        return ['jobs' => array_map([self::class, 'out'], array_values(array_filter($st->fetchAll(), fn ($j) => $a->canProject($j['project_id'])))), 'kinds' => self::KINDS];
    }

    private static function out(array $j): array
    {
        foreach (['interval_minutes', 'enabled', 'next_run_at', 'claimed_until', 'last_run_at', 'runs', 'created_at', 'updated_at'] as $k) {
            $j[$k] = $j[$k] === null ? null : (int)$j[$k];
        }
        unset($j['user_id']);
        return Util::withTime($j);
    }

    private static function get(Actor $a, string $id): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM agent_jobs WHERE id = ? AND user_id = ?');
        $st->execute([$id, $a->userId]);
        $j = $st->fetch();
        if (!$j) {
            throw new HttpError(404, 'job not found');
        }
        $a->requireProject($j['project_id']);
        return $j;
    }

    public static function save(Actor $a, array $in): array
    {
        $a->require('write');
        if ($a->type() === 'agent') {
            throw new HttpError(403, 'only the user can create or change scheduled AI jobs');
        }
        $id = Util::id($in, 'job_id', false);
        $cur = $id ? self::get($a, $id) : null;
        $kind = (string)($in['kind'] ?? $cur['kind'] ?? 'process_all');
        if (!in_array($kind, self::KINDS, true)) {
            throw new HttpError(400, 'kind must be one of ' . implode(', ', self::KINDS));
        }
        $pid = array_key_exists('project_id', $in) ? Util::id($in, 'project_id', false) : ($cur['project_id'] ?? null);
        if ($pid !== null) {
            Projects::get($a, $pid);
        }
        $prompt = array_key_exists('prompt', $in) ? Util::str($in, 'prompt', 20000) : ($cur['prompt'] ?? null);
        if ($kind === 'custom' && trim((string)$prompt) === '') {
            throw new HttpError(400, "a custom job needs a 'prompt'");
        }
        $connection = array_key_exists('agent_id', $in) ? ($in['agent_id'] === null ? null : (int)$in['agent_id']) : ($cur['connection_id'] ?? null);
        if ($connection !== null) {
            Policy::agent($a, (int)$connection);
            $cq = Db::pdo()->prepare('SELECT 1 FROM agents WHERE id=? AND user_id=?');
            $cq->execute([$connection,$a->userId]);
            if (!$cq->fetchColumn()) {
                throw new HttpError(400, 'unknown AI connection');
            }
        } elseif (Policy::permissions($a)['agents'] !== null) {
            throw new HttpError(403, 'choose a specific allowed AI connection');
        }
        $interval = max(5, min(7 * 24 * 60, (int)($in['interval_minutes'] ?? $cur['interval_minutes'] ?? 60)));
        $now = Auth::now();
        $row = [
            'name' => Util::str($in, 'name', 255) ?? $cur['name'] ?? ($kind . ($pid ? '' : ' (all projects)')),
            'kind' => $kind, 'prompt' => $prompt, 'project_id' => $pid,'connection_id' => $connection,'requested_by' => $a->personId(),
            'runner' => Util::str($in, 'runner', 64) ?? $cur['runner'] ?? 'local',
            'interval_minutes' => $interval,
            'enabled' => array_key_exists('enabled', $in) ? (int)(bool)$in['enabled'] : (int)($cur['enabled'] ?? 1),
            'updated_at' => $now,
        ];
        $pdo = Db::pdo();
        if ($cur) {
            $sets = implode(', ', array_map(fn ($k) => "`$k` = ?", array_keys($row)));
            $pdo->prepare("UPDATE agent_jobs SET $sets WHERE id = ?")->execute([...array_values($row), $id]);
        } else {
            $id = Sync::uuid();
            $row += ['id' => $id, 'user_id' => $a->userId, 'next_run_at' => $now, 'created_at' => $now];
            $cols = implode(', ', array_map(fn ($k) => "`$k`", array_keys($row)));
            $pdo->prepare("INSERT INTO agent_jobs ($cols) VALUES (" . implode(', ', array_fill(0, count($row), '?')) . ')')
                ->execute(array_values($row));
        }
        History::log($a, $pid, null, 'agent_job', ($cur ? 'updated: ' : 'created: ') . $row['name']
            . " — every {$interval} min" . ($row['enabled'] ? '' : ' (paused)'));
        return ['job_id' => $id];
    }

    public static function delete(Actor $a, array $in): array
    {
        $a->require('write');
        if ($a->type() === 'agent') {
            throw new HttpError(403, 'only the user can delete scheduled AI jobs');
        }
        $j = self::get($a, Util::id($in, 'job_id'));
        Db::pdo()->prepare('DELETE FROM agent_jobs WHERE id = ?')->execute([$j['id']]);
        History::log($a, $j['project_id'], null, 'agent_job', 'deleted: ' . $j['name']);
        return ['ok' => true];
    }

    /** Ask the server to run a job now (next runner poll). */
    public static function runNow(Actor $a, array $in): array
    {
        $a->require('write');
        $j = self::get($a, Util::id($in, 'job_id'));
        Db::pdo()->prepare('UPDATE agent_jobs SET next_run_at = 0, updated_at = ? WHERE id = ?')->execute([Auth::now(), $j['id']]);
        return ['ok' => true];
    }

    /** Runner: take the most overdue enabled job (or nothing). Returns the instructions to give the model. */
    public static function claimDue(Actor $a, array $in): array
    {
        $a->require('write');
        $runner = Util::str($in, 'runner', 64) ?? 'local';
        $now = Auth::now();
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            $scope = '';
            $scopeArgs = [];
            if ($a->projectIds !== null) {
                if (!$a->projectIds) {
                    $pdo->commit();
                    return ['job' => null];
                }$scope = ' AND project_id IN ('.implode(',', array_fill(0, count($a->projectIds), '?')).')';
                $scopeArgs = $a->projectIds;
            }
            $scope .= ' AND (connection_id IS NULL OR connection_id=?)';
            $scopeArgs[] = $a->agentId ?? 0;
            $st = $pdo->prepare('SELECT * FROM agent_jobs WHERE user_id = ? AND enabled = 1 AND runner = ? AND next_run_at <= ?
                                    AND (claimed_until IS NULL OR claimed_until < ?)
                                  ' . $scope . ' ORDER BY next_run_at LIMIT 1 FOR UPDATE');
            $st->execute([$a->userId, $runner, $now, $now,...$scopeArgs]);
            $j = $st->fetch();
            if (!$j) {
                $pdo->commit();
                return ['job' => null];
            }
            if ($j['requested_by'] !== null && $a->isAgent()) {
                try {
                    $requester = Auth::forPerson((int)$j['requested_by']);
                    Policy::agent($requester, $a->agentId);
                    $requester->requireLevel($j['project_id'], 'manager');
                } catch (HttpError) {
                    $pdo->prepare('UPDATE agent_jobs SET enabled=0 WHERE id=?')->execute([$j['id']]);
                    $pdo->commit();
                    return ['job' => null];
                }
            }
            $model = Util::str($in, 'model', 64);
            $pdo->prepare('UPDATE agent_jobs SET claimed_by = ?, claimed_until = ?, claimed_model = ? WHERE id = ?')
                ->execute([$a->name, $now + self::CLAIM_MS, $model, $j['id']]);
            Ai::recordModel($a, $model);
            if ($a->isAgent()) {
                WorkRuns::start($a, ['project_id' => $j['project_id'],'job_id' => $j['id'],'goal' => $j['name'],'model' => $model]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['job' => self::out($j) + ['instructions' => self::instructions($a, $j)]];
    }

    private static function instructions(Actor $a, array $j): string
    {
        $prompts = Guide::prompts();
        $text = $j['kind'] === 'custom' ? (string)$j['prompt'] : ($prompts[$j['kind']]['text'] ?? $prompts['process_all']['text']);
        if ($j['project_id']) {
            $p = Projects::get($a, $j['project_id']);
            $text .= "\n\nScope: only the project \"{$p['name']}\" (project_id {$p['id']}); ignore other projects.";
        }
        if ($j['kind'] !== 'custom' && trim((string)$j['prompt']) !== '') {
            $text .= "\n\nExtra instructions from the user: " . $j['prompt'];
        }
        return $text . "\n\nYou are running unattended: do not wait for answers. Where the guide says to ask the user, "
            . "leave the item unchanged and list it under 'needs the user' in your final report. Finish with a short "
            . "Persian report (what you changed, what needs the user).\n\n--- Agent guide ---\n" . Guide::text();
    }

    /** Runner: report the outcome; schedules the next run. */
    public static function finish(Actor $a, array $in): array
    {
        $a->require('write');
        $j = self::get($a, Util::id($in, 'job_id'));
        if ($j['claimed_by'] !== $a->name || (int)$j['claimed_until'] < Auth::now()) {
            throw new HttpError(409, 'only the live runner can finish this job');
        }
        $status = in_array($in['status'] ?? '', ['ok', 'error'], true) ? $in['status'] : 'ok';
        $result = Util::str($in, 'result', 60000) ?? '';
        if (mb_strlen(trim($result)) < 10) {
            throw new HttpError(422, "give a 'result': a short report of what was done");
        }
        $now = Auth::now();
        Db::pdo()->prepare('UPDATE agent_jobs SET claimed_by = NULL, claimed_until = NULL, last_run_at = ?, last_status = ?,
                                   last_result = ?, runs = runs + 1, next_run_at = ? WHERE id = ?')
            ->execute([$now, $status, $result, $now + (int)$j['interval_minutes'] * 60000, $j['id']]);
        if ($a->isAgent()) {
            $rq = Db::pdo()->prepare("SELECT id FROM agent_runs WHERE job_id=? AND agent_id=? AND status='running' ORDER BY started_at DESC LIMIT 1");
            $rq->execute([$j['id'],$a->agentId]);
            $rid = $rq->fetchColumn();
            if ($rid) {
                WorkRuns::finish($a, ['run_id' => $rid,'report' => $result,'status' => $status === 'ok' ? 'completed' : 'failed']);
            }
        }
        History::log($a, $j['project_id'], null, 'agent_job_run', $j['name'] . ' — ' . $status . ': ' . mb_substr($result, 0, 1500));
        return ['ok' => true, 'next_run_at' => $now + (int)$j['interval_minutes'] * 60000];
    }
}
