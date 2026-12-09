<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Evidence-based model choice. The user keeps a catalog of model profiles (which connection, which model, measured
 * quality with the evidence for it, capabilities, privacy, price per million tokens, latency). A recommendation for a
 * task only uses profiles whose connection exists, is not paused, is allowed for the asking user and can open the
 * task's project; a profile without evidence is listed as "unevaluated" and never recommended. Nothing is assigned or
 * spent automatically: the result is three options (main, economic, precise) with the estimated cost.
 */
final class ModelRouting
{
    public const CAPABILITIES = ['code', 'vision', 'tools', 'long_context', 'persian', 'reasoning'];
    private const NEEDS = [
        'task_code' => ['code', 'tools'], 'task_engineering' => ['reasoning'], 'task_writing' => [], 'task_simple' => [],
        'task_general' => [],
    ];
    private const MIN_QUALITY = ['task_code' => 70, 'task_engineering' => 75, 'task_writing' => 60, 'task_simple' => 40, 'task_general' => 55];

    public static function catalog(Actor $a, array $in = []): array
    {
        $a->require('read');
        Policy::module($a, 'ai');
        $c = Settings::get($a->userId, 'model_profiles') ?: ['version' => 0, 'currency' => 'USD', 'profiles' => []];
        return $c + ['capabilities' => self::CAPABILITIES];
    }

