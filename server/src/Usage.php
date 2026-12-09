<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Tokens the AIs used, as they report them (input_tokens / output_tokens on the tool call that ends a piece of work,
 * or report_usage). Each record is tied to the document, task and project it was spent on, so the app shows the total
 * per document, per task, per project and per model.
 */
final class Usage
{
    private const MAX = 50_000_000;

    public static function record(Actor $a, ?string $projectId, ?string $fileId, ?string $taskId, ?string $model, int $in,
                                  int $out, ?string $tool, bool $estimated = false): void
    {
        $in = max(0, min(self::MAX, $in));
        $out = max(0, min(self::MAX, $out));
        if ($in + $out === 0) {
            return;
        }
        if ($model === null && $a->isAgent()) {
            $st = Db::pdo()->prepare('SELECT model FROM agents WHERE id = ?');
            $st->execute([$a->agentId]);
            $model = $st->fetchColumn() ?: null;
        }
        if (!$estimated && ($fileId !== null || $taskId !== null)) {
            // real numbers replace what was estimated for the same work
            Db::pdo()->prepare('DELETE FROM ai_usage WHERE user_id = ? AND agent = ? AND estimated = 1 AND (task_id = ? OR file_id = ?)')
                ->execute([$a->userId, mb_substr($a->name, 0, 64), $taskId ?? '-', $fileId ?? '-']);
        }
        Db::pdo()->prepare('INSERT INTO ai_usage (user_id, project_id, file_id, task_id, agent, model, input_tokens, output_tokens,
                                 tool, created_at, estimated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$a->userId, $projectId, $fileId, $taskId, mb_substr($a->name, 0, 64),
                $model === null ? null : mb_substr($model, 0, 64), $in, $out, $tool, Auth::now(), $estimated ? 1 : 0]);
    }

    /**
     * Estimate for a tool call of an AI that did not report its tokens: what the call sent (output) and what it read
     * back (input), counted from the text (about 4 Latin characters or 2 Persian letters per token). Only the part
     * TaskMAN sees, so it is a lower bound of the real usage; marked estimated.
     */
    public static function estimate(Actor $a, string $tool, array $args, array $result): void
    {
        if (!$a->isAgent() || isset($args['input_tokens']) || isset($args['output_tokens']) || $tool === 'report_usage') {
            return;
        }
        try {
            static $reports = [];
            if (!isset($reports[$a->name])) {
                $st = Db::pdo()->prepare('SELECT 1 FROM ai_usage WHERE user_id = ? AND agent = ? AND estimated = 0 AND created_at > ? LIMIT 1');
                $st->execute([$a->userId, mb_substr($a->name, 0, 64), Auth::now() - 30 * 86400000]);
                $reports[$a->name] = (bool)$st->fetchColumn();
            }
            if ($reports[$a->name]) {
                return; // this AI reports its real usage: no estimates
            }
            $sent = self::countText(json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
            $read = self::countText(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
            $fileId = Util::id($args, 'file_id', false) ?? (isset($result['file_id']) && is_string($result['file_id'])
                && Sync::validId($result['file_id']) ? (string)$result['file_id'] : null);
            $taskId = Util::id($args, 'task_id', false) ?? (isset($result['task_id']) && is_string($result['task_id'])
                && Sync::validId($result['task_id']) ? (string)$result['task_id'] : null);
            $pid = Util::id($args, 'project_id', false) ?? (isset($result['project_id']) && is_string($result['project_id'])
                && Sync::validId($result['project_id']) ? (string)$result['project_id'] : null);
            [$pid, $fileId, $taskId] = self::resolve($a, $pid, $fileId, $taskId);
            self::record($a, $pid, $fileId, $taskId, null, $read, $sent, $tool, true);
        } catch (\Throwable $e) {
            // an estimate never breaks a tool call
        }
    }

    /** Rough token count of a text: Latin/ASCII ~4 characters per token, other scripts (Persian) ~2. */
    public static function countText(string $t): int
    {
        $len = strlen($t);
        if ($len === 0) {
            return 0;
        }
        $ascii = $len - (int)preg_match_all('/[\x80-\xFF]/', $t);
        $other = mb_strlen($t, 'UTF-8') - $ascii;
        return (int)ceil($ascii / 4 + $other / 2);
    }

    /** Tokens given on any write tool call: attributed to its file / task / project. */
    public static function fromTool(Actor $a, string $tool, array $args, array $result): void
    {
        $fileId = Util::id($args, 'file_id', false) ?? (isset($result['file_id']) && Sync::validId($result['file_id'])
            ? (string)$result['file_id'] : null);
        $taskId = Util::id($args, 'task_id', false) ?? (isset($result['task_id']) && Sync::validId($result['task_id'])
            ? (string)$result['task_id'] : null);
        [$pid, $fileId, $taskId] = self::resolve($a, Util::id($args, 'project_id', false), $fileId, $taskId);
        self::record($a, $pid, $fileId, $taskId, Util::str($args, 'model', 64), (int)($args['input_tokens'] ?? 0),
            (int)($args['output_tokens'] ?? 0), $tool);
    }

    private static function resolve(Actor $a, ?string $pid, ?string $fileId, ?string $taskId): array
    {
        $pdo = Db::pdo();
        if ($fileId !== null) {
            $st = $pdo->prepare('SELECT project_id FROM files WHERE id = ? AND user_id = ?');
            $st->execute([$fileId, $a->userId]);
            $p = $st->fetchColumn();
            if ($p === false) {
                $fileId = null;
            } else {
                $pid = (string)$p;
            }
        }
        if ($taskId !== null) {
            $st = $pdo->prepare('SELECT project_id, ref_file_id FROM tasks WHERE id = ? AND user_id = ?');
            $st->execute([$taskId, $a->userId]);
            $t = $st->fetch();
            if (!$t) {
                $taskId = null;
            } else {
                $pid ??= $t['project_id'];
                $fileId ??= $t['ref_file_id']; // work on a system task about a document counts for that document
            }
        }
        if ($pid !== null) {
            $a->requireProject($pid);
        }
        return [$pid, $fileId, $taskId];
    }

    /** Tool report_usage: tokens spent on a task, document or project (e.g. at the end of a session). */
    public static function report(Actor $a, array $in): array
    {
        $a->require('write');
        [$pid, $fileId, $taskId] = self::resolve($a, Util::id($in, 'project_id', false), Util::id($in, 'file_id', false),
            Util::id($in, 'task_id', false));
        $i = (int)($in['input_tokens'] ?? 0);
        $o = (int)($in['output_tokens'] ?? 0);
        if ($i + $o <= 0) {
            throw new HttpError(400, 'give input_tokens and/or output_tokens');
        }
        self::record($a, $pid, $fileId, $taskId, Util::str($in, 'model', 64), $i, $o, 'report_usage');
        return ['ok' => true, 'project_id' => $pid, 'file_id' => $fileId, 'task_id' => $taskId];
    }

    /** Totals for a project: all, per model, per AI, top documents and tasks, and per day (last 30 days). */
    public static function project(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $pdo = Db::pdo();
        $q = function (string $sql, array $args) use ($pdo): array {
            $st = $pdo->prepare($sql);
            $st->execute($args);
            return $st->fetchAll();
        };
        $base = [$a->userId, $pid];
        $tot = $q('SELECT COALESCE(SUM(input_tokens),0) AS input_tokens, COALESCE(SUM(output_tokens),0) AS output_tokens,
                          COUNT(*) AS records, COALESCE(SUM(CASE WHEN estimated = 1 THEN input_tokens + output_tokens ELSE 0 END),0) AS est
                     FROM ai_usage WHERE user_id = ? AND project_id = ?', $base)[0];
        $cast = fn(array $rows) => array_map(fn($r) => array_merge($r, ['input_tokens' => (int)$r['input_tokens'],
            'output_tokens' => (int)$r['output_tokens'], 'total' => (int)$r['input_tokens'] + (int)$r['output_tokens']]), $rows);
        $byModel = $cast($q("SELECT COALESCE(model, '—') AS model, SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens
                               FROM ai_usage WHERE user_id = ? AND project_id = ? GROUP BY COALESCE(model, '—')
                              ORDER BY SUM(input_tokens + output_tokens) DESC", $base));
        $byAgent = $cast($q('SELECT agent, SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens
                               FROM ai_usage WHERE user_id = ? AND project_id = ? GROUP BY agent
                              ORDER BY SUM(input_tokens + output_tokens) DESC', $base));
        $files = $cast($q('SELECT u.file_id, f.path, f.doc_code, f.doc_title, SUM(u.input_tokens) AS input_tokens,
                                  SUM(u.output_tokens) AS output_tokens
                             FROM ai_usage u JOIN files f ON f.id = u.file_id
                            WHERE u.user_id = ? AND u.project_id = ? GROUP BY u.file_id, f.path, f.doc_code, f.doc_title
                            ORDER BY SUM(u.input_tokens + u.output_tokens) DESC LIMIT 20', $base));
        $tasks = $cast($q('SELECT u.task_id, t.title, SUM(u.input_tokens) AS input_tokens, SUM(u.output_tokens) AS output_tokens
                             FROM ai_usage u JOIN tasks t ON t.id = u.task_id
                            WHERE u.user_id = ? AND u.project_id = ? GROUP BY u.task_id, t.title
                            ORDER BY SUM(u.input_tokens + u.output_tokens) DESC LIMIT 20', $base));
        $since = Auth::now() - 30 * 86400000;
        $days = [];
        foreach ($q('SELECT created_at, input_tokens + output_tokens AS t FROM ai_usage WHERE user_id = ? AND project_id = ?
                        AND created_at > ?', [...$base, $since]) as $r) {
            $d = date('Y-m-d', intdiv((int)$r['created_at'], 1000));
            $days[$d] = ($days[$d] ?? 0) + (int)$r['t'];
        }
        ksort($days);
        return [
            'project_id' => $pid,
            'input_tokens' => (int)$tot['input_tokens'], 'output_tokens' => (int)$tot['output_tokens'],
            'total' => (int)$tot['input_tokens'] + (int)$tot['output_tokens'], 'records' => (int)$tot['records'],
            'estimated' => (int)$tot['est'],
            'note' => 'estimated = counted by TaskMAN from what the AIs sent and read (they did not report exact tokens); '
                . 'a lower bound of real usage. Exact numbers come from input_tokens / output_tokens or report_usage.',
            'by_model' => $byModel, 'by_agent' => $byAgent, 'top_documents' => $files, 'top_tasks' => $tasks,
            'per_day' => array_map(fn($d, $t) => ['day' => $d, 'total' => $t], array_keys($days), $days),
        ];
    }

    /** file_id => total tokens (for the MDL and document lists). */
    public static function perFile(int $uid, array $fileIds): array
    {
        if (!$fileIds) {
            return [];
        }
        $in = implode(',', array_fill(0, count($fileIds), '?'));
        $st = Db::pdo()->prepare("SELECT file_id, SUM(input_tokens + output_tokens) AS t FROM ai_usage
                                   WHERE user_id = ? AND file_id IN ($in) GROUP BY file_id");
        $st->execute([$uid, ...$fileIds]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[$r['file_id']] = (int)$r['t'];
        }
        return $out;
    }

    /** Usage records of one document or task. */
    public static function detail(int $uid, ?string $fileId, ?string $taskId): array
    {
        $col = $fileId !== null ? 'file_id' : 'task_id';
        $st = Db::pdo()->prepare("SELECT agent, model, input_tokens, output_tokens, tool, task_id, created_at FROM ai_usage
                                   WHERE user_id = ? AND $col = ? ORDER BY created_at DESC LIMIT 100");
        $st->execute([$uid, $fileId ?? $taskId]);
        $rows = array_map([Util::class, 'withTime'], $st->fetchAll());
        $total = array_sum(array_map(fn($r) => (int)$r['input_tokens'] + (int)$r['output_tokens'], $rows));
        return ['total' => $total, 'records' => $rows];
    }
}
