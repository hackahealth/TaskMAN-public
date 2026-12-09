<?php

declare(strict_types=1);

namespace TaskMan;

final class FileBrowser
{
    public const VIEWS = ['auto','flat','mdl','category','path','daily','monthly','yearly'];
    public static function settings(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $a->requireLevel($pid, 'manager');
        $view = (string)($in['view'] ?? 'auto');
        $basis = $in['date_basis'] ?? 'uploaded';
        $tz = $in['timezone'] ?? 'UTC';
        if (!in_array($view, self::VIEWS, true) || !in_array($basis, ['uploaded','document'], true) || !in_array($tz, \DateTimeZone::listIdentifiers(), true) && $tz !== 'UTC') {
            throw new HttpError(400, 'invalid folder settings');
        }
        Sync::serverUpdate('projects', $pid, ['file_view_confirmed' => 1,'file_view' => $view,'date_basis' => $basis,'timezone' => $tz]);
        History::log($a, $pid, null, 'file_view_changed', "$view / $basis / $tz");
        return ['ok' => true];
    }
    public const CATEGORY_LABELS = [
        'document' => ['سند', 'Document'], 'drawing' => ['نقشه', 'Drawing'], 'letter' => ['نامه', 'Letter'],
        'minutes' => ['صورتجلسه', 'Minutes'], 'report' => ['گزارش', 'Report'], 'calculation' => ['محاسبات', 'Calculation'],
        'datasheet' => ['دیتاشیت', 'Data sheet'], 'contract' => ['قرارداد', 'Contract'], 'invoice' => ['فاکتور', 'Invoice'],
        'photo' => ['عکس', 'Photo'], 'other' => ['سایر', 'Other'],
    ];

    /** Discipline key (civil, electrical …) from what a person or an AI typed: key, English/Persian name or code letter. */
    public static function disciplineKey(?string $d, array $rules): ?string
    {
        $t = trim((string)$d);
        if ($t === '') return null;
        $low = mb_strtolower($t);
        if (isset(DocRules::DISCIPLINES[$low])) return $low;
        foreach (DocRules::DISCIPLINES as $key => [$letter, $fa, $en]) {
            if ($low === mb_strtolower($en) || $t === $fa || strtoupper($t) === (string)($rules['disciplines'][$key] ?? $letter)) return $key;
        }
        return null;
    }

    public static function disciplineLabel(?string $d, array $rules): ?string
    {
        $key = self::disciplineKey($d, $rules);
        if ($key !== null) return DocRules::label($rules, 'discipline', $key);
        $t = trim((string)$d);
        return $t === '' ? null : $t;
    }

    public static function typeKey(array $rules, ?string $code): ?string
    {
        return $code ? DocRules::parseName($rules, $code)['type'] : null;
    }

    public static function categoryLabel(string $category, string $lang): string
    {
        return self::CATEGORY_LABELS[$category][$lang === 'en' ? 1 : 0] ?? $category;
    }

    /** Hidden from document views: AI workspace and files a person marked as working drafts. */
    public static function isWorkspace(array $f, array $rules): bool
    {
        return DocRules::inWorkspace($rules, (string)$f['path']) || ($f['workspace_role'] ?? 'official') === 'working_draft';
    }

