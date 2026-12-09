<?php

declare(strict_types=1);
namespace TaskMan;

/** Small versioned workflow policies and one-use human confirmations. All ledger writes run under Atomic. */
final class WorkflowV2
{
    public static function policy(int $owner, ?string $pid): array
    {
        $global = (array)Settings::get($owner, 'workflow_v2');
        $local = $pid ? (array)Settings::get($owner, 'workflow_v2:'.$pid) : [];
        return ['scope' => $local ? 'project' : ($global ? 'workspace' : 'builtin')] + $local + $global + ['default_ai_permission' => 'any'];
    }

    public static function readPolicy(Actor $a, array $in): array
    {
        $a->require('read'); Policy::module($a,'ai');
        $pid=Util::id($in,'project_id',false);
        if ($pid) Projects::get($a,$pid); else $a->requireAdmin();
        return ['policy'=>self::policy($a->userId,$pid)];
    }

    public static function configure(Actor $a, array $in): array
    {
        $a->require('write');
        if ($a->isAgent()) throw new HttpError(403, 'only a person configures workflow permissions');
        $pid = Util::id($in, 'project_id', false);
        if ($pid !== null) {
            Projects::get($a, $pid);
            $a->requireLevel($pid, 'manager');
        } elseif (!$a->isAdmin()) {
            throw new HttpError(403, 'workspace policy requires an administrator');
        }
        $mode = (string)($in['default_ai_permission'] ?? '');
        if (!in_array($mode, ['any', 'none', 'agent', 'inherit'], true) || ($mode === 'inherit' && $pid === null)) {
            throw new HttpError(422, 'invalid default_ai_permission');
        }
        $agent = $mode === 'agent' ? Util::str($in, 'agent', 64, true) : null;
        if ($agent !== null) {
            $q = Db::pdo()->prepare('SELECT id FROM agents WHERE user_id=? AND name=?');
            $q->execute([$a->userId, $agent]);
            if (!$q->fetchColumn()) throw new HttpError(422, 'unknown AI connection');
        }
        return Atomic::run($a->userId, function () use ($a, $pid, $mode, $agent) {
            Settings::set($a->userId, 'workflow_v2'.($pid ? ':'.$pid : ''), $mode === 'inherit' ? [] : ['default_ai_permission' => $mode, 'agent' => $agent]);
            History::log($a, $pid, null, 'workflow_policy', $mode.($agent ? ': '.$agent : ''));
            return ['policy' => self::policy($a->userId, $pid)];
        });
    }

    /** Bind a human's actual approval to exact output bytes, not an agent's statement of approval. */
    public static function confirm(Actor $a, array $in): array
    {
        $a->require('write');
        if ($a->isAgent()) throw new HttpError(403, 'a human must confirm the output');
        return Atomic::run($a->userId, function () use ($a, $in) {
            $t = Tasks::get($a, Util::id($in, 'task_id'));
            $a->requireTask($t, 'edit');
            $digest = strtolower((string)($in['result_sha256'] ?? ''));
            if (!preg_match('/^[a-f0-9]{64}$/D', $digest)) throw new HttpError(422, 'result_sha256 must identify the exact composed output');
            $artifacts = $in['artifacts'] ?? [];
            if (!is_array($artifacts) || count($artifacts) > 20) throw new HttpError(422, 'artifacts must contain at most 20 file/version references');
            foreach ($artifacts as $ref) {
                if (!is_array($ref) || empty($ref['file_id']) || empty($ref['version'])) throw new HttpError(422, 'artifact needs file_id and version');
                $f = FileStore::resolve($a, $ref);
                if ($f['project_id'] !== $t['project_id']) throw new HttpError(403, 'artifact belongs to another project');
                FileStore::versionRow($f, (int)$ref['version']);
                if ((int)$f['version_no'] !== (int)$ref['version']) throw new HttpError(409, 'approve the current artifact version');
            }
            $id = Sync::uuid();
            Settings::set($a->userId, 'output_confirmation:'.$id, ['task_id' => $t['id'], 'digest' => $digest,
                'person' => $a->name, 'person_id' => $a->personId(), 'at' => Auth::now(), 'used' => false, 'task_revision' => (int)$t['rev'], 'artifacts' => $artifacts,
                'note' => Util::str($in, 'note', 1000, true)]);
            History::log($a, $t['project_id'], $t['id'], 'output_confirmed', $digest);
            return ['confirmation_id' => $id, 'result_sha256' => $digest];
        });
    }

