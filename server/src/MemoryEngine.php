<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 2.2 memory engine: works like an AI model's memory instead of a list of notes.
 *
 *  - Inverted term index (memory_terms) with Persian/English normalisation and light stemming: recall is one indexed
 *    query, no LIKE '%…%' scans, works on shared hosting MySQL/MariaDB.
 *  - Ranking = BM25 relevance × trust (state) × freshness × kind × pin × scope, optional embedding re-rank.
 *  - Save = dedupe (identical → same memory), auto-update (same text, new numbers → the new one replaces the old),
 *    topic slots (same topic → newest is current), similar/conflicting decisions reported inline to the caller.
 *  - Current vs. history: a memory replaced by a newer one (supersedes) is hidden from recall unless asked for.
 */
final class MemoryEngine
{
    private const STOP = ['و','در','به','از','که','را','با','این','آن','برای','است','بود','شد','شود','می','ها','های','هم','یا','تا',
        'بر','یک','هر','نیز','اما','اگر','چه','کرد','کند','کنند','شده','باید','دارد','ای','ی','پس','روی','نه','همه','خود','ما','من',
        'the','a','an','and','or','of','to','in','on','for','is','are','was','be','by','with','at','it','this','that','as','from'];
    private const STATE_WEIGHT = ['confirmed' => 1.0, 'proposed' => 0.82, 'disputed' => 0.35, 'superseded' => 0.15];
    private const KIND_WEIGHT = ['instruction' => 1.15, 'decision' => 1.12, 'preference' => 1.1, 'fact' => 1.0, 'summary' => 0.95, 'note' => 0.9];
    /** Freshness half-life in days per kind: decisions and instructions age slowly, notes fast. */
    private const HALF_LIFE = ['instruction' => 720, 'preference' => 720, 'decision' => 365, 'fact' => 240, 'summary' => 120, 'note' => 90];

