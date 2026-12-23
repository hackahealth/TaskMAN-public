<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Document register on top of project files.
 *  - category: document, drawing, letter, minutes, report, calculation, datasheet, contract, invoice, photo, other
 *    (guessed from name/extension on upload, editable);
 *  - documents: internal and client codes, title, discipline, revision (00, 01 …), status, planned date;
 *  - letters: direction (in/out/internal), party, letter date, open/closed, reply due date;
 *  - review comments per file (optionally per version), open / resolved;
 *  - MDL (master document list: latest state of every document) and MDR (register: every event of every document,
 *    built from versions, comments and doc_events).
 */
final class Documents
{
    public const CATEGORIES = ['document', 'drawing', 'letter', 'minutes', 'report', 'calculation', 'datasheet', 'contract',
        'invoice', 'photo', 'other'];
    /** Categories that belong to the MDL (besides any file with an internal code that is not a letter). */
    public const MDL_CATEGORIES = ['document', 'drawing', 'report', 'calculation', 'datasheet'];
    /**
     * "other" is both the default and a category a person can choose. A file is uncategorized only while nobody has set
     * its category: an explicit set_file_info(category=…) always leaves a 'category' event, even other → other.
     */
    public const UNCATEGORIZED_SQL = "(f.category = 'other' AND NOT EXISTS (SELECT 1 FROM doc_events ce
                                        WHERE ce.file_id = f.id AND ce.event = 'category'))";

    public const STATUSES = ['planned', 'draft', 'issued', 'for_review', 'commented', 'approved', 'rejected', 'superseded', 'void'];
    public const DIRECTIONS = ['in', 'out', 'internal'];
    public const LETTER_STATES = ['open', 'closed'];

    private const OUT_COLS = 'f.id, f.project_id, f.path, f.category, f.doc_code, f.client_doc_code, f.doc_title, f.doc_lang, f.revision,
        f.doc_status, f.direction, f.party, f.doc_date, f.letter_state, f.reply_due, f.discipline, f.planned_at,
        f.version_no, f.size, f.mime, f.locked_by, f.locked_until, f.needs_review, f.needs_review_reason, f.created_at, f.updated_at';

    /** Category from file name / folder / extension (Persian and English words). */
    public static function guessCategory(string $path, ?string $mime = null): string
    {
        $p = mb_strtolower(Search::normalize($path));
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $has = static function (array $words) use ($p): bool {
            foreach ($words as $w) {
                if (preg_match('/(^|[^a-z])' . preg_quote($w, '/') . '/u', $p)) {
                    return true;
                }
            }
            return false;
        };
        return match (true) {
            $has(['letter', 'ltr', 'correspondence', 'نامه', 'مکاتبات', 'مکاتبه']) => 'letter',
            $has(['minutes', 'mom', 'صورتجلسه', 'صورت جلسه', 'صورت‌جلسه']) => 'minutes',
            $has(['invoice', 'proforma', 'pro-forma', 'فاکتور', 'صورتحساب', 'صورت وضعیت', 'صورت‌وضعیت']) => 'invoice',
            $has(['contract', 'agreement', 'قرارداد', 'الحاقیه']) => 'contract',
            in_array($ext, ['dwg', 'dxf', 'dgn', 'rvt', 'skp'], true) || $has(['drawing', 'dwg', 'نقشه', 'sld', 'layout']) => 'drawing',
            in_array($ext, ['jpg', 'jpeg', 'png', 'heic', 'webp', 'gif', 'bmp', 'mp4', 'mov'], true)
                || $has(['photo', 'image', 'عکس', 'تصویر']) => 'photo',
            $has(['datasheet', 'data sheet', 'catalog', 'catalogue', 'دیتاشیت', 'کاتالوگ', 'brochure']) => 'datasheet',
            $has(['calc', 'calculation', 'محاسبات', 'محاسبه', 'pvsyst', 'simulation', 'شبیه']) => 'calculation',
            $has(['report', 'گزارش']) => 'report',
            $has(['spec', 'specification', 'مشخصات فنی', 'procedure', 'method statement', 'دستورالعمل', 'mdl', 'mdr']) => 'document',
            default => 'other',
        };
    }

    // ------------------------------------------------------------ editing

    public static function setInfo(Actor $a, array $in): array
    {
        return Atomic::run($a->userId,fn () => self::setInfoInternal($a,$in));
    }

    private static function setInfoInternal(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a, $in);
        $set = [];
        if (isset($in['category'])) {
            if (!in_array($in['category'], self::CATEGORIES, true)) {
                throw new HttpError(400, 'category must be one of ' . implode(', ', self::CATEGORIES));
            }
            $set['category'] = $in['category'];
        }
        foreach (['doc_code' => 128, 'client_doc_code' => 128, 'doc_title' => 255, 'party' => 255, 'discipline' => 64] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $v = Util::str($in, $k, $max);
                $set[$k] = $v === null ? null : (in_array($k, ['doc_code', 'client_doc_code'], true) ? self::code($v) : trim($v));
            }
        }
        foreach (['doc_date', 'reply_due', 'planned_at'] as $k) {
            if (array_key_exists($k, $in)) {
                $set[$k] = Util::time($in[$k]);
            }
        }
        if (array_key_exists('doc_lang', $in)) {
            $l = $in['doc_lang'] ?: null;
            if ($l !== null && !in_array($l, Signers::LANGS, true)) {
                throw new HttpError(400, 'doc_lang must be fa or en');
            }
            $set['doc_lang'] = $l;
        }
        if (array_key_exists('revision', $in)) {
            $r = trim((string)($in['revision'] ?? ''));
            if ($r !== '' && !preg_match('/^[A-Za-z0-9.\-]{1,16}$/', $r)) {
                throw new HttpError(400, 'revision must be short, e.g. 00, 01, A, B1');
            }
            $set['revision'] = $r === '' ? null : $r;
        }
        foreach (['doc_status' => self::STATUSES, 'direction' => self::DIRECTIONS, 'letter_state' => self::LETTER_STATES] as $k => $allowed) {
            if (array_key_exists($k, $in)) {
                $s = $in[$k];
                if ($s !== null && $s !== '' && !in_array($s, $allowed, true)) {
                    throw new HttpError(400, "$k must be one of " . implode(', ', $allowed));
                }
                $set[$k] = $s ?: null;
            }
        }
        if (in_array($set['doc_status']??'', ['issued','approved'], true) && (int)$f['version_no'] > 0) {
            DocumentQa::requirePassed($a,$f['id'],(int)($in['version']??$f['version_no']));
        }
        $transmittal = Util::str($in, 'transmittal', 64);
        $note = Util::str($in, 'note', 1000);
        if (!$set && $transmittal === null && $note === null) {
            throw new HttpError(400, 'nothing to change');
        }
        $warnings = [];
        $merged = null;
        if (!empty($set['doc_code'])) {
            $dup = self::byCode($a, $f['project_id'], 'doc_code', $set['doc_code'], $f['id']);
            if ($dup && (int)$dup['version_no'] === 0) {
                $merged = $dup; // a planned MDL entry gets its file: take over its plan and history
            } elseif ($dup) {
                $own = ($f['doc_parent_id'] ?? null) === $dup['id'];
                throw new HttpError(409, "internal code {$set['doc_code']} is already used by {$dup['path']} (file_id {$dup['id']}), the primary file of that document; "
                    . ($own ? 'this file is already one of its parts, so it needs no code of its own. '
                        : 'a code stays unique per project. To add this file to that document upload it with the code in its name '
                          . '(same format = new version, other format or sheet = a part), or move_file it next to the document. ')
                    . 'document_parts lists the document\'s files.');
            }
        }
        if (!empty($set['doc_code']) || !empty($in['proposal_id'])) {
            NumberedDocuments::file($a,$f,(string)($set['doc_code'] ?? $f['doc_code']),Util::id($in,'proposal_id',false),$merged['id'] ?? null);
        }
        if (!empty($set['client_doc_code'])) {
            $dup = self::byCode($a, $f['project_id'], 'client_doc_code', $set['client_doc_code'], $f['id']);
            if ($dup && (int)$dup['version_no'] !== 0) {
                $warnings[] = "client code {$set['client_doc_code']} is also used by {$dup['path']}";
            }
        }
        $cat = $set['category'] ?? $f['category'];
        if (in_array($cat, ['other', 'photo'], true) && (!empty($set['doc_code']) || !empty($set['revision']))) {
            $set['category'] = $cat = 'document';
        }
        if ($cat === 'letter' && !array_key_exists('letter_state', $set) && $f['letter_state'] === null
            && ($set['direction'] ?? $f['direction']) === 'in') {
            $set['letter_state'] = 'open'; // an incoming letter needs an answer until it is closed
        }
        if ($merged) {
            foreach (['client_doc_code', 'doc_title', 'discipline', 'planned_at'] as $k) {
                if (!array_key_exists($k, $set) && $f[$k] === null && $merged[$k] !== null) {
                    $set[$k] = $merged[$k];
                }
            }
            if (($set['doc_status'] ?? $f['doc_status']) === null) {
                $set['doc_status'] = 'draft';
            }
            Db::pdo()->prepare('UPDATE doc_events SET file_id = ? WHERE file_id = ?')->execute([$f['id'], $merged['id']]);
            Db::pdo()->prepare('UPDATE file_comments SET file_id = ? WHERE file_id = ?')->execute([$f['id'], $merged['id']]);
            Sync::serverUpdate('files', $merged['id'], ['deleted' => 1]);
            self::event($a, $f, 'linked', $merged['path'], $f['path'], 'فایل به ردیف برنامه‌ریزی‌شدهٔ MDL وصل شد');
        }
        if ($set) {
            Sync::serverUpdate('files', $f['id'], $set);
        }
        $ver = (int)($in['version'] ?? $f['version_no']);
        if (array_key_exists('revision', $set)) {
            // The revision belongs to the version it was set on (latest unless a version is given).
            Db::pdo()->prepare('UPDATE file_versions SET revision = ? WHERE file_id = ? AND version_no = ?')
                ->execute([$set['revision'], $f['id'], $ver]);
        }
        // MDR: one event per meaningful change.
        $labels = ['doc_status' => 'status', 'revision' => 'revision', 'letter_state' => 'letter_state', 'category' => 'category',
            'doc_code' => 'code', 'client_doc_code' => 'client_code', 'planned_at' => 'planned'];
        $info = [];
        foreach ($set as $k => $v) {
            $old = $f[$k] ?? null;
            if ((string)$old === (string)$v) {
                continue;
            }
            if (isset($labels[$k])) {
                self::event(
                    $a,
                    $f + ['revision' => $set['revision'] ?? $f['revision']],
                    $labels[$k],
                    self::show($k, $old),
                    self::show($k, $v),
                    null,
                    null,
                    $ver
                );
            } else {
                $info[] = $k;
            }
        }
        if (($in['category'] ?? null) === 'other' && ($set['category'] ?? null) === 'other' && $f['category'] === 'other'
            && !self::categorySet($f['id'])) {
            // chosen on purpose: no longer "uncategorized"
            self::event($a, $f, 'category', null, 'other', null, null, $ver);
        }
        if ($info) {
            self::event($a, $f, 'info', null, implode(', ', $info), null, null, $ver);
        }
        if ($transmittal !== null || $note !== null) {
            self::event(
                $a,
                $f + ['revision' => $set['revision'] ?? $f['revision']],
                $transmittal !== null ? 'transmittal' : 'note',
                null,
                $set['doc_status'] ?? $f['doc_status'],
                $note,
                $transmittal,
                $ver
            );
        }
        $after = $set + $f;
        if (($after['category'] ?? null) === 'letter' && ($after['direction'] ?? null) === 'in'
            && ($after['letter_state'] ?? null) === 'open' && empty($after['reply_draft'])) {
            Insights::askReplyDraft($a, $after);
        }
        History::log($a, $f['project_id'], null, 'document_updated', $f['path'] . ' — '
            . implode(', ', array_map(fn ($k, $v) => "$k=" . ($v ?? '∅'), array_keys($set), $set))
            . ($transmittal !== null ? " · transmittal $transmittal" : '') . ($note !== null ? " · $note" : ''));
        return ['ok' => true, 'file_id' => $f['id'], 'warnings' => $warnings, 'merged_planned' => $merged['id'] ?? null];
    }

    /** Whether someone has set this file's category (so "other" is a choice, not the default). */
    public static function categorySet(string $fileId): bool
    {
        $st = Db::pdo()->prepare("SELECT 1 FROM doc_events WHERE file_id = ? AND event = 'category' LIMIT 1");
        $st->execute([$fileId]);
        return (bool)$st->fetchColumn();
    }

    private static function show(string $k, mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        return in_array($k, ['doc_date', 'reply_due', 'planned_at'], true) ? date('Y-m-d', intdiv((int)$v, 1000)) : (string)$v;
    }

    public static function event(
        Actor $a,
        array $f,
        string $event,
        ?string $from = null,
        ?string $to = null,
        ?string $note = null,
        ?string $transmittal = null,
        ?int $version = null
    ): void {
        Db::pdo()->prepare('INSERT INTO doc_events (user_id, project_id, file_id, version_no, revision, event, from_value, to_value,
                                transmittal, note, author, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$a->userId, $f['project_id'], $f['id'], $version ?? (int)$f['version_no'], $f['revision'] ?? null, $event,
                $from === null ? null : mb_substr($from, 0, 255), $to === null ? null : mb_substr($to, 0, 255),
                $transmittal, $note === null ? null : mb_substr($note, 0, 1000), $a->name, Auth::now()]);
        DocSync::onEvent($a, $f, $event, $transmittal, $version); // 2.2: MDL + MDR + status + memory in step
    }

    /** A document that is planned in the MDL but has no file yet (version 0). Uploading or coding a file links it. */
    public static function plan(Actor $a, array $in): array
    {
        return Atomic::run($a->userId,fn () => self::planInternal($a,$in));
    }

    private static function planInternal(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $code = self::code(Util::str($in, 'doc_code', 128, true));
        if (self::byCode($a, $pid, 'doc_code', $code)) {
            throw new HttpError(409, "internal code $code already exists");
        }
        $cat = (string)($in['category'] ?? 'document');
        if (!in_array($cat, self::CATEGORIES, true) || $cat === 'letter') {
            throw new HttpError(400, 'category must be a document category');
        }
        $id = Sync::uuid();
        $row = ['id' => $id, 'user_id' => $a->userId, 'project_id' => $pid,
            'path' => FileStore::cleanPath('_mdl/' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $code)),
            'version_no' => 0, 'size' => 0, 'category' => $cat, 'doc_code' => $code, 'doc_status' => 'planned',
            'doc_title' => Util::str($in, 'doc_title', 255), 'client_doc_code' => ($c = Util::str($in, 'client_doc_code', 128)) ? self::code($c) : null,
            'discipline' => Util::str($in, 'discipline', 64), 'planned_at' => Util::time($in['planned_at'] ?? null)];
        NumberedDocuments::file($a,$row,$code,Util::id($in,'proposal_id',false));
        Sync::serverInsert('files', $row);
        self::event(
            $a,
            $row,
            'planned',
            null,
            $row['planned_at'] ? date('Y-m-d', intdiv($row['planned_at'], 1000)) : null,
            Util::str($in, 'note', 1000),
            null,
            0
        );
        History::log($a, $pid, null, 'document_planned', "$code — " . ($row['doc_title'] ?? ''));
        return ['file_id' => $id, 'path' => $row['path']];
    }

    public static function code(string $v): string
    {
        return strtoupper(preg_replace('/\s+/u', '', Search::normalize($v)) ?? $v);
    }

    public static function byCode(Actor $a, string $pid, string $col, string $code, ?string $exceptId = null): ?array
    {
        $st = Db::pdo()->prepare("SELECT * FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0
                                   AND `$col` = ? AND id <> ? LIMIT 1");
        $st->execute([$a->userId, $pid, $code, $exceptId ?? '']);
        return $st->fetch() ?: null;
    }

    /** Find documents by internal or client code (exact or partial), in one project or all. */
    public static function find(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $code = self::code(Util::str($in, 'code', 128, true));
        $pid = Util::id($in, 'project_id', false);
        $where = 'f.user_id = ? AND f.deleted = 0 AND (f.doc_code LIKE ? OR f.client_doc_code LIKE ?)';
        $like = '%' . addcslashes($code, '%_\\') . '%';
        $args = [$a->userId, $like, $like];
        if ($pid !== null) {
            Projects::get($a, $pid);
            $where .= ' AND f.project_id = ?';
            $args[] = $pid;
        }
        $st = Db::pdo()->prepare("SELECT f.id, f.project_id, p.name AS project_name, f.path, f.category, f.doc_code,
                                         f.client_doc_code, f.doc_title, f.revision, f.doc_status, f.version_no, f.updated_at
                                    FROM files f JOIN projects p ON p.id = f.project_id
                                   WHERE $where ORDER BY f.doc_code LIMIT 50");
        $st->execute($args);
        $rows = array_values(array_filter($st->fetchAll(), fn ($r) => $a->canProject($r['project_id'])));
        return ['documents' => array_map([self::class, 'row'], $rows)];
    }

    /** Put uncategorized files (default 'other', never set by anyone) into a category guessed from their name. */
    public static function autoCategorize(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $dry = !empty($in['dry_run']);
        $st = Db::pdo()->prepare('SELECT f.id, f.path, f.mime FROM files f WHERE f.user_id = ? AND f.project_id = ? AND f.deleted = 0
                                    AND ' . self::UNCATEGORIZED_SQL . " AND (f.doc_code IS NULL OR f.doc_code = '')");
        $st->execute([$a->userId, $pid]);
        $changed = [];
        foreach ($st->fetchAll() as $f) {
            $c = self::guessCategory($f['path'], $f['mime']);
            if ($c !== 'other') {
                $changed[] = ['file_id' => $f['id'], 'path' => $f['path'], 'category' => $c];
                if (!$dry) {
                    Sync::serverUpdate('files', $f['id'], ['category' => $c]);
                }
            }
        }
        if (!$dry && $changed) {
            History::log($a, $pid, null, 'files_categorized', count($changed) . ' فایل دسته‌بندی شد');
        }
        return ['changed' => $changed, 'count' => count($changed), 'dry_run' => $dry];
    }

    // ------------------------------------------------------------ views

    /**
     * Project files with register fields. Filters: category (one or comma list; "uncategorized" = default other that nobody set),
     * view = letters_open | letters_in | letters_out | documents | with_open_comments, q (path/code/title/party), folder.
     */
    public static function list(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $where = 'f.user_id = ? AND f.project_id = ? AND f.deleted = 0';
        $args = [$a->userId, $pid];
        if (!empty($in['category'])) {
            $asked = array_map('trim', explode(',', (string)$in['category']));
            $cats = array_values(array_intersect($asked, self::CATEGORIES));
            $uncat = in_array('uncategorized', $asked, true);
            if (!$cats && !$uncat) {
                throw new HttpError(400, 'category must be uncategorized or one of ' . implode(', ', self::CATEGORIES));
            }
            $or = [];
            if ($cats) {
                $or[] = 'f.category IN (' . implode(',', array_fill(0, count($cats), '?')) . ')';
                array_push($args, ...$cats);
            }
            if ($uncat) {
                $or[] = self::UNCATEGORIZED_SQL;
            }
            $where .= ' AND (' . implode(' OR ', $or) . ')';
        }
        $openComments = "(SELECT COUNT(*) FROM file_comments c WHERE c.file_id = f.id AND c.deleted = 0 AND c.status = 'open')";
        switch ((string)($in['view'] ?? '')) {
            case 'letters_open':
                $where .= " AND f.category = 'letter' AND f.letter_state = 'open'";
                break;
            case 'letters_in':
                $where .= " AND f.category = 'letter' AND f.direction = 'in'";
                break;
            case 'letters_out':
                $where .= " AND f.category = 'letter' AND f.direction = 'out'";
                break;
            case 'documents':
                $where .= ' AND ' . self::mdlWhere();
                break;
            case 'with_open_comments':
                $where .= " AND $openComments > 0";
                break;
            case '':
                break;
            default:
                throw new HttpError(400, 'view must be letters_open, letters_in, letters_out, documents or with_open_comments');
        }
        if (empty($in['include_planned'])) {
            $where .= ' AND f.version_no > 0';
        }
        if (empty($in['include_parts'])) {
            // 2.1: native files and sheets are parts of their primary document row, not separate documents
            $where .= ' AND f.doc_parent_id IS NULL';
        }
        if (!empty($in['folder'])) {
            $where .= ' AND f.path LIKE ?';
            $args[] = addcslashes(trim((string)$in['folder'], '/'), '%_\\') . '/%';
        }
        if (($q = Util::str($in, 'q', 100)) !== null) {
            $where .= ' AND (f.path LIKE ? OR f.doc_code LIKE ? OR f.client_doc_code LIKE ? OR f.doc_title LIKE ? OR f.party LIKE ?)';
            $like = '%' . addcslashes(Search::normalize($q), '%_\\') . '%';
            array_push($args, $like, $like, $like, $like, $like);
        }
        $limit = max(1, min(500, (int)($in['limit'] ?? 200)));
        $offset = max(0, (int)($in['offset'] ?? 0));
        $order = match ((string)($in['sort'] ?? '')) {
            'recent' => 'f.updated_at DESC',
            'date' => 'COALESCE(f.doc_date, f.created_at) DESC',
            default => "f.category = 'other', f.category, f.doc_code IS NULL, f.doc_code, f.path",
        };
        $st = Db::pdo()->prepare('SELECT ' . self::OUT_COLS . ",
                                         (SELECT COUNT(*) FROM file_comments c WHERE c.file_id = f.id AND c.deleted = 0) AS comments,
                                         $openComments AS open_comments, f.doc_parent_id, f.part_kind, f.sheet_no,
                                         (SELECT COUNT(*) FROM files p WHERE p.doc_parent_id = f.id AND p.deleted = 0) AS parts_count
                                    FROM files f WHERE $where ORDER BY $order LIMIT " . ($limit + 1) . " OFFSET $offset");
        $st->execute($args);
        $rows = array_map([self::class, 'row'], $st->fetchAll());
        $more = count($rows) > $limit;
        return ['documents' => array_slice($rows, 0, $limit), 'has_more' => $more, 'next_offset' => $more ? $offset + $limit : null];
    }

    private static function mdlWhere(): string
    {
        $cats = "'" . implode("','", self::MDL_CATEGORIES) . "'";
        return "(f.category IN ($cats) OR (f.doc_code IS NOT NULL AND f.doc_code <> '' AND f.category <> 'letter'))";
    }

    private static function row(array $r): array
    {
        foreach (['version_no', 'size', 'comments', 'open_comments', 'doc_date', 'reply_due', 'planned_at', 'locked_until',
                     'created_at', 'updated_at', 'versions', 'needs_review', 'sheet_no', 'parts_count', 'sheets'] as $k) {
            if (array_key_exists($k, $r) && $r[$k] !== null) {
                $r[$k] = (int)$r[$k];
            }
        }
        if (array_key_exists('locked_until', $r) && (int)$r['locked_until'] <= Auth::now()) {
            $r['locked_by'] = null;
            $r['locked_until'] = null;
        }
        if (array_key_exists('version_no', $r)) {
            $r['planned_only'] = $r['version_no'] === 0;
        }
        return Util::withTime($r);
    }

    /** Counts for the file manager: per category, open letters, open comments, uncategorized, planned. */
    public static function overview(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $pdo = Db::pdo();
        // 2.1: counts are official files: document parts are counted in "parts", the AI workspace in "workspace"
        $wsLike = strtr(rtrim((string)DocRules::forProject($a->userId, $pid)['workspace'], '/') . '/', ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']) . '%';
        $st = $pdo->prepare('SELECT category, COUNT(*) AS n, COALESCE(SUM(size), 0) AS bytes FROM files
                              WHERE user_id = ? AND project_id = ? AND deleted = 0 AND version_no > 0 AND doc_parent_id IS NULL AND path NOT LIKE ? GROUP BY category');
        $st->execute([$a->userId, $pid, $wsLike]);
        $wsq = $pdo->prepare('SELECT COUNT(*) FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0 AND version_no > 0 AND path LIKE ?');
        $wsq->execute([$a->userId, $pid, $wsLike]);
        $workspaceCount = (int)$wsq->fetchColumn();
        $cats = array_fill_keys(self::CATEGORIES, ['count' => 0, 'bytes' => 0]);
        $total = 0;
        foreach ($st->fetchAll() as $r) {
            $cats[$r['category']] = ['count' => (int)$r['n'], 'bytes' => (int)$r['bytes']];
            $total += (int)$r['n'];
        }
        $one = function (string $sql) use ($pdo, $a, $pid): int {
            $s = $pdo->prepare($sql);
            $s->execute([$a->userId, $pid]);
            return (int)$s->fetchColumn();
        };
        $now = Auth::now();
        return [
            'total' => $total,
            'categories' => $cats,
            'open_letters' => $one("SELECT COUNT(*) FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0
                                     AND category = 'letter' AND letter_state = 'open'"),
            'overdue_letters' => $one("SELECT COUNT(*) FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0
                                     AND category = 'letter' AND letter_state = 'open' AND reply_due IS NOT NULL AND reply_due < $now"),
            'open_comments' => $one("SELECT COUNT(*) FROM file_comments c JOIN files f ON f.id = c.file_id
                                     WHERE c.user_id = ? AND f.project_id = ? AND f.deleted = 0 AND c.deleted = 0 AND c.status = 'open'"),
            'all_comments' => $one('SELECT COUNT(*) FROM file_comments c JOIN files f ON f.id = c.file_id
                                     WHERE c.user_id = ? AND f.project_id = ? AND f.deleted = 0 AND c.deleted = 0'),
            // 2.1: one document = its primary row; native files and sheets (parts) are counted in "parts"
            'documents' => $one('SELECT COUNT(*) FROM files f WHERE f.user_id = ? AND f.project_id = ? AND f.deleted = 0
                                 AND f.doc_parent_id IS NULL AND ' . self::mdlWhere()),
            'parts' => $one('SELECT COUNT(*) FROM files f WHERE f.user_id = ? AND f.project_id = ? AND f.deleted = 0
                             AND f.doc_parent_id IS NOT NULL'),
            'planned' => $one('SELECT COUNT(*) FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0 AND version_no = 0'),
            'workspace' => $workspaceCount,
            'files' => $total, // real files with at least one version; planned MDL rows are counted only in "planned"
            // "other" chosen on purpose is a category like any other; only files nobody has categorized need attention
            'uncategorized' => $one('SELECT COUNT(*) FROM files f WHERE f.user_id = ? AND f.project_id = ? AND f.deleted = 0
                                     AND f.version_no > 0 AND ' . self::UNCATEGORIZED_SQL),
        ];
    }

    /** Review comments of a whole project (default: open ones), newest first, with their document. */
    public static function projectComments(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $status = (string)($in['status'] ?? 'open');
        $where = 'c.user_id = ? AND f.project_id = ? AND f.deleted = 0 AND c.deleted = 0';
        $args = [$a->userId, $pid];
        if ($status !== 'all') {
            if (!in_array($status, ['open', 'resolved'], true)) {
                throw new HttpError(400, 'status must be open, resolved or all');
            }
            $where .= ' AND c.status = ?';
            $args[] = $status;
        }
        $limit = max(1, min(500, (int)($in['limit'] ?? 200)));
        $offset = max(0, (int)($in['offset'] ?? 0));
        $st = Db::pdo()->prepare("SELECT c.id, c.file_id, c.version_no, c.author, c.body, c.status, c.created_at, c.updated_at,
                                         f.path, f.category, f.doc_code, f.doc_title, f.revision, f.doc_status
                                    FROM file_comments c JOIN files f ON f.id = c.file_id
                                   WHERE $where ORDER BY c.created_at DESC LIMIT " . ($limit + 1) . " OFFSET $offset");
        $st->execute($args);
        $rows = array_map([self::class, 'row'], $st->fetchAll());
        $more = count($rows) > $limit;
        return ['comments' => array_slice($rows, 0, $limit), 'has_more' => $more, 'next_offset' => $more ? $offset + $limit : null];
    }

    /**
     * MDL: every document of the project with its latest state: codes, title, discipline, revision, status,
     * versions, first/last issue, last event (what, who, when), open comments, planned date and whether it is late.
     */
    public static function mdl(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        $p = Projects::get($a, $pid);
        $rules = DocRules::forProject($a->userId, $pid);
        // 2.1: one row per document (the primary file); its native files and sheets are listed as parts
        $where = 'f.user_id = ? AND f.project_id = ? AND f.deleted = 0 AND f.doc_parent_id IS NULL AND ' . self::mdlWhere();
        $args = [$a->userId, $pid];
        if (!empty($in['discipline'])) {
            $where .= ' AND f.discipline = ?';
            $args[] = (string)$in['discipline'];
        }
        if (!empty($in['status'])) {
            $where .= ' AND f.doc_status = ?';
            $args[] = (string)$in['status'];
        }
        $compact = array_key_exists('compact', $in) ? (bool)$in['compact'] : $a->isAgent();
        $limit = max(1, min(1000, (int)($in['limit'] ?? 200)));
        $offset = max(0, (int)($in['offset'] ?? 0));
        $st = Db::pdo()->prepare('SELECT ' . self::OUT_COLS . ",
                    (SELECT COUNT(*) FROM file_comments c WHERE c.file_id = f.id AND c.deleted = 0) AS comments,
                    (SELECT COUNT(*) FROM file_comments c WHERE c.file_id = f.id AND c.deleted = 0 AND c.status = 'open') AS open_comments,
                    (SELECT MIN(e.created_at) FROM doc_events e WHERE e.file_id = f.id AND (e.event = 'transmittal'
                        OR (e.event = 'status' AND e.to_value = 'issued'))) AS first_issued_at,
                    (SELECT MAX(e.created_at) FROM doc_events e WHERE e.file_id = f.id AND (e.event = 'transmittal'
                        OR (e.event = 'status' AND e.to_value = 'issued'))) AS last_issued_at,
                    (SELECT e.transmittal FROM doc_events e WHERE e.file_id = f.id AND e.transmittal IS NOT NULL
                        ORDER BY e.created_at DESC, e.id DESC LIMIT 1) AS last_transmittal
               FROM files f WHERE $where ORDER BY f.doc_code IS NULL, f.doc_code, f.path LIMIT 5000");
        $st->execute($args);
        $now = Auth::now();
        $metadata = FileMetadata::project($a->userId, $pid);
        $all = [];
        $byStatus = [];
        $late = 0;
        $needsReview = 0;
        foreach ($st->fetchAll() as $r) {
            if (FileBrowser::isWorkspace(FileMetadata::decorate($r, $metadata), $rules)) {
                continue; // AI workspace and working drafts are not documents
            }
            $r['late'] = $r['planned_at'] !== null && (int)$r['planned_at'] < $now
                && in_array($r['doc_status'] ?? 'draft', ['planned', 'draft', null], true);
            $byStatus[$r['doc_status'] ?? 'none'] = ($byStatus[$r['doc_status'] ?? 'none'] ?? 0) + 1;
            $late += $r['late'] ? 1 : 0;
            $needsReview += (int)($r['needs_review'] ?? 0) ? 1 : 0;
            $all[] = $r;
        }
        $total = count($all);
        $page = array_slice($all, $offset, $limit);
        $parts = self::partsOf($a->userId, array_column($page, 'id'));
        $tokens = $compact ? [] : Usage::perFile($a->userId, array_column($page, 'id'));
        $signers = $compact ? [] : Signers::namesForProject($a->userId, $p['id'], $page);
        $issues = $compact ? [] : DocRevisions::latest(array_column($page, 'id'));
        $docs = [];
        foreach ($page as $r) {
            $own = $parts[$r['id']] ?? [];
            $ext = strtolower(pathinfo((string)$r['path'], PATHINFO_EXTENSION));
            $formats = array_values(array_unique(array_filter([(int)$r['version_no'] > 0 ? $ext : '', ...array_column($own, 'ext')], 'strlen')));
            $sheetNos = array_unique(array_filter(array_column($own, 'sheet_no'), fn ($n) => $n !== null));
            $sheets = max((int)$r['version_no'] > 0 || $own ? 1 : 0, count($sheetNos));
            if ($compact) {
                $docs[] = ['id' => $r['id'], 'code' => $r['doc_code'], 'title' => $r['doc_title'],
                    'discipline' => FileBrowser::disciplineKey($r['discipline'], $rules) ?? $r['discipline'],
                    'type' => FileBrowser::typeKey($rules, $r['doc_code']), 'revision' => $r['revision'], 'status' => $r['doc_status'],
                    'version' => (int)$r['version_no'], 'path' => (int)$r['version_no'] > 0 ? $r['path'] : null,
                    'parts_count' => count($own), 'late' => $r['late']];
                continue;
            }
            foreach (['first_issued_at', 'last_issued_at'] as $k) {
                $r[$k] = $r[$k] === null ? null : (int)$r[$k];
            }
            $r['last_event'] = self::timeline($a, $r['id'], 1)[0] ?? null;
            $r = self::row($r);
            $r['type'] = FileBrowser::typeKey($rules, $r['doc_code']);
            $r['parts'] = $own;
            $r['parts_count'] = count($own);
            $r['formats'] = $formats;
            $r['sheets'] = $sheets;
            $r['tokens'] = $tokens[$r['id']] ?? 0;
            $r['signers'] = $signers[$r['id']] ?? null;
            $i = $issues[$r['id']] ?? null;
            $r['last_issue'] = $i ? array_intersect_key($i, array_flip(['revision', 'purpose', 'purpose_label', 'review_code', 'review_effect', 'reply_due', 'waiting', 'reply_overdue'])) : null;
            $r['needs_review'] = (bool)(int)($r['needs_review'] ?? 0);
            $docs[] = $r;
        }
        $more = $offset + $limit < $total;
        $out = ['project' => ['id' => $p['id'], 'name' => $p['name'], 'code' => $p['code'] ?? null],
            'documents' => $docs, 'count' => $total, 'returned' => count($docs), 'offset' => $offset, 'limit' => $limit,
            'has_more' => $more, 'next_offset' => $more ? $offset + $limit : null, 'compact' => $compact,
            'by_status' => $byStatus, 'late' => $late, 'needs_review' => $needsReview];
        if (!$compact) {
            $out['tokens'] = array_sum($tokens);
            $out['signer_labels'] = Signers::labels($a->userId);
        }
        return $out;
    }

    /** Parts (native files, sheets) of primary document rows: parent id => list of light rows. */
    public static function partsOf(int $uid, array $ids): array
    {
        if (!$ids) return [];
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $st = Db::pdo()->prepare('SELECT id, doc_parent_id, path, part_kind, sheet_no, version_no FROM files
                                       WHERE user_id = ? AND deleted = 0 AND doc_parent_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
                                       ORDER BY part_kind <> \'native\', sheet_no, path');
            $st->execute([$uid, ...$chunk]);
            foreach ($st->fetchAll() as $r) {
                $out[$r['doc_parent_id']][] = ['id' => $r['id'], 'path' => $r['path'], 'ext' => strtolower(pathinfo($r['path'], PATHINFO_EXTENSION)),
                    'part_kind' => $r['part_kind'], 'sheet_no' => $r['sheet_no'] === null ? null : (int)$r['sheet_no'], 'version_no' => (int)$r['version_no']];
            }
        }
        return $out;
    }

    /** Every MDL row with full fields (pages of 1000), for exports and forecasts. */
    public static function mdlAll(Actor $a, array $in): array
    {
        $first = self::mdl($a, ['compact' => false, 'limit' => 1000, 'offset' => 0] + $in);
        $docs = $first['documents'];
        $next = $first['next_offset'];
        while ($next !== null) {
            $page = self::mdl($a, ['compact' => false, 'limit' => 1000, 'offset' => $next] + $in);
            array_push($docs, ...$page['documents']);
            $next = $page['next_offset'];
        }
        $first['documents'] = $docs;
        $first['returned'] = count($docs);
        $first['has_more'] = false;
        $first['next_offset'] = null;
        return $first;
    }

    /**
     * MDR: the history of documents, newest first — every version upload, revision and status change,
     * transmittal, note and review comment (one document with file_id, or the whole project).
     */
    public static function mdr(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        if (!empty($in['file_id'])) {
            $f = FileStore::resolve($a, $in);
            return ['file' => self::row(array_intersect_key($f, array_flip(['id', 'project_id', 'path', 'category', 'doc_code',
                'client_doc_code', 'doc_title', 'revision', 'doc_status', 'discipline', 'planned_at', 'version_no', 'updated_at']))),
                'events' => self::timeline($a, $f['id'], max(1, min(1000, (int)($in['limit'] ?? 500))))];
        }
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $limit = max(1, min(500, (int)($in['limit'] ?? 200)));
        $offset = max(0, (int)($in['offset'] ?? 0));
        $rows = self::events($a, 'f.project_id = ? AND ' . self::mdlWhere(), [$pid], $limit + 1, $offset);
        $more = count($rows) > $limit;
        return ['events' => array_slice($rows, 0, $limit), 'has_more' => $more, 'next_offset' => $more ? $offset + $limit : null];
    }

    /** @return list<array> newest first */
    private static function timeline(Actor $a, string $fileId, int $limit): array
    {
        return self::events($a, 'f.id = ?', [$fileId], $limit, 0);
    }

    private static function events(Actor $a, string $fileWhere, array $fileArgs, int $limit, int $offset): array
    {
        $base = "f.user_id = ? AND f.deleted = 0 AND $fileWhere";
        $cols = 'f.id AS file_id, f.path, f.doc_code, f.doc_title';
        $sql = "SELECT * FROM (
            SELECT $cols, _utf8mb4'version' COLLATE utf8mb4_unicode_ci AS event, v.version_no, v.revision, NULL AS from_value,
                   CAST(v.size AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci AS to_value,
                   NULL AS transmittal, v.message AS note, v.author, v.created_at, CONCAT('v', v.id) AS eid
              FROM file_versions v JOIN files f ON f.id = v.file_id WHERE $base
            UNION ALL
            SELECT $cols, e.event, e.version_no, e.revision, e.from_value, e.to_value, e.transmittal, e.note, e.author,
                   e.created_at, CONCAT('e', e.id) AS eid
              FROM doc_events e JOIN files f ON f.id = e.file_id WHERE $base
            UNION ALL
            SELECT $cols, _utf8mb4'comment' COLLATE utf8mb4_unicode_ci AS event, c.version_no, NULL, NULL, c.status, NULL, c.body, c.author, c.created_at,
                   CONCAT('c', c.id) AS eid
              FROM file_comments c JOIN files f ON f.id = c.file_id WHERE $base AND c.deleted = 0
          ) x ORDER BY created_at DESC, eid DESC LIMIT $limit OFFSET $offset";
        $args = [];
        for ($i = 0; $i < 3; $i++) {
            array_push($args, $a->userId, ...$fileArgs);
        }
        $st = Db::pdo()->prepare($sql);
        $st->execute($args);
        return array_map(function ($r) {
            unset($r['eid']);
            $r['version_no'] = $r['version_no'] === null ? null : (int)$r['version_no'];
            $r['created_at'] = (int)$r['created_at'];
            if ($r['event'] === 'comment') {
                $r['note'] = mb_substr((string)$r['note'], 0, 500);
            }
            return Util::withTime($r);
        }, $st->fetchAll());
    }

    /** MDL as CSV (opens in Excel; UTF-8 with BOM). */
    public static function mdlCsv(Actor $a, string $pid): never
    {
        $m = self::mdlAll($a, ['project_id' => $pid]);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="MDL-' . preg_replace(
            '/[^A-Za-z0-9_-]+/',
            '_',
            (string)($m['project']['code'] ?: 'project')
        ) . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv(
            $out,
            ['Code', 'Client code', 'Title', 'Discipline', 'Category', 'Rev', 'Status', 'Version', 'Planned',
            'First issued', 'Last issued', 'Last transmittal', 'Open comments', 'Prepared by', 'Checked by', 'Approved by', 'Last event',
            'Last event at', 'File', 'Formats', 'Parts'],
            ',',
            '"',
            ''
        );
        $d = fn ($v) => $v ? date('Y-m-d', intdiv((int)$v, 1000)) : '';
        foreach ($m['documents'] as $r) {
            $e = $r['last_event'];
            fputcsv(
                $out,
                [$r['doc_code'], $r['client_doc_code'], $r['doc_title'], $r['discipline'], $r['category'], $r['revision'],
                $r['doc_status'], $r['version_no'], $d($r['planned_at']), $d($r['first_issued_at']), $d($r['last_issued_at']),
                $r['last_transmittal'], $r['open_comments'], $r['signers']['author'] ?? '', $r['signers']['reviewer'] ?? '',
                $r['signers']['approver'] ?? '', $e ? $e['event'] . ($e['to_value'] ? ': ' . $e['to_value'] : '') : '', $e ? date('Y-m-d H:i', intdiv($e['created_at'], 1000)) : '', $r['planned_only'] ? '' : $r['path'],
                implode(' ', $r['formats']), $r['parts_count']],
                ',',
                '"',
                ''
            );
        }
        fclose($out);
        exit;
    }

    /** One document: register fields, all versions with revision labels, comments and the full timeline. */
    public static function detail(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a, $in);
        $v = Db::pdo()->prepare('SELECT version_no, revision, size, author, message, created_at FROM file_versions
                                  WHERE file_id = ? ORDER BY version_no DESC');
        $v->execute([$f['id']]);
        return [
            'file' => self::row(array_intersect_key($f, array_flip(['id', 'project_id', 'path', 'category', 'doc_code',
                'client_doc_code', 'doc_title', 'revision', 'doc_status', 'direction', 'party', 'doc_date', 'letter_state',
                'reply_due', 'discipline', 'planned_at', 'version_no', 'size', 'updated_at', 'needs_review', 'needs_review_reason',
                'reply_draft']))) + ['doc_lang' => Signers::langOf($f), 'doc_lang_set' => $f['doc_lang'] ?? null],
            'versions' => array_map([Util::class, 'withTime'], $v->fetchAll()),
            'comments' => self::comments($a, $f['id']),
            'events' => self::timeline($a, $f['id'], 300),
            'links' => Insights::links($a, $f['id']),
            'usage' => Usage::detail($a->userId, $f['id'], null),
            'signers' => Signers::forFile($a->userId, $f),
            'signer_labels' => Signers::labels($a->userId),
        ];
    }

    public static function addComment(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a, $in);
        $id = Sync::uuid();
        $now = Auth::now();
        $ver = isset($in['version']) ? (int)$in['version'] : (int)$f['version_no'];
        Db::pdo()->prepare('INSERT INTO file_comments (id, user_id, file_id, version_no, author, body, status, created_at, updated_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $a->userId, $f['id'], $ver, $a->name, Util::str($in, 'body', 20000, true), 'open', $now, $now]);
        History::log($a, $f['project_id'], null, 'document_comment', $f['path'] . ' v' . $ver . ': '
            . mb_substr((string)$in['body'], 0, 200));
        return ['comment_id' => $id];
    }

    public static function setCommentStatus(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $cid = Util::id($in, 'comment_id');
        $st = Db::pdo()->prepare('SELECT c.*, f.project_id, f.path, f.revision FROM file_comments c JOIN files f ON f.id = c.file_id
                                   WHERE c.id = ? AND c.user_id = ? AND c.deleted = 0');
        $st->execute([$cid, $a->userId]);
        $c = $st->fetch();
        if (!$c) {
            throw new HttpError(404, 'comment not found');
        }
        $a->requireProject($c['project_id']);
        $status = (string)($in['status'] ?? '');
        if (!in_array($status, ['open', 'resolved'], true)) {
            throw new HttpError(400, 'status must be open or resolved');
        }
        Db::pdo()->prepare('UPDATE file_comments SET status = ?, updated_at = ? WHERE id = ?')->execute([$status, Auth::now(), $cid]);
        if ($status !== $c['status']) {
            self::event(
                $a,
                ['id' => $c['file_id'], 'project_id' => $c['project_id'], 'revision' => $c['revision'],
                'version_no' => $c['version_no']],
                $status === 'resolved' ? 'comment_resolved' : 'comment_reopened',
                null,
                null,
                mb_substr((string)$c['body'], 0, 300)
            );
        }
        History::log($a, $c['project_id'], null, 'document_comment', $c['path'] . ': comment ' . $status);
        return ['ok' => true];
    }

    private static function comments(Actor $a, string $fileId): array
    {
        $st = Db::pdo()->prepare('SELECT id, version_no, author, body, status, created_at, updated_at FROM file_comments
                                   WHERE file_id = ? AND user_id = ? AND deleted = 0 ORDER BY created_at');
        $st->execute([$fileId, $a->userId]);
        return array_map([Util::class, 'withTime'], $st->fetchAll());
    }
}
