<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 2.1: server-side document identity on upload. FileStore::storeFile asks route() where a file that is uploaded to a
 * path holding no file yet really belongs (DocRules decide): the AI workspace (helper files), an existing file with the
 * same bytes (nothing is stored), a new version of a document's primary file, a part (native file / sheet) of that
 * document, or a new primary document at its server-chosen folder. Every decision is logged; nothing is hard-deleted.
 * Also: move_file and document_parts tools.
 */
final class DocIdentity
{
    /** Document type (DocRules::TYPES key) → file category (Documents::CATEGORIES). */
    public const TYPE_CATEGORY = ['drawing' => 'drawing', 'typical' => 'drawing', 'calculation' => 'calculation',
        'datasheet' => 'datasheet', 'report' => 'report', 'specification' => 'document', 'list' => 'document',
        'mto' => 'document', 'procedure' => 'document', 'letter' => 'letter'];

    /** place input: auto (server applies the rules) or as_given (people only, when the project enforces paths). */
    public static function place(array $in): string
    {
        $p = $in['place'] ?? null;
        if ($p === null || $p === '') {
            return 'auto';
        }
        if (!in_array($p, ['auto', 'as_given'], true)) {
            throw new HttpError(400, 'place must be auto or as_given');
        }
        return $p;
    }

    private static function ext(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    private static function dir(string $path): string
    {
        $d = dirname($path);
        return $d === '.' ? '' : $d;
    }

    private static function join(string $dir, string $name): string
    {
        return FileStore::cleanPath(($dir === '' ? '' : $dir . '/') . $name);
    }

    public static function findPath(Actor $a, string $pid, string $path): ?array
    {
        $st = Db::pdo()->prepare('SELECT * FROM files WHERE user_id = ? AND project_id = ? AND path = ? AND deleted = 0');
        $st->execute([$a->userId, $pid, $path]);
        return $st->fetch() ?: null;
    }

    public static function parts(Actor $a, string $primaryId): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM files WHERE user_id = ? AND doc_parent_id = ? AND deleted = 0 ORDER BY path');
        $st->execute([$a->userId, $primaryId]);
        return $st->fetchAll();
    }

