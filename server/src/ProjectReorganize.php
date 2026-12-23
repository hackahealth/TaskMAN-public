<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 2.1: clean up a project that grew without document rules (folders per AI session, a new revision uploaded as a new
 * file, native files and sheets not linked, helper scripts among documents, byte-identical copies).
 *
 * reorganize_preview builds a plan and changes nothing; a person applies all or part of it (reorganize_apply), each
 * item re-validated against the data of that moment; reorganize_undo reverses what can be reversed safely.
 * Nothing is ever hard-deleted: emptied or duplicate rows are soft-deleted, every change writes History and doc_events.
 */
final class ProjectReorganize
{
    public const ACTIONS = ['to_workspace', 'dedupe', 'set_identity', 'attach_part', 'merge_revision', 'move'];
    private const PAGE = 200;
    /** Tables whose rows point at (file_id, version_no) and are renumbered with a merge. */
    private const VERSION_TABLES = ['file_versions', 'file_text', 'knowledge_chunks', 'doc_events', 'doc_revisions'];
    /** Category of a document from its type letters (only used when the file has no useful category yet). */
    private const TYPE_CATEGORY = ['drawing' => 'drawing', 'calculation' => 'calculation', 'datasheet' => 'datasheet', 'report' => 'report',
        'specification' => 'document', 'list' => 'document', 'typical' => 'drawing', 'mto' => 'document', 'procedure' => 'document', 'letter' => 'letter'];

    // ------------------------------------------------------------ helpers

    /** Order of revisions: issue codes A1 < B1 < B2 … come before Rev00 < Rev01 …; unknown = 0. */
    public static function revRank(?string $rev): int
    {
        $r = trim((string)$rev);
        if ($r === '') return 0;
        if (preg_match('/^Rev\.?\s?(\d{1,3})$/i', $r, $m) || preg_match('/^(\d{1,3})$/', $r, $m)) return 100000 + (int)$m[1];
        if (preg_match('/^([A-Z])(\d{1,2})$/i', $r, $m)) return (ord(strtoupper($m[1])) - 64) * 100 + (int)$m[2];
        if (preg_match('/^([A-Z])$/i', $r, $m)) return (ord(strtoupper($m[1])) - 64) * 100;
        return 0;
    }

    /** Code that identifies the file: its doc_code, or a code at the start of its file name (a letter that mentions a code is not that document). */
    private static function identity(array $rules, array $f): array
    {
        $parsed = DocRules::parseName($rules, (string)$f['path']);
        $code = $f['doc_code'] ?: null;
        if ($code === null && $parsed['code'] !== null && str_starts_with(ltrim(basename((string)$f['path'])), $parsed['code'])) {
            $code = $parsed['code'];
        }
        return [$code, $parsed];
    }

    private static function plan(int $uid, string $pid, string $planId): array
    {
        $plan = Settings::get($uid, 'reorg:' . $pid . ':' . $planId);
        if (!is_array($plan) || ($plan['project_id'] ?? '') !== $pid) {
            throw new HttpError(404, 'plan not found; run reorganize_preview again');
        }
        return $plan;
    }

    private static function save(int $uid, array $plan): void
    {
        Settings::set($uid, 'reorg:' . $plan['project_id'] . ':' . $plan['plan_id'], $plan);
    }

    private static function file(int $uid, string $id): ?array
    {
        $st = Db::pdo()->prepare('SELECT * FROM files WHERE user_id = ? AND id = ? AND deleted = 0');
        $st->execute([$uid, $id]);
        return $st->fetch() ?: null;
    }

    private static function pathTaken(int $uid, string $pid, string $path, string $except): bool
    {
        $st = Db::pdo()->prepare('SELECT COUNT(*) FROM files WHERE user_id = ? AND project_id = ? AND path = ? AND deleted = 0 AND id <> ?');
        $st->execute([$uid, $pid, $path, $except]);
        return (int)$st->fetchColumn() > 0;
    }

    /**
     * Why the versions of this file cannot be renumbered safely (null = they can). $versionBoundOnly: only links that
     * name an exact version (a file that keeps its id but whose version numbers shift).
     */
    public static function blockers(int $uid, string $id, bool $versionBoundOnly): ?string
    {
        $pdo = Db::pdo();
        $count = static function (string $sql, array $args) use ($pdo): int {
            $st = $pdo->prepare($sql);
            $st->execute($args);
            return (int)$st->fetchColumn();
        };
        $checks = [
            'review comments' => ['SELECT COUNT(*) FROM file_comments WHERE file_id = ? AND deleted = 0' . ($versionBoundOnly ? ' AND version_no IS NOT NULL' : ''), [$id]],
            'transmittals' => ['SELECT COUNT(*) FROM doc_events WHERE file_id = ? AND transmittal IS NOT NULL', [$id]],
            'transmittal items' => ['SELECT COUNT(*) FROM transmittals WHERE user_id = ? AND items LIKE ?', [$uid, '%' . $id . '%']],
            'portal releases' => ['SELECT COUNT(*) FROM portal_releases WHERE file_id = ?', [$id]],
            'portal sheets' => ['SELECT COUNT(*) FROM portal_sheets WHERE file_id = ? OR attach_file_id = ?', [$id, $id]],
            'issue requests' => ['SELECT COUNT(*) FROM doc_issues WHERE file_id = ?', [$id]],
            'generation manifests' => ['SELECT COUNT(*) FROM doc_generations WHERE file_id = ?', [$id]],
            'quality checks' => ['SELECT COUNT(*) FROM settings WHERE user_id = ? AND k LIKE ?', [$uid, 'docqa:' . $id . ':%']],
        ];
        if (!$versionBoundOnly) {
            $checks += [
                'comment replies' => ['SELECT COUNT(*) FROM comment_replies WHERE file_id = ?', [$id]],
                'signers' => ['SELECT COUNT(*) FROM doc_signers WHERE file_id = ?', [$id]],
                'dependencies' => ['SELECT COUNT(*) FROM doc_links WHERE file_id = ? OR depends_on = ?', [$id, $id]],
                'numbered document' => ['SELECT COUNT(*) FROM numbered_documents WHERE file_id = ?', [$id]],
            ];
        }
        $found = [];
        foreach ($checks as $what => [$sql, $args]) {
            try {
                if ($count($sql, $args) > 0) $found[] = $what;
            } catch (\PDOException) {
                // a table of an optional module that does not exist on this server
            }
        }
        return $found ? 'has ' . implode(', ', $found) . ' tied to its versions; merge by hand' : null;
    }

