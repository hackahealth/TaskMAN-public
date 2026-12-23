<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 3.0 stage 2: the revision register. One row per formal issue of a document (revision + purpose), with the transmittal
 * that carried it, the reply deadline and the answer of the client (review code, letter / comment sheet number, files).
 * Transmittals and the client portal fill it by themselves; an answer that came by letter or e-mail is recorded here.
 */
final class DocRevisions
{
    /** Used until the project has review codes of its own (portal_save_settings). */
    public const CODES = [['code' => 'A', 'label' => 'تأیید', 'effect' => 'approved'], ['code' => 'B', 'label' => 'تأیید با نظر', 'effect' => 'approved_with_comments'],
        ['code' => 'C', 'label' => 'اصلاح و ارسال مجدد', 'effect' => 'revise'], ['code' => 'D', 'label' => 'رد', 'effect' => 'rejected'],
        ['code' => 'I', 'label' => 'جهت اطلاع', 'effect' => 'info']];
    private const FINAL = ['for_construction', 'as_built'];
    /** Purposes the client answers with a review code. */
    private const ANSWERED = ['for_review', 'for_approval'];

    public static function table(): string
    {
        return "CREATE TABLE IF NOT EXISTS doc_revisions (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL, file_id CHAR(36) NOT NULL,
            version_no INT NOT NULL, revision VARCHAR(16) NOT NULL DEFAULT '', purpose VARCHAR(24) NOT NULL,
            change_note VARCHAR(1000) NULL, transmittal VARCHAR(64) NULL, issued_at BIGINT NOT NULL, reply_due BIGINT NULL,
            review_code VARCHAR(16) NULL, review_effect VARCHAR(24) NULL, review_label VARCHAR(255) NULL, reviewed_at BIGINT NULL,
            review_ref VARCHAR(128) NULL, review_note TEXT NULL, review_files TEXT NULL, review_source VARCHAR(8) NULL,
            reviewed_by VARCHAR(128) NULL, created_by VARCHAR(64) NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            INDEX(file_id,issued_at), INDEX(project_id,issued_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }

    /** Creates the table and fills it from the transmittals and portal answers that already exist. */
    public static function migrate(): void
    {
        $pdo = Db::pdo();
        $pdo->exec(self::table());
        if ($pdo->query('SELECT 1 FROM doc_revisions LIMIT 1')->fetchColumn()) {
            return;
        }
        $known = array_flip($pdo->query('SELECT id FROM files WHERE deleted=0')->fetchAll(\PDO::FETCH_COLUMN));
        foreach ($pdo->query('SELECT * FROM transmittals ORDER BY created_at')->fetchAll() as $t) {
            foreach (json_decode((string)$t['items'], true) ?: [] as $i) {
                if (isset($known[$i['file_id'] ?? ''])) {
                    self::register((int)$t['user_id'], $t['project_id'], $i['file_id'], (int)($i['version'] ?? 1), $i['revision'] ?? null,
                        (string)$t['purpose'], ['transmittal' => $t['number'], 'issued_at' => (int)$t['created_at'], 'created_by' => $t['author']]);
                }
            }
        }
        $sheets = $pdo->query("SELECT s.*,r.version_no,r.revision,r.purpose,r.transmittal_no,r.released_at,p.portal FROM portal_sheets s
            JOIN portal_releases r ON r.id=s.release_id JOIN projects p ON p.id=s.project_id WHERE s.decision IS NOT NULL AND s.decision<>'' ORDER BY s.created_at")->fetchAll();
        foreach ($sheets as $s) {
            $code = Portal::codeOf(Portal::config($s), $s['decision']);
            if ($code && isset($known[$s['file_id']])) {
                self::fromPortal((int)$s['user_id'], $s['project_id'], $s['file_id'], $s, $code, $s['note'], $s['attach_file_id'], 'درگاه کارفرما', (int)$s['created_at']);
            }
        }
    }

    // ------------------------------------------------------------------ writing

    /** One row per file + revision + purpose; sending the same issue again keeps the first row (and fills what was empty). */
    private static function register(int $uid, string $pid, string $fid, int $version, ?string $revision, string $purpose, array $x): string
    {
        $revision = mb_substr((string)$revision, 0, 16);
        $q = Db::pdo()->prepare("SELECT * FROM doc_revisions WHERE file_id=? AND revision=? AND purpose=? AND (revision<>'' OR version_no=?) LIMIT 1");
        $q->execute([$fid, $revision, $purpose, $version]);
        $row = $q->fetch();
        if ($row) {
            $set = array_filter(['version_no' => max((int)$row['version_no'], $version)] + array_intersect_key($x, array_flip(['transmittal', 'reply_due', 'change_note'])),
                fn ($v, $k) => $k === 'version_no' || ($v !== null && $row[$k] === null), ARRAY_FILTER_USE_BOTH);
            Contracts::write('doc_revisions', $set + ['updated_at' => Auth::now()], $row['id']);
            return $row['id'];
        }
        $id = Sync::uuid();
        $now = Auth::now();
        Contracts::write('doc_revisions', ['id' => $id, 'user_id' => $uid, 'project_id' => $pid, 'file_id' => $fid, 'version_no' => $version,
            'revision' => $revision, 'purpose' => $purpose, 'transmittal' => $x['transmittal'] ?? null, 'issued_at' => $x['issued_at'] ?? $now,
            'reply_due' => $x['reply_due'] ?? null, 'change_note' => $x['change_note'] ?? null,
            'created_by' => mb_substr((string)($x['created_by'] ?? ''), 0, 64), 'created_at' => $now, 'updated_at' => $now]);
        return $id;
    }

    /** A document left with a transmittal. */
    public static function sent(Actor $a, array $f, string $purpose, string $transmittal, ?int $replyDue): void
    {
        self::register($a->userId, $f['project_id'], $f['id'], (int)$f['version_no'], $f['revision'], $purpose,
            ['transmittal' => $transmittal, 'reply_due' => $replyDue, 'created_by' => $a->name]);
    }

    /** A document was put on the client portal: an issue of its own unless a transmittal already registered this version. */
    public static function published(Actor $a, array $f, ?array $tr): void
    {
        $q = Db::pdo()->prepare('SELECT 1 FROM doc_revisions WHERE file_id=? AND version_no=? AND revision=? LIMIT 1');
        $q->execute([$f['id'], $f['version_no'], (string)$f['revision']]);
        if (!$q->fetchColumn()) {
            self::register($a->userId, $f['project_id'], $f['id'], (int)$f['version_no'], $f['revision'], $tr['purpose'] ?? 'for_review',
                ['transmittal' => $tr['number'] ?? null, 'created_by' => $a->name]);
        }
    }

    /** The client answered on the portal: $rel = the released version (version_no, revision, purpose, transmittal_no, released_at). */
    public static function fromPortal(int $uid, string $pid, string $fid, array $rel, array $code, ?string $note, ?string $file, string $who, ?int $at = null): void
    {
        $q = Db::pdo()->prepare('SELECT id FROM doc_revisions WHERE file_id=? AND version_no=? AND revision=? ORDER BY issued_at DESC,created_at DESC LIMIT 1');
        $q->execute([$fid, $rel['version_no'], (string)$rel['revision']]);
        $id = $q->fetchColumn() ?: self::register($uid, $pid, $fid, (int)$rel['version_no'], $rel['revision'], $rel['purpose'] ?: 'for_review',
            ['transmittal' => $rel['transmittal_no'], 'issued_at' => (int)$rel['released_at'], 'created_by' => $who]);
        self::answer($id, $code, ['review_note' => $note, 'review_files' => $file ? json_encode([$file]) : null, 'review_source' => 'portal',
            'reviewed_by' => mb_substr($who, 0, 128), 'reviewed_at' => $at ?? Auth::now()]);
    }

    private static function answer(string $id, array $code, array $x): void
    {
        Contracts::write('doc_revisions', $x + ['review_code' => (string)$code['code'], 'review_effect' => $code['effect'],
            'review_label' => $code['label'], 'updated_at' => Auth::now()], $id);
    }

    private static function codes(array $project): array
    {
        return Portal::config($project)['review_codes'] ?: self::CODES;
    }

    /** Register a formal issue that has no transmittal, optionally naming the new revision of the uploaded file. */
    public static function issue(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $f = self::file($a, $in, true);
            $purpose = (string)($in['purpose'] ?? '');
            if (!isset(Transmittals::PURPOSES[$purpose])) {
                throw new HttpError(422, 'purpose must be one of ' . implode(', ', array_keys(Transmittals::PURPOSES)));
            }
            if ((int)$f['version_no'] === 0) {
                throw new HttpError(409, 'this document has no file yet');
            }
            $rev = array_key_exists('revision', $in) ? trim((string)$in['revision']) : (string)$f['revision'];
            if ($rev === '') {
                throw new HttpError(422, 'give the revision of this issue');
            }
            $q = Db::pdo()->prepare("SELECT 1 FROM doc_revisions WHERE file_id=? AND revision=? AND review_effect IN ('revise','rejected') LIMIT 1");
            $q->execute([$f['id'], $rev]);
            if ($q->fetchColumn()) {
                throw new HttpError(409, "revision $rev was returned by the client; issue a new revision");
            }
            DocumentQa::requirePassed($a, $f['id'], (int)$f['version_no']);
            $set = $rev !== (string)$f['revision'] ? ['revision' => $rev] : [];
            if ($f['doc_status'] !== 'approved' || $set) {
                $set['doc_status'] = in_array($purpose, self::ANSWERED, true) ? 'for_review' : 'issued';
            }
            Documents::setInfo($a, ['file_id' => $f['id'], 'note' => 'صدور Rev ' . $rev . ' — ' . Transmittals::PURPOSES[$purpose]] + $set);
            $id = self::register($a->userId, $f['project_id'], $f['id'], (int)$f['version_no'], $rev, $purpose, ['created_by' => $a->name,
                'issued_at' => Util::time($in['issued_at'] ?? null), 'reply_due' => Util::time($in['reply_due'] ?? null), 'change_note' => Util::str($in, 'change_note', 1000)]);
            return ['issue_id' => $id] + self::get($a, ['file_id' => $f['id']]);
        });
    }