    /** Admin (a person): replace the catalog. base_version guards against two editors overwriting each other. */
    public static function saveCatalog(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'ai');
        if ($a->isAgent()) {
            throw new HttpError(403, 'only a person edits the model catalog');
        }
        $a->requireAdmin();
        $list = $in['profiles'] ?? null;
        if (!is_array($list) || ($list && !array_is_list($list)) || count($list) > 100) {
            throw new HttpError(422, 'profiles must be a list (at most 100)');
        }
        $currency = strtoupper((string)($in['currency'] ?? 'USD'));
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new HttpError(422, 'currency must be a 3-letter code');
        }
        $clean = [];
        $seen = [];
        foreach ($list as $p) {
            $id = (string)($p['id'] ?? '');
            if (!preg_match('/^[a-zA-Z0-9_.-]{1,40}$/D', $id) || isset($seen[$id])) {
                throw new HttpError(422, 'each profile needs a unique id (letters, digits, _ . -)');
            }
            $seen[$id] = true;
            $agentId = (int)($p['agent_id'] ?? 0);
            $st = Db::pdo()->prepare('SELECT 1 FROM agents WHERE id = ? AND user_id = ?');
            $st->execute([$agentId, $a->userId]);
            if (!$st->fetchColumn()) {
                throw new HttpError(422, "profile $id: agent_id must be one of your AI connections");
            }
            $quality = $p['quality'] ?? null;
            $evidence = trim((string)($p['evidence'] ?? ''));
            if ($quality !== null && (!is_numeric($quality) || $quality < 0 || $quality > 100)) {
                throw new HttpError(422, "profile $id: quality is 0 to 100");
            }
            if ($quality !== null && $evidence === '') {
                throw new HttpError(422, "profile $id: a quality score needs its evidence (what was tested, when)");
            }
            foreach (['price_in', 'price_out'] as $k) {
                if (!is_numeric($p[$k] ?? null) || $p[$k] < 0) {
                    throw new HttpError(422, "profile $id: $k (per million tokens) is required");
                }
            }
            $privacy = (string)($p['privacy'] ?? 'cloud');
            if (!in_array($privacy, ['local', 'cloud'], true)) {
                throw new HttpError(422, "profile $id: privacy is local or cloud");
            }
            $clean[] = ['id' => $id, 'agent_id' => $agentId, 'model' => mb_substr(trim((string)($p['model'] ?? '')), 0, 64),
                'quality' => $quality === null ? null : (float)$quality, 'evidence' => mb_substr($evidence, 0, 500),
                'capabilities' => array_values(array_intersect((array)($p['capabilities'] ?? []), self::CAPABILITIES)),
                'privacy' => $privacy, 'price_in' => (float)$p['price_in'], 'price_out' => (float)$p['price_out'],
                'price_checked' => mb_substr((string)($p['price_checked'] ?? ''), 0, 10),
                'latency' => in_array($p['latency'] ?? '', ['fast', 'normal', 'slow'], true) ? $p['latency'] : 'normal',
                'paused' => !empty($p['paused'])];
        }
        return Atomic::run($a->userId, function () use ($a, $in, $clean, $currency) {
            $old = Settings::get($a->userId, 'model_profiles') ?: ['version' => 0];
            if ((int)($in['base_version'] ?? -1) !== (int)$old['version']) {
                throw new HttpError(409, 'catalog changed; reload before saving');
            }
            $out = ['version' => (int)$old['version'] + 1, 'currency' => $currency, 'profiles' => $clean, 'author' => $a->name,
                'updated_at' => Auth::now()];
            Settings::set($a->userId, 'model_profiles', $out);
            return $out;
        });
    }

    public static function recommend(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'ai');
        $t = Tasks::get($a, Util::id($in, 'task_id'));
        $kind = Ai::classify($t);
        $needs = array_values(array_unique([...(self::NEEDS[$kind] ?? []),
            ...array_intersect((array)($in['capabilities'] ?? []), self::CAPABILITIES)]));
        $confidential = !empty($in['confidential']);
        $minQuality = isset($in['min_quality']) ? max(0, min(100, (float)$in['min_quality'])) : (self::MIN_QUALITY[$kind] ?? 55);
        $maxCost = isset($in['max_cost']) && is_numeric($in['max_cost']) ? (float)$in['max_cost'] : null;
        $text = $t['title'] . "\n" . ($t['description'] ?? '');
        $inTok = max(2000, Usage::countText($text) * 6 + 4000); // the task plus the context an AI reads to do it
        $outTok = match ($kind) {
            'task_simple' => 800, 'task_writing' => 3000, 'task_code' => 6000, 'task_engineering' => 6000, default => 2000
        };
        $cat = Settings::get($a->userId, 'model_profiles') ?: ['version' => 0, 'currency' => 'USD', 'profiles' => []];
        $agents = [];
        $st = Db::pdo()->prepare('SELECT ag.id, ag.name, ag.limits_json, ag.access_projects,
                                         (SELECT COUNT(*) FROM api_tokens t WHERE t.agent_id = ag.id AND t.revoked = 0) AS tokens
                                    FROM agents ag WHERE ag.user_id = ?');
        $st->execute([$a->userId]);
        foreach ($st->fetchAll() as $r) {
            $agents[(int)$r['id']] = $r;
        }
        $scores = [];
        foreach (Ai::scores($a)['scores'] as $s) {
            $scores[$s['agent']] = $s;
        }
        $ok = [];
        $excluded = [];
        foreach ($cat['profiles'] as $p) {
            $ag = $agents[$p['agent_id']] ?? null;
            $why = null;
            if (!$ag || (int)$ag['tokens'] === 0) {
                $why = 'connection is not connected';
            } else {
                try {
                    Policy::agent($a, (int)$ag['id']);
                } catch (HttpError) {
                    $why = 'connection is not allowed for you';
                }
            }
            $limits = $ag ? (json_decode((string)$ag['limits_json'], true) ?: []) : [];
            if ($why === null && (!empty($p['paused']) || !empty($limits['paused']))) {
                $why = 'paused';
            }
            if ($why === null && $t['project_id'] && !self::agentCanOpen($a->userId, $ag, $t['project_id'])) {
                $why = 'connection has no access to this project';
            }
            if ($why === null && $p['quality'] === null) {
                $why = 'unevaluated: no quality evidence yet';
            }
            if ($why === null && $confidential && $p['privacy'] !== 'local') {
                $why = 'confidential task: only local models';
            }
            if ($why === null && ($lack = array_diff($needs, $p['capabilities']))) {
                $why = 'lacks: ' . implode(', ', $lack);
            }
            $cost = round(($inTok * $p['price_in'] + $outTok * $p['price_out']) / 1e6, 4);
            if ($why === null && $maxCost !== null && $cost > $maxCost) {
                $why = 'over the cost limit';
            }
            $row = ['profile_id' => $p['id'], 'agent_id' => $p['agent_id'], 'agent' => $ag['name'] ?? null, 'model' => $p['model'],
                'quality' => $p['quality'], 'evidence' => $p['evidence'], 'privacy' => $p['privacy'], 'latency' => $p['latency'],
                'estimated_cost' => $cost, 'price_checked' => $p['price_checked'],
                'observed' => isset($scores[$ag['name'] ?? '']) ? array_intersect_key($scores[$ag['name']], array_flip(['done', 'approval_rate', 'reviewed', 'tokens_per_task'])) : null];
            if ($why !== null) {
                $excluded[] = $row + ['reason' => $why];
            } else {
                $ok[] = $row;
            }
        }
        $pick = function (array $list, callable $cmp): ?array {
            usort($list, $cmp);
            return $list[0] ?? null;
        };
        $enough = array_values(array_filter($ok, fn ($r) => $r['quality'] >= $minQuality));
        // cost until accepted: a rejected result is paid again, so divide by the chance of acceptance
        $total = fn ($r) => $r['estimated_cost'] / max(0.2, ($r['observed']['approval_rate'] ?? null) ?? $r['quality'] / 100);
        $options = [
            'main' => $pick($enough, fn ($x, $y) => [$total($x) > 0 ? -$x['quality'] / (1 + $total($x)) : -$x['quality'], $x['profile_id']]
                <=> [$total($y) > 0 ? -$y['quality'] / (1 + $total($y)) : -$y['quality'], $y['profile_id']]),
            'economic' => $pick($enough, fn ($x, $y) => [$total($x), -$x['quality']] <=> [$total($y), -$y['quality']]),
            'precise' => $pick($ok, fn ($x, $y) => [-$x['quality'], $x['estimated_cost']] <=> [-$y['quality'], $y['estimated_cost']]),
        ];
        return ['task_id' => $t['id'], 'kind' => $kind, 'needs' => $needs, 'min_quality' => $minQuality, 'confidential' => $confidential,
            'estimated_tokens' => ['input' => $inTok, 'output' => $outTok], 'currency' => $cat['currency'] ?? 'USD',
            'catalog_version' => (int)$cat['version'], 'options' => $options, 'eligible' => $ok, 'excluded' => $excluded,
            'note' => 'A suggestion only: nothing is assigned or spent. Assign with set_ai_permission / set_ai_suggestion. '
                . 'Costs are estimates from the catalog prices; check price_checked.'];
    }

    /** The connection's own project list (when set) and at least one live token that reaches the project. */
    private static function agentCanOpen(int $uid, array $ag, string $pid): bool
    {
        if ($ag['access_projects'] !== null && $ag['access_projects'] !== '*'
            && !in_array($pid, json_decode((string)$ag['access_projects'], true) ?: [], true)) {
            return false;
        }
        $st = Db::pdo()->prepare('SELECT project_ids FROM api_tokens WHERE agent_id = ? AND user_id = ? AND revoked = 0
                                    AND (expires_at IS NULL OR expires_at > ?)');
        $st->execute([$ag['id'], $uid, Auth::now()]);
        foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $p) {
            if ($p === null || $p === '' || in_array($pid, json_decode((string)$p, true) ?: [], true)) {
                return true;
            }
        }
        return false;
    }

    /** Estimated vs provider-reported token use, per model. */
    public static function usage(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'ai');
        $pid = Util::id($in, 'project_id', false);
        if ($pid) {
            Projects::get($a, $pid);
        } elseif ($a->projectIds !== null) {
            throw new HttpError(403, 'give project_id');
        }
        $since = Auth::now() - max(1, min(365, (int)($in['days'] ?? 30))) * 86400000;
        $st = Db::pdo()->prepare('SELECT COALESCE(model, agent) AS model, estimated, SUM(input_tokens) AS input, SUM(output_tokens) AS output, COUNT(*) AS n
                                    FROM ai_usage WHERE user_id = ? AND created_at > ?' . ($pid ? ' AND project_id = ?' : '')
            . ' GROUP BY COALESCE(model, agent), estimated');
        $st->execute($pid ? [$a->userId, $since, $pid] : [$a->userId, $since]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $m = &$out[$r['model']];
            $m ??= ['model' => $r['model'], 'reported' => ['input' => 0, 'output' => 0, 'records' => 0], 'estimated' => ['input' => 0, 'output' => 0, 'records' => 0]];
            $m[(int)$r['estimated'] ? 'estimated' : 'reported'] = ['input' => (int)$r['input'], 'output' => (int)$r['output'], 'records' => (int)$r['n']];
            unset($m);
        }
        return ['models' => array_values($out), 'note' => 'reported = sent by the AI/provider; estimated = counted by the server from tool calls'];
    }
}