    // ------------------------------------------------------------ preview

    public static function preview(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $a->requireLevel($pid, 'manager');
        if (!empty($in['plan_id'])) {
            return self::page(self::plan($a->userId, $pid, (string)$in['plan_id']), max(0, (int)($in['offset'] ?? 0)));
        }
        $rules = DocRules::forProject($a->userId, $pid);
        $meta = FileMetadata::project($a->userId, $pid);
        $st = Db::pdo()->prepare('SELECT id, path, version_no, sha256, size, category, doc_code, discipline, revision, doc_title,
                                         doc_parent_id, part_kind, sheet_no, created_at, updated_at
                                    FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0 ORDER BY created_at, id');
        $st->execute([$a->userId, $pid]);
        $files = [];
        $taken = [];
        $plannedCodes = [];
        foreach ($st->fetchAll() as $f) {
            $taken[$f['path']] = $f['id'];
            if ((int)$f['version_no'] === 0) {
                if ($f['doc_code']) $plannedCodes[$f['doc_code']] = $f['id'];
                continue;
            }
            $f = FileMetadata::decorate($f, $meta);
            if (FileBrowser::isWorkspace($f, $rules)) continue;
            $files[$f['id']] = $f;
        }
        $items = [];
        $n = 0;
        $add = function (array $f, string $action, ?string $to, string $reason, string $group, array $extra = []) use (&$items, &$n): void {
            $items[] = ['id' => 'i' . (++$n), 'file_id' => $f['id'], 'path' => $f['path'], 'action' => $action, 'to' => $to,
                'reason' => $reason, 'group' => $group, 'status' => isset($extra['manual']) ? 'manual' : 'planned',
                'sha' => $f['sha256'], 'ver' => (int)$f['version_no']] + array_diff_key($extra, ['manual' => 1]);
        };
        // a free path: the wanted one, or "name (2).ext" … when another file already sits there
        $reserve = function (string $to, string $self) use (&$taken): string {
            $base = $to;
            for ($i = 2; isset($taken[$to]) && $taken[$to] !== $self; $i++) {
                $ext = pathinfo($base, PATHINFO_EXTENSION);
                $to = $ext === '' ? "$base ($i)" : substr($base, 0, -strlen($ext) - 1) . " ($i).$ext";
            }
            $taken[$to] = $self;
            return $to;
        };
        $done = [];

        // 1. helper material → AI workspace
        foreach ($files as $f) {
            if ($f['doc_code'] || $f['doc_parent_id'] || !DocRules::isHelper($f['path'])) continue;
            $add($f, 'to_workspace', $reserve(DocRules::workspacePath($rules, $f['path']), $f['id']),
                'helper file (script, log, generator data) belongs in the AI workspace', 'ws:' . $f['id']);
            $done[$f['id']] = true;
        }

        // 2. byte-identical copies: keep the official / oldest one
        $bySha = [];
        foreach ($files as $f) {
            if (!isset($done[$f['id']]) && $f['sha256']) $bySha[$f['sha256']][] = $f;
        }
        foreach ($bySha as $group) {
            if (count($group) < 2) continue;
            usort($group, function ($x, $y) use ($rules) {
                return [$x['doc_code'] ? 0 : 1, self::identity($rules, $x)[0] ? 0 : 1, (int)$x['created_at'], $x['id']]
                    <=> [$y['doc_code'] ? 0 : 1, self::identity($rules, $y)[0] ? 0 : 1, (int)$y['created_at'], $y['id']];
            });
            $keep = array_shift($group);
            $keepCode = self::identity($rules, $keep)[0];
            foreach ($group as $m) {
                if ($m['doc_code']) continue; // a row that holds a document code is an identity, never a copy
                $code = self::identity($rules, $m)[0];
                if ($code !== null && $keepCode !== null && $code !== $keepCode) continue; // never across document codes
                $why = self::blockers($a->userId, $m['id'], false);
                $add($m, 'dedupe', $keep['path'], $why ?? 'byte-identical copy of ' . $keep['path'] . '; the copy is soft-deleted',
                    'dup:' . $m['id'], ['target_id' => $keep['id'], 'target_sha' => $keep['sha256'], 'target_ver' => (int)$keep['version_no']]
                    + ($why ? ['manual' => true] : []));
                $done[$m['id']] = true;
            }
        }

        // 3. documents: one primary per code, older revisions merged, other formats / sheets attached, official folder
        $groups = [];
        $parsedOf = [];
        foreach ($files as $f) {
            if (isset($done[$f['id']])) continue;
            [$code, $parsed] = self::identity($rules, $f);
            if ($code === null) continue;
            $parsedOf[$f['id']] = $parsed;
            $groups[$code][] = $f;
        }
        ksort($groups, SORT_NATURAL);
        foreach ($groups as $code => $members) {
            $g = 'code:' . $code;
            $rank = fn (array $f) => [self::revRank($parsedOf[$f['id']]['revision'] ?? null) ?: self::revRank($f['revision']), (int)$f['created_at'], $f['id']];
            $holder = null;
            foreach ($members as $f) {
                if ($f['doc_code'] === $code) $holder = $f;
            }
            $pdfs = array_values(array_filter($members, fn ($f) => in_array(strtolower(pathinfo($f['path'], PATHINFO_EXTENSION)), DocRules::PRIMARY_EXT, true)));
            usort($pdfs, fn ($x, $y) => $rank($x) <=> $rank($y));
            if ($pdfs) {
                $survivor = $holder && in_array($holder, $pdfs, true) ? $holder : end($pdfs);
                $newest = end($pdfs);
            } else {
                $survivor = $holder ?? $members[0];
                $newest = $survivor;
            }
            $sRank = $rank($survivor);
            $plannedRow = isset($plannedCodes[$code]) ? $plannedCodes[$code] : null;
            $merges = function (array $older, array $target, string $kind) use (&$add, $rank, $g, $a, $code) {
                $tRank = $rank($target);
                $before = array_values(array_filter($older, fn ($f) => $rank($f) < $tRank));
                $after = array_values(array_filter($older, fn ($f) => $rank($f) >= $tRank));
                usort($before, fn ($x, $y) => $rank($y) <=> $rank($x)); // newest of the older ones first: each goes in front
                usort($after, fn ($x, $y) => $rank($x) <=> $rank($y));
                $targetBlock = $before ? self::blockers($a->userId, $target['id'], true) : null;
                foreach ([['before', $before], ['after', $after]] as [$pos, $list]) {
                    foreach ($list as $f) {
                        $why = self::blockers($a->userId, $f['id'], false) ?? ($targetBlock ? 'target ' . $targetBlock : null);
                        $add($f, 'merge_revision', $target['path'], $why ?? ($pos === 'before'
                            ? "older revision of $code: its versions become the earlier versions of {$target['path']}"
                            : "newer revision of $code: its versions become the later versions of {$target['path']}") . ($kind === 'part' ? ' (part)' : ''),
                            $g, ['target_id' => $target['id'], 'target_sha' => $target['sha256'], 'target_ver' => (int)$target['version_no'], 'position' => $pos]
                            + ($why ? ['manual' => true] : []));
                    }
                }
            };
            // identity of the primary row
            $disc = FileBrowser::disciplineKey($survivor['discipline'], $rules);
            $parsedNewest = $parsedOf[$newest['id']];
            $set = [];
            if ($survivor['doc_code'] !== $code) $set['doc_code'] = $code;
            if ($disc === null && $parsedNewest['discipline']) {
                $set['discipline'] = $parsedNewest['discipline'];
                $disc = $parsedNewest['discipline'];
            }
            if (isset($set['doc_code']) || !$survivor['revision']) {
                $rev = $parsedNewest['revision'] ?: ($newest['revision'] ?: null);
                if ($rev && $rev !== $survivor['revision']) $set['revision'] = $rev;
            }
            $title = $survivor['doc_title'] ?: $parsedNewest['title'];
            if (!$survivor['doc_title'] && $parsedNewest['title']) $set['doc_title'] = mb_substr($parsedNewest['title'], 0, 255);
            $type = $parsedNewest['type'];
            $cat = $type ? (self::TYPE_CATEGORY[$type] ?? null) : null;
            if ($cat && $cat !== $survivor['category'] && in_array($survivor['category'], ['letter', 'other'], true) && $type !== 'letter') $set['category'] = $cat;
            if ($set) {
                $extra = [];
                if ($holder && $holder['id'] !== $survivor['id']) $extra['clear_from'] = $holder['id'];
                if ($plannedRow) $extra['manual'] = true;
                $add($survivor, 'set_identity', null, $plannedRow ? "a planned MDL row already holds $code: link the file with set_file_info"
                    : "file name holds $code: set " . implode(', ', array_keys($set)), $g, ['set' => $set] + $extra);
            }
            // older / newer revisions of the primary format
            $merges(array_values(array_filter($pdfs, fn ($f) => $f['id'] !== $survivor['id'])), $survivor, 'primary');
            // native files and sheets: one part row per (format, sheet), older revisions merged into the newest
            $sub = [];
            foreach ($members as $f) {
                if ($f['id'] === $survivor['id'] || in_array($f, $pdfs, true)) continue;
                $sheet = $parsedOf[$f['id']]['sheet'] ?? ($f['sheet_no'] !== null ? (int)$f['sheet_no'] : null);
                $sub[strtolower(pathinfo($f['path'], PATHINFO_EXTENSION)) . '|' . ($sheet ?? '')][] = $f + ['_sheet' => $sheet];
            }
            $survivorKey = strtolower(pathinfo($survivor['path'], PATHINFO_EXTENSION)) . '|' . ($parsedOf[$survivor['id']]['sheet'] ?? '');
            $partRows = [];
            ksort($sub, SORT_NATURAL);
            foreach ($sub as $key => $list) {
                usort($list, fn ($x, $y) => $rank($x) <=> $rank($y));
                if (!$pdfs && $key === $survivorKey) {
                    $merges($list, $survivor, 'primary');
                    continue;
                }
                $part = array_pop($list);
                $merges($list, $part, 'part');
                $kind = $part['_sheet'] !== null ? 'sheet' : 'native';
                if ($part['doc_parent_id'] !== $survivor['id'] || $part['part_kind'] !== $kind || ($part['sheet_no'] === null ? null : (int)$part['sheet_no']) !== $part['_sheet']) {
                    $add($part, 'attach_part', $survivor['path'], ($kind === 'sheet' ? 'sheet ' . $part['_sheet'] : 'native file') . " of $code",
                        $g, ['target_id' => $survivor['id'], 'part_kind' => $kind, 'sheet_no' => $part['_sheet']]);
                }
                $partRows[] = $part;
            }
            // official folder (parts follow their primary)
            $folder = DocRules::docFolder($rules, $code, $disc ?? $parsedNewest['discipline'], $type, $title);
            if ($folder !== null) {
                $to = $folder . '/' . basename($newest['path']);
                if ($survivor['path'] !== $to) {
                    $add($survivor, 'move', $reserve($to, $survivor['id']), "official folder of $code", $g);
                }
                foreach ($partRows as $part) {
                    $pto = $folder . '/' . basename($part['path']);
                    if ($part['path'] !== $pto) $add($part, 'move', $reserve($pto, $part['id']), "part follows its primary $code", $g);
                }
            }
        }
        $plan = ['plan_id' => substr(Sync::uuid(), 0, 8), 'project_id' => $pid, 'created_at' => Auth::now(), 'created_by' => $a->name,
            'rules' => ['path_template' => $rules['path_template'], 'workspace' => $rules['workspace'], 'lang' => $rules['lang']],
            'items' => $items, 'applied' => []];
        self::save($a->userId, $plan);
        History::log($a, $pid, null, 'reorganize_preview', 'plan ' . $plan['plan_id'] . ': ' . count($items) . ' items');
        return self::page($plan, 0);
    }

    private static function summary(array $items): array
    {
        $sum = array_fill_keys(self::ACTIONS, 0) + ['manual' => 0, 'applied' => 0, 'skipped' => 0];
        foreach ($items as $i) {
            $sum[$i['action']]++;
            if (in_array($i['status'], ['manual', 'applied', 'skipped'], true)) $sum[$i['status']]++;
        }
        return $sum;
    }

    private static function page(array $plan, int $offset): array
    {
        $items = array_map(fn ($i) => array_diff_key($i, ['sha' => 1, 'ver' => 1, 'target_sha' => 1, 'target_ver' => 1]),
            array_slice($plan['items'], $offset, self::PAGE));
        $total = count($plan['items']);
        return ['plan_id' => $plan['plan_id'], 'project_id' => $plan['project_id'], 'created_at' => $plan['created_at'],
            'summary' => self::summary($plan['items']), 'total' => $total, 'items' => $items,
            'has_more' => $offset + self::PAGE < $total, 'next_offset' => $offset + self::PAGE < $total ? $offset + self::PAGE : null,
            'applied' => count($plan['applied'] ?? []),
            'how' => 'Nothing has changed yet. A person applies the plan with reorganize_apply (all, some item_ids or some actions); '
                . 'items marked manual are never applied. Moves, part links and identity changes can be undone with reorganize_undo.'];
    }

    // ------------------------------------------------------------ apply

    public static function apply(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $a->requireLevel($pid, 'manager');
        if ($a->isAgent()) {
            throw new HttpError(403, 'reorganizing a project needs a person: show the preview to the user and let them apply it');
        }
        $plan = self::plan($a->userId, $pid, Util::str($in, 'plan_id', 64, true));
        $onlyIds = isset($in['item_ids']) ? array_map('strval', (array)$in['item_ids']) : null;
        $onlyActions = isset($in['actions']) ? array_map('strval', (array)$in['actions']) : null;
        if ($onlyActions && array_diff($onlyActions, self::ACTIONS)) throw new HttpError(422, 'actions must be of ' . implode(', ', self::ACTIONS));
        $groups = [];
        foreach ($plan['items'] as $idx => $item) {
            if (!in_array($item['status'], ['planned', 'skipped'], true)) continue;
            if ($onlyIds !== null && !in_array($item['id'], $onlyIds, true)) continue;
            if ($onlyActions !== null && !in_array($item['action'], $onlyActions, true)) continue;
            $groups[$item['group']][] = $idx;
        }
        $touched = [];
        $applied = 0;
        $skipped = [];
        foreach ($groups as $idxs) {
            $snapshot = $plan;
            $touchedBefore = $touched;
            try {
                Atomic::run($a->userId, function () use ($a, $pid, $idxs, &$plan, &$touched, &$applied, &$skipped) {
                    $groupApplied = 0;
                    $groupSkipped = [];
                    foreach ($idxs as $idx) {
                        $item = $plan['items'][$idx];
                        $why = self::stale($a, $pid, $item, $touched);
                        if ($why !== null) {
                            $plan['items'][$idx]['status'] = 'skipped';
                            $plan['items'][$idx]['skip_reason'] = $why;
                            $groupSkipped[] = ['id' => $item['id'], 'action' => $item['action'], 'path' => $item['path'], 'reason' => $why];
                            continue;
                        }
                        $undo = self::applyItem($a, $pid, $item);
                        $touched[$item['file_id']] = true;
                        foreach (['target_id', 'clear_from'] as $k) {
                            if (!empty($item[$k])) $touched[$item[$k]] = true;
                        }
                        $plan['items'][$idx]['status'] = 'applied';
                        unset($plan['items'][$idx]['skip_reason']);
                        $plan['applied'][] = ['item_id' => $item['id'], 'action' => $item['action'], 'file_id' => $item['file_id'],
                            'target_id' => $item['target_id'] ?? null, 'to' => $item['to'], 'undo' => $undo, 'at' => Auth::now(), 'by' => $a->name];
                        $groupApplied++;
                    }
                    self::save($a->userId, $plan);
                    $applied += $groupApplied;
                    array_push($skipped, ...$groupSkipped);
                });
            } catch (\Throwable $e) {
                $plan = $snapshot;
                $touched = $touchedBefore;
                $reason = $e instanceof HttpError ? $e->getMessage() : 'error: ' . $e->getMessage();
                foreach ($idxs as $idx) {
                    $plan['items'][$idx]['status'] = 'skipped';
                    $plan['items'][$idx]['skip_reason'] = $reason;
                    $skipped[] = ['id' => $plan['items'][$idx]['id'], 'action' => $plan['items'][$idx]['action'],
                        'path' => $plan['items'][$idx]['path'], 'reason' => $reason];
                }
                self::save($a->userId, $plan);
            }
        }
        History::log($a, $pid, null, 'reorganize_apply', 'plan ' . $plan['plan_id'] . ": $applied applied, " . count($skipped) . ' skipped');
        return ['ok' => true, 'plan_id' => $plan['plan_id'], 'applied' => $applied, 'skipped' => count($skipped),
            'skipped_items' => array_slice($skipped, 0, self::PAGE), 'summary' => self::summary($plan['items'])];
    }

    /** Why an item no longer fits the data (null = still valid). */
    private static function stale(Actor $a, string $pid, array $item, array $touched): ?string
    {
        $f = self::file($a->userId, $item['file_id']);
        if (!$f || $f['project_id'] !== $pid) return 'file no longer exists';
        if (!isset($touched[$f['id']]) && ($f['path'] !== $item['path'] || $f['sha256'] !== $item['sha'] || (int)$f['version_no'] !== (int)$item['ver'])) {
            return 'file changed since the preview';
        }
        $target = null;
        if (!empty($item['target_id'])) {
            $target = self::file($a->userId, $item['target_id']);
            if (!$target || $target['project_id'] !== $pid) return 'target document no longer exists';
            if (isset($item['target_sha']) && !isset($touched[$target['id']])
                && ($target['sha256'] !== $item['target_sha'] || (int)$target['version_no'] !== (int)$item['target_ver'])) {
                return 'target document changed since the preview';
            }
        }
        switch ($item['action']) {
            case 'move':
            case 'to_workspace':
                if (self::pathTaken($a->userId, $pid, (string)$item['to'], $f['id'])) return 'another file is at ' . $item['to'];
                break;
            case 'dedupe':
                if ($target['sha256'] !== $f['sha256']) return 'the copies are no longer identical';
                if ($f['doc_code']) return 'the copy now holds a document code';
                if ($why = self::blockers($a->userId, $f['id'], false)) return $why;
                break;
            case 'merge_revision':
                if ($why = self::blockers($a->userId, $f['id'], false)) return $why;
                if (($item['position'] ?? 'after') === 'before' && ($why = self::blockers($a->userId, $target['id'], true))) return 'target ' . $why;
                break;
            case 'set_identity':
                if (isset($item['set']['doc_code'])) {
                    $st = Db::pdo()->prepare('SELECT id FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0 AND doc_code = ? AND id <> ?');
                    $st->execute([$a->userId, $pid, $item['set']['doc_code'], $f['id']]);
                    foreach ($st->fetchAll(\PDO::FETCH_COLUMN) as $other) {
                        if ($other !== ($item['clear_from'] ?? null)) return 'code ' . $item['set']['doc_code'] . ' is now held by another file';
                    }
                }
                break;
        }
        return null;
    }

    /** Apply one item (inside a transaction); returns what undo needs. */
    private static function applyItem(Actor $a, string $pid, array $item): ?array
    {
        $f = self::file($a->userId, $item['file_id']);
        switch ($item['action']) {
            case 'move':
            case 'to_workspace':
                Sync::serverUpdate('files', $f['id'], ['path' => $item['to']]);
                Documents::event($a, $f, 'moved', $f['path'], $item['to'], 'reorganize: ' . $item['reason']);
                History::log($a, $pid, null, 'file_moved', $f['path'] . ' → ' . $item['to']);
                return ['path' => $f['path']];
            case 'dedupe':
                $children = self::children($f['id']);
                foreach ($children as $c) {
                    Sync::serverUpdate('files', $c, ['doc_parent_id' => $item['target_id']]);
                }
                Sync::serverUpdate('files', $f['id'], ['deleted' => 1]);
                $keep = self::file($a->userId, $item['target_id']);
                Documents::event($a, $f, 'deduplicated', $f['path'], $keep['path'], 'byte-identical copy removed (soft delete)');
                Documents::event($a, $keep, 'deduplicated', $f['path'], $keep['path'], 'a byte-identical copy was removed');
                History::log($a, $pid, null, 'file_deduplicated', $f['path'] . ' = ' . $keep['path']);
                return ['children' => $children];
            case 'set_identity':
                $undo = ['fields' => array_intersect_key($f, $item['set'])];
                if (!empty($item['clear_from'])) {
                    $h = self::file($a->userId, $item['clear_from']);
                    if ($h) {
                        $undo['clear_from'] = ['id' => $h['id'], 'doc_code' => $h['doc_code']];
                        Sync::serverUpdate('files', $h['id'], ['doc_code' => null]);
                        Documents::event($a, $h, 'identity', $h['doc_code'], null, 'code moved to the primary file ' . $f['path']);
                    }
                }
                Sync::serverUpdate('files', $f['id'], $item['set']);
                $f2 = array_merge($f, $item['set']);
                if (isset($item['set']['category'])) {
                    Documents::event($a, $f2, 'category', $f['category'], $item['set']['category'], 'reorganize');
                }
                Documents::event($a, $f2, 'identity', $f['doc_code'], $item['set']['doc_code'] ?? $f['doc_code'],
                    'reorganize: ' . implode(', ', array_map(fn ($k, $v) => "$k=$v", array_keys($item['set']), $item['set'])));
                History::log($a, $pid, null, 'document_updated', $f['path'] . ' — ' . json_encode($item['set'], JSON_UNESCAPED_UNICODE));
                return $undo;
            case 'attach_part':
                $undo = ['doc_parent_id' => $f['doc_parent_id'], 'part_kind' => $f['part_kind'], 'sheet_no' => $f['sheet_no'] === null ? null : (int)$f['sheet_no']];
                Sync::serverUpdate('files', $f['id'], ['doc_parent_id' => $item['target_id'], 'part_kind' => $item['part_kind'], 'sheet_no' => $item['sheet_no']]);
                // a part of a part would be invisible: its own parts move to the primary
                foreach (self::children($f['id']) as $c) {
                    Sync::serverUpdate('files', $c, ['doc_parent_id' => $item['target_id']]);
                    $undo['children'][] = $c;
                }
                $primary = self::file($a->userId, $item['target_id']);
                Documents::event($a, $f, 'part_attached', null, $primary['path'], $item['part_kind'] . ($item['sheet_no'] !== null ? ' ' . $item['sheet_no'] : ''));
                Documents::event($a, $primary, 'part_attached', null, $f['path'], $item['part_kind'] . ($item['sheet_no'] !== null ? ' ' . $item['sheet_no'] : ''));
                History::log($a, $pid, null, 'document_part_attached', $f['path'] . ' → ' . $primary['path']);
                return $undo;
            case 'merge_revision':
                self::merge($a, $pid, $f, self::file($a->userId, $item['target_id']), ($item['position'] ?? 'after') === 'before');
                return null;
        }
        throw new HttpError(422, 'unknown action ' . $item['action']);
    }

    private static function children(string $id): array
    {
        $st = Db::pdo()->prepare('SELECT id FROM files WHERE doc_parent_id = ? AND deleted = 0');
        $st->execute([$id]);
        return $st->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * The versions of $x become versions of $s: before = in front of the existing ones (an older revision), else after.
     * Every table that names (file_id, version_no) is renumbered in the same transaction; numbers pass through negative
     * values so the unique keys (file_id, version_no) never collide. $x is soft-deleted, empty.
     */
    private static function merge(Actor $a, string $pid, array $x, array $s, bool $before): void
    {
        $pdo = Db::pdo();
        $max = static function (string $id) use ($pdo): int {
            $st = $pdo->prepare('SELECT COALESCE(MAX(version_no), 0) FROM file_versions WHERE file_id = ?');
            $st->execute([$id]);
            return (int)$st->fetchColumn();
        };
        $m = $max($x['id']);
        $n = $max($s['id']);
        $rules = DocRules::forProject($a->userId, $pid);
        $xRev = DocRules::parseName($rules, $x['path'])['revision'] ?: $x['revision'];
        $sRev = DocRules::parseName($rules, $s['path'])['revision'] ?: $s['revision'];
        // revision label on versions that have none, so the history still says which revision each version was
        $pdo->prepare('UPDATE file_versions SET revision = ? WHERE file_id = ? AND revision IS NULL')->execute([$xRev, $x['id']]);
        $pdo->prepare('UPDATE file_versions SET revision = ? WHERE file_id = ? AND revision IS NULL')->execute([$sRev, $s['id']]);
        // short-lived links name an exact version: they are dropped rather than pointed at another version
        foreach (['download_tickets', 'preview_tickets'] as $t) {
            $pdo->prepare("DELETE FROM `$t` WHERE file_id IN (?, ?)")->execute([$x['id'], $before ? $s['id'] : $x['id']]);
        }
        foreach (self::VERSION_TABLES as $t) {
            if ($before) {
                $pdo->prepare("UPDATE `$t` SET version_no = -(version_no + ?) WHERE file_id = ? AND version_no > 0")->execute([$m, $s['id']]);
                $pdo->prepare("UPDATE `$t` SET file_id = ?, version_no = -version_no WHERE file_id = ? AND version_no > 0")->execute([$s['id'], $x['id']]);
            } else {
                $pdo->prepare("UPDATE `$t` SET file_id = ?, version_no = -(version_no + ?) WHERE file_id = ? AND version_no > 0")->execute([$s['id'], $n, $x['id']]);
            }
            $pdo->prepare("UPDATE `$t` SET version_no = -version_no WHERE file_id = ? AND version_no < 0")->execute([$s['id']]);
        }
        // events without a version (planned, category …) and file-level links follow the document
        $pdo->prepare('UPDATE doc_events SET file_id = ? WHERE file_id = ?')->execute([$s['id'], $x['id']]);
        foreach (['ai_usage' => 'file_id', 'commitments' => 'file_id', 'tasks' => 'ref_file_id'] as $t => $col) {
            try {
                $pdo->prepare("UPDATE `$t` SET `$col` = ? WHERE `$col` = ? AND user_id = ?")->execute([$s['id'], $x['id'], $a->userId]);
            } catch (\PDOException) {
                // optional table
            }
        }
        foreach (self::children($x['id']) as $c) {
            Sync::serverUpdate('files', $c, ['doc_parent_id' => $s['id']]);
        }
        $fields = ['version_no' => $m + $n];
        if (!$before) {
            $fields += ['size' => $x['size'], 'mime' => $x['mime'], 'sha256' => $x['sha256']];
        }
        $newest = self::revRank($xRev) > self::revRank($sRev) ? $xRev : $sRev;
        if ($s['doc_code'] && $newest && $newest !== $s['revision']) $fields['revision'] = $newest;
        Sync::serverUpdate('files', $s['id'], $fields);
        Sync::serverUpdate('files', $x['id'], ['deleted' => 1]);
        $range = $before ? '1–' . $m : ($n + 1) . '–' . ($n + $m);
        $note = "versions 1–$m of {$x['path']} ({$xRev}) are now versions $range of {$s['path']}";
        Documents::event($a, array_merge($s, $fields), 'merged', $x['path'], $s['path'], $note, null, $m + $n);
        $pdo->prepare('INSERT INTO doc_events (user_id, project_id, file_id, version_no, revision, event, from_value, to_value, note, author, created_at)
                       VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$a->userId, $pid, $x['id'], $xRev, 'merged_into', mb_substr($x['path'], 0, 255), mb_substr($s['path'], 0, 255),
                mb_substr($note . ' (this row is soft-deleted)', 0, 1000), $a->name, Auth::now()]);
        History::log($a, $pid, null, 'document_merged', $note);
    }

    // ------------------------------------------------------------ undo

    public static function undo(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $a->requireLevel($pid, 'manager');
        if ($a->isAgent()) {
            throw new HttpError(403, 'undoing a reorganization needs a person');
        }
        $plan = self::plan($a->userId, $pid, Util::str($in, 'plan_id', 64, true));
        $undone = 0;
        $not = [];
        $index = array_flip(array_column($plan['items'], 'id'));
        for ($i = count($plan['applied']) - 1; $i >= 0; $i--) {
            $e = $plan['applied'][$i];
            if (!empty($e['undone'])) continue;
            try {
                $why = Atomic::run($a->userId, fn () => self::undoOne($a, $pid, $e));
            } catch (\Throwable $ex) {
                $why = $ex->getMessage();
            }
            if ($why === null) {
                $plan['applied'][$i]['undone'] = Auth::now();
                if (isset($index[$e['item_id']])) {
                    $plan['items'][$index[$e['item_id']]]['status'] = 'planned';
                    $plan['items'][$index[$e['item_id']]]['undone'] = true;
                }
                $undone++;
            } else {
                $not[] = ['item_id' => $e['item_id'], 'action' => $e['action'], 'file_id' => $e['file_id'], 'reason' => $why];
            }
        }
        self::save($a->userId, $plan);
        History::log($a, $pid, null, 'reorganize_undo', 'plan ' . $plan['plan_id'] . ": $undone undone, " . count($not) . ' not undone');
        return ['ok' => true, 'plan_id' => $plan['plan_id'], 'undone' => $undone, 'not_undone' => count($not), 'not_undone_items' => array_slice($not, 0, self::PAGE)];
    }

    /** Reverse one applied entry; returns why it cannot be reversed, or null when done. */
    private static function undoOne(Actor $a, string $pid, array $e): ?string
    {
        $pdo = Db::pdo();
        switch ($e['action']) {
            case 'move':
            case 'to_workspace':
                $f = self::file($a->userId, $e['file_id']);
                if (!$f || $f['path'] !== $e['to']) return 'the file was changed or moved again';
                if (self::pathTaken($a->userId, $pid, $e['undo']['path'], $f['id'])) return 'another file is now at ' . $e['undo']['path'];
                Sync::serverUpdate('files', $f['id'], ['path' => $e['undo']['path']]);
                Documents::event($a, $f, 'moved', $f['path'], $e['undo']['path'], 'reorganize undo');
                History::log($a, $pid, null, 'file_moved', $f['path'] . ' → ' . $e['undo']['path'] . ' (undo)');
                return null;
            case 'attach_part':
                $f = self::file($a->userId, $e['file_id']);
                if (!$f || $f['doc_parent_id'] !== $e['target_id']) return 'the part link was changed again';
                Sync::serverUpdate('files', $f['id'], ['doc_parent_id' => $e['undo']['doc_parent_id'], 'part_kind' => $e['undo']['part_kind'], 'sheet_no' => $e['undo']['sheet_no']]);
                foreach ($e['undo']['children'] ?? [] as $c) {
                    Sync::serverUpdate('files', $c, ['doc_parent_id' => $f['id']]);
                }
                Documents::event($a, $f, 'part_detached', $e['target_id'], $e['undo']['doc_parent_id'], 'reorganize undo');
                History::log($a, $pid, null, 'document_part_detached', $f['path'] . ' (undo)');
                return null;
            case 'set_identity':
                $f = self::file($a->userId, $e['file_id']);
                if (!$f) return 'the file no longer exists';
                Sync::serverUpdate('files', $f['id'], $e['undo']['fields']);
                if (!empty($e['undo']['clear_from']['doc_code'])) {
                    $st = $pdo->prepare('SELECT COUNT(*) FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0 AND doc_code = ?');
                    $st->execute([$a->userId, $pid, $e['undo']['clear_from']['doc_code']]);
                    if ((int)$st->fetchColumn() === 0 && ($h = self::file($a->userId, $e['undo']['clear_from']['id']))) {
                        Sync::serverUpdate('files', $h['id'], ['doc_code' => $e['undo']['clear_from']['doc_code']]);
                    }
                }
                Documents::event($a, $f, 'identity', $f['doc_code'], $e['undo']['fields']['doc_code'] ?? $f['doc_code'], 'reorganize undo');
                History::log($a, $pid, null, 'document_updated', $f['path'] . ' — identity restored (undo)');
                return null;
            case 'dedupe':
                $st = $pdo->prepare('SELECT * FROM files WHERE user_id = ? AND id = ? AND deleted = 1');
                $st->execute([$a->userId, $e['file_id']]);
                $f = $st->fetch();
                if (!$f) return 'the copy is no longer soft-deleted';
                if (self::pathTaken($a->userId, $pid, $f['path'], $f['id'])) return 'another file is now at ' . $f['path'];
                Sync::serverUpdate('files', $f['id'], ['deleted' => 0]);
                foreach ($e['undo']['children'] ?? [] as $c) {
                    Sync::serverUpdate('files', $c, ['doc_parent_id' => $f['id']]);
                }
                Documents::event($a, $f, 'restored', null, $f['path'], 'reorganize undo of a duplicate removal');
                History::log($a, $pid, null, 'file_restored', $f['path'] . ' (undo)');
                return null;
            case 'merge_revision':
                return 'a revision merge is not undoable automatically (its versions were renumbered); the history keeps every version';
        }
        return 'unknown action';
    }

    // ------------------------------------------------------------ tools

    public static function tools(): array
    {
        $s = fn ($type, $desc, $extra = []) => ['type' => $type, 'description' => $desc] + $extra;
        $def = fn ($description, $properties, $required, $read, $method) => ['description' => $description,
            'input' => ['type' => 'object', 'properties' => (object)$properties, 'required' => $required, 'additionalProperties' => false],
            'read' => $read, 'run' => fn (Actor $a, array $i) => self::$method($a, $i)];
        $pid = $s('string', 'Project UUID');
        $plan = $s('string', 'plan_id from reorganize_preview');
        return [
            'reorganize_preview' => $def('Project manager: plan a clean-up of project documents WITHOUT changing anything: helper files to the AI workspace, '
                . 'byte-identical copies, document identity from file names, native files / sheets attached as parts, older revisions merged as earlier '
                . 'versions, official folders. Returns summary counts, the first 200 items and plan_id; pass plan_id + offset to page an existing plan.',
                ['project_id' => $pid, 'plan_id' => $plan, 'offset' => $s('integer', 'With plan_id: skip this many items')], ['project_id'], false, 'preview'),
            'reorganize_apply' => $def('Project manager, a person only: apply a reorganize plan (all items, or only item_ids / actions). Each item is '
                . 'checked again against current data; changed items are skipped and reported. Files are never hard-deleted.',
                ['project_id' => $pid, 'plan_id' => $plan, 'item_ids' => $s('array', 'Only these items', ['items' => ['type' => 'string']]),
                 'actions' => $s('array', 'Only these actions', ['items' => ['type' => 'string', 'enum' => self::ACTIONS]])], ['project_id', 'plan_id'], false, 'apply'),
            'reorganize_undo' => $def('Project manager, a person only: undo what can be undone of an applied plan (moves, part links, identity, '
                . 'duplicate removals); revision merges are reported as not undoable.',
                ['project_id' => $pid, 'plan_id' => $plan], ['project_id', 'plan_id'], false, 'undo'),
        ];
    }
}
