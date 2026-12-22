<?php

declare(strict_types=1);

namespace TaskMan;

/** Durable, append-only checkpoints and final reports, independent of chat sessions. */
final class WorkRuns
{
    public static function start(Actor $a, array $in, bool $implicit = false): array
    {
        $a->require('write');
        if (!$a->isAgent()) {
            throw new HttpError(403, 'a work run belongs to an AI connection');
        }
        $pid = Util::id($in, 'project_id', false);
        if (!empty($in['task_id'])) {
            $pid = Tasks::get($a, Util::id($in, 'task_id'))['project_id'];
        }
        $a->requireProject($pid);
        $a->requireLevel($pid, 'editor');
        self::expire($a);
        if (!$implicit) {
            // An explicit run takes over: the automatic bookkeeping run of this connection in this project is closed.
            self::closeImplicit($a, $pid);
        }
        self::limits($a);
        $id = Sync::uuid();
        $now = Auth::now();
        $st = Db::pdo()->prepare('INSERT INTO agent_runs (id,user_id,project_id,task_id,job_id,agent_id,member_id,model,goal,context_version,started_at,updated_at,lease_until,implicit) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $st->execute([$id,$a->userId,$pid,$in['task_id'] ?? null,$in['job_id'] ?? null,$a->agentId,$a->memberId,Util::str($in, 'model', 128),Util::str($in, 'goal', 10000, true),$in['context_version'] ?? null,$now,$now,$now + 1800000,$implicit ? 1 : 0]);
        return ['run_id' => $id];
    }

    /**
     * 2.1: a run is "implicit" when one write opened it automatically (no start_work_run). Rows from 2.0 have no flag,
     * so they are recognized by a heuristic: no model, no checkpoint and no report, and the goal is just the name of the
     * tool that opened it (create_task, update_task, upload_chunk, file_uploaded, sync_tasks …) — that is exactly what
     * record() wrote as goal. Implicit runs are bookkeeping, never "interrupted work": when their lease ends they are
     * completed with an automatic report that summarizes their events.
     */
    public static function isImplicit(array $r, ?array $tools = null): bool
    {
        if (!empty($r['implicit'])) {
            return true;
        }
        if (($r['model'] ?? null) !== null || trim((string)($r['report'] ?? '')) !== '') {
            return false;
        }
        $g = trim((string)($r['goal'] ?? ''));
        if (!preg_match('/^[a-z][a-z0-9_]{2,63}$/', $g)) {
            return false;
        }
        if (!($g === 'file_uploaded' || str_starts_with($g, 'sync_') || isset(Tools::all()[$g]))) {
            return false;
        }
        $tools ??= self::eventTools((string)$r['id']);
        return !in_array('checkpoint', array_keys($tools), true);
    }

    /** tool => count of a run's events. */
    private static function eventTools(string $runId): array
    {
        $q = Db::pdo()->prepare('SELECT tool, COUNT(*) AS n FROM run_events WHERE run_id=? GROUP BY tool ORDER BY n DESC, tool');
        $q->execute([$runId]);
        $out = [];
        foreach ($q->fetchAll() as $e) {
            $out[(string)$e['tool']] = (int)$e['n'];
        }
        return $out;
    }

    /** «ثبت خودکار: N عمل» + the tools used, e.g. «ثبت خودکار: ۳ عمل (create_task×2، update_task)». */
    public static function autoReport(array $tools): string
    {
        $n = array_sum($tools);
        $parts = [];
        foreach ($tools as $t => $c) {
            $parts[] = $c > 1 ? $t . '×' . $c : $t;
        }
        return 'ثبت خودکار: ' . $n . ' عمل' . ($parts ? ' (' . implode('، ', $parts) . ')' : '');
    }

    /** Complete an implicit run with its automatic report (lease ended, or an explicit run took over). */
    private static function completeImplicit(array $r, ?array $tools = null): void
    {
        $tools ??= self::eventTools((string)$r['id']);
        $now = Auth::now();
        $end = $r['status'] === 'running' ? min($now, (int)$r['lease_until']) : (int)($r['finished_at'] ?? $now);
        Db::pdo()->prepare("UPDATE agent_runs SET status='completed',implicit=1,report=COALESCE(report,?),finished_at=?,updated_at=? WHERE id=? AND status IN ('running','interrupted')")
            ->execute([self::autoReport($tools), $end, $now, $r['id']]);
    }

    private static function closeImplicit(Actor $a, ?string $pid): void
    {
        $q = Db::pdo()->prepare("SELECT * FROM agent_runs WHERE user_id=? AND agent_id=? AND member_id <=> ? AND project_id <=> ? AND status='running' AND implicit=1");
        $q->execute([$a->userId, $a->agentId, $a->memberId, $pid]);
        foreach ($q->fetchAll() as $r) {
            self::completeImplicit($r);
        }
    }
    /**
     * Mark expired explicit leases interrupted without inventing success or replacing a checkpoint report.
     * Expired implicit runs (and 2.0 rows that look implicit, see isImplicit) are completed with an automatic report.
     */
    public static function expire(Actor $a): int
    {
        $now = Auth::now();
        $sql = "SELECT * FROM agent_runs WHERE user_id=? AND ((status='running' AND lease_until<?)"
            . " OR (status='interrupted' AND implicit=0 AND model IS NULL AND report IS NULL AND goal REGEXP '^[a-z][a-z0-9_]{2,63}$'))";
        $args = [$a->userId, $now];
        if ($a->isAgent()) {
            $sql .= ' AND agent_id=? AND member_id <=> ?';
            array_push($args, $a->agentId, $a->memberId);
        }
        if ($a->projectIds !== null) {
            if (!$a->projectIds) return 0;
            $sql .= ' AND project_id IN ('.implode(',', array_fill(0, count($a->projectIds), '?')).')';
            array_push($args, ...$a->projectIds);
        }
        $q = Db::pdo()->prepare($sql . ' LIMIT 500');
        $q->execute($args);
        $n = 0;
        foreach ($q->fetchAll() as $r) {
            $tools = self::eventTools((string)$r['id']);
            if (self::isImplicit($r, $tools)) {
                self::completeImplicit($r, $tools);
                $n++;
            } elseif ($r['status'] === 'running') {
                $u = Db::pdo()->prepare("UPDATE agent_runs SET status='interrupted',finished_at=?,updated_at=? WHERE id=? AND status='running' AND lease_until<?");
                $u->execute([$now, $now, $r['id'], $now]);
                $n += $u->rowCount();
            }
        }
        return $n;
    }
    public static function limits(Actor $a, bool $parallel = true): void
    {
        if (!$a->isAgent()) {
            return;
        }
        $st = Db::pdo()->prepare('SELECT limits_json FROM agents WHERE id=? AND user_id=?');
        $st->execute([$a->agentId,$a->userId]);
        $l = json_decode((string)$st->fetchColumn(), true) ?: [];
        if (!empty($l['paused'])) {
            throw new HttpError(403, 'this AI connection is paused');
        }
        if ($parallel && !empty($l['max_parallel'])) {
            $q = Db::pdo()->prepare("SELECT COUNT(*) FROM agent_runs WHERE agent_id=? AND status='running' AND implicit=0 AND lease_until>?");
            $q->execute([$a->agentId,Auth::now()]);
            if ((int)$q->fetchColumn() >= (int)$l['max_parallel']) {
                throw new HttpError(429, 'AI parallel run limit reached');
            }
        }
        if (!empty($l['daily_tokens'])) {
            $q = Db::pdo()->prepare('SELECT COALESCE(SUM(input_tokens+output_tokens),0) FROM ai_usage WHERE user_id=? AND agent=? AND created_at>=?');
            $q->execute([$a->userId,$a->name,Auth::now() - 86400000]);
            if ((int)$q->fetchColumn() >= (int)$l['daily_tokens']) {
                throw new HttpError(429, 'AI daily token budget reached');
            }
        }
    }
    private static function own(Actor $a, string $id): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM agent_runs WHERE id=? AND user_id=?');
        $st->execute([$id,$a->userId]);
        $r = $st->fetch();
        if (!$r) {
            throw new HttpError(404, 'run not found');
        }
        $a->requireProject($r['project_id']);
        $a->requireLevel($r['project_id'], 'editor');
        if (!$a->isAgent() || (int)$r['agent_id'] !== $a->agentId || ($r['member_id'] === null ? null : (int)$r['member_id']) !== $a->memberId) {
            throw new HttpError(403, 'this run belongs to another connection');
        }
        if ($r['status'] !== 'running') {
            throw new HttpError(409, 'run already finished');
        }
        return $r;
    }
    public static function checkpoint(Actor $a, array $in): array
    {
        $a->require('write');
        $r = self::own($a, Util::id($in, 'run_id'));
        $note = Util::str($in, 'report', 60000, true);
        $now = Auth::now();
        Db::pdo()->prepare('INSERT INTO run_events (run_id,actor_id,tool,details,created_at) VALUES (?,?,?,?,?)')->execute([$r['id'],$a->agentId,'checkpoint',$note,$now]);
        Db::pdo()->prepare('UPDATE agent_runs SET updated_at=?,lease_until=? WHERE id=?')->execute([$now,$now + 1800000,$r['id']]);
        return ['ok' => true];
    }
    public static function finish(Actor $a, array $in): array
    {
        $a->require('write');
        $r = self::own($a, Util::id($in, 'run_id'));
        $report = Util::str($in, 'report', 60000, true);
        if (mb_strlen(trim($report)) < 10) {
            throw new HttpError(422, 'a meaningful final report is required');
        }
        $status = $in['status'] ?? 'completed';
        if (!in_array($status, ['completed','blocked','interrupted','failed'], true)) {
            throw new HttpError(400, 'invalid run status');
        }
        $artifacts = $in['artifacts'] ?? [];
        if (!is_array($artifacts) || count($artifacts) > 100) {
            throw new HttpError(400, 'artifacts must be a list of source references');
        }
        foreach ($artifacts as $ref) {
            if (!is_array($ref)) {
                throw new HttpError(400, 'invalid artifact');
            }
            if (!empty($ref['file_id'])) {
                $file = FileStore::resolve($a, $ref);
                if ($file['project_id'] !== $r['project_id']) {
                    throw new HttpError(403, 'artifact belongs to another project');
                }FileStore::versionRow($file, isset($ref['version']) ? (int)$ref['version'] : null);
            } elseif (!empty($ref['task_id'])) {
                $task = Tasks::get($a, Util::id($ref, 'task_id'));
                if ($task['project_id'] !== $r['project_id']) {
                    throw new HttpError(403, 'artifact belongs to another project');
                }
            } else {
                throw new HttpError(400, 'artifact needs file_id or task_id');
            }
        }
        if ($status === 'completed' && !empty($r['project_id']) && empty($in['_writeback_checked'])) {
            WriteBack::guardFinish($a, $r['project_id'], $report . "\n" . (string)($in['changes'] ?? ''), (int)$r['started_at'], $in);
        }
        $now = Auth::now();
        Db::pdo()->prepare("UPDATE agent_runs SET status=?,report=?,changes_text=?,remaining=?,blockers=?,next_step=?,artifacts=?,updated_at=?,finished_at=? WHERE id=? AND status='running'")
            ->execute([$status,$report,Util::str($in, 'changes', 60000),Util::str($in, 'remaining', 20000),Util::str($in, 'blockers', 20000),Util::str($in, 'next_step', 20000),json_encode($in['artifacts'] ?? []),$now,$now,$r['id']]);
        History::log($a, $r['project_id'], $r['task_id'], 'run_finished', $r['id'].' — '.$report);
        return ['ok' => true,'run_id' => $r['id']];
    }
    public static function list(Actor $a, array $in): array
    {
        Policy::module($a, 'reports');
        $a->require('read');
        $pid = Util::id($in, 'project_id', false);
        if ($pid !== null) {
            $a->requireProject($pid);
        }
        $sql = 'SELECT r.*, ag.name AS agent FROM agent_runs r JOIN agents ag ON ag.id=r.agent_id WHERE r.user_id=?';
        $args = [$a->userId];
        if ($pid !== null) {
            $sql .= ' AND r.project_id=?';
            $args[] = $pid;
        }
        if (!empty($in['explicit_only'])) {
            $sql .= ' AND r.implicit=0';
        }
        if ($a->projectIds !== null) {
            if (!$a->projectIds) {
                return ['runs' => []];
            } $sql .= ' AND r.project_id IN ('.implode(',', array_fill(0, count($a->projectIds), '?')).')';
            array_push($args, ...$a->projectIds);
        }
        $limit = max(1, min(100, (int)($in['limit'] ?? 30)));
        $offset = max(0, (int)($in['offset'] ?? 0));
        $st = Db::pdo()->prepare($sql." ORDER BY r.updated_at DESC,r.id DESC LIMIT ".($limit + 1)." OFFSET $offset");
        $st->execute($args);
        $rows = $st->fetchAll();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $now = Auth::now();
        foreach ($rows as &$r) {
            $tools = self::eventTools((string)$r['id']);
            $implicit = self::isImplicit($r, $tools);
            $expired = $r['status'] === 'running' && (int)$r['lease_until'] < $now;
            $r['implicit'] = $implicit;
            if ($implicit && ($expired || ($r['status'] === 'interrupted' && $r['report'] === null))) {
                // Lazily: bookkeeping of single writes is finished work, not an interruption (expire() stores it).
                $r['effective_status'] = 'completed';
                $r['report'] ??= self::autoReport($tools);
            } else {
                $r['effective_status'] = $expired ? 'interrupted' : $r['status'];
            }
            $q = Db::pdo()->prepare('SELECT id,tool,details,created_at FROM run_events WHERE run_id=? ORDER BY id DESC LIMIT 50');
            $q->execute([$r['id']]);
            $r['events'] = $q->fetchAll();
            unset($r['user_id']);
        }
        return ['runs' => $rows,'has_more' => $more,'next_offset' => $more ? $offset + $limit : null];
    }
    public static function record(Actor $a, string $tool, array $in, array $out, ?string $pid): void
    {
        if (!$a->isAgent() || in_array($tool, ['start_work_run','checkpoint_work_run','finish_work_run','report_usage','claim_due_job','finish_agent_job'], true)) {
            return;
        }
        $id = null;
        if (!empty($in['work_run_id'])) {
            $run = self::own($a, Util::id($in, 'work_run_id'));
            // 2.2: tools without a project of their own (upload_chunk, …) join the run's project instead of failing
            if ($pid !== null && $run['project_id'] !== $pid) {
                throw new HttpError(403, 'run belongs to another project');
            }
            $id = $run['id'];
        }
        if (!$id) {
            $sql = "SELECT id FROM agent_runs WHERE user_id=? AND agent_id=? AND member_id <=> ? AND project_id <=> ? AND status='running' AND lease_until>?";
            $args = [$a->userId,$a->agentId,$a->memberId,$pid,Auth::now()];
            if (!empty($in['task_id'])) {
                // (the automatic run of a connection collects all its single writes in the project, whatever the task)
                $sql .= ' AND (task_id <=> ? OR implicit=1)';
                $args[] = $in['task_id'];
            }
            // An explicit run of this connection is preferred over the automatic one.
            $q = Db::pdo()->prepare($sql.' ORDER BY implicit ASC, updated_at DESC LIMIT 2');
            $q->execute($args);
            $matches = $q->fetchAll(\PDO::FETCH_COLUMN);

            $id = $matches[0] ?? null;
        }
        if (!$id) {
            $id = self::start($a, ['project_id' => $pid,'goal' => $in['doing'] ?? $tool,'task_id' => $in['task_id'] ?? null,'model' => $in['model'] ?? null], true)['run_id'];
        }
        $safe = array_intersect_key($in, array_flip(['task_id','file_id','project_id','memory_id','path','doing','result','changes','remaining','blockers']));
        Db::pdo()->prepare('INSERT INTO run_events (run_id,actor_id,tool,details,created_at) VALUES (?,?,?,?,?)')->execute([$id,$a->agentId,$tool,json_encode(['input' => $safe,'output' => array_intersect_key($out, array_flip(['file_id','task_id','memory_id','version','status']))], JSON_UNESCAPED_UNICODE),Auth::now()]);
        Db::pdo()->prepare('UPDATE agent_runs SET updated_at=?,lease_until=? WHERE id=?')->execute([Auth::now(),Auth::now() + 1800000,$id]);
        if (in_array($tool, ['complete_task','finish_agent_job'], true)) {
            self::finish($a, ['run_id' => $id,'report' => $in['result'] ?? 'کار انجام شد و نتیجه در تسک ثبت شد.','changes' => $in['changes'] ?? null,'remaining' => $in['remaining'] ?? null,'blockers' => $in['blockers'] ?? null,
                'no_writeback_reason' => $in['no_writeback_reason'] ?? null, '_writeback_checked' => $tool === 'complete_task']);
        }
    }
}