    /**
     * Where an upload to a path that holds no file yet belongs. Runs inside the storeFile transaction.
     * $hints: doc_code / revision given with the upload (used when the name holds no code).
     * Returns ['kind' => plain|duplicate|helper|version|part_version|new_part|new_primary|promote, ...].
     */
    public static function route(Actor $a, string $pid, string $path, string $sha, string $place, bool $dedupe, array $hints = []): array
    {
        $rules = DocRules::forProject($a->userId, $pid);
        $enforce = (bool)$rules['enforce_paths'];
        if ($place === 'as_given') {
            if ($a->isAgent() && $enforce) {
                throw new HttpError(403, 'place=as_given is only for people: this project enforces document paths (see get_doc_rules); upload without place and the server chooses the path');
            }
            return ['kind' => 'plain'];
        }
        if ($dedupe) {
            // the current bytes of a file, or any older version of it (e.g. revision B1 uploaded again)
            $st = Db::pdo()->prepare('SELECT f.*, v.version_no AS dup_version FROM files f JOIN file_versions v ON v.file_id = f.id
                                       WHERE f.user_id = ? AND f.project_id = ? AND f.deleted = 0 AND f.version_no > 0 AND v.sha256 = ?
                                       ORDER BY v.version_no = f.version_no DESC, f.doc_code IS NULL, f.created_at, v.version_no DESC LIMIT 1');
            $st->execute([$a->userId, $pid, $sha]);
            if ($dup = $st->fetch()) {
                $old = (int)$dup['dup_version'] !== (int)$dup['version_no'];
                return ['kind' => 'duplicate', 'file' => $dup, 'version' => (int)$dup['dup_version'],
                    'reason' => 'identical bytes are already stored as ' . $dup['path'] . ($old ? ' (version ' . $dup['dup_version'] . ')' : '')];
            }
        }
        // the same requested path as an earlier upload the rules placed elsewhere: a new version of that file
        $st = Db::pdo()->prepare("SELECT f.* FROM doc_events e JOIN files f ON f.id = e.file_id WHERE e.user_id = ? AND e.project_id = ?
                                   AND e.event = 'routed' AND e.from_value = ? AND f.deleted = 0 AND f.version_no > 0
                                   ORDER BY e.id DESC LIMIT 1");
        $st->execute([$a->userId, $pid, mb_substr($path, 0, 255)]);
        if (mb_strlen($path) <= 255 && ($prev = $st->fetch())) {
            return ['kind' => 'version', 'file' => $prev, 'parse' => [], 'move_to' => null,
                'reason' => 'this path was placed at ' . $prev['path'] . ' before'];
        }
        if (DocRules::inWorkspace($rules, $path)) {
            return ['kind' => 'plain']; // workspace material is never a document
        }
        if (DocRules::isHelper($path)) {
            return $enforce
                ? ['kind' => 'helper', 'path' => FileStore::cleanPath(DocRules::workspacePath($rules, $path)),
                    'reason' => 'helper file (script/log/generator data) belongs in the AI workspace']
                : ['kind' => 'plain'];
        }
        $p = DocRules::parseName($rules, $path);
        if (!$p['code'] && !empty($hints['doc_code'])) {
            // a code given with the upload counts only when it is a code by the project rules
            $hp = DocRules::parseName($rules, Documents::code((string)$hints['doc_code']) . '.' . $p['ext']);
            if ($hp['code'] !== null && $hp['code'] === Documents::code((string)$hints['doc_code'])) {
                $p['code'] = $hp['code'];
                $p['discipline'] ??= $hp['discipline'];
                $p['type'] ??= $hp['type'];
            }
        }
        if (!$p['revision'] && !empty($hints['revision']) && preg_match('/^[A-Za-z0-9.\-]{1,16}$/', (string)$hints['revision'])) {
            $p['revision'] = (string)$hints['revision'];
        }
        if (!$p['code']) {
            return ['kind' => 'plain'];
        }
        $code = Documents::code($p['code']);
        $p['code'] = $code;
        $name = basename($path);
        $primary = Documents::byCode($a, $pid, 'doc_code', $code);
        if ($primary && !empty($primary['doc_parent_id'])) {
            $primary = null; // defensive: a part never holds a code
        }
        if (!$primary) {
            $target = $path;
            if ($enforce && $p['type'] !== 'letter') {
                $folder = DocRules::docFolder($rules, $code, $p['discipline'], $p['type'], $p['title']);
                if ($folder !== null) {
                    $target = self::join($folder, $name);
                }
            }
            return ['kind' => 'new_primary', 'path' => $target, 'parse' => $p,
                'reason' => "new document $code" . ($target !== $path ? ' at its rule folder' : '')];
        }
        if ((int)$primary['version_no'] === 0) {
            // a planned MDL row gets its first file: it becomes version 1 of that row at a real path
            $folder = $enforce ? DocRules::docFolder($rules, $code, $primary['discipline'] ?? $p['discipline'], $p['type'],
                $primary['doc_title'] ?? $p['title']) : null;
            return ['kind' => 'version', 'file' => $primary, 'parse' => $p,
                'move_to' => $folder !== null ? self::join($folder, $name) : $path,
                'reason' => "first file of planned document $code"];
        }
        $pExt = self::ext($primary['path']);
        $pSheet = $primary['sheet_no'] === null ? null : (int)$primary['sheet_no'];
        if ($p['ext'] === $pExt && $p['sheet'] === $pSheet) {
            $move = null;
            if ($enforce && $p['type'] !== 'letter') {
                $folder = DocRules::docFolder($rules, $code, $primary['discipline'] ?? $p['discipline'], $p['type'],
                    $primary['doc_title'] ?? $p['title']);
                if ($folder !== null && self::dir($primary['path']) !== $folder) {
                    $move = self::join($folder, basename($primary['path']));
                }
            }
            return ['kind' => 'version', 'file' => $primary, 'parse' => $p, 'move_to' => $move,
                'reason' => "new version of document $code"];
        }
        if ($p['primary_format'] && $p['sheet'] === null && !in_array($pExt, DocRules::PRIMARY_EXT, true)) {
            return ['kind' => 'promote', 'old' => $primary, 'parse' => $p, 'path' => self::join(self::dir($primary['path']), $name),
                'reason' => "PDF of document $code becomes its primary file; " . basename($primary['path']) . ' becomes a native part'];
        }
        foreach (self::parts($a, $primary['id']) as $part) {
            $s = $part['sheet_no'] === null ? null : (int)$part['sheet_no'];
            if (self::ext($part['path']) === $p['ext'] && $s === $p['sheet']) {
                return ['kind' => 'part_version', 'file' => $part, 'primary' => $primary, 'parse' => $p,
                    'reason' => "new version of " . ($s !== null ? "sheet $s" : $p['ext'] . ' file') . " of document $code"];
            }
        }
        return ['kind' => 'new_part', 'primary' => $primary, 'parse' => $p, 'path' => self::join(self::dir($primary['path']), $name),
            'part_kind' => $p['sheet'] !== null ? 'sheet' : 'native', 'sheet_no' => $p['sheet'],
            'reason' => ($p['sheet'] !== null ? "sheet {$p['sheet']}" : $p['ext'] . ' file') . " of document $code"];
    }

    /**
     * The file row an upload lands on after routing, or null for a new row; may change the plan's path when the chosen
     * path is taken by an unrelated file (then the requested, free path is kept).
     */
    public static function target(Actor $a, string $pid, array &$plan, string $requested): ?array
    {
        if (in_array($plan['kind'], ['version', 'part_version'], true)) {
            return $plan['file'];
        }
        if (!isset($plan['path']) || $plan['path'] === $requested) {
            return null;
        }
        $f = self::findPath($a, $pid, $plan['path']);
        if (!$f) {
            return null;
        }
        $fits = match ($plan['kind']) {
            'helper' => true,
            'new_primary' => empty($f['doc_code']) && empty($f['doc_parent_id']),
            'new_part' => ($f['doc_parent_id'] ?? null) === $plan['primary']['id'],
            default => false,
        };
        if ($fits) {
            return $f;
        }
        $plan['path'] = $requested;
        return null;
    }

    /** Extra columns for a new row created by the plan. */
    public static function insertFields(array $plan, string $id): array
    {
        $p = $plan['parse'] ?? [];
        switch ($plan['kind']) {
            case 'new_primary':
                $cat = self::TYPE_CATEGORY[$p['type'] ?? ''] ?? null;
                return ['doc_code' => $p['code'], 'discipline' => $p['discipline'], 'revision' => $p['revision'],
                    'doc_title' => $p['title'] !== null ? mb_substr($p['title'], 0, 255) : null, 'sheet_no' => $p['sheet'],
                    '_category' => $cat];
            case 'new_part':
                $pr = $plan['primary'];
                return ['doc_parent_id' => $pr['id'], 'part_kind' => $plan['part_kind'], 'sheet_no' => $plan['sheet_no'],
                    'discipline' => $pr['discipline'], 'revision' => $p['revision'], '_category' => $pr['category']];
            case 'promote':
                $o = $plan['old'];
                return ['doc_code' => $o['doc_code'], 'client_doc_code' => $o['client_doc_code'], 'doc_title' => $o['doc_title'],
                    'discipline' => $o['discipline'] ?? $p['discipline'], 'doc_status' => $o['doc_status'], 'planned_at' => $o['planned_at'],
                    'doc_lang' => $o['doc_lang'], 'revision' => $p['revision'] ?? $o['revision'], '_category' => $o['category']];
        }
        return [];
    }

    /** Work done after the version row exists (moves, revision, demotion, events). Returns response fields. */
    public static function after(Actor $a, string $pid, array $plan, string $id, int $ver, string $requested, string $path): array
    {
        $p = $plan['parse'] ?? [];
        $out = [];
        $setRevision = function (array $f, ?string $rev) use ($a, $ver, $id): void {
            if ($rev === null || $rev === '') {
                return;
            }
            Db::pdo()->prepare('UPDATE file_versions SET revision = ? WHERE file_id = ? AND version_no = ?')->execute([$rev, $id, $ver]);
            if ((string)$f['revision'] !== $rev) {
                Sync::serverUpdate('files', $id, ['revision' => $rev]);
                if (!empty($f['doc_code'])) {
                    Documents::event($a, ['id' => $id, 'project_id' => $f['project_id'], 'version_no' => $ver, 'revision' => $rev],
                        'revision', $f['revision'] ?: null, $rev, 'از نام فایل بارگذاری‌شده', null, $ver);
                }
            }
        };
        switch ($plan['kind']) {
            case 'helper':
                $out = ['routed_to' => $path];
                break;
            case 'version':
                $f = $plan['file'];
                if ((int)$f['version_no'] === 0) {
                    $set = [];
                    foreach (['discipline' => $p['discipline'], 'doc_title' => $p['title']] as $k => $v) {
                        if ($f[$k] === null && $v !== null) {
                            $set[$k] = $v;
                        }
                    }
                    if (($f['doc_status'] ?? null) === 'planned') {
                        $set['doc_status'] = 'draft';
                    }
                    if ($set) {
                        Sync::serverUpdate('files', $id, $set);
                    }
                    Documents::event($a, ['version_no' => $ver] + $f, 'linked', $f['path'], $plan['move_to'], 'اولین فایل سند برنامه‌ریزی‌شده', null, $ver);
                }
                if (!empty($plan['move_to']) && $plan['move_to'] !== $f['path']) {
                    self::moveWithParts($a, $f, $plan['move_to'], 'مسیر سند طبق قواعد پروژه');
                }
                $setRevision($f, $p['revision'] ?? null);
                $out = ['merged_into' => $f['id'], 'routed_to' => $plan['move_to'] ?? $f['path']];
                break;
            case 'part_version':
                $setRevision($plan['file'], $p['revision'] ?? null);
                $out = ['part_of' => $plan['primary']['id'], 'routed_to' => $plan['file']['path'],
                    'part_kind' => $plan['file']['part_kind'], 'sheet_no' => $plan['file']['sheet_no'] === null ? null : (int)$plan['file']['sheet_no']];
                break;
            case 'new_part':
                Db::pdo()->prepare('UPDATE file_versions SET revision = ? WHERE file_id = ? AND version_no = ?')->execute([$p['revision'] ?? null, $id, $ver]);
                Documents::event($a, $plan['primary'], 'part_added', null, $path, $plan['part_kind'] . ($plan['sheet_no'] !== null ? ' ' . $plan['sheet_no'] : ''));
                $out = ['part_of' => $plan['primary']['id'], 'routed_to' => $path, 'part_kind' => $plan['part_kind'], 'sheet_no' => $plan['sheet_no']];
                break;
            case 'new_primary':
                Db::pdo()->prepare('UPDATE file_versions SET revision = ? WHERE file_id = ? AND version_no = ?')->execute([$p['revision'] ?? null, $id, $ver]);
                $row = ['id' => $id, 'project_id' => $pid, 'version_no' => $ver, 'revision' => $p['revision'] ?? null];
                NumberedDocuments::file($a, $row, (string)$p['code']);
                Documents::event($a, $row, 'code', null, (string)$p['code'], 'از نام فایل بارگذاری‌شده', null, $ver);
                $out = ['routed_to' => $path, 'doc_code' => $p['code']];
                break;
            case 'promote':
                $o = $plan['old'];
                Sync::serverUpdate('files', $o['id'], ['doc_code' => null, 'doc_parent_id' => $id,
                    'part_kind' => $o['sheet_no'] !== null ? 'sheet' : 'native']);
                foreach (self::parts($a, $o['id']) as $part) {
                    Sync::serverUpdate('files', $part['id'], ['doc_parent_id' => $id]);
                }
                Db::pdo()->prepare('UPDATE file_versions SET revision = ? WHERE file_id = ? AND version_no = ?')
                    ->execute([$p['revision'] ?? $o['revision'], $id, $ver]);
                $row = ['id' => $id, 'project_id' => $pid, 'version_no' => $ver, 'revision' => $p['revision'] ?? $o['revision']];
                NumberedDocuments::file($a, $row, (string)$o['doc_code'], null, $o['id']);
                Documents::event($a, $row, 'promoted', $o['path'], $path, 'PDF فایل اصلی سند شد', null, $ver);
                Documents::event($a, $o, 'demoted', 'primary', 'native', 'فایل اصلی سند: ' . $path);
                $out = ['routed_to' => $path, 'doc_code' => $o['doc_code'], 'promoted_over' => $o['id']];
                break;
        }
        if ($path !== $requested) {
            $out['requested_path'] = $requested;
        }
        if (($out['routed_to'] ?? $path) !== $requested && mb_strlen($requested) <= 255) {
            Documents::event($a, ['id' => $id, 'project_id' => $pid, 'version_no' => $ver, 'revision' => null], 'routed', $requested,
                $out['routed_to'] ?? $path, $plan['reason'], null, $ver);
        }
        $out['reason'] = $plan['reason'];
        History::log($a, $pid, null, 'file_routed', "$requested → " . ($out['routed_to'] ?? $path) . ' — ' . $plan['reason']);
        return $out;
    }

    // ------------------------------------------------------------ moving

    /** Change a file's virtual path (blobs keep their store_key, so old versions stay readable). */
    private static function moveOne(Actor $a, array $f, string $new, ?string $why): void
    {
        Sync::serverUpdate('files', $f['id'], ['path' => $new]);
        Documents::event($a, $f, 'moved', $f['path'], $new, $why);
        History::log($a, $f['project_id'], null, 'file_moved', "{$f['path']} → $new" . ($why ? " — $why" : ''));
    }

    /** Move a file; a primary document takes its parts along to the same folder. Refuses collisions. */
    public static function moveWithParts(Actor $a, array $f, string $new, ?string $why): array
    {
        $moves = [[$f, $new]];
        if (empty($f['doc_parent_id'])) {
            foreach (self::parts($a, $f['id']) as $part) {
                $moves[] = [$part, self::join(self::dir($new), basename($part['path']))];
            }
        }
        $ids = array_map(fn ($m) => $m[0]['id'], $moves);
        $seen = [];
        foreach ($moves as [$row, $to]) {
            if (isset($seen[$to])) {
                throw new HttpError(409, "two files would move to $to");
            }
            $seen[$to] = true;
            $there = self::findPath($a, $row['project_id'], $to);
            if ($there && !in_array($there['id'], $ids, true)) {
                throw new HttpError(409, "a file already exists at $to (file_id {$there['id']}); choose another path or delete/move that file first");
            }
        }
        $done = [];
        // two steps so files of the same set can swap places without a temporary collision
        foreach ($moves as [$row, $to]) {
            if ($row['path'] !== $to) {
                Db::pdo()->prepare('UPDATE files SET path = ? WHERE id = ?')->execute(['~moving/' . $row['id'], $row['id']]);
            }
        }
        foreach ($moves as [$row, $to]) {
            if ($row['path'] !== $to) {
                self::moveOne($a, $row, $to, $why);
                $done[] = ['file_id' => $row['id'], 'from' => $row['path'], 'to' => $to];
            }
        }
        return $done;
    }

    public static function move(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $a->require('write');
            Policy::module($a, 'documents');
            $f = FileStore::resolve($a, $in);
            $a->requireLevel($f['project_id'], 'editor');
            if ((int)$f['version_no'] === 0) {
                throw new HttpError(409, 'a planned MDL row has no file to move');
            }
            $raw = trim((string)($in['new_path'] ?? ''));
            if ($raw === '') {
                throw new HttpError(400, "'new_path' is required");
            }
            if (str_ends_with(str_replace('\\', '/', $raw), '/')) {
                $raw .= basename($f['path']);
            }
            $new = FileStore::cleanPath($raw);
            if (self::ext($new) !== self::ext($f['path'])) {
                throw new HttpError(422, 'move_file keeps the file type: the new path must end with .' . self::ext($f['path']));
            }
            if ($new === $f['path']) {
                return ['ok' => true, 'file_id' => $f['id'], 'path' => $new, 'moved' => []];
            }
            if ($who = ($f['locked_by'] && (int)$f['locked_until'] > Auth::now() && $f['locked_by'] !== $a->name ? $f['locked_by'] : null)) {
                throw new HttpError(423, "file is locked by $who");
            }
            $moved = self::moveWithParts($a, $f, $new, Util::str($in, 'note', 500));
            return ['ok' => true, 'file_id' => $f['id'], 'path' => $new, 'moved' => $moved];
        });
    }

