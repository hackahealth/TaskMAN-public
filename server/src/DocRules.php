<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 2.1: per-project document rules — the single place that decides document identity (code, discipline, type,
 * revision, sheet), the server-chosen path of an official document, the AI workspace and folder-name language.
 * Every AI gets the same rules (get_doc_rules / project context) and the server applies them, so the layout no
 * longer depends on which model uploaded a file.
 */
final class DocRules
{
    public const DISCIPLINES = [
        'civil' => ['C', 'عمران', 'Civil'],
        'structural' => ['S', 'سازه', 'Structural'],
        'architectural' => ['A', 'معماری', 'Architectural'],
        'electrical' => ['E', 'برق', 'Electrical'],
        'mechanical' => ['M', 'مکانیک', 'Mechanical'],
        'instrumentation' => ['H', 'ابزار دقیق', 'Instrumentation'],
        'communication' => ['N', 'مخابرات و شبکه', 'Communication'],
        'process' => ['P', 'فرایند', 'Process'],
        'geotechnical' => ['G', 'ژئوتکنیک', 'Geotechnical'],
        'general' => ['X', 'عمومی', 'General'],
    ];
    public const TYPES = [
        'drawing' => ['DR', 'نقشه', 'Drawing'],
        'calculation' => ['CA', 'محاسبات', 'Calculation'],
        'datasheet' => ['DS', 'دیتاشیت', 'Data sheet'],
        'specification' => ['SP', 'مشخصات فنی', 'Specification'],
        'list' => ['LI', 'فهرست', 'List'],
        'report' => ['RP', 'گزارش', 'Report'],
        'typical' => ['TC', 'جزئیات تیپ', 'Typical detail'],
        'mto' => ['MT', 'برآورد مصالح', 'MTO'],
        'procedure' => ['PR', 'روش اجرایی', 'Procedure'],
        'letter' => ['LT', 'نامه', 'Letter'],
    ];
    /** Formats that carry the document itself; any other format with the same code is a part (native file / sheet). */
    public const PRIMARY_EXT = ['pdf'];
    /** Helper material an AI uses to produce documents; it lives in the workspace, never among official documents. */
    public const HELPER_EXT = ['py', 'js', 'ts', 'sh', 'ps1', 'bat', 'log', 'tmp', 'pyc', 'ipynb'];
    public const HELPER_DIRS = ['_generators', '_tmp', '_workspace', '__pycache__', 'node_modules', '.notes'];

    public static function defaults(): array
    {
        return [
            'path_template' => '02.Design/{discipline}/{code} - {title}',
            'letters_path' => '03.Letters/{direction}',
            'inputs_path' => '01.Inputs',
            'management_path' => '00.Project_Management',
            'workspace' => '_workspace',
            'lang' => 'fa',
            'enforce_paths' => true,
            // project-number-...-<discipline letter>-<type letters>-<number>, e.g. 1008-137-22-E-DR-006
            'code_regex' => '(?<code>[A-Z0-9]{2,}(?:-[A-Z0-9]{1,6}){1,4}-(?<disc>[A-Z])-(?<type>[A-Z]{2})-(?<num>\d{2,4}))',
            // tokens of DocNumbers; the result has to match code_regex
            'code_pattern' => '{PRJ}-{JYY}-{DISC}-{TYP}-{SEQ}',
            'disciplines' => array_map(fn ($d) => $d[0], self::DISCIPLINES),
            'types' => array_map(fn ($t) => $t[0], self::TYPES),
        ];
    }

    public static function forProject(int $uid, string $pid): array
    {
        $saved = Settings::get($uid, 'docrules:' . $pid);
        $r = self::defaults();
        if (is_array($saved)) {
            foreach ($saved as $k => $v) {
                if (array_key_exists($k, $r)) $r[$k] = $v;
            }
        }
        return $r;
    }

    public static function get(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $r = self::forProject($a->userId, $pid);
        return ['project_id' => $pid, 'rules' => $r, 'labels' => self::labels($r['lang']),
            'saved' => is_array(Settings::get($a->userId, 'docrules:' . $pid)),
            'how' => 'Official documents get their path from path_template; a file whose name holds an existing document code becomes a new version (same revision text) or a part (other format / sheet) of that document. Helper files (scripts, logs, generator data) go to the workspace folder. Never invent your own folder layout.'];
    }