    public static function completion(Actor $a, array $t, array $in, ?string $result): array
    {
        $source = (string)($in['execution_source'] ?? ($a->isAgent() ? 'autonomous' : 'interactive'));
        if (!in_array($source, ['interactive', 'scheduled', 'autonomous'], true)) throw new HttpError(422, 'invalid execution_source');
        $mode = (string)($in['approval_mode'] ?? ($a->isAgent() ? 'autonomous' : 'user_confirmed'));
        if (!in_array($mode, ['user_confirmed', 'draft_or_review', 'autonomous'], true)) throw new HttpError(422, 'invalid approval_mode');
        $digest = hash('sha256', (string)$result);
        $person = $a->isAgent() ? null : $a->name;
        if ($mode === 'user_confirmed' && $a->isAgent()) {
            if ($source !== 'interactive') throw new HttpError(422, 'scheduled/autonomous execution cannot consume interactive approval');
            $id = Util::id($in, 'confirmation_id');
            $c = (array)Settings::get($a->userId, 'output_confirmation:'.$id);
            if (!$c || !empty($c['used']) || ($c['task_id'] ?? '') !== $t['id'] || !hash_equals((string)($c['digest'] ?? ''), $digest)
                || (int)($c['task_revision'] ?? 0) !== (int)$t['rev'] || (int)($c['at'] ?? 0) < Auth::now() - 86400000) {
                throw new HttpError(409, 'human confirmation missing, expired, consumed or for different output');
            }
            foreach ($c['artifacts'] ?? [] as $ref) {
                $f = FileStore::resolve($a, $ref);
                if ((int)$f['version_no'] !== (int)$ref['version']) throw new HttpError(409, 'approved artifact changed; obtain a new confirmation');
            }
            $c['used'] = true;
            Settings::set($a->userId, 'output_confirmation:'.$id, $c);
            $person = $c['person'];
        }
        $review = $a->isAgent() && $mode !== 'user_confirmed' && ($t['ai_kind'] ?? '') !== 'review';
        // Preserve the established admin switch for legacy clients; explicit autonomous/draft always needs review.
        if (!isset($in['approval_mode']) && !Settings::get($a->userId, 'ai_review')) $review = false;
        $meta = ['execution_source' => $source, 'approval_mode' => $mode, 'result_sha256' => $digest, 'confirmed_by' => $person, 'at' => Auth::now()];
        Settings::set($a->userId, 'task_output:'.$t['id'], $meta);
        History::log($a, $t['project_id'], $t['id'], 'task_output', json_encode($meta, JSON_UNESCAPED_UNICODE));
        return ['review' => $review] + $meta;
    }

    public static function bulkReview(Actor $a, array $in): array
    {
        $ids = $in['task_ids'] ?? [];
        if (!is_array($ids) || !$ids || count($ids) > 50) throw new HttpError(422, 'task_ids must contain 1 to 50 ids');
        $out = [];
        foreach (array_unique($ids) as $id) {
            try {
                $out[] = ['task_id' => $id] + Tasks::review($a, ['task_id' => $id, 'verdict' => $in['verdict'] ?? '', 'note' => $in['note'] ?? null]);
            } catch (HttpError $e) {
                $out[] = ['task_id' => $id, 'ok' => false, 'error' => $e->getMessage()];
            }
        }
        return ['results' => $out];
    }

