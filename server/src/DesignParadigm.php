<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 2.2 «پارادایم طراحی»: one versioned, workspace-wide reference for designing and writing engineering documents —
 * writing & presentation standard (structure, tone, terms, language, units, tables, drawings, title block by project
 * parties, coding, file names, revision rules) and design standard (inputs, basis & assumptions, calculation method,
 * decision record, interdisciplinary coordination, pre-issue checks). Contract/site specific rules stay in each project's
 * standards (get_project_standards). An AI drafts it from the latest approved documents (design_paradigm_sources);
 * only a person approves a version. Every document generation reads the approved version.
 */
final class DesignParadigm
{
    public const SECTIONS = ['writing', 'presentation', 'coding_and_revisions', 'design_inputs', 'calculation_and_decisions',
        'coordination', 'pre_issue_checklist', 'project_specific_boundaries', 'open_conflicts'];

    private static function key(): string
    {
        return 'design_paradigm';
    }

    public static function get(Actor $a, array $in = []): array
    {
        $a->require('read');
        $cur = Settings::get($a->userId, self::key());
        $prop = Settings::get($a->userId, self::key() . ':proposed');
        $out = ['approved' => is_array($cur) ? $cur : null, 'proposed' => is_array($prop) ? $prop : null,
            'sections' => self::SECTIONS];
        if (!empty($in['version']) && is_array($cur) && (int)$in['version'] !== (int)$cur['version']) {
            $old = Settings::get($a->userId, self::key() . ':v' . (int)$in['version']);
            $out['requested_version'] = is_array($old) ? $old : null;
        }
        if (!is_array($cur)) {
            $out['note'] = 'No approved design paradigm yet. Draft one: design_paradigm_sources → write sections → save_design_paradigm (a person approves).';
        }
        return $out;
    }