    /** The answer of the client that came by letter, e-mail or meeting. It moves progress and money, so a person records it. */
    public static function review(Actor $a, array $in): array
    {
        if ($a->isAgent()) {
            throw new HttpError(403, 'recording the review result of the client requires a human');
        }
        return Atomic::run($a->userId, function () use ($a, $in) {
            $f = self::file($a, $in, true);
            $rows = self::rows('file_id=?', [$f['id']]);
            $id = Util::id($in, 'issue_id', false) ?? ($rows[0]['id'] ?? null);
            $row = array_column($rows, null, 'id')[$id] ?? null;
            if (!$row) {
                throw new HttpError($rows ? 404 : 409, $rows ? 'issue not found' : 'this document has not been issued yet');
            }
            $codes = array_column(self::codes(Projects::get($a, $f['project_id'])), null, 'code');
            $code = $codes[(string)($in['code'] ?? '')] ?? null;
            if (!$code) {
                throw new HttpError(422, 'code must be one of ' . implode(', ', array_keys($codes)));
            }
            $note = Util::str($in, 'note', 5000);
            $files = array_values(array_unique(array_map('strval', (array)($in['file_ids'] ?? []))));
            foreach ($files as $x) {
                Contracts::fileIn($a, $x, $f['project_id']);
            }
            if (in_array($code['effect'], ['revise', 'rejected'], true) && $note === null && !$files) {
                throw new HttpError(422, 'comments or the comment sheet are required for this code');
            }
            self::answer($id, $code, ['reviewed_at' => Util::time($in['reviewed_at'] ?? null) ?? Auth::now(), 'review_ref' => Util::str($in, 'ref', 128),
                'review_note' => $note, 'review_files' => $files ? json_encode($files) : null, 'review_source' => 'staff', 'reviewed_by' => mb_substr($a->name, 0, 128)]);
            $info = ['file_id' => $f['id'], 'note' => 'نتیجهٔ بررسی Rev ' . ($row['revision'] ?? '—') . ' — کد ' . $code['code'] . ' (' . $code['label'] . ')'
                . (($r = Util::str($in, 'ref', 128)) ? " — $r" : '')];
            $status = Portal::statusFor($code['effect']);
            if ($id === $rows[0]['id'] && $status !== null && $status !== $f['doc_status']) {
                $info['doc_status'] = $status; // an answer to an older issue never changes the state of the document
            }
            Documents::setInfo($a, $info);
            return self::get($a, ['file_id' => $f['id']]);
        });
    }

