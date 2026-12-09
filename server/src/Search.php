<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Global text search over projects, tasks, memories, files, contacts and history (LIKE-based: works for Persian on any
 * MySQL). Persian/Arabic letter variants (ی/ي/ى، ک/ك، ه/ة/ۀ) and Persian/Arabic/Latin digits match each other.
 */
final class Search
{
    public static function run(Actor $a, array $in): array
    {
        $a->require('read');
        $q = Util::str($in, 'query', 200, true);
        $pid = Util::id($in, 'project_id', false);
        if ($pid !== null) {
            $a->requireProject($pid);
        }
        $limit = max(1, min(50, (int)($in['limit'] ?? 20)));
        $terms = array_slice(array_filter(preg_split('/\s+/u', self::normalize($q)) ?: []), 0, 6);
        $pdo = Db::pdo();
        $out = [];

        $run = function (string $table, array $cols, string $select) use ($a, $pid, $terms, $limit, $pdo): array {
            $where = ['user_id = ?', 'deleted = 0'];
            $args = [$a->userId];
            foreach ($terms as $t) {
                $or = [];
                foreach (self::variants($t) as $v) {
                    foreach ($cols as $c) {
                        $or[] = "$c LIKE ?";
                        $args[] = '%' . addcslashes($v, '%_\\') . '%';
                    }
                }
                $where[] = '(' . implode(' OR ', $or) . ')';
            }
            if ($pid !== null) {
                $where[] = ($table === 'projects' ? 'id' : 'project_id') . ' = ?';
                $args[] = $pid;
            }
            $order = $table === 'history' ? 'created_at' : 'updated_at';
            $st = $pdo->prepare("SELECT $select FROM $table WHERE " . implode(' AND ', $where)
                . " ORDER BY $order DESC LIMIT $limit");
            $st->execute($args);
            return array_values(array_filter(
                array_map([Util::class, 'withTime'], $st->fetchAll()),
                fn ($r) => $a->canProject($r['project_id'] ?? ($table === 'projects' ? $r['id'] : null))
            ));
        };

        $types = array_values(array_filter(array_intersect((array)($in['types'] ?? self::TYPES), self::TYPES), fn ($t) => in_array($t === 'contents' ? 'documents' : Policy::tableModule($t), Policy::permissions($a)['modules'], true)));
        if (in_array('projects', $types, true)) {
            $out['projects'] = $run(
                'projects',
                ['name', 'code', 'client_code', 'client_name', 'description', 'brief', 'profile'],
                'id, name, code, client_code, client_name, status, LEFT(description, 300) AS description, updated_at'
            );
        }
        if (in_array('tasks', $types, true)) {
            $out['tasks'] = $run(
                'tasks',
                ['title', 'description', 'result'],
                'id, project_id, parent_id, title, status, LEFT(description, 300) AS description, updated_at'
            );
        }
        if (in_array('memories', $types, true)) {
            // 2.2: ranked by the memory engine; the word scan stays as a fallback for partial words
            $ranked = MemoryEngine::recall($a, $q, ['project_id' => $pid, 'limit' => $limit, 'include_global' => true, 'all_projects' => $pid === null, 'min_score' => 0.05, 'touch' => false]);
            $out['memories'] = $ranked['memories'] ?: $run('memories', ['content', 'tags'], 'id, project_id, kind, content, tags, author, updated_at');
        }
        if (in_array('files', $types, true)) {
            $out['files'] = $run(
                'files',
                ['path', 'doc_code', 'client_doc_code', 'doc_title'],
                'id, project_id, path, category, doc_code, client_doc_code, doc_title, revision, version_no, size, updated_at'
            );
        }
        if (in_array('contents', $types, true)) {
            $out['contents'] = TextIndex::search($a, $terms, $pid, $limit);
        }
        if (in_array('contacts', $types, true)) {
            $out['contacts'] = $run('contacts', ['name', 'phone', 'role'], 'id, project_id, name, phone, role, updated_at');
        }
        if (in_array('history', $types, true)) {
            $out['history'] = $run(
                'history',
                ['details', 'actor_name'],
                'id, project_id, task_id, action, LEFT(details, 300) AS details, actor_name, created_at'
            );
        }
        return $out;
    }

    public const TYPES = ['projects', 'tasks', 'memories', 'files', 'contents', 'contacts', 'history'];

    /** Canonical form used for matching: Persian letters, Latin digits, no tatweel / zero-width marks. */
    public static function normalize(string $s): string
    {
        $s = strtr($s, [
            'ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', 'ـ' => '', "\u{200C}" => ' ', "\u{200F}" => '', "\u{200E}" => '',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /** Spellings the stored text may use for a normalized term (bounded to keep the query small). */
    public static function variants(string $t): array
    {
        $out = [$t];
        $maps = [
            ['ی' => 'ي'], ['ک' => 'ك'],
            ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹'],
        ];
        foreach ($maps as $m) {
            foreach ($out as $o) {
                $v = strtr($o, $m);
                if (!in_array($v, $out, true)) {
                    $out[] = $v;
                }
            }
        }
        // "ی" and "ک" together in Arabic form, Persian/Arabic digits — enough for typical data; cap the list.
        return array_slice($out, 0, 8);
    }
}
