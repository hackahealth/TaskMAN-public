<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 3.0 stage 2: a whole document list (MDL / MDR of the client, in any Excel or CSV layout) becomes planned documents of
 * the project, and priced items when a contract is given. Without apply it only shows what would happen.
 */
final class DocList
{
    private const MAX = 1000;
    /** Field => header pattern, tried in this order; each column is used once. */
    private const FIELDS = [
        'client_doc_code' => '/(client|employer|owner).*(no|num|code)|(شماره|کد).*(کارفرما|مشتری)/ui',
        'planned_at' => '/date|plan|تاریخ|برنامه/ui',
        'title' => '/title|description|عنوان|شرح/ui',
        'type' => '/type|نوع/ui',
        'discipline' => '/disc|دیسیپلین|رشته/ui',
        'cbs_code' => '/\b(cbs|wbs)\b/ui',
        'unit_rate' => '/rate|price|(^|\s)فی(\s|$)|قیمت|نرخ/ui',
        'est_hours' => '/hour|man.?h|ساعت/ui',
        'weight' => '/weight|وزن/ui',
        'qty' => '/qty|quantity|sheets|تعداد|برگ/ui',
        'role' => '/role|تخصص|سمت/ui',
        'doc_code' => '/code|doc.*(no|num)|(شماره|کد)/ui',
    ];
    private const ITEM = ['cbs_code', 'unit_rate', 'est_hours', 'weight', 'qty', 'role'];

    // ------------------------------------------------------------------ reading a sheet