    public static function tables(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS memory_terms (
                memory_id CHAR(36) NOT NULL, user_id INT NOT NULL, project_id CHAR(36) NULL, term VARCHAR(32) NOT NULL,
                tf SMALLINT NOT NULL DEFAULT 1, PRIMARY KEY (memory_id, term), INDEX mt_lookup (user_id, term, project_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin',
            'CREATE TABLE IF NOT EXISTS memory_vectors (
                memory_id CHAR(36) NOT NULL, version_no INT NOT NULL, model_hash CHAR(64) NOT NULL, vec MEDIUMTEXT NOT NULL,
                PRIMARY KEY (memory_id, model_hash)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        ];
    }

    public const COLUMNS = ['norm_hash' => 'CHAR(40) NULL', 'term_count' => 'SMALLINT NULL', 'topic' => 'VARCHAR(128) NULL',
        'recall_count' => 'INT NOT NULL DEFAULT 0', 'last_recalled_at' => 'BIGINT NULL', 'expires_at' => 'BIGINT NULL',
        'replaced_by' => 'CHAR(36) NULL'];

    // ------------------------------------------------------------------ text

    public static function normalize(string $s): string
    {
        $s = mb_strtolower(Search::normalize(strtr($s, ['٫' => '.', '٬' => ',', '،' => ','])));
        $s = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $s) ?? $s; // Arabic diacritics
        $s = preg_replace('/[^\p{L}\p{N}.\/\-]+/u', ' ', $s) ?? $s;
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /** Stemmed index terms with their counts. */
    public static function terms(string $s): array
    {
        $out = [];
        foreach (explode(' ', self::normalize($s)) as $w) {
            $w = trim($w, '.-/');
            if ($w === '' || in_array($w, self::STOP, true)) {
                continue;
            }
            $w = self::stem($w);
            if (mb_strlen($w) < 2 && !ctype_digit($w)) {
                continue;
            }
            $w = mb_substr($w, 0, 32);
            $out[$w] = ($out[$w] ?? 0) + 1;
        }
        return $out;
    }

    public static function stem(string $w): string
    {
        if (preg_match('/^[a-z]+$/', $w)) {
            foreach (['ies' => 'y', 'ing' => '', 'ed' => '', 'es' => '', 's' => ''] as $suf => $rep) {
                if (strlen($w) > strlen($suf) + 3 && str_ends_with($w, $suf)) {
                    return substr($w, 0, -strlen($suf)) . $rep;
                }
            }
            return $w;
        }
        if (preg_match('/^\p{Arabic}+$/u', $w)) {
            foreach (['هایی','های','ها','ترین','تر','یی','ات','ان'] as $suf) {
                if (mb_strlen($w) > mb_strlen($suf) + 2 && str_ends_with($w, $suf)) {
                    return mb_substr($w, 0, -mb_strlen($suf));
                }
            }
        }
        return $w;
    }

    private static function hash(string $content): string
    {
        return sha1(self::normalize($content));
    }

    private static function jaccard(array $a, array $b): float
    {
        $a = array_keys($a);
        $b = array_keys($b);
        $u = count(array_unique(array_merge($a, $b)));
        return $u ? count(array_intersect($a, $b)) / $u : 0.0;
    }

    /** Same words, different numbers: an updated value ("depth 2 m" → "depth 2.5 m"). */
    private static function numbersOnlyDiffer(array $a, array $b): bool
    {
        $words = fn (array $t) => array_values(array_filter(array_keys($t), fn ($w) => !preg_match('/\d/', (string)$w)));
        $nums = fn (array $t) => array_values(array_filter(array_keys($t), fn ($w) => (bool)preg_match('/\d/', (string)$w)));
        $wa = $words($a);
        $wb = $words($b);
        sort($wa);
        sort($wb);
        $na = $nums($a);
        $nb = $nums($b);
        sort($na);
        sort($nb);
        return $wa === $wb && count($wa) >= 2 && $na !== $nb && $na && $nb;
    }

    /** "decision no. 3", "item #4", "ردیف ۵": the number names a separate item, it is not a value that changed. */
    private static function numberedItem(string $text): bool
    {
        return (bool)preg_match('/(شماره|ردیف|بند|مورد|کد|فاز|بلوک|واحد|no\.?|number|item|#)\s*\d/iu', self::normalize($text) . ' ' . Search::normalize($text));
    }

    // ------------------------------------------------------------------ index

    public static function index(array $m): void
    {
        $pdo = Db::pdo();
        $pdo->prepare('DELETE FROM memory_terms WHERE memory_id = ?')->execute([$m['id']]);
        $terms = self::terms((string)$m['content'] . ' ' . str_replace(',', ' ', (string)($m['tags'] ?? '')) . ' ' . (string)($m['topic'] ?? ''));
        if ($terms) {
            $rows = [];
            $args = [];
            foreach ($terms as $t => $tf) {
                $rows[] = '(?,?,?,?,?)';
                array_push($args, $m['id'], (int)$m['user_id'], $m['project_id'], (string)$t, min(30000, $tf));
            }
            foreach (array_chunk($rows, 200, true) as $i => $chunk) {
                $slice = array_slice($args, $i * 200 * 5, count($chunk) * 5);
                $pdo->prepare('INSERT IGNORE INTO memory_terms (memory_id,user_id,project_id,term,tf) VALUES ' . implode(',', $chunk))->execute($slice);
            }
        }
        $pdo->prepare('UPDATE memories SET term_count = ?, norm_hash = ? WHERE id = ?')
            ->execute([max(1, array_sum($terms)), self::hash((string)$m['content']), $m['id']]);
    }

    /** Index memories saved before 2.2 (or by the app via sync) — a bounded batch per call. */
    public static function catchUp(int $uid, int $max = 300): int
    {
        $q = Db::pdo()->prepare('SELECT id, user_id, project_id, content, tags, topic FROM memories WHERE user_id = ? AND deleted = 0 AND term_count IS NULL LIMIT ' . $max);
        $q->execute([$uid]);
        $n = 0;
        foreach ($q->fetchAll() as $m) {
            self::index($m);
            $n++;
        }
        return $n;
    }

    public static function reindex(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'memories');
        if (!empty($in['all'])) {
            $a->requireAdmin();
            Db::pdo()->prepare('UPDATE memories SET term_count = NULL WHERE user_id = ?')->execute([$a->userId]);
        }
        $n = self::catchUp($a->userId, 2000);
        $left = Db::pdo()->prepare('SELECT COUNT(*) FROM memories WHERE user_id = ? AND deleted = 0 AND term_count IS NULL');
        $left->execute([$a->userId]);
        return ['indexed' => $n, 'remaining' => (int)$left->fetchColumn()];
    }

    // ------------------------------------------------------------------ recall