    // ------------------------------------------------------------------ reading

    private static function file(Actor $a, array $in, bool $write): array
    {
        $a->require($write ? 'write' : 'read');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a, $in);
        if ($write) {
            $a->requireLevel($f['project_id'], 'editor');
        }
        return $f;
    }

    /** Newest issue first. */
    private static function rows(string $where, array $args, int $limit = 1000): array
    {
        $q = Db::pdo()->prepare("SELECT * FROM doc_revisions WHERE $where ORDER BY issued_at DESC,created_at DESC,id LIMIT $limit");
        $q->execute($args);
        $now = Auth::now();
        return array_map(function ($r) use ($now) {
            unset($r['user_id']);
            foreach (['version_no', 'issued_at', 'reply_due', 'reviewed_at', 'created_at', 'updated_at'] as $k) {
                $r[$k] = $r[$k] === null ? null : (int)$r[$k];
            }
            $r['revision'] = $r['revision'] === '' ? null : $r['revision'];
            $r['purpose_label'] = Transmittals::PURPOSES[$r['purpose']] ?? $r['purpose'];
            $r['review_files'] = json_decode((string)$r['review_files'], true) ?: [];
            $r['waiting'] = $r['review_code'] === null && in_array($r['purpose'], self::ANSWERED, true);
            $r['reply_overdue'] = $r['waiting'] && $r['reply_due'] !== null && $r['reply_due'] < $now;
            return Util::withTime($r);
        }, $q->fetchAll());
    }

    public static function get(Actor $a, array $in): array
    {
        $f = self::file($a, $in, false);
        $rows = self::rows('file_id=?', [$f['id']]);
        foreach ($rows as $i => &$r) {
            $r['current'] = $i === 0;
            $r['waiting'] = $r['waiting'] && $i === 0; // an issue replaced by a newer one waits for nobody
            $r['reply_overdue'] = $r['reply_overdue'] && $i === 0;
        }
        unset($r);
        return ['file_id' => $f['id'], 'doc_code' => $f['doc_code'], 'client_doc_code' => $f['client_doc_code'], 'title' => $f['doc_title'],
            'revision' => $f['revision'], 'status' => $f['doc_status'], 'issues' => $rows, 'purposes' => Transmittals::PURPOSES,
            'review_codes' => array_map(fn ($c) => ['code' => (string)$c['code'], 'label' => $c['label'], 'effect' => $c['effect']], self::codes(Projects::get($a, $f['project_id'])))];
    }

    /** Latest issue of each document: file id => row. */
    public static function latest(array $files): array
    {
        $out = [];
        foreach (array_chunk($files, 500) as $chunk) {
            foreach (self::rows('file_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')', $chunk, 100000) as $r) {
                $out[$r['file_id']] ??= $r;
            }
        }
        return $out;
    }

    /**
     * Steps of progress each document has reached: file id => [issued|commented|resubmitted|approved|final => true].
     * Documents that never went through the register count by the status a person gave them.
     */
    public static function reached(array $files): array
    {
        $out = [];
        $pdo = Db::pdo();
        foreach (array_chunk(array_values(array_unique($files)), 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $q = $pdo->prepare("SELECT file_id,version_no,revision,purpose,review_effect FROM doc_revisions WHERE file_id IN ($marks) ORDER BY issued_at,created_at,id");
            $q->execute($chunk);
            $returned = [];
            foreach ($q->fetchAll() as $r) {
                $id = $r['file_id'];
                $key = $r['revision'] !== '' ? $r['revision'] : 'v' . $r['version_no'];
                $out[$id]['issued'] = true;
                if (isset($returned[$id]) && $returned[$id] !== $key) {
                    $out[$id]['resubmitted'] = true;
                }
                if (in_array($r['purpose'], self::FINAL, true)) {
                    $out[$id]['final'] = true;
                }
                if ($r['review_effect'] !== null && $r['review_effect'] !== 'info') {
                    $out[$id]['commented'] = true;
                    $returned[$id] ??= $key;
                    if (in_array($r['review_effect'], ['approved', 'approved_with_comments'], true)) {
                        $out[$id]['approved'] = true;
                    }
                }
            }
            $registered = $out;
            $q = $pdo->prepare("SELECT file_id,to_value FROM doc_events WHERE file_id IN ($marks) AND event='status' ORDER BY id");
            $q->execute($chunk);
            foreach ($q->fetchAll() as $e) {
                $id = $e['file_id'];
                if ($e['to_value'] === 'approved') {
                    $out[$id]['approved'] = true;
                } elseif (isset($registered[$id])) {
                    continue;
                } elseif (in_array($e['to_value'], ['issued', 'for_review'], true)) {
                    $out[$id]['issued'] = true;
                    if (isset($out[$id]['commented'])) {
                        $out[$id]['resubmitted'] = true;
                    }
                } elseif (in_array($e['to_value'], ['commented', 'rejected'], true)) {
                    $out[$id]['issued'] = $out[$id]['commented'] = true;
                }
            }
            $q = $pdo->prepare("SELECT DISTINCT file_id FROM doc_issues WHERE file_id IN ($marks) AND status='approved' AND valid_for_use=1");
            $q->execute($chunk);
            foreach ($q->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $out[$id]['final'] = true;
            }
            $q = $pdo->prepare("SELECT id FROM files WHERE id IN ($marks) AND (doc_status='void' OR deleted=1)");
            $q->execute($chunk);
            foreach ($q->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                unset($out[$id]); // a void document earns nothing
            }
        }
        return $out;
    }

    /** Compare the stored bytes of a project with the checksum taken at upload. */
    public static function verifyFiles(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $p = Projects::get($a, Util::id($in, 'project_id'));
        $limit = 200;
        $offset = max(0, (int)($in['offset'] ?? 0));
        $q = Db::pdo()->prepare('SELECT v.id,v.file_id,v.version_no,v.stored_path,v.sha256,v.store_id,f.path,f.doc_code FROM file_versions v JOIN files f ON f.id=v.file_id
            WHERE f.user_id=? AND f.project_id=? AND f.deleted=0 ORDER BY v.id LIMIT ' . ($limit + 1) . " OFFSET $offset");
        $q->execute([$a->userId, $p['id']]);
        $rows = $q->fetchAll();
        $more = count($rows) > $limit;
        $out = ['ok' => 0, 'without_checksum' => 0, 'kept_elsewhere' => 0, 'problems' => []];
        foreach (array_slice($rows, 0, $limit) as $v) {
            $bytes = Blobs::local($a->userId, $v);
            if (!is_file($bytes)) {
                if (!empty($v['store_id'])) {
                    $out['kept_elsewhere']++; // checked against its checksum whenever it is fetched
                    continue;
                }
                $why = 'missing';
            } elseif (empty($v['sha256'])) {
                $out['without_checksum']++;
                continue;
            } elseif (hash_equals(strtolower($v['sha256']), (string)hash_file('sha256', $bytes))) {
                $out['ok']++;
                continue;
            } else {
                $why = 'changed';
            }
            $out['problems'][] = ['file_id' => $v['file_id'], 'path' => $v['path'], 'doc_code' => $v['doc_code'], 'version' => (int)$v['version_no'], 'problem' => $why];
        }
        return $out + ['has_more' => $more, 'next_offset' => $more ? $offset + $limit : null];
    }

    public static function tools(): array
    {
        $s = fn (string $type, string $d, array $x = []) => ['type' => $type, 'description' => $d] + $x;
        $def = fn (string $d, array $p, array $req, bool $read, callable $run) => ['description' => $d, 'read' => $read, 'run' => $run,
            'input' => ['type' => 'object', 'properties' => (object)$p, 'required' => $req, 'additionalProperties' => false]];
        $fid = ['file_id' => $s('string', 'Document UUID')];
        return [
            'get_document_revisions' => $def('Revision register of a document: every formal issue with purpose, transmittal, reply deadline and review result of the client.',
                $fid, ['file_id'], true, fn (Actor $a, array $i) => self::get($a, $i)),
            'issue_document_revision' => $def('Register the issue of the uploaded file as a revision, without a transmittal. A revision the client returned cannot be issued again.', $fid + [
                'revision' => $s('string', 'Revision (default: current)'), 'purpose' => $s('string', 'Purpose', ['enum' => array_keys(Transmittals::PURPOSES)]),
                'change_note' => $s('string', 'What changed'), 'issued_at' => $s('string', 'Date (default now)'), 'reply_due' => $s('string', 'Reply expected by')],
                ['file_id', 'purpose'], false, fn (Actor $a, array $i) => self::issue($a, $i)),
            'record_document_review' => $def('Human only: record the review result of the client for an issue (default: the latest one). Sets the document status by the effect of the code.', $fid + [
                'issue_id' => $s('string', 'Issue of get_document_revisions'), 'code' => $s('string', 'Review code of the project (default codes A, B, C, D, I)'),
                'reviewed_at' => $s('string', 'Date of the answer'), 'ref' => $s('string', 'Letter / comment sheet number'), 'note' => $s('string', 'Comments'),
                'file_ids' => $s('array', 'Comment sheet files of the project', ['items' => ['type' => 'string']])], ['file_id', 'code'], false, fn (Actor $a, array $i) => self::review($a, $i)),
            'verify_project_files' => $def('Compare the stored files of a project with the checksum taken at upload (200 versions per page).',
                ['project_id' => $s('string', 'Project UUID'), 'offset' => $s('integer', 'Page offset')], ['project_id'], true, fn (Actor $a, array $i) => self::verifyFiles($a, $i)),
        ];
    }
}
