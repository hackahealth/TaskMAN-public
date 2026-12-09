<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Issue workflow of a document: the stages come from the project standard (each with its own contractor / consultant /
 * client abbreviation; a code means only what that project says). Stages run in order; skipping one needs a stated
 * exception from a project manager. Anyone with edit access may request an issue, only a person (never an AI) with
 * manager access approves it. Every issue keeps a snapshot of the stage, the codes and the standard version it used, so
 * later changes to the standard never rewrite history. "Valid for use" is the latest approved issue of a stage marked
 * valid_for_use, which may be older than the latest uploaded version.
 */
final class IssueWorkflow
{
    public const SQL = [
        'CREATE TABLE IF NOT EXISTS doc_issues (
  id               CHAR(36) PRIMARY KEY,
  user_id          INT NOT NULL,
  project_id       CHAR(36) NOT NULL,
  file_id          CHAR(36) NOT NULL,
  version_no       INT NOT NULL,
  revision         VARCHAR(16) NULL,
  stage_id         VARCHAR(40) NOT NULL,
  stage_index      INT NOT NULL,
  stage_label      VARCHAR(128) NULL,
  codes            TEXT NOT NULL,
  standard_version INT NOT NULL,
  valid_for_use    TINYINT NOT NULL DEFAULT 0,
  status           VARCHAR(16) NOT NULL,
  exception_reason VARCHAR(1000) NULL,
  note             VARCHAR(1000) NULL,
  requested_by     VARCHAR(64) NOT NULL,
  decided_by       VARCHAR(64) NULL,
  decision_note    VARCHAR(1000) NULL,
  decided_at       BIGINT NULL,
  created_at       BIGINT NOT NULL,
  INDEX (file_id, created_at),
  INDEX (project_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        'CREATE TABLE IF NOT EXISTS comment_replies (
  id          CHAR(36) PRIMARY KEY,
  user_id     INT NOT NULL,
  project_id  CHAR(36) NOT NULL,
  file_id     CHAR(36) NOT NULL,
  comment_id  CHAR(36) NOT NULL,
  body        MEDIUMTEXT NOT NULL,
  owner       VARCHAR(128) NULL,
  due_at      BIGINT NULL,
  author      VARCHAR(64) NOT NULL,
  created_at  BIGINT NOT NULL,
  INDEX (comment_id, created_at),
  INDEX (project_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ];

    /** Request an issue of one exact version at a stage of the project standard. */
    public static function request(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a, $in);
        $a->requireLevel($f['project_id'], 'editor');
        if ((int)$f['version_no'] === 0) {
            throw new HttpError(409, 'this MDL row has no file yet; upload the document first');
        }
        $ver = isset($in['version']) ? (int)$in['version'] : (int)$f['version_no'];
        if ($ver < 1 || $ver > (int)$f['version_no']) {
            throw new HttpError(404, 'version not found');
        }
        $std = ProjectStandards::get($a, ['project_id' => $f['project_id']]);
        $stages = array_values($std['data']['issue_stages'] ?? []);
        if (!$stages) {
            throw new HttpError(409, 'the project standard has no issue stages yet (save_project_standards)');
        }
        $stageId = (string)($in['stage_id'] ?? '');
        $idx = null;
        foreach ($stages as $i => $s) {
            if (($s['id'] ?? null) === $stageId) {
                $idx = $i;
            }
        }
        if ($idx === null) {
            throw new HttpError(422, 'stage_id must be one of: ' . implode(', ', array_column($stages, 'id')));
        }
        $reason = Util::str($in, 'exception_reason', 1000);
        return Atomic::run($a->userId, function () use ($a, $f, $ver, $std, $stages, $idx, $reason, $in) {
            $pdo = Db::pdo();
            $st = $pdo->prepare("SELECT id FROM doc_issues WHERE file_id = ? AND version_no = ? AND stage_id = ? AND status <> 'rejected'");
            $st->execute([$f['id'], $ver, $stages[$idx]['id']]);
            if ($st->fetchColumn()) {
                throw new HttpError(409, 'this version is already requested or issued at this stage');
            }
            if ($idx > 0) {
                $st = $pdo->prepare("SELECT 1 FROM doc_issues WHERE file_id = ? AND stage_id = ? AND status = 'approved' LIMIT 1");
                $st->execute([$f['id'], $stages[$idx - 1]['id']]);
                if (!$st->fetchColumn()) {
                    if ($reason === null) {
                        throw new HttpError(409, 'previous stage "' . $stages[$idx - 1]['id'] . '" is not approved; give exception_reason to skip it');
                    }
                    $a->requireLevel($f['project_id'], 'manager');
                    if ($a->isAgent()) {
                        throw new HttpError(403, 'only a person can skip a stage');
                    }
                }
            }
            $rev = $pdo->prepare('SELECT revision FROM file_versions WHERE file_id = ? AND version_no = ?');
            $rev->execute([$f['id'], $ver]);
            $s = $stages[$idx];
            $id = Sync::uuid();
            $pdo->prepare('INSERT INTO doc_issues (id, user_id, project_id, file_id, version_no, revision, stage_id, stage_index, stage_label,
                            codes, standard_version, valid_for_use, status, exception_reason, note, requested_by, created_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$id, $a->userId, $f['project_id'], $f['id'], $ver, $rev->fetchColumn() ?: null, $s['id'], $idx,
                    isset($s['label']) ? mb_substr((string)$s['label'], 0, 128) : null, json_encode($s['codes'], JSON_UNESCAPED_UNICODE),
                    (int)$std['version'], empty($s['valid_for_use']) ? 0 : 1, 'pending', $reason, Util::str($in, 'note', 1000),
                    $a->name, Auth::now()]);
            Documents::event($a, $f, 'issue_requested', null, self::codeText($s['codes']), $reason, null, $ver);
            History::log($a, $f['project_id'], null, 'issue_requested', $f['path'] . " v$ver → " . $s['id'] . ($reason ? " (exception: $reason)" : ''));
            return ['issue_id' => $id, 'status' => 'pending', 'needs' => 'a project manager (person) approves with decide_issue',
                'code_columns' => ProjectStandards::columns($s)];
        });
    }