    /** The newest issued / approved documents per category and discipline (the material to learn the paradigm from). */
    public static function sources(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $q = Db::pdo()->prepare("SELECT f.id, f.project_id, p.name AS project, f.path, f.doc_code, f.doc_title, f.category, f.discipline,
                    f.revision, f.doc_status, f.version_no, f.updated_at
               FROM files f JOIN projects p ON p.id = f.project_id AND p.deleted = 0
              WHERE f.user_id = ? AND f.deleted = 0 AND f.version_no > 0 AND f.doc_parent_id IS NULL
                AND f.doc_code IS NOT NULL AND f.doc_code <> ''
                AND LOWER(COALESCE(f.doc_status, '')) IN ('issued', 'approved', 'ifc', 'ifa', 'afc', 'final', 'صادرشده', 'تأییدشده')
              ORDER BY f.updated_at DESC LIMIT 3000");
        $q->execute([$a->userId]);
        $groups = [];
        foreach ($q->fetchAll() as $f) {
            if (!$a->canProject($f['project_id'])) {
                continue;
            }
            $k = ($f['category'] ?: 'document') . ' / ' . ($f['discipline'] ?: '—');
            if (count($groups[$k] ?? []) < (int)($in['per_group'] ?? 3)) {
                $groups[$k][] = Util::withTime($f);
            }
        }
        ksort($groups);
        return ['groups' => $groups, 'group_count' => count($groups),
            'how' => 'Read these with get_file_content, find the common rules per section, list where documents disagree in '
                . 'open_conflicts (for the user to decide), and save_design_paradigm. Unapproved documents are not used.'];
    }

    public static function save(Actor $a, array $in): array
    {
        $a->require('write');
        $sections = $in['sections'] ?? null;
        if (!is_array($sections) || !$sections) {
            throw new HttpError(400, 'sections must be an object: {' . implode(', ', self::SECTIONS) . '} → markdown text');
        }
        $clean = [];
        foreach ($sections as $k => $v) {
            if (!in_array($k, self::SECTIONS, true)) {
                throw new HttpError(400, "unknown section $k");
            }
            $clean[$k] = mb_substr((string)$v, 0, 40000);
        }
        $cur = Settings::get($a->userId, self::key());
        $base = is_array($cur) ? (int)$cur['version'] : 0;
        if (isset($in['base_version']) && (int)$in['base_version'] !== $base) {
            throw new HttpError(409, "the approved version is now $base: read get_design_paradigm and merge");
        }
        $doc = ['version' => $base + 1, 'sections' => (is_array($cur) ? $cur['sections'] : []) + [] , 'note' => Util::str($in, 'note', 1000),
            'author' => $a->name, 'saved_at' => Auth::now(), 'sources' => array_slice((array)($in['sources'] ?? []), 0, 200)];
        $doc['sections'] = $clean + (is_array($cur) ? (array)$cur['sections'] : []);
        if ($a->isAgent()) {
            Settings::set($a->userId, self::key() . ':proposed', $doc + ['state' => 'proposed', 'base_version' => $base]);
            History::log($a, null, null, 'design_paradigm', 'پیش‌نویس پارادایم طراحی برای تأیید');
            return ['state' => 'proposed', 'version' => $doc['version'],
                'note' => 'Saved as a proposal. The user approves it in the app (approve_design_paradigm) before it is used.'];
        }
        return self::publish($a, $doc);
    }

    private static function publish(Actor $a, array $doc): array
    {
        $doc['state'] = 'approved';
        $doc['approved_by'] = $a->name;
        Settings::set($a->userId, self::key(), $doc);
        Settings::set($a->userId, self::key() . ':v' . $doc['version'], $doc);
        Settings::set($a->userId, self::key() . ':proposed', null);
        History::log($a, null, null, 'design_paradigm', 'پارادایم طراحی نسخهٔ ' . $doc['version'] . ' تأیید شد');
        return ['state' => 'approved', 'version' => $doc['version']];
    }

    public static function approve(Actor $a, array $in): array
    {
        $a->require('write');
        if ($a->isAgent()) {
            throw new HttpError(403, 'only a person approves the design paradigm');
        }
        $prop = Settings::get($a->userId, self::key() . ':proposed');
        if (!is_array($prop)) {
            throw new HttpError(404, 'no proposed design paradigm');
        }
        if (!empty($in['reject'])) {
            Settings::set($a->userId, self::key() . ':proposed', null);
            return ['state' => 'rejected'];
        }
        $cur = Settings::get($a->userId, self::key());
        $prop['version'] = (is_array($cur) ? (int)$cur['version'] : 0) + 1;
        unset($prop['base_version']);
        return self::publish($a, $prop);
    }

    public static function tools(): array
    {
        $s = fn (string $type, string $d, array $x = []) => ['type' => $type, 'description' => $d] + $x;
        $obj = fn (array $p, array $req = []) => ['type' => 'object', 'properties' => (object)$p] + ($req ? ['required' => $req] : []);
        return [
            'get_design_paradigm' => ['description' => 'The approved design paradigm (پارادایم طراحی): how engineering documents are designed and written in this workspace (sections: '
                . implode(', ', self::SECTIONS) . '). Follow it for every document together with get_project_standards.',
                'input' => $obj(['version' => $s('integer', 'An older approved version.')]), 'read' => true,
                'run' => fn (Actor $a, array $i) => self::get($a, $i)],
            'design_paradigm_sources' => ['description' => 'The newest issued/approved documents per category and discipline, to draft or update the design paradigm from.',
                'input' => $obj(['per_group' => $s('integer', 'Documents per group (default 3).')]), 'read' => true,
                'run' => fn (Actor $a, array $i) => self::sources($a, $i)],
            'save_design_paradigm' => ['description' => 'Save sections of the design paradigm (markdown). From an AI it is a proposal the user approves; from a person it is approved at once.',
                'input' => $obj(['sections' => $s('object', 'section → markdown'), 'base_version' => $s('integer', 'Approved version you started from.'),
                    'note' => $s('string', 'What changed.'), 'sources' => $s('array', 'Documents used [{file_id, version}].', ['items' => ['type' => 'object']])], ['sections']),
                'read' => false, 'run' => fn (Actor $a, array $i) => self::save($a, $i)],
            'approve_design_paradigm' => ['description' => 'Person only: approve (or reject=true) the proposed design paradigm.',
                'input' => $obj(['reject' => $s('boolean', 'Reject the proposal.')]), 'read' => false,
                'run' => fn (Actor $a, array $i) => self::approve($a, $i)],
        ];
    }
}