    /** Read-only cleanup candidates. Different source revisions are deliberately kept separate. */
    public static function duplicates(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $limit = max(1, min(500, (int)($in['limit'] ?? 200)));
        $offset = max(0, (int)($in['offset'] ?? 0));
        $q = Db::pdo()->prepare("SELECT * FROM tasks WHERE user_id=? AND project_id=? AND deleted=0 AND status IN ('todo','doing','blocked','review') ORDER BY created_at,id LIMIT ".($limit + 1)." OFFSET ".$offset);
        $q->execute([$a->userId, $pid]);
        $rows = $q->fetchAll();
        $more = count($rows) > $limit;
        $groups = [];
        foreach (array_slice($rows, 0, $limit) as $t) {
            if (!$a->canSeeTask($t)) continue;
            $key = hash('sha256', json_encode([$t['project_id'], $t['ai_kind'], $t['ref_file_id'], $t['source_ref'], Search::normalize(trim($t['title']))]));
            $groups[$key][] = Tasks::brief($t);
        }
        return ['groups' => array_values(array_filter($groups, fn($g) => count($g) > 1)), 'has_more' => $more,
            'next_offset' => $more ? $offset + $limit : null, 'note' => 'Candidates within this page only; no task is deleted, merged or approved. Compare source versions before cleanup.'];
    }

    public static function tools(): array
    {
        $s = fn(string $d) => ['type' => 'string', 'description' => $d];
        $obj = fn(array $p, array $r) => ['type' => 'object', 'properties' => (object)$p, 'required' => $r, 'additionalProperties' => false];
        return [
            'get_workflow_policy' => ['description'=>'Read effective project or workspace AI permission policy.', 'input'=>$obj(['project_id'=>$s('Optional project UUID')],[]), 'read'=>true, 'run'=>fn(Actor $a,array $i)=>self::readPolicy($a,$i)],
            'audit_duplicate_tasks' => ['description' => 'Read-only duplicate open-task candidates within one bounded project page. Different source events are kept separate; returns pagination and never deletes tasks.', 'input' => $obj(['project_id' => $s('Project UUID'), 'limit' => ['type' => 'integer'], 'offset' => ['type' => 'integer']], ['project_id']), 'read' => true, 'run' => fn(Actor $a, array $i) => self::duplicates($a, $i)],
            'save_workflow_policy' => ['description' => 'Human: set project/workspace default AI permission. Explicit per-task grants and connection ACL still take precedence.', 'input' => $obj(['project_id' => $s('Optional project UUID'), 'default_ai_permission' => ['type' => 'string', 'enum' => ['any','none','agent','inherit']], 'agent' => $s('Connection name for agent mode')], ['default_ai_permission']), 'read' => false, 'run' => fn(Actor $a, array $i) => self::configure($a, $i)],
            'confirm_task_output' => ['description' => 'Human only: grant one-use approval for exact SHA-256 of complete_task composed result (result plus changes/remaining/blockers). Expires after 24 hours.', 'task_access' => true, 'input' => $obj(['task_id' => $s('Task UUID'), 'result_sha256' => $s('Exact composed result SHA-256'), 'note' => $s('Human approval evidence'), 'artifacts' => ['type' => 'array', 'maxItems' => 20, 'items' => ['type' => 'object', 'properties' => ['file_id' => ['type' => 'string'], 'version' => ['type' => 'integer']], 'required' => ['file_id','version'], 'additionalProperties' => false]]], ['task_id','result_sha256','note']), 'read' => false, 'run' => fn(Actor $a, array $i) => self::confirm($a, $i)],
            'bulk_review_tasks' => ['description' => 'Review up to 50 tasks, enforcing normal access, assigned-reviewer and no-self-review rules for each item; returns per-item outcomes.', 'task_access' => true, 'input' => $obj(['task_ids' => ['type' => 'array', 'items' => ['type' => 'string'], 'minItems' => 1, 'maxItems' => 50], 'verdict' => ['type' => 'string', 'enum' => ['approve','reject']], 'note' => $s('Required rejection explanation')], ['task_ids','verdict']), 'read' => false, 'run' => fn(Actor $a, array $i) => self::bulkReview($a, $i)],
        ];
    }
}
