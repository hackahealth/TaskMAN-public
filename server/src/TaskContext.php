<?php

declare(strict_types=1);

namespace TaskMan;

/** A bounded entry point; full instructions are fetched explicitly when omitted. */
final class TaskContext
{
    public static function get(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'tasks');
        $t = Tasks::get($a, Util::id($in, 'task_id'));
        $limit = max(1, min(20, (int)($in['limit'] ?? 5)));
        $budget = max(256, min(8000, (int)($in['text_chars'] ?? 2000)));
        $omitted = [];
        $task = array_intersect_key($t, array_flip(['id','project_id','parent_id','title','status','priority','due_at','rev']));
        foreach (['description','result'] as $field) {
            $value = (string)($t[$field] ?? '');
            if (mb_strlen($value) > $budget) {
                $omitted[] = ['field' => $field, 'chars' => mb_strlen($value), 'tool' => 'get_task', 'arguments' => ['task_id' => $t['id']]];
            } else {
                $task[$field] = $value;
            }
        }
        $q = Db::pdo()->prepare('SELECT id,title,status,rev FROM tasks WHERE user_id=? AND parent_id=? AND deleted=0 ORDER BY sort_order,id LIMIT '.($limit + 1));
        $q->execute([$a->userId,$t['id']]);
        $children = $q->fetchAll();
        $more = count($children) > $limit;
        $out = [
            'schema_version' => 1,
            'task' => $task,
            'subtasks' => array_slice($children, 0, $limit),
            'subtasks_has_more' => $more,
            'omitted' => $omitted,
            'instructions_complete' => !$omitted,
            'retrieval' => [
                'task_details' => ['tool' => 'get_task','arguments' => ['task_id' => $t['id']]],
            ],
            'execution_rules' => [
                'Fetch omitted instructions before making changes; do not infer missing requirements.',
                'Read exact source versions needed for this task. This packet does not contain all project rules.',
                'Missing acceptance criteria must be resolved before final approval.',
                'Record outcome, sources, changes, blockers and next step before finishing.',
            ],
            'limits' => ['subtasks' => $limit,'text_chars_per_field' => $budget],
        ];
        $contract = Settings::get($a->userId, 'contract:'.$t['id']);
        if ($contract) {
            $out['contract'] = $contract;
            if (!empty($contract['data']['missing_inputs'])) {
                $out['execution_rules'][] = 'The contract lists missing inputs: ask for them; do not fill them in yourself.';
            }
        } else {
            $out['contract'] = null;
        }
        if ($t['project_id']) {
            $p = Projects::get($a, $t['project_id']);
            if (in_array('documents', Policy::permissions($a)['modules'], true)) {
                $standard = ProjectStandards::get($a, ['project_id' => $t['project_id']]);
                $out['standards'] = ['version' => $standard['version'], 'retrieval' => ['tool' => 'get_project_standards', 'arguments' => ['project_id' => $t['project_id']]]];
            }
            $out['project'] = array_intersect_key($p, array_flip(['id','name','rev']));
            $out['retrieval']['project_rules'] = ['tool' => 'get_project_context','arguments' => ['project_id' => $t['project_id']]];
        }
        return $out;
    }

    private const FIELDS = ['goal' => 'string', 'acceptance_criteria' => 'list', 'steps' => 'list', 'constraints' => 'list',
        'missing_inputs' => 'list', 'output_format' => 'string', 'sources' => 'sources'];

    /**
     * The execution contract of a task: goal, acceptance criteria, steps, constraints, missing inputs, output format and
     * the exact source versions. Versioned; base_version guards concurrent edits; old versions stay readable.
     */
    public static function saveContract(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'tasks');
        $t = Tasks::get($a, Util::id($in, 'task_id'));
        if ($t['project_id']) {
            $a->requireLevel($t['project_id'], 'editor');
        }
        $d = $in['data'] ?? null;
        if (!is_array($d) || ($d && array_is_list($d))) {
            throw new HttpError(422, 'data must be an object');
        }
        $clean = [];
        foreach (self::FIELDS as $k => $type) {
            $v = $d[$k] ?? ($type === 'string' ? '' : []);
            if ($type === 'string') {
                $clean[$k] = mb_substr(trim((string)(is_scalar($v) ? $v : '')), 0, 4000);
            } elseif ($type === 'list') {
                $clean[$k] = array_values(array_filter(array_map(fn ($x) => mb_substr(trim((string)(is_scalar($x) ? $x : '')), 0, 1000),
                    is_array($v) ? array_slice($v, 0, 50) : []), 'strlen'));
            } else {
                $clean[$k] = [];
                foreach (is_array($v) ? array_slice($v, 0, 50) : [] as $s) {
                    $f = FileStore::resolve($a, ['file_id' => $s['file_id'] ?? null]);
                    if ($f['project_id'] !== $t['project_id']) {
                        throw new HttpError(403, 'a source belongs to another project');
                    }
                    $ver = (int)($s['version'] ?? $f['version_no']);
                    if ($ver < 1 || $ver > (int)$f['version_no']) {
                        throw new HttpError(404, 'source version not found');
                    }
                    $clean[$k][] = ['file_id' => $f['id'], 'path' => $f['path'], 'version' => $ver];
                }
            }
        }
        if ($clean['goal'] === '') {
            throw new HttpError(422, 'goal is required');
        }
        return Atomic::run($a->userId, function () use ($a, $t, $in, $clean) {
            $old = Settings::get($a->userId, 'contract:'.$t['id']) ?: ['version' => 0];
            if ((int)($in['base_version'] ?? -1) !== (int)$old['version']) {
                throw new HttpError(409, 'contract changed; reload before saving');
            }
            $out = ['version' => (int)$old['version'] + 1, 'data' => $clean, 'author' => $a->name, 'created_at' => Auth::now()];
            Settings::set($a->userId, 'contract:'.$t['id'].':'.$out['version'], $out);
            Settings::set($a->userId, 'contract:'.$t['id'], $out);
            History::log($a, $t['project_id'], $t['id'], 'task_contract', 'Execution contract v'.$out['version']);
            return $out;
        });
    }

    public static function getContract(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'tasks');
        $t = Tasks::get($a, Util::id($in, 'task_id'));
        $c = Settings::get($a->userId, 'contract:'.$t['id'].(isset($in['version']) ? ':'.(int)$in['version'] : ''));
        if (!$c && isset($in['version'])) {
            throw new HttpError(404, 'contract version not found');
        }
        return $c ?: ['version' => 0, 'data' => null];
    }
}