    public static function browse(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        $p = Projects::get($a, $pid);
        $view = $in['view'] ?? $p['file_view'];
        if (!in_array($view, self::VIEWS, true)) {
            throw new HttpError(400, 'invalid view');
        }
        $rules = DocRules::forProject($a->userId, $pid);
        $labels = DocRules::labels((string)$rules['lang']);
        $q = Db::pdo()->prepare('SELECT f.*, ' . Documents::UNCATEGORIZED_SQL . ' AS uncategorized
                                   FROM files f WHERE f.user_id=? AND f.project_id=? AND f.deleted=0 ORDER BY f.path');
        $q->execute([$a->userId,$pid]);
        $rows = $q->fetchAll();
        $metadata = FileMetadata::project($a->userId, $pid);
        $sort = (string)($in['sort'] ?? 'name');
        if (!in_array($sort, ['recent','name','code','size'], true)) throw new HttpError(422, 'invalid sort');
        $byId = [];
        foreach ($rows as &$r) {
            $r = FileMetadata::decorate($r, $metadata);
            $r['uncategorized'] = (bool)$r['uncategorized'];
            $r['planned_only'] = (int)$r['version_no'] === 0; // MDL row without a file: nothing to download
            $r['in_workspace'] = self::isWorkspace($r, $rules);
            $byId[$r['id']] = true;
        }
        unset($r);
        // Parts (native files, sheets) belong to their primary document row; an orphan part (primary gone) stays visible.
        $partsOf = [];
        foreach ($rows as $r) {
            if (!empty($r['doc_parent_id']) && isset($byId[$r['doc_parent_id']])) {
                $partsOf[$r['doc_parent_id']][] = ['id' => $r['id'], 'path' => $r['path'], 'ext' => strtolower(pathinfo($r['path'], PATHINFO_EXTENSION)),
                    'part_kind' => $r['part_kind'], 'sheet_no' => $r['sheet_no'] === null ? null : (int)$r['sheet_no'], 'version_no' => (int)$r['version_no']];
            }
        }
        $rows = array_values(array_filter($rows, fn ($r) => empty($r['doc_parent_id']) || !isset($byId[$r['doc_parent_id']])));
        foreach ($rows as &$r) {
            $parts = $partsOf[$r['id']] ?? [];
            usort($parts, fn ($x, $y) => [$x['part_kind'] !== 'native', (int)$x['sheet_no'], $x['path']] <=> [$y['part_kind'] !== 'native', (int)$y['sheet_no'], $y['path']]);
            $r['parts'] = $parts;
            $ext = strtolower(pathinfo($r['path'], PATHINFO_EXTENSION));
            $r['formats'] = array_values(array_unique(array_filter([$r['planned_only'] ? '' : $ext, ...array_column($parts, 'ext')], 'strlen')));
            $sheets = array_unique(array_filter(array_column($parts, 'sheet_no'), fn ($n) => $n !== null));
            $r['sheets'] = max($r['planned_only'] && !$parts ? 0 : 1, count($sheets));
        }
        unset($r);
        $wantWorkspace = !empty($in['workspace']) || ($in['workspace_role'] ?? '') === 'working_draft';
        $official = array_values(array_filter($rows, fn ($f) => !$f['in_workspace']));
        if ($view === 'auto') {
            $view = array_filter($official, fn ($f) => !empty($f['doc_code']) && $f['category'] !== 'letter') ? 'mdl' : 'category';
        }
        if (!empty($in['workspace']) && $view !== 'flat') $view = 'path';
        $at = array_map('strval', (array)($in['folder'] ?? []));
        $folders = [];
        $files = [];
        $rawTerm = (string)($in['q'] ?? '');
        $term = mb_strtolower(Search::normalize(mb_substr($rawTerm,0,200)));
        $allTerms = array_values(array_filter(preg_split('/\s+/u',$term) ?: [], 'strlen'));
        $terms = array_slice($allTerms,0,6);
        $content = [];
        $searchHasMore = false;
        if ($terms) {
            foreach (TextIndex::search($a,$terms,$pid,500,$searchHasMore) as $hit) $content[$hit['id']]=$hit;
        }
        foreach ($rows as $f) {
            if ($f['in_workspace'] !== $wantWorkspace) continue;
            if (isset($in['pinned']) && $f['pinned'] !== (bool)$in['pinned']) continue;
            if (!empty($in['workspace_role']) && $f['workspace_role'] !== $in['workspace_role']) continue;
            if (!empty($in['ext']) && !in_array(strtolower(ltrim((string)$in['ext'], '.')), $f['formats'] ?: [strtolower(pathinfo($f['path'], PATHINFO_EXTENSION))], true)) continue;
            if (!empty($in['category']) && ($in['category'] === 'uncategorized' ? !$f['uncategorized'] : $f['category'] !== $in['category'])) {
                continue;
            }
            if (($in['filter'] ?? '') === 'letters_open' && ($f['category'] !== 'letter' || $f['letter_state'] !== 'open')) {
                continue;
            }
            if (($in['filter'] ?? '') === 'letters_in' && $f['direction'] !== 'in') {
                continue;
            }
            if (($in['filter'] ?? '') === 'letters_out' && $f['direction'] !== 'out') {
                continue;
            }
            if ($terms) {
                $metadataText = mb_strtolower(Search::normalize($f['path'].' '.implode(' ', array_column($f['parts'], 'path')).' '.$f['doc_title'].' '.$f['doc_code'].' '.($f['client_doc_code']??'').' '.$f['party']));
                $metadataMatch = !array_filter($terms, fn($t)=>!str_contains($metadataText,$t));
                $hit = $content[$f['id']] ?? null;
                foreach ($f['parts'] as $part) $hit ??= $content[$part['id']] ?? null;
                if (!$metadataMatch && !$hit) continue;
                $f['search_match'] = $metadataMatch ? 'metadata' : 'content';
                $f['search_rank'] = $metadataMatch ? 1 : 0;
                $f['search_source'] = ['file_id'=>$hit['id'] ?? $f['id'],'version'=>(int)$f['version_no'],'revision'=>$f['revision'], 'snippet'=>$hit['snippet']??null];
            }
            $parts = self::parts($f, $p, $view, $rules, $labels);
            if (array_slice($parts, 0, count($at)) !== $at) {
                continue;
            }
            if (count($parts) > count($at)) {
                $name = $parts[count($at)];
                $folders[$name] = ($folders[$name] ?? 0) + 1;
            } else {
                unset($f['user_id'], $f['in_workspace']);
                $files[] = $f;
            }
        }
        uksort($folders, 'strnatcasecmp');
        $out = [];
        foreach ($folders as $name => $count) {
            $out[] = ['name' => (string)$name,'count' => $count,'folder' => [...$at,(string)$name]];
        }
        $offset = max(0, (int)($in['offset'] ?? 0));
        $limit = max(1, min(500, (int)($in['limit'] ?? 100)));
        $n = count($files);
        usort($files, static function ($a, $b) use ($sort) {
            $rank = ($b['search_rank']??0) <=> ($a['search_rank']??0);
            if ($rank) return $rank;
            $order = match ($sort) {
                'recent' => (int)$b['updated_at'] <=> (int)$a['updated_at'],
                'size' => (int)$b['size'] <=> (int)$a['size'],
                'code' => strnatcasecmp((string)$a['doc_code'], (string)$b['doc_code']),
                default => strnatcasecmp($a['path'], $b['path']),
            };
            return $order ?: strcmp($a['id'], $b['id']);
        });
        $planned = count(array_filter($rows, fn ($f) => $f['planned_only']));
        // 2.1: real_files = official files (not planned rows, not document parts, not the AI workspace), as in files_overview and context
        $realFiles = count(array_filter($rows, fn ($f) => !$f['planned_only'] && empty($f['doc_parent_id']) && !DocRules::inWorkspace($rules ?? DocRules::forProject($a->userId, $pid), (string)$f['path'])));
        $res = ['search_has_more'=>$searchHasMore, 'search_limit'=>500, 'query_truncated'=>mb_strlen($rawTerm)>200 || count($allTerms)>6, 'sort' => $sort, 'real_files' => $realFiles,'planned_rows' => $planned,'folders' => $out,'documents' => array_slice($files, $offset, $limit),'folder' => $at,'view' => $view,'configured_view' => $p['file_view'],'date_basis' => $p['date_basis'],'timezone' => $p['timezone'],'total_files' => $n,'has_more' => $offset + $limit < $n,'next_offset' => $offset + $limit < $n ? $offset + $limit : null,
            'lang' => $rules['lang'], 'workspace' => $wantWorkspace];
        if (!$at) {
            $recent = array_values(array_filter($official, fn ($f) => !$f['planned_only']));
            usort($recent, fn ($x, $y) => [(int)$y['updated_at'], $x['id']] <=> [(int)$x['updated_at'], $y['id']]);
            $res['recent'] = array_map(fn ($f) => Util::withTime(['id' => $f['id'], 'path' => $f['path'], 'doc_code' => $f['doc_code'], 'doc_title' => $f['doc_title'],
                'revision' => $f['revision'], 'version_no' => (int)$f['version_no'], 'category' => $f['category'], 'formats' => $f['formats'],
                'updated_at' => (int)$f['updated_at']]), array_slice($recent, 0, 10));
            $oc = Db::pdo()->prepare("SELECT COUNT(*) FROM file_comments c JOIN files f ON f.id = c.file_id
                                       WHERE c.user_id = ? AND f.project_id = ? AND f.deleted = 0 AND c.deleted = 0 AND c.status = 'open'");
            $oc->execute([$a->userId, $pid]);
            $res['attention'] = [
                'uncategorized' => count(array_filter($official, fn ($f) => $f['uncategorized'] && !$f['planned_only'])),
                'open_comments' => (int)$oc->fetchColumn(),
                'no_discipline' => count(array_filter($official, fn ($f) => !empty($f['doc_code']) && $f['category'] !== 'letter' && trim((string)$f['discipline']) === '')),
                'workspace' => count($rows) - count($official),
            ];
        }
        return $res;
    }

    /** Virtual folder of a file in a view; every name comes from DocRules::labels in the project's one language. */
    private static function parts(array $f, array $p, string $view, array $rules, array $labels): array
    {
        if ($view === 'flat') return [];
        $L = $labels['folders'];
        $lang = (string)$rules['lang'];
        if ($view === 'path') {
            return array_values(array_filter(explode('/', dirname($f['path'])), fn ($x) => $x !== '.' && $x !== ''));
        }
        $top = $f['category'] === 'letter' ? $L['letters'] : (!empty($f['uncategorized']) ? $L['uncategorized'] : $L['documents']);
        if (in_array($view, ['daily','monthly','yearly'], true)) {
            $stamp = $p['date_basis'] === 'document' ? $f['doc_date'] : $f['created_at'];
            if (!$stamp) {
                return [$top,$L['no_date']];
            }
            $d = (new \DateTimeImmutable('@'.intdiv((int)$stamp, 1000)))->setTimezone(new \DateTimeZone($p['timezone']));
            return [$top,$d->format('Y'),...($view !== 'yearly' ? [$d->format('m')] : []),...($view === 'daily' ? [$d->format('d')] : [])];
        }
        if ($f['category'] === 'letter') {
            return [$top, match($f['direction']) {
                'in' => $L['in'],'out' => $L['out'],default => $L['unknown']
            }];
        }
        if (!empty($f['uncategorized']) && empty($f['doc_code'])) {
            return [$top, $L['unknown']];
        }
        if ($view === 'mdl') {
            if (!empty($f['doc_code'])) {
                $type = self::typeKey($rules, $f['doc_code']);
                return [$L['documents'], self::disciplineLabel($f['discipline'], $rules) ?? $L['no_discipline'],
                    $type ? DocRules::label($rules, 'type', $type) : $L['no_type']];
            }
            return [$L['documents'], $L['uncoded'], self::categoryLabel((string)$f['category'], $lang)];
        }
        return [$L['documents'], self::categoryLabel((string)$f['category'], $lang)];
    }
}