    // ------------------------------------------------------------ parts

    private static function partRow(array $r): array
    {
        return ['id' => $r['id'], 'path' => $r['path'], 'part_kind' => $r['part_kind'],
            'sheet_no' => $r['sheet_no'] === null ? null : (int)$r['sheet_no'], 'ext' => self::ext($r['path']),
            'version_no' => (int)$r['version_no'], 'revision' => $r['revision'], 'size' => (int)$r['size']];
    }

    public static function documentParts(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a, $in);
        $primary = $f;
        if (!empty($f['doc_parent_id'])) {
            $primary = FileStore::resolve($a, ['file_id' => $f['doc_parent_id']]);
        }
        $parts = self::parts($a, $primary['id']);
        usort($parts, fn ($x, $y) => [$x['part_kind'] === 'sheet' ? 1 : 0, (int)$x['sheet_no'], $x['path']]
            <=> [$y['part_kind'] === 'sheet' ? 1 : 0, (int)$y['sheet_no'], $y['path']]);
        return ['primary' => self::partRow($primary) + ['doc_code' => $primary['doc_code'], 'doc_title' => $primary['doc_title'],
                'discipline' => $primary['discipline'], 'category' => $primary['category']],
            'parts' => array_map([self::class, 'partRow'], $parts), 'asked_file_id' => $f['id'],
            'asked_is_part' => !empty($f['doc_parent_id'])];
    }

    public static function tools(): array
    {
        $s = fn ($type, $desc, $extra = []) => ['type' => $type, 'description' => $desc] + $extra;
        $uuid = $s('string', 'File UUID', ['format' => 'uuid']);
        return [
            'move_file' => ['description' => 'Move or rename a project file (virtual path; all versions stay readable). Moving a '
                    . 'document\'s primary file moves its parts (native files, sheets) to the same folder. Refuses a path that is '
                    . 'taken. Documents with a code already get their folder from get_doc_rules — move only to fix a wrong place.',
                'input' => ['type' => 'object', 'properties' => (object)['file_id' => $uuid, 'project_id' => $s('string', 'Project UUID (with path)'),
                    'path' => $s('string', 'Current path (with project_id)'), 'new_path' => $s('string', 'New path, or a folder ending with /'),
                    'note' => $s('string', 'Why (kept in the document history)')], 'required' => ['new_path'], 'additionalProperties' => false],
                'read' => false, 'run' => fn (Actor $a, array $i) => self::move($a, $i)],
            'document_parts' => ['description' => 'A document\'s primary file and its parts (native DXF/DWG/DOCX/XLSX files and sheets) '
                    . 'with version and revision. Give the primary or any part.',
                'input' => ['type' => 'object', 'properties' => (object)['file_id' => $uuid, 'project_id' => $s('string', 'Project UUID (with path)'),
                    'path' => $s('string', 'Path (with project_id)')], 'additionalProperties' => false],
                'read' => true, 'run' => fn (Actor $a, array $i) => self::documentParts($a, $i)],
        ];
    }
}