    public static function save(Actor $a, array $in): array
    {
        $a->require('write');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $a->requireLevel($pid, 'manager');
        $cur = self::forProject($a->userId, $pid);
        foreach (['path_template' => 255, 'letters_path' => 255, 'inputs_path' => 255, 'management_path' => 255, 'workspace' => 64, 'code_regex' => 500] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $v = trim((string)$in[$k]);
                if ($v === '' || mb_strlen($v) > $max) throw new HttpError(422, "invalid $k");
                $cur[$k] = $k === 'code_regex' ? $v : trim(FileStore::cleanPath($v), '/');
            }
        }
        if (array_key_exists('lang', $in)) {
            if (!in_array($in['lang'], ['fa', 'en'], true)) throw new HttpError(422, 'lang must be fa or en');
            $cur['lang'] = $in['lang'];
        }
        if (array_key_exists('code_pattern', $in)) $cur['code_pattern'] = DocNumbers::checkPattern((string)$in['code_pattern']);
        if (array_key_exists('enforce_paths', $in)) $cur['enforce_paths'] = (bool)$in['enforce_paths'];
        foreach (['disciplines' => self::DISCIPLINES, 'types' => self::TYPES] as $k => $known) {
            if (isset($in[$k])) {
                if (!is_array($in[$k])) throw new HttpError(422, "$k must be an object key => letters");
                foreach ($in[$k] as $key => $letters) {
                    if (!preg_match('/^[a-z_]{2,32}$/', (string)$key) || !preg_match('/^[A-Z0-9]{1,4}$/', (string)$letters)) {
                        throw new HttpError(422, "invalid $k entry $key");
                    }
                }
                $cur[$k] = $in[$k] + $cur[$k];
            }
        }
        if (@preg_match('/' . str_replace('/', '\/', $cur['code_regex']) . '/u', '') === false) throw new HttpError(422, 'code_regex is not a valid regular expression');
        if (!str_contains($cur['code_regex'], '?<code>')) throw new HttpError(422, 'code_regex needs a named group "code"');
        Settings::set($a->userId, 'docrules:' . $pid, $cur);
        History::log($a, $pid, null, 'doc_rules_changed', $cur['path_template'] . ' / ' . $cur['lang']);
        return ['ok' => true, 'rules' => $cur];
    }

    /** Localized names for folders: every virtual folder name comes from here, in one language. */
    public static function labels(string $lang): array
    {
        $i = $lang === 'en' ? 2 : 1;
        return [
            'disciplines' => array_map(fn ($d) => $d[$i], self::DISCIPLINES),
            'types' => array_map(fn ($t) => $t[$i], self::TYPES),
            'folders' => $lang === 'en'
                ? ['documents' => 'Documents', 'letters' => 'Letters', 'in' => 'Incoming', 'out' => 'Outgoing', 'unknown' => 'Unknown',
                   'no_discipline' => 'No discipline', 'no_type' => 'No type', 'uncoded' => 'Without document code',
                   'workspace' => 'AI workspace', 'uncategorized' => 'Needs category', 'no_date' => 'No date', 'inputs' => 'Inputs']
                : ['documents' => 'اسناد', 'letters' => 'نامه‌ها', 'in' => 'وارده', 'out' => 'صادره', 'unknown' => 'نامشخص',
                   'no_discipline' => 'بدون دیسیپلین', 'no_type' => 'بدون نوع', 'uncoded' => 'بدون کد مدرک',
                   'workspace' => 'فضای کار AI', 'uncategorized' => 'نیازمند دسته‌بندی', 'no_date' => 'بدون تاریخ', 'inputs' => 'ورودی‌ها'],
        ];
    }

    public static function label(array $rules, string $kind, ?string $key): ?string
    {
        if ($key === null || $key === '') return null;
        $l = self::labels($rules['lang']);
        $map = $kind === 'type' ? $l['types'] : $l['disciplines'];
        return $map[$key] ?? $key;
    }

    /**
     * Read identity from a file name: code, discipline, type, revision, sheet and a clean title.
     * "1008-137-22-C-DR-063.B1 - Pole Foundation - Sheet 2 - Rev01.dxf" →
     * code 1008-137-22-C-DR-063, discipline civil, type drawing, revision Rev01 (B1 when no RevNN), sheet 2.
     */
    public static function parseName(array $rules, string $path): array
    {
        $name = basename($path);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $base = $ext === '' ? $name : substr($name, 0, -strlen($ext) - 1);
        $out = ['code' => null, 'discipline' => null, 'type' => null, 'revision' => null, 'issue' => null, 'sheet' => null,
            'title' => null, 'ext' => $ext, 'primary_format' => in_array($ext, self::PRIMARY_EXT, true)];
        $re = '/' . str_replace('/', '\/', (string)$rules['code_regex']) . '/u';
        if (@preg_match($re, $base, $m) && !empty($m['code'])) {
            $out['code'] = $m['code'];
            if (!empty($m['disc'])) $out['discipline'] = array_search($m['disc'], $rules['disciplines'], true) ?: null;
            if (!empty($m['type'])) $out['type'] = array_search($m['type'], $rules['types'], true) ?: null;
            $rest = substr($base, strpos($base, $m['code']) + strlen($m['code']));
            if (preg_match('/^\.([A-Z]\d{1,2})\b/', $rest, $im)) {
                $out['issue'] = $im[1];
                $rest = substr($rest, strlen($im[0]));
            }
        } else {
            $rest = $base;
        }
        if (preg_match('/(?:^|[\s_\-.])Rev\.?\s?(\d{1,3})\b/i', $rest, $rm)) {
            $out['revision'] = 'Rev' . str_pad($rm[1], 2, '0', STR_PAD_LEFT);
            $rest = str_replace($rm[0], '', $rest);
        }
        $out['revision'] ??= $out['issue'];
        if (preg_match('/(?:^|[\s_\-])(?:Sheet|Sh\.?|شیت)\s?(\d{1,3})\b/iu', $rest, $sm)) {
            $out['sheet'] = (int)$sm[1];
            $rest = str_replace($sm[0], '', $rest);
        }
        $title = trim(preg_replace('/\s*-\s*(?=-|$)/u', '', trim($rest, " -_.\t")) ?? '', " -_.\t");
        $out['title'] = $title !== '' ? preg_replace('/\s{2,}/u', ' ', $title) : null;
        return $out;
    }

    /** True for material that belongs in the AI workspace, not among documents. */
    public static function isHelper(string $path): bool
    {
        $p = strtolower(str_replace('\\', '/', $path));
        if (in_array(pathinfo($p, PATHINFO_EXTENSION), self::HELPER_EXT, true)) return true;
        foreach (explode('/', $p) as $seg) {
            if (in_array($seg, self::HELPER_DIRS, true) || str_starts_with($seg, 'skill-kb')) return true;
        }
        return false;
    }

    public static function inWorkspace(array $rules, string $path): bool
    {
        return str_starts_with($path, rtrim((string)$rules['workspace'], '/') . '/');
    }

    /** Folder of an official document: path_template filled with localized discipline and the document's code/title. */
    public static function docFolder(array $rules, ?string $code, ?string $discipline, ?string $type, ?string $title): ?string
    {
        if ($code === null || $code === '') return null;
        $l = self::labels($rules['lang']);
        $disc = self::label($rules, 'discipline', $discipline) ?? $l['folders']['no_discipline'];
        $clean = fn (string $s) => trim(preg_replace('/[\/\\\\<>:"|?*\x00-\x1f]+/u', ' ', $s) ?? '', ' .');
        $folder = strtr((string)$rules['path_template'], [
            '{discipline}' => $clean($disc),
            '{type}' => $clean(self::label($rules, 'type', $type) ?? $l['folders']['no_type']),
            '{code}' => $clean($code),
            '{title}' => $clean($title ?? ''),
        ]);
        $folder = preg_replace('#\s+-\s*(?=/|$)#u', '', $folder) ?? $folder; // "{code} - " with no title
        return trim(preg_replace('#/+#', '/', $folder) ?? $folder, '/');
    }

    /** Workspace path for a helper file, keeping the AI's own sub-folder names below the workspace root. */
    public static function workspacePath(array $rules, string $path): string
    {
        $ws = rtrim((string)$rules['workspace'], '/');
        return self::inWorkspace($rules, $path) ? $path : $ws . '/' . ltrim($path, '/');
    }

    public static function tools(): array
    {
        $s = fn ($type, $desc, $extra = []) => ['type' => $type, 'description' => $desc] + $extra;
        $def = fn ($description, $properties, $required, $read, $method) => ['description' => $description,
            'input' => ['type' => 'object', 'properties' => (object)$properties, 'required' => $required, 'additionalProperties' => false],
            'read' => $read, 'run' => fn (Actor $a, array $i) => self::$method($a, $i)];
        return [
            'get_doc_rules' => $def('Document rules of a project: how codes are read, the server-chosen folder of each official document, the AI workspace and folder language. Read before uploading documents; never invent a folder layout.',
                ['project_id' => $s('string', 'Project UUID')], ['project_id'], true, 'get'),
            'save_doc_rules' => $def('Project manager: change document rules (path template, language fa/en, workspace, code regex, discipline/type letters).',
                ['project_id' => $s('string', 'Project UUID'), 'path_template' => $s('string', 'e.g. 02.Design/{discipline}/{code} - {title}; also {type}'),
                 'letters_path' => $s('string', 'Letters folder, {direction} = in/out'), 'inputs_path' => $s('string', 'Client inputs folder'),
                 'management_path' => $s('string', 'Management folder'), 'workspace' => $s('string', 'AI workspace folder'),
                 'lang' => $s('string', 'Folder-name language', ['enum' => ['fa', 'en']]), 'enforce_paths' => $s('boolean', 'Server moves official documents to their template path'),
                 'code_pattern' => $s('string', 'Pattern of next_document_code: {PRJ} {DISC} {TYP} {JYY} {JMM} {YY} {MM} {SEQ}'),
                 'code_regex' => $s('string', 'Regex with named groups code, disc, type'), 'disciplines' => $s('object', 'discipline key => code letter'),
                 'types' => $s('object', 'type key => code letters')], ['project_id'], false, 'save'),
        ];
    }
}