    /** Person with manager access: approve or reject a requested issue. */
    public static function decide(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        if ($a->isAgent()) {
            throw new HttpError(403, 'only a person approves an issue');
        }
        $id = Util::id($in, 'issue_id');
        $decision = (string)($in['decision'] ?? '');
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new HttpError(400, 'decision must be approved or rejected');
        }
        return Atomic::run($a->userId, function () use ($a, $id, $decision, $in) {
            $st = Db::pdo()->prepare('SELECT * FROM doc_issues WHERE id = ? AND user_id = ? FOR UPDATE');
            $st->execute([$id, $a->userId]);
            $i = $st->fetch();
            if (!$i) {
                throw new HttpError(404, 'issue not found');
            }
            $a->requireLevel($i['project_id'], 'manager');
            if ($i['status'] !== 'pending') {
                throw new HttpError(409, 'this issue was already ' . $i['status']);
            }
            if ($decision === 'approved') DocumentQa::requirePassed($a,$i['file_id'],(int)$i['version_no']);
            $note = Util::str($in, 'note', 1000);
            Db::pdo()->prepare('UPDATE doc_issues SET status = ?, decided_by = ?, decision_note = ?, decided_at = ? WHERE id = ?')
                ->execute([$decision, $a->name, $note, Auth::now(), $id]);
            $f = FileStore::resolve($a, ['file_id' => $i['file_id']]);
            $codes = json_decode($i['codes'], true) ?: [];
            if ($decision === 'approved') {
                Documents::event($a, $f + ['revision' => $i['revision']], 'issued', null, self::codeText($codes), $note, null, (int)$i['version_no']);
                if ((int)$i['version_no'] === (int)$f['version_no'] && !in_array($f['doc_status'], ['approved'], true)) {
                    Sync::serverUpdate('files', $f['id'], ['doc_status' => 'issued']);
                }
            } else {
                Documents::event($a, $f, 'issue_rejected', null, self::codeText($codes), $note, null, (int)$i['version_no']);
            }
            History::log($a, $i['project_id'], null, 'issue_' . $decision, $f['path'] . ' v' . $i['version_no'] . ' → ' . $i['stage_id']);
            return ['ok' => true, 'status' => $decision];
        });
    }

    /** Issues of a file (or of a whole project) with the version valid for use next to the latest one. */
    public static function status(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        if (!empty($in['file_id']) || !empty($in['path'])) {
            $f = FileStore::resolve($a, $in);
            $where = 'i.file_id = ?';
            $arg = $f['id'];
        } else {
            $pid = Util::id($in, 'project_id');
            Projects::get($a, $pid);
            $where = 'i.project_id = ?';
            $arg = $pid;
        }
        $st = Db::pdo()->prepare("SELECT i.*, f.path, f.doc_code, f.doc_title, f.version_no AS latest_version FROM doc_issues i
                                    JOIN files f ON f.id = i.file_id AND f.deleted = 0
                                   WHERE i.user_id = ? AND $where ORDER BY i.created_at DESC LIMIT 500");
        $st->execute([$a->userId, $arg]);
        $issues = [];
        $docs = [];
        foreach ($st->fetchAll() as $r) {
            $r['codes'] = json_decode($r['codes'], true) ?: [];
            foreach (['version_no', 'stage_index', 'standard_version', 'valid_for_use', 'latest_version', 'decided_at', 'created_at'] as $k) {
                $r[$k] = $r[$k] === null ? null : (int)$r[$k];
            }
            $r['valid_for_use'] = (bool)$r['valid_for_use'];
            $issues[] = Util::withTime($r);
            $d = &$docs[$r['file_id']];
            $d ??= ['file_id' => $r['file_id'], 'path' => $r['path'], 'doc_code' => $r['doc_code'], 'latest_version' => $r['latest_version'],
                'valid_for_use' => null, 'pending' => 0];
            if ($r['status'] === 'pending') {
                $d['pending']++;
            }
            if ($r['status'] === 'approved' && $r['valid_for_use'] && ($d['valid_for_use'] === null || $r['version_no'] > $d['valid_for_use']['version'])) {
                $d['valid_for_use'] = ['version' => $r['version_no'], 'revision' => $r['revision'], 'stage_id' => $r['stage_id'], 'issue_id' => $r['id']];
            }
            unset($d);
        }
        foreach ($docs as &$d) {
            $d['latest_is_valid_for_use'] = $d['valid_for_use'] !== null && $d['valid_for_use']['version'] === $d['latest_version'];
        }
        unset($d);
        return ['issues' => $issues, 'documents' => array_values($docs)];
    }

    /** Answer a review comment of a document, with an owner and a due date; optionally close it. */
    public static function reply(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $cid = Util::id($in, 'comment_id');
        $st = Db::pdo()->prepare('SELECT c.id, c.file_id, f.project_id FROM file_comments c JOIN files f ON f.id = c.file_id
                                   WHERE c.id = ? AND c.user_id = ? AND c.deleted = 0');
        $st->execute([$cid, $a->userId]);
        $c = $st->fetch();
        if (!$c) {
            throw new HttpError(404, 'comment not found');
        }
        $a->requireLevel($c['project_id'], 'editor');
        $id = Sync::uuid();
        Db::pdo()->prepare('INSERT INTO comment_replies (id, user_id, project_id, file_id, comment_id, body, owner, due_at, author, created_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $a->userId, $c['project_id'], $c['file_id'], $cid, Util::str($in, 'body', 20000, true),
                Util::str($in, 'owner', 128), Util::time($in['due'] ?? null), $a->name, Auth::now()]);
        if (!empty($in['resolve'])) {
            Documents::setCommentStatus($a, ['comment_id' => $cid, 'status' => 'resolved']);
        }
        return ['reply_id' => $id];
    }

    public static function replies(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $cid = Util::id($in, 'comment_id');
        $st = Db::pdo()->prepare('SELECT * FROM comment_replies WHERE comment_id = ? AND user_id = ? ORDER BY created_at');
        $st->execute([$cid, $a->userId]);
        $rows = $st->fetchAll();
        if ($rows) {
            $a->requireProject($rows[0]['project_id']);
        }
        return ['replies' => array_map(fn ($r) => Util::withTime($r + ['due_at' => $r['due_at'] === null ? null : (int)$r['due_at']]), $rows)];
    }

    private static function codeText(array $codes): string
    {
        $parts = [];
        foreach (ProjectStandards::columns(['codes' => $codes]) as $c) {
            $parts[] = $c['code'] . ' (' . implode('/', $c['parties']) . ')';
        }
        return mb_substr(implode(', ', $parts), 0, 255);
    }
}