    /** @return array<string, list<list<string>>> sheet name => rows with every cell in its own column */
    private static function sheets(string $abs, string $path): array
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, ['csv', 'tsv', 'txt'], true)) {
            $s = (string)file_get_contents($abs, false, null, 0, 8 << 20);
            $s = mb_check_encoding($s, 'UTF-8') ? preg_replace('/^\xEF\xBB\xBF/', '', $s) : mb_convert_encoding($s, 'UTF-8', 'Windows-1256');
            $first = strtok((string)$s, "\n") ?: '';
            $sep = ',';
            foreach ([';', "\t"] as $x) {
                $sep = substr_count($first, $x) > substr_count($first, $sep) ? $x : $sep;
            }
            $h = fopen('php://temp', 'r+');
            fwrite($h, (string)$s);
            rewind($h);
            $rows = [];
            while (count($rows) < 5000 && ($r = fgetcsv($h, null, $sep, '"', '')) !== false) {
                $rows[] = array_map(fn ($v) => trim((string)$v), $r);
            }
            return ['CSV' => $rows];
        }
        $z = class_exists(\ZipArchive::class) ? new \ZipArchive() : null;
        if (!in_array($ext, ['xlsx', 'xlsm'], true) || !$z || $z->open($abs) !== true) {
            throw new HttpError(422, 'the list must be an xlsx or csv file');
        }
        $part = function (string $n) use ($z): string {
            $st = $z->statName($n);
            if ($st && $st['size'] > 64 << 20) {
                throw new HttpError(422, 'the workbook is too large');
            }
            return $st ? (string)$z->getFromName($n) : '';
        };
        $plain = fn (string $x) => trim(html_entity_decode(strip_tags((string)preg_replace('#<rPh.*?</rPh>#s', '', $x)), ENT_QUOTES | ENT_XML1, 'UTF-8'));
        preg_match_all('#<si>(.*?)</si>|<si/>#s', $part('xl/sharedStrings.xml'), $m);
        $shared = array_map($plain, $m[1]);
        preg_match_all('#<Relationship\b[^>]*>#', $part('xl/_rels/workbook.xml.rels'), $m);
        $target = [];
        foreach ($m[0] as $r) {
            if (preg_match('/\bId="([^"]+)"/', $r, $i) && preg_match('/\bTarget="([^"]+)"/', $r, $t)) {
                $target[$i[1]] = str_starts_with($t[1], '/') ? ltrim($t[1], '/') : 'xl/' . $t[1];
            }
        }
        $out = [];
        preg_match_all('#<sheet\b[^>]*>#', $part('xl/workbook.xml'), $m);
        foreach ($m[0] as $sh) {
            if (!preg_match('/\bname="([^"]*)"/', $sh, $n) || !preg_match('/\br:id="([^"]+)"/', $sh, $i)) {
                continue;
            }
            $rows = [];
            preg_match_all('#<row\b[^>]*?(?:/>|>(.*?)</row>)#s', $part($target[$i[1]] ?? ''), $rm);
            foreach (array_slice($rm[1], 0, 5000) as $x) {
                $row = [];
                preg_match_all('#<c\b([^>]*?)(?:/>|>(.*?)</c>)#s', $x, $cs, PREG_SET_ORDER);
                foreach ($cs as $c) {
                    $col = count($row);
                    if (preg_match('/\br="([A-Z]{1,3})\d+"/', $c[1], $ref)) {
                        $col = 0;
                        foreach (str_split($ref[1]) as $ch) {
                            $col = $col * 26 + ord($ch) - 64;
                        }
                        $col--;
                    }
                    if ($col > 200) {
                        break;
                    }
                    $row = array_pad($row, $col + 1, '');
                    $v = preg_match('#<v[^>]*>(.*?)</v>#s', $c[2] ?? '', $vm) ? $plain($vm[1]) : $plain((string)preg_replace('#<f\b.*?</f>#s', '', $c[2] ?? ''));
                    $row[$col] = str_contains($c[1], 't="s"') ? ($shared[(int)$v] ?? '') : $v;
                }
                $rows[] = $row;
            }
            $out[html_entity_decode($n[1], ENT_QUOTES | ENT_XML1, 'UTF-8')] = $rows;
        }
        $z->close();
        return $out;
    }

    /** Field => column index of a header row. */
    private static function detect(array $header): array
    {
        $map = [];
        foreach (self::FIELDS as $k => $re) {
            foreach ($header as $j => $h) {
                if ($h !== '' && !in_array($j, $map, true) && preg_match($re, $h)) {
                    $map[$k] = $j;
                    break;
                }
            }
        }
        return $map;
    }

    /** Rows of the chosen sheet as field => text. */
    private static function table(Actor $a, array $f, array $in): array
    {
        $sheets = self::sheets(Blobs::path($a->userId, FileStore::versionRow($f, null)), $f['path']);
        if (!$sheets) {
            throw new HttpError(422, 'the workbook has no sheet');
        }
        $name = (string)($in['sheet'] ?? '');
        if ($name !== '' && !isset($sheets[$name])) {
            throw new HttpError(422, 'sheet must be one of: ' . implode(', ', array_keys($sheets)));
        }
        $best = null;
        foreach ($name !== '' ? [$name => $sheets[$name]] : $sheets as $n => $rows) {
            $from = isset($in['header_row']) ? (int)$in['header_row'] - 1 : 0;
            foreach (array_slice($rows, $from, isset($in['header_row']) ? 1 : 15, true) as $i => $r) {
                $map = self::detect($r);
                if ($best === null || count($map) > count($best[2])) {
                    $best = [$n, $i, $map];
                }
            }
        }
        [$name, $head, $map] = $best ?? [array_key_first($sheets), 0, []];
        $header = $sheets[$name][$head] ?? [];
        foreach ((array)($in['columns'] ?? []) as $k => $col) {
            if (!isset(self::FIELDS[$k])) {
                throw new HttpError(422, 'columns may name: ' . implode(', ', array_keys(self::FIELDS)));
            }
            $j = is_int($col) ? $col - 1 : array_search(trim((string)$col), $header, true);
            if ($col === null || $col === '') {
                unset($map[$k]);
            } elseif ($j === false || $j < 0) {
                throw new HttpError(422, "column of $k was not found in the header row");
            } else {
                $map[$k] = $j;
            }
        }
        if (!isset($map['title']) && !isset($map['doc_code'])) {
            throw new HttpError(422, 'no title or code column was found; give header_row and columns');
        }
        $out = [];
        foreach (array_slice($sheets[$name], $head + 1, null, true) as $i => $r) {
            $x = array_filter(array_map(fn ($j) => trim((string)($r[$j] ?? '')), $map), fn ($v) => $v !== '');
            if (isset($x['title']) || isset($x['doc_code'])) {
                $out[$i + 1] = $x;
            }
        }
        return ['source' => ['sheets' => array_keys($sheets), 'sheet' => $name, 'header_row' => $head + 1, 'header' => $header,
            'columns' => array_map(fn ($j) => $j + 1, $map)], 'rows' => $out];
    }

    // ------------------------------------------------------------------ values

    /** Key of a discipline / type from its key, letters (ours or the client's) or Persian / English name. */
    private static function key(string $v, array $letters, array $client, array $names): ?string
    {
        $u = mb_strtoupper(trim($v));
        foreach ($letters as $k => $l) {
            $all = array_map('mb_strtoupper', [$k, $l, $client[$k] ?? $l, ...array_slice($names[$k] ?? [], 1)]);
            if (in_array($u, $all, true)) {
                return $k;
            }
        }
        return null;
    }

    private static function date(string $v): int
    {
        $v = strtr($v, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '-' => '/', '.' => '/']);
        if (preg_match('#^(1[34]\d\d)/(\d{1,2})/(\d{1,2})$#D', $v, $m)) {
            if ((int)$m[2] < 1 || (int)$m[2] > 12 || (int)$m[3] < 1 || (int)$m[3] > Jalali::monthLength((int)$m[1], (int)$m[2])) {
                throw new HttpError(422, 'invalid date');
            }
            return Jalali::ms(Jalali::make((int)$m[1], (int)$m[2], (int)$m[3]));
        }
        if (preg_match('/^\d{5}(\/\d+)?$/D', $v)) { // serial day of Excel
            $v = gmdate('Y/m/d', ((int)$v - 25569) * 86400);
        }
        if (!preg_match('#^(20\d\d)/(\d{1,2})/(\d{1,2})#', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new HttpError(422, 'invalid date');
        }
        return Jalali::ms(new \DateTimeImmutable("$m[1]-$m[2]-$m[3]", Jalali::tz()));
    }

    private static function number(string $v): string
    {
        $v = strtr($v, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٫' => '.', ',' => '', '٬' => '', '،' => '', ' ' => '', '%' => '', '٪' => '']);
        Money::parse($v, 3, 'number');
        return $v;
    }

    // ------------------------------------------------------------------ import

    public static function import(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $p = Projects::get($a, Util::id($in, 'project_id'));
        $a->requireLevel($p['id'], 'editor');
        return Atomic::run($a->userId, function () use ($a, $in, $p) {
            $contract = null;
            if (!empty($in['contract_id'])) {
                $contract = Contracts::find($a, Util::id($in, 'contract_id'), true);
                if ($contract['project_id'] !== $p['id']) {
                    throw new HttpError(422, 'the contract belongs to another project');
                }
            }
            if (isset($in['rows'])) {
                $t = ['source' => null, 'rows' => []];
                foreach (array_values((array)$in['rows']) as $i => $r) {
                    $t['rows'][$i + 1] = array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string)$v) : '', array_intersect_key((array)$r, self::FIELDS)), fn ($v) => $v !== '');
                }
            } else {
                $f = FileStore::resolve($a, ['file_id' => Util::id($in, 'file_id')]);
                if ($f['project_id'] !== $p['id']) {
                    throw new HttpError(422, 'the list belongs to another project');
                }
                $t = self::table($a, $f, $in);
            }
            if (count($t['rows']) > self::MAX) {
                throw new HttpError(422, 'at most ' . self::MAX . ' rows in one import');
            }
            $rules = DocRules::forProject($a->userId, $p['id']);
            $client = DocNumbers::scheme($a->userId, $p['id']);
            $numbers = new DocNumbers($a, $p);
            $cfg = $contract ? ContractPricing::config($contract) : null;
            $seen = [];
            $priced = [];
            if ($contract) {
                $q = Db::pdo()->prepare('SELECT file_id,id FROM contract_items WHERE contract_id=? AND file_id IS NOT NULL');
                $q->execute([$contract['id']]);
                $priced = array_column($q->fetchAll(), 'id', 'file_id');
            }
            $out = [];
            foreach ($t['rows'] as $line => $r) {
                $row = ['line' => $line, 'action' => 'new'] + $r;
                try {
                    foreach (['discipline' => [$rules['disciplines'], $client['disciplines'], DocRules::DISCIPLINES], 'type' => [$rules['types'], $client['types'], DocRules::TYPES]] as $k => $maps) {
                        if (isset($r[$k]) && ($row[$k] = self::key($r[$k], ...$maps)) === null) {
                            throw new HttpError(422, "unknown $k: {$r[$k]}");
                        }
                    }
                    if (isset($r['planned_at'])) {
                        $row['planned_at'] = self::date($r['planned_at']);
                    }
                    foreach (['unit_rate', 'est_hours', 'weight', 'qty'] as $k) {
                        if (isset($r[$k])) {
                            $row[$k] = self::number($r[$k]);
                        }
                    }
                    if ($cfg && isset($r['cbs_code'])) {
                        $row['cbs_code'] = strtoupper($r['cbs_code']);
                        if (!in_array($row['cbs_code'], array_column($cfg['cbs'], 'code'), true)) {
                            throw new HttpError(422, "cbs code {$row['cbs_code']} is not defined in the contract");
                        }
                    }
                    if ($cfg && isset($r['role']) && !in_array($r['role'], array_column($cfg['roles'], 'role'), true)) {
                        throw new HttpError(422, "role {$r['role']} has no rate in the contract");
                    }
                    $file = null;
                    foreach (['doc_code', 'client_doc_code'] as $k) {
                        if (isset($r[$k])) {
                            $row[$k] = Documents::code($r[$k]);
                            $file ??= Documents::byCode($a, $p['id'], $k, $row[$k]);
                        }
                    }
                    if ($file) {
                        $row = ['line' => $line, 'action' => 'update', 'file_id' => $file['id'], 'doc_code' => $file['doc_code']] + $row;
                    } elseif (!isset($row['title'])) {
                        throw new HttpError(422, 'a new document needs a title');
                    } elseif (!isset($row['doc_code'])) {
                        $row['doc_code'] = $numbers->next($row['discipline'] ?? null, $row['type'] ?? null);
                        $row['generated_code'] = true;
                    }
                    $row['discipline'] ??= DocRules::parseName($rules, (string)$row['doc_code'])['discipline'];
                    if (isset($seen[$row['doc_code']])) {
                        throw new HttpError(422, 'the code is repeated on line ' . $seen[$row['doc_code']]);
                    }
                    $seen[$row['doc_code']] = $line;
                } catch (HttpError $e) {
                    $row = ['line' => $line, 'action' => 'error', 'error' => $e->getMessage()] + $r;
                }
                $out[] = $row;
            }
            $count = array_count_values(array_column($out, 'action')) + ['new' => 0, 'update' => 0, 'error' => 0];
            $res = ['project_id' => $p['id'], 'applied' => false, 'counts' => $count, 'source' => $t['source'], 'rows' => $out];
            if (empty($in['apply'])) {
                return $res;
            }
            if ($count['error'] > 0) {
                throw new HttpError(422, 'nothing was imported: line ' . implode(', ', array_slice(array_column(array_filter($out, fn ($r) => $r['action'] === 'error'), 'line'), 0, 20)) . ' has errors');
            }
            $items = [];
            foreach ($res['rows'] as &$r) {
                $doc = array_filter(['doc_title' => $r['title'] ?? null, 'client_doc_code' => $r['client_doc_code'] ?? null, 'discipline' => $r['discipline'] ?? null,
                    'planned_at' => $r['planned_at'] ?? null], fn ($v) => $v !== null);
                if ($r['action'] === 'new') {
                    $r['file_id'] = Documents::plan($a, $doc + ['project_id' => $p['id'], 'doc_code' => $r['doc_code'],
                        'category' => DocIdentity::TYPE_CATEGORY[$r['type'] ?? DocRules::parseName($rules, $r['doc_code'])['type'] ?? ''] ?? 'document'])['file_id'];
                } elseif ($doc) {
                    Documents::setInfo($a, $doc + ['file_id' => $r['file_id']]);
                }
                if ($contract) {
                    $items[] = array_intersect_key($r, array_flip(self::ITEM)) + (isset($priced[$r['file_id']]) ? ['id' => $priced[$r['file_id']]] : ['file_id' => $r['file_id']])
                        + (isset($r['title']) ? ['title' => $r['title']] : []) + (isset($r['planned_at']) ? ['due_at' => $r['planned_at']] : []);
                }
            }
            unset($r);
            if ($items) {
                $res['contract'] = array_intersect_key(ContractPricing::saveItems($a, ['contract_id' => $contract['id'], 'base_version' => $in['base_version'] ?? null, 'items' => $items]),
                    ['version' => 1, 'totals' => 1, 'warnings' => 1]);
            }
            return ['applied' => true] + $res;
        });
    }

    public static function tools(): array
    {
        $s = fn (string $type, string $d, array $x = []) => ['type' => $type, 'description' => $d] + $x;
        return ['import_document_list' => [
            'description' => 'Import a document list (xlsx / csv file of the project in any layout, or rows) as planned MDL documents. An existing internal or client code updates that document; '
                . 'a row without a code gets the next number of the project. With contract_id the rows also become priced items. Without apply it only returns the preview.',
            'input' => ['type' => 'object', 'properties' => [
                'project_id' => $s('string', 'Project UUID'), 'file_id' => $s('string', 'The uploaded list'), 'sheet' => $s('string', 'Sheet name (default: detected)'),
                'header_row' => $s('integer', 'Row of the column titles (default: detected)'),
                'columns' => $s('object', 'Field => column number (from 1) or title, when detection is wrong. Fields: ' . implode(', ', array_keys(self::FIELDS))),
                'rows' => $s('array', 'Rows instead of a file, with the same fields', ['items' => ['type' => 'object']]),
                'contract_id' => $s('string', 'Also price the rows in this contract'), 'base_version' => $s('integer', 'Contract version read before the change'),
                'apply' => $s('boolean', 'Write; nothing is written while a row has an error')], 'required' => ['project_id'], 'additionalProperties' => false],
            'read' => false, 'run' => fn (Actor $a, array $i) => self::import($a, $i)]];
    }
}