    /**
     * Ranked memories for a question / task / piece of work.
     * opts: project_id, limit, include_global (default true), include_history, kinds, min_score, touch (count the recall)
     */
    public static function recall(Actor $a, string $query, array $opts = []): array
    {
        $t0 = microtime(true);
        $pid = $opts['project_id'] ?? null;
        $limit = max(1, min(50, (int)($opts['limit'] ?? 8)));
        $withGlobal = $opts['include_global'] ?? true;
        $history = !empty($opts['include_history']);
        self::catchUp($a->userId, 200);
        $qTerms = array_slice(self::terms($query), 0, 24, true);
        if (!$qTerms) {
            return ['memories' => [], 'took_ms' => 0, 'query_terms' => []];
        }
        $pdo = Db::pdo();
        $scope = $pid === null ? (!empty($opts['all_projects']) ? '1=1' : 'project_id IS NULL') : ($withGlobal ? '(project_id = ? OR project_id IS NULL)' : 'project_id = ?');
        $scopeArgs = $pid === null ? [] : [$pid];
        $in = implode(',', array_fill(0, count($qTerms), '?'));
        $hits = $pdo->prepare("SELECT memory_id, term, tf FROM memory_terms WHERE user_id = ? AND term IN ($in) AND $scope LIMIT 20000");
        $hits->execute([$a->userId, ...array_map('strval', array_keys($qTerms)), ...$scopeArgs]);
        $byMem = [];
        $df = [];
        foreach ($hits->fetchAll() as $h) {
            $byMem[$h['memory_id']][$h['term']] = (int)$h['tf'];
            $df[$h['term']] = ($df[$h['term']] ?? 0) + 1;
        }
        if (!$byMem) {
            return ['memories' => [], 'took_ms' => (int)round((microtime(true) - $t0) * 1000), 'query_terms' => array_keys($qTerms)];
        }
        $stats = $pdo->prepare("SELECT COUNT(*) AS n, AVG(term_count) AS avgdl FROM memories WHERE user_id = ? AND deleted = 0 AND $scope");
        $stats->execute([$a->userId, ...$scopeArgs]);
        $st = $stats->fetch();
        $n = max(1, (int)$st['n']);
        $avgdl = max(1.0, (float)$st['avgdl']);
        // BM25 on the candidates; keep the best 200 for the full ranking.
        $pre = [];
        foreach ($byMem as $id => $terms) {
            $s = 0.0;
            foreach ($terms as $t => $tf) {
                $idf = log(1 + ($n - $df[$t] + 0.5) / ($df[$t] + 0.5));
                $s += $idf * ($tf * 2.2) / ($tf + 1.2);
            }
            $pre[$id] = $s;
        }
        arsort($pre);
        $pre = array_slice($pre, 0, 200, true);
        $ids = array_keys($pre);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $rows = $pdo->prepare("SELECT id, project_id, kind, content, tags, topic, author, source, pinned, state, version_no, evidence, supersedes,
                replaced_by, confirmed_by, term_count, created_at, updated_at, expires_at, recall_count FROM memories
                WHERE user_id = ? AND deleted = 0 AND id IN ($ph)");
        $rows->execute([$a->userId, ...$ids]);
        $now = Auth::now();
        $maxBm = max($pre) ?: 1.0;
        $qCount = count($qTerms);
        $out = [];
        foreach ($rows->fetchAll() as $m) {
            if (!$a->canProject($m['project_id'])) {
                continue;
            }
            if (!empty($opts['kinds']) && !in_array($m['kind'], (array)$opts['kinds'], true)) {
                continue;
            }
            $expired = $m['expires_at'] !== null && (int)$m['expires_at'] <= $now;
            $replaced = $m['replaced_by'] !== null || $m['state'] === 'superseded';
            if (!$history && ($expired || $replaced)) {
                continue;
            }
            $dl = max(1, (int)$m['term_count']);
            $bm = $pre[$m['id']] * (1.2 + 1) / (1.2 * (1 - 0.75 + 0.75 * $dl / $avgdl) + 1) / 2.2 * 2; // length normalisation
            $coverage = count($byMem[$m['id']]) / $qCount;
            $rel = 0.65 * min(1.0, $bm / max(0.0001, $maxBm)) + 0.35 * $coverage;
            $ageDays = max(0, ($now - (int)$m['updated_at']) / 86400000);
            $fresh = 0.55 + 0.45 * pow(0.5, $ageDays / (self::HALF_LIFE[$m['kind']] ?? 180));
            $score = $rel * (self::STATE_WEIGHT[$m['state']] ?? 0.8) * $fresh * (self::KIND_WEIGHT[$m['kind']] ?? 1.0)
                * ($m['pinned'] ? 1.2 : 1.0) * ($m['project_id'] === null && $pid !== null ? 0.88 : 1.0)
                * (1 + min(0.1, (int)$m['recall_count'] / 200));
            if ($expired) {
                $score *= 0.3;
            }
            $out[] = ['score' => round($score, 4), 'matched' => array_keys($byMem[$m['id']])] + $m;
        }
        // Optional embedding re-rank (only when the admin configured an embedding model).
        if (!empty($opts['semantic']) && $out) {
            $out = self::semanticRerank($a, $query, $out);
        }
        usort($out, fn ($x, $y) => $y['score'] <=> $x['score']);
        $min = (float)($opts['min_score'] ?? 0.12);
        $out = array_values(array_filter($out, fn ($m) => $m['score'] >= $min));
        $out = array_slice($out, 0, $limit);
        if ($out && ($opts['touch'] ?? true)) {
            $ids = array_column($out, 'id');
            $pdo->prepare('UPDATE memories SET recall_count = recall_count + 1, last_recalled_at = ? WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')')
                ->execute([$now, ...$ids]);
        }
        return ['memories' => array_map(fn ($m) => self::present($m, (int)($opts['max_chars'] ?? 800)), $out),
            'took_ms' => (int)round((microtime(true) - $t0) * 1000), 'query_terms' => array_keys($qTerms)];
    }

    /** Compact view of a memory for an AI. */
    public static function present(array $m, int $maxChars = 800): array
    {
        $content = (string)$m['content'];
        $r = ['id' => $m['id'], 'kind' => $m['kind'], 'state' => $m['state'], 'content' => mb_substr($content, 0, $maxChars)];
        if (mb_strlen($content) > $maxChars) {
            $r['truncated'] = true;
        }
        foreach (['score', 'topic', 'project_id', 'replaced_by', 'supersedes', 'expires_at'] as $k) {
            if (isset($m[$k]) && $m[$k] !== null && $m[$k] !== '') {
                $r[$k] = $m[$k];
            }
        }
        if (array_key_exists('project_id', $m) && $m['project_id'] === null) {
            $r['scope'] = 'global';
        }
        if (!empty($m['pinned'])) {
            $r['pinned'] = true;
        }
        $r['author'] = $m['author'] ?? null;
        $r['updated'] = isset($m['updated_at']) ? date('Y-m-d', intdiv((int)$m['updated_at'], 1000)) : null;
        if (!empty($m['matched'])) {
            $r['matched'] = $m['matched'];
        }
        return $r;
    }

    private static function semanticRerank(Actor $a, string $query, array $cands): array
    {
        try {
            $cfg = Semantic::config($a->userId);
            if (empty($cfg['url'])) {
                return $cands;
            }
            $hash = hash('sha256', $cfg['url'] . '|' . $cfg['model']);
            $pdo = Db::pdo();
            $ids = array_column($cands, 'id');
            $q = $pdo->prepare('SELECT memory_id, version_no, vec FROM memory_vectors WHERE model_hash = ? AND memory_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $q->execute([$hash, ...$ids]);
            $vecs = [];
            foreach ($q->fetchAll() as $r) {
                $vecs[$r['memory_id']] = [(int)$r['version_no'], json_decode($r['vec'], true)];
            }
            $missing = array_values(array_filter($cands, fn ($m) => !isset($vecs[$m['id']]) || $vecs[$m['id']][0] !== (int)$m['version_no']));
            $missing = array_slice($missing, 0, 32);
            $texts = array_merge([$query], array_map(fn ($m) => mb_substr((string)$m['content'], 0, 2000), $missing));
            $emb = Semantic::embedTexts($cfg, $texts);
            $qv = array_shift($emb);
            foreach ($missing as $i => $m) {
                $vecs[$m['id']] = [(int)$m['version_no'], $emb[$i]];
                $pdo->prepare('REPLACE INTO memory_vectors (memory_id, version_no, model_hash, vec) VALUES (?,?,?,?)')
                    ->execute([$m['id'], (int)$m['version_no'], $hash, json_encode($emb[$i])]);
            }
            foreach ($cands as &$m) {
                if (isset($vecs[$m['id']])) {
                    $cos = self::cosine($qv, $vecs[$m['id']][1]);
                    $m['score'] = round($m['score'] * 0.6 + max(0, $cos) * 0.4, 4);
                }
            }
            unset($m);
        } catch (\Throwable $e) {
            error_log('TaskMAN memory semantic rerank: ' . $e->getMessage());
        }
        return $cands;
    }

    private static function cosine(array $x, array $y): float
    {
        $d = $nx = $ny = 0.0;
        foreach ($x as $i => $v) {
            $w = (float)($y[$i] ?? 0);
            $d += $v * $w;
            $nx += $v * $v;
            $ny += $w * $w;
        }
        return $nx && $ny ? $d / sqrt($nx * $ny) : 0.0;
    }

    // ------------------------------------------------------------------ save

    /**
     * Runs before a memory is inserted. Returns ['action' => 'insert'|'duplicate'|'replace', 'existing' => row|null,
     * 'similar' => [...], 'conflicts' => [...]].
     */
    public static function beforeSave(Actor $a, ?string $pid, string $kind, string $content, ?string $topic): array
    {
        $pdo = Db::pdo();
        $hash = self::hash($content);
        $q = $pdo->prepare('SELECT * FROM memories WHERE user_id = ? AND deleted = 0 AND project_id <=> ? AND norm_hash = ? AND replaced_by IS NULL
                             AND state <> \'superseded\' ORDER BY updated_at DESC LIMIT 1');
        $q->execute([$a->userId, $pid, $hash]);
        if ($dup = $q->fetch()) {
            return ['action' => 'duplicate', 'existing' => $dup, 'similar' => [], 'conflicts' => []];
        }
        $replace = null;
        if ($topic !== null && $topic !== '') {
            $t = $pdo->prepare('SELECT * FROM memories WHERE user_id = ? AND deleted = 0 AND project_id <=> ? AND topic = ? AND replaced_by IS NULL
                                 AND state <> \'superseded\' ORDER BY updated_at DESC LIMIT 1');
            $t->execute([$a->userId, $pid, $topic]);
            $replace = $t->fetch() ?: null;
        }
        $mine = self::terms($content);
        $similar = [];
        $conflicts = [];
        $near = self::recall($a, $content, ['project_id' => $pid, 'include_global' => false, 'limit' => 6, 'touch' => false, 'min_score' => 0.05, 'max_chars' => 100000]);
        foreach ($near['memories'] as $m) {
            $full = $pdo->prepare('SELECT * FROM memories WHERE id = ?');
            $full->execute([$m['id']]);
            $row = $full->fetch();
            if (!$row) {
                continue;
            }
            $other = self::terms((string)$row['content']);
            $sim = round(self::jaccard($mine, $other), 2);
            if ($replace === null && $row['kind'] === $kind && self::numbersOnlyDiffer($mine, $other)
                && !self::numberedItem($content) && !self::numberedItem((string)$row['content'])) {
                $replace = $row;
                continue;
            }
            if ($sim >= 0.9 && $row['kind'] === $kind) {
                return ['action' => 'duplicate', 'existing' => $row, 'similar' => [], 'conflicts' => []];
            }
            if ($sim >= 0.3) {
                $item = ['id' => $row['id'], 'kind' => $row['kind'], 'state' => $row['state'], 'similarity' => $sim,
                    'content' => mb_substr((string)$row['content'], 0, 300), 'updated' => date('Y-m-d', intdiv((int)$row['updated_at'], 1000))];
                $similar[] = $item;
                if ($kind === 'decision' && $row['kind'] === 'decision') {
                    $conflicts[] = $item;
                }
            }
        }
        return ['action' => $replace ? 'replace' : 'insert', 'existing' => $replace, 'similar' => $similar, 'conflicts' => $conflicts];
    }

    /** After a new memory replaced an older one: the older one leaves recall (history kept). */
    public static function markReplaced(string $oldId, string $newId): void
    {
        Db::pdo()->prepare('UPDATE memories SET replaced_by = ? WHERE id = ?')->execute([$newId, $oldId]);
    }

    // ------------------------------------------------------------------ consolidation

    /** Duplicate clusters of a project; apply (person only) forgets the extra copies, keeping the best one. */
    public static function consolidate(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'memories');
        $pid = Util::id($in, 'project_id', false);
        $a->requireProject($pid);
        self::catchUp($a->userId, 2000);
        $q = Db::pdo()->prepare('SELECT id, kind, content, state, pinned, updated_at, version_no, norm_hash FROM memories WHERE user_id = ? AND deleted = 0
                                  AND project_id <=> ? AND replaced_by IS NULL AND state <> \'superseded\' ORDER BY updated_at DESC LIMIT 3000');
        $q->execute([$a->userId, $pid]);
        $rows = $q->fetchAll();
        $terms = [];
        foreach ($rows as $r) {
            $terms[$r['id']] = self::terms((string)$r['content']);
        }
        $groups = [];
        $seen = [];
        $byHash = [];
        foreach ($rows as $r) {
            $byHash[$r['norm_hash']][] = $r;
        }
        foreach ($rows as $i => $r) {
            if (isset($seen[$r['id']])) {
                continue;
            }
            $g = [$r];
            foreach ($byHash[$r['norm_hash']] as $o) {
                if ($o['id'] !== $r['id'] && !isset($seen[$o['id']])) {
                    $g[] = $o;
                }
            }
            if (count($rows) <= 1500) {
                foreach (array_slice($rows, $i + 1) as $o) {
                    if (!isset($seen[$o['id']]) && $o['kind'] === $r['kind'] && !in_array($o, $g, true)
                        && self::jaccard($terms[$r['id']], $terms[$o['id']]) >= 0.9) {
                        $g[] = $o;
                    }
                }
            }
            if (count($g) > 1) {
                usort($g, fn ($x, $y) => [($y['state'] === 'confirmed'), $y['pinned'], $y['updated_at']] <=> [($x['state'] === 'confirmed'), $x['pinned'], $x['updated_at']]);
                foreach ($g as $m) {
                    $seen[$m['id']] = true;
                }
                $groups[] = ['keep' => self::present($g[0], 300), 'remove' => array_map(fn ($m) => self::present($m, 160), array_slice($g, 1))];
            }
        }
        $removed = 0;
        if (!empty($in['apply'])) {
            if ($a->isAgent()) {
                throw new HttpError(403, 'a person applies memory cleanup; show the preview to the user');
            }
            $a->require('write');
            foreach ($groups as $g) {
                foreach ($g['remove'] as $m) {
                    Memories::forget($a, ['memory_id' => $m['id']]);
                    $removed++;
                }
            }
        }
        return ['groups' => array_slice($groups, 0, 100), 'group_count' => count($groups),
            'duplicates' => array_sum(array_map(fn ($g) => count($g['remove']), $groups)), 'applied' => !empty($in['apply']), 'removed' => $removed];
    }

    // ------------------------------------------------------------------ auto-recall for other tools

    /** A few relevant memories to attach to a tool answer (agents get memory without asking). */
    public static function hints(Actor $a, ?string $pid, string $text, int $limit = 4): array
    {
        if (trim($text) === '' || Settings::get($a->userId, 'memory_auto_recall') === false) {
            return [];
        }
        if (!in_array('memories', Policy::permissions($a)['modules'], true)) {
            return [];
        }
        try {
            return self::recall($a, $text, ['project_id' => $pid, 'limit' => $limit, 'max_chars' => 320, 'min_score' => 0.2])['memories'];
        } catch (\Throwable $e) {
            error_log('TaskMAN memory hints: ' . $e->getMessage());
            return [];
        }
    }

    /** Always-on memories for a scope: pinned, instructions and preferences (what an assistant keeps in mind). */
    public static function standing(Actor $a, ?string $pid, int $limit = 8): array
    {
        $q = Db::pdo()->prepare("SELECT id, project_id, kind, content, topic, author, pinned, state, updated_at, expires_at FROM memories
            WHERE user_id = ? AND deleted = 0 AND replaced_by IS NULL AND state NOT IN ('superseded','disputed')
              AND (expires_at IS NULL OR expires_at > ?) AND " . ($pid === null ? 'project_id IS NULL' : '(project_id = ? OR project_id IS NULL)') . "
              AND (pinned = 1 OR kind IN ('instruction','preference'))
            ORDER BY pinned DESC, project_id IS NULL, (state = 'confirmed') DESC, updated_at DESC LIMIT " . max(1, min(30, $limit)));
        $q->execute($pid === null ? [$a->userId, Auth::now()] : [$a->userId, Auth::now(), $pid]);
        return array_map(fn ($m) => self::present($m, 400), $q->fetchAll());
    }
}
