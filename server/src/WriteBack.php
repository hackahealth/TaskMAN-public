<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 2.3 — write-back enforced by the server, not left to the model.
 *
 * Problem seen live: a model edited a document in its own chat but never saved the new version (or its history) back
 * to TaskMAN, and another squeezed the project brief into a broken one-liner. The shared memory only works when every
 * change comes back, so:
 *
 *  - checkout_document (and lock_file for AIs) opens an edit checkout: the AI holds the file / brief / description and
 *    MUST either save a new version (write_file, update_project_brief, update_project) or release it with a reason.
 *    Until then every tool answer of that AI carries writeback_required.
 *  - unlock_file, finish_work_run and complete_task are refused while an AI still holds an unsaved checkout.
 *  - finish_work_run / complete_task are refused when the report says a document was changed but that AI saved
 *    nothing to the project (no_writeback_reason overrides when nothing needed saving).
 *  - AI writes to an existing file need the version they edited (base_version or a checkout): no blind overwrites.
 *  - TextGuard refuses writes that damage the text; the attempt is quarantined for the user instead of lost.
 *  - Checkouts that expire without a save are logged (writeback_missed) and listed for the user in get_pending_work.
 */
final class WriteBack
{
    public const DEFAULT_MINUTES = 120;

    public static function tables(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS edit_checkouts (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                project_id CHAR(36) NOT NULL,
                target VARCHAR(16) NOT NULL,
                target_id CHAR(36) NOT NULL,
                path VARCHAR(1024) NULL,
                agent_name VARCHAR(64) NOT NULL,
                work_run_id CHAR(36) NULL,
                task_id CHAR(36) NULL,
                base_version BIGINT NULL,
                base_sha CHAR(64) NULL,
                intent VARCHAR(500) NULL,
                opened_at BIGINT NOT NULL,
                expires_at BIGINT NOT NULL,
                closed_at BIGINT NULL,
                outcome VARCHAR(16) NULL,
                result_version BIGINT NULL,
                reason VARCHAR(500) NULL,
                INDEX ec_agent (user_id, agent_name, closed_at),
                INDEX ec_target (user_id, target, target_id, closed_at),
                INDEX ec_project (project_id, closed_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS write_quarantine (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                project_id CHAR(36) NOT NULL,
                target VARCHAR(16) NOT NULL,
                target_id CHAR(36) NULL,
                path VARCHAR(1024) NULL,
                agent_name VARCHAR(64) NOT NULL,
                content MEDIUMTEXT NOT NULL,
                problems TEXT NOT NULL,
                created_at BIGINT NOT NULL,
                decided_at BIGINT NULL,
                decision VARCHAR(16) NULL,
                decided_by VARCHAR(64) NULL,
                INDEX wq_open (user_id, project_id, decided_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    public static function migrate(): void
    {
        $pdo = Db::pdo();
        foreach (self::tables() as $sql) {
            $pdo->exec($sql);
        }
        $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'brief_versions' AND COLUMN_NAME = 'field'");
        $st->execute();
        if ((int)$st->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE brief_versions ADD COLUMN field VARCHAR(16) NOT NULL DEFAULT 'brief'");
            $pdo->exec('CREATE INDEX bv_field ON brief_versions (project_id, field, created_at)');
        }
    }

    // ------------------------------------------------------------------ checkouts

    /** checkout_document: hold a file, the brief or the description for editing; returns the current text to edit. */
    public static function checkout(Actor $a, array $in): array
    {
        $a->require('write');
        $target = (string)($in['target'] ?? 'file');
        $minutes = max(5, min(24 * 60, (int)($in['minutes'] ?? self::DEFAULT_MINUTES)));
        $intent = Util::str($in, 'intent', 500);
        if ($target === 'brief' || $target === 'description') {
            $pid = Util::id($in, 'project_id');
            $p = Projects::get($a, $pid);
            $a->requireLevel($pid, 'editor');
            $text = (string)($p[$target] ?? '');
            $base = $target === 'brief' ? (int)($p['brief_updated_at'] ?? 0) : null;
            $id = self::open($a, $pid, $target, $pid, null, $base, hash('sha256', $text), $intent, $minutes, $in);
            return ['checkout_id' => $id, 'target' => $target, 'project_id' => $pid, $target => $text,
                'base_version' => $base, 'expires_in_minutes' => $minutes,
                'save_with' => $target === 'brief'
                    ? "update_project_brief(project_id, brief = the COMPLETE new brief, base_brief_updated_at = $base)"
                    : 'update_project(project_id, description = the complete new description)',
                'rule' => 'You MUST save your edited version back before you finish, or call release_checkout with a reason.'];
        }
        if ($target !== 'file') {
            throw new HttpError(400, 'target must be file, brief or description');
        }
        $lock = FileStore::lock($a, $in + ['minutes' => $minutes]);
        $f = FileStore::resolve($a, $in);
        $out = ['checkout_id' => $lock['checkout_id'] ?? null, 'target' => 'file', 'file_id' => $f['id'], 'path' => $f['path'],
            'project_id' => $f['project_id'], 'base_version' => (int)$f['version_no'], 'locked_until' => $lock['locked_until'],
            'save_with' => "write_file(project_id, path, content = the COMPLETE new text, base_version = {$f['version_no']}, message = what changed)"
                . ' — binary files: the upload API with the same path',
            'rule' => 'You MUST save your edited version back before you finish, or call release_checkout with a reason.'];
        if (TextGuard::kindForPath($f['path']) !== null && (int)$f['size'] <= 400000) {
            try {
                $r = FileStore::read($a, ['file_id' => $f['id']]);
                if (isset($r['content']) && is_string($r['content'])) {
                    $out['content'] = $r['content'];
                }
            } catch (\Throwable) {
                // the checkout stands; the AI can read the file itself
            }
        }
        return $out;
    }

    /** Called by FileStore::lock for AIs: a lock taken to edit is a checkout. */
    public static function openForLock(Actor $a, array $f, int $minutes, array $in): ?int
    {
        if (!$a->isAgent()) {
            return null;
        }
        return self::open($a, $f['project_id'], 'file', $f['id'], $f['path'], (int)$f['version_no'], $f['sha256'] ?? null,
            Util::str($in, 'intent', 500), $minutes, $in);
    }

    private static function open(Actor $a, string $pid, string $target, string $targetId, ?string $path, ?int $base, ?string $sha, ?string $intent, int $minutes, array $in): int
    {
        $now = Auth::now();
        $until = $now + $minutes * 60000;
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT id FROM edit_checkouts WHERE user_id=? AND agent_name=? AND target=? AND target_id=? AND closed_at IS NULL ORDER BY id DESC LIMIT 1');
        $st->execute([$a->userId, $a->name, $target, $targetId]);
        $run = Util::id($in, 'work_run_id', false);
        $task = Util::id($in, 'task_id', false);
        if ($id = $st->fetchColumn()) {
            $pdo->prepare('UPDATE edit_checkouts SET expires_at=?, base_version=?, base_sha=?, intent=COALESCE(?, intent) WHERE id=?')
                ->execute([$until, $base, $sha, $intent, $id]);
            return (int)$id;
        }
        $pdo->prepare('INSERT INTO edit_checkouts (user_id, project_id, target, target_id, path, agent_name, work_run_id, task_id, base_version, base_sha, intent, opened_at, expires_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$a->userId, $pid, $target, $targetId, $path, $a->name, $run, $task, $base, $sha, $intent, $now, $until]);
        $id = (int)$pdo->lastInsertId();
        History::log($a, $pid, $task, 'checkout_opened', ($path ?? $target) . ($intent ? " — $intent" : ''));
        return $id;
    }

    /** The open checkout of this AI on a target (null when none). */
    public static function current(Actor $a, string $target, string $targetId): ?array
    {
        if (!$a->isAgent()) {
            return null;
        }
        $st = Db::pdo()->prepare('SELECT * FROM edit_checkouts WHERE user_id=? AND agent_name=? AND target=? AND target_id=? AND closed_at IS NULL ORDER BY id DESC LIMIT 1');
        $st->execute([$a->userId, $a->name, $target, $targetId]);
        return $st->fetch() ?: null;
    }

    /** A new version was saved: close this AI's checkouts of the target as written. */
    public static function written(Actor $a, string $target, string $targetId, ?int $version): void
    {
        if (!$a->isAgent()) {
            return;
        }
        Db::pdo()->prepare("UPDATE edit_checkouts SET closed_at=?, outcome='written', result_version=? WHERE user_id=? AND agent_name=? AND target=? AND target_id=? AND closed_at IS NULL")
            ->execute([Auth::now(), $version, $a->userId, $a->name, $target, $targetId]);
    }

    /** release_checkout: nothing to save (or give up) — needs a reason, which goes to the activity log. */
    public static function release(Actor $a, array $in): array
    {
        $a->require('write');
        $reason = trim((string)($in['reason'] ?? ''));
        if (mb_strlen($reason) < 10) {
            throw new HttpError(422, 'say why nothing is saved (reason, at least a sentence): e.g. "no change was needed" or "the user cancelled"');
        }
        $pdo = Db::pdo();
        if (!empty($in['checkout_id'])) {
            $st = $pdo->prepare('SELECT * FROM edit_checkouts WHERE id=? AND user_id=? AND closed_at IS NULL');
            $st->execute([(int)$in['checkout_id'], $a->userId]);
        } elseif (in_array($in['target'] ?? '', ['brief', 'description'], true)) {
            $st = $pdo->prepare('SELECT * FROM edit_checkouts WHERE user_id=? AND agent_name=? AND target=? AND target_id=? AND closed_at IS NULL');
            $st->execute([$a->userId, $a->name, $in['target'], Util::id($in, 'project_id')]);
        } else {
            $f = FileStore::resolve($a, $in);
            $st = $pdo->prepare("SELECT * FROM edit_checkouts WHERE user_id=? AND agent_name=? AND target='file' AND target_id=? AND closed_at IS NULL");
            $st->execute([$a->userId, $a->name, $f['id']]);
        }
        $rows = $st->fetchAll();
        if (!$rows) {
            throw new HttpError(404, 'no open checkout found');
        }
        foreach ($rows as $c) {
            if ($c['agent_name'] !== $a->name && $a->isAgent()) {
                throw new HttpError(403, "checkout #{$c['id']} belongs to {$c['agent_name']}");
            }
            $a->requireProject($c['project_id']);
            $pdo->prepare("UPDATE edit_checkouts SET closed_at=?, outcome=?, reason=? WHERE id=?")
                ->execute([Auth::now(), $a->isAgent() ? 'no_change' : 'released_by_user', mb_substr($reason, 0, 500), $c['id']]);
            if ($c['target'] === 'file') {
                $f = Db::pdo()->prepare('SELECT locked_by FROM files WHERE id=?');
                $f->execute([$c['target_id']]);
                if ($f->fetchColumn() === $c['agent_name']) {
                    Sync::serverUpdate('files', $c['target_id'], ['locked_by' => null, 'locked_until' => null]);
                }
            }
            History::log($a, $c['project_id'], $c['task_id'], 'checkout_released', ($c['path'] ?? $c['target']) . ' — ' . mb_substr($reason, 0, 300));
        }
        return ['ok' => true, 'released' => count($rows)];
    }

    /** Close expired checkouts as missed (logged once) so the user sees the write-backs that never came. */
    public static function sweep(int $userId): void
    {
        $now = Auth::now();
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT * FROM edit_checkouts WHERE user_id=? AND closed_at IS NULL AND expires_at < ? LIMIT 50');
        $st->execute([$userId, $now]);
        foreach ($st->fetchAll() as $c) {
            $pdo->prepare("UPDATE edit_checkouts SET closed_at=?, outcome='expired' WHERE id=? AND closed_at IS NULL")->execute([$now, $c['id']]);
            Sync::serverInsert('history', [
                'id' => Sync::uuid(), 'user_id' => $userId, 'project_id' => $c['project_id'], 'task_id' => $c['task_id'],
                'action' => 'writeback_missed', 'actor_type' => 'agent', 'actor_name' => $c['agent_name'],
                'details' => mb_substr("{$c['agent_name']} checked out " . ($c['path'] ?? $c['target']) . ' but never saved it back'
                    . ($c['intent'] ? " ({$c['intent']})" : ''), 0, 2000),
            ]);
        }
    }

    /** Open checkouts of this AI (optionally of one project). */
    public static function openOf(Actor $a, ?string $projectId = null): array
    {
        if (!$a->isAgent()) {
            return [];
        }
        self::sweep($a->userId);
        $sql = 'SELECT id, project_id, target, target_id, path, base_version, intent, expires_at FROM edit_checkouts
                WHERE user_id=? AND agent_name=? AND closed_at IS NULL';
        $args = [$a->userId, $a->name];
        if ($projectId !== null) {
            $sql .= ' AND project_id=?';
            $args[] = $projectId;
        }
        $st = Db::pdo()->prepare($sql . ' ORDER BY id LIMIT 20');
        $st->execute($args);
        return $st->fetchAll();
    }

    /** Attached to every tool answer of an AI while it holds unsaved checkouts. */
    public static function notice(Actor $a): ?array
    {
        try {
            $open = self::openOf($a);
        } catch (\Throwable) {
            return null; // before the 2.3 schema exists
        }
        if (!$open) {
            return null;
        }
        return ['message' => 'You checked these out to edit and have NOT saved them back to TaskMAN. Save the complete edited '
                . 'version now (write_file with base_version / update_project_brief / update_project), or release_checkout with a reason. '
                . 'Your edits in the chat are lost to the other AIs and the user until you do.',
            'items' => array_map(fn ($c) => ['checkout_id' => (int)$c['id'], 'target' => $c['target'], 'project_id' => $c['project_id'],
                'path' => $c['path'], 'base_version' => $c['base_version'] === null ? null : (int)$c['base_version'], 'intent' => $c['intent'],
                'expires' => date('Y-m-d H:i', intdiv((int)$c['expires_at'], 1000))], $open)];
    }

    // ------------------------------------------------------------------ guards

    /** write_file by an AI over an existing file: it must say which version it edited (or hold a checkout). */
    public static function requireBase(Actor $a, array $f, array $in): void
    {
        if (!$a->isAgent()) {
            return;
        }
        $current = (int)$f['version_no'];
        $base = $in['base_version'] ?? null;
        if ($base !== null && $base !== '') {
            if ((int)$base !== $current) {
                throw new HttpError(409, "{$f['path']} is at version $current but you edited version $base: another change was saved "
                    . 'after you read it. Read the latest version, merge your changes into it, then write with base_version=' . $current);
            }
            return;
        }
        $c = self::current($a, 'file', $f['id']);
        if ($c) {
            if ((int)$c['base_version'] !== $current) {
                throw new HttpError(409, "{$f['path']} changed (v{$c['base_version']} → v$current) since your checkout: read the latest version, "
                    . "merge, then write with base_version=$current");
            }
            return;
        }
        throw new HttpError(428, "{$f['path']} already exists (version $current). Pass base_version = the version you read and edited "
            . "(read it first if you did not: get_file_content / read_file), or checkout_document first. This keeps an AI from "
            . 'overwriting a newer version it never saw.');
    }

    private const EDIT_VERBS = '/(اصلاح|ویرایش|بازنویسی|بازنگری|به[\x{200C}\s]?روز|بروز|بهروز|تکمیل|ترجمه|revis|edit|updat|fix|correct|rewr|modif|amend)/iu';
    private const DOC_WORDS = '/(سند|اسناد|مدرک|مدارک|فایل|متن|نسخه|خلاصه|شناسنامه|گزارش|نقشه|جدول|document|file|brief|draft|report|\.md\b|\.docx?\b|\.xlsx?\b|\.pdf\b|\bRev\.?\s?\d)/iu';
    private const NEGATION = '/(نیاز(ی)? به (اصلاح|تغییر) نبود|بدون تغییر|تغییری (لازم )?نبود|no (change|edit)s? (was |were )?(needed|required|made)|unchanged)/iu';

    /**
     * finish_work_run / complete_task: refuse while the AI holds unsaved checkouts in the project, or when its report says
     * a document was changed but it saved nothing to the project since $since.
     */
    public static function guardFinish(Actor $a, ?string $projectId, string $report, int $since, array $in): void
    {
        if (!$a->isAgent() || $projectId === null) {
            return;
        }
        $override = trim((string)($in['no_writeback_reason'] ?? ''));
        try {
            $open = self::openOf($a, $projectId);
        } catch (\Throwable) {
            return;
        }
        if ($open) {
            if (mb_strlen($override) >= 10) {
                foreach ($open as $c) {
                    self::release($a, ['checkout_id' => $c['id'], 'reason' => $override]);
                }
            } else {
                $list = implode(', ', array_map(fn ($c) => '#' . $c['id'] . ' ' . ($c['path'] ?? $c['target']), $open));
                throw new HttpError(409, "you still hold unsaved checkouts in this project: $list. Save the edited versions back to "
                    . 'TaskMAN first (write_file with base_version / update_project_brief / update_project), or release_checkout with a '
                    . 'reason, or pass no_writeback_reason if nothing needed saving. Nothing was closed.');
            }
        }
        if (mb_strlen($override) >= 10 || !preg_match(self::EDIT_VERBS, $report) || !preg_match(self::DOC_WORDS, $report)
            || preg_match(self::NEGATION, $report)) {
            return;
        }
        $since = max($since, Auth::now() - 24 * 3600 * 1000);
        if (self::savedSince($a, $projectId, $since)) {
            return;
        }
        throw new HttpError(409, 'your report says documents/text were changed, but you saved nothing to this project: the user '
            . 'and the other AIs only see what is in TaskMAN. Save every changed document (write_file / upload with the same path '
            . 'so it becomes a new version, update_project_brief, set_file_info for revision/status), then finish again. If nothing '
            . 'needed saving, pass no_writeback_reason. Nothing was closed.');
    }

    private static function savedSince(Actor $a, string $projectId, int $since): bool
    {
        $pdo = Db::pdo();
        $st = $pdo->prepare('SELECT 1 FROM file_versions v JOIN files f ON f.id = v.file_id WHERE f.user_id=? AND f.project_id=? AND v.author=? AND v.created_at >= ? LIMIT 1');
        $st->execute([$a->userId, $projectId, $a->name, $since]);
        if ($st->fetchColumn()) {
            return true;
        }
        $st = $pdo->prepare('SELECT 1 FROM brief_versions WHERE project_id=? AND author=? AND created_at >= ? LIMIT 1');
        $st->execute([$projectId, $a->name, $since]);
        if ($st->fetchColumn()) {
            return true;
        }
        $st = $pdo->prepare("SELECT 1 FROM history WHERE user_id=? AND project_id=? AND actor_name=? AND created_at >= ?
                              AND action IN ('document_updated','doc_register','doc_issued','transmittal_created','file_moved','standards_updated') LIMIT 1");
        $st->execute([$a->userId, $projectId, $a->name, $since]);
        return (bool)$st->fetchColumn();
    }

    // ------------------------------------------------------------------ quarantine

    public static function quarantine(Actor $a, string $projectId, string $target, ?string $targetId, string $content, array $problems, ?string $path = null): int
    {
        // Outside the refused write's transaction would be better, but Atomic rolls back on the 422: keep a copy in a
        // separate connection-independent way by writing after the rollback (deferred).
        $row = [$a->userId, $projectId, $target, $targetId, $path, $a->name, $content, json_encode($problems, JSON_UNESCAPED_UNICODE), Auth::now()];
        $sql = 'INSERT INTO write_quarantine (user_id, project_id, target, target_id, path, agent_name, content, problems, created_at) VALUES (?,?,?,?,?,?,?,?,?)';
        $pdo = Db::pdo();
        if ($pdo->inTransaction()) {
            Atomic::onRollback(static function () use ($sql, $row, $a, $projectId, $target) {
                try {
                    Db::pdo()->prepare($sql)->execute($row);
                    History::log($a, $projectId, null, 'write_quarantined', $target);
                } catch (\Throwable $e) {
                    error_log('TaskMAN quarantine: ' . $e->getMessage());
                }
            });
            $n = $pdo->query('SELECT COALESCE(MAX(id),0)+1 FROM write_quarantine')->fetchColumn();
            return (int)$n;
        }
        $pdo->prepare($sql)->execute($row);
        History::log($a, $projectId, null, 'write_quarantined', $target);
        return (int)$pdo->lastInsertId();
    }

    /** list_writebacks: open and missed checkouts and quarantined writes (for the user, or an AI checking itself). */
    public static function list(Actor $a, array $in): array
    {
        $a->require('read');
        self::sweep($a->userId);
        $pid = Util::id($in, 'project_id', false);
        if ($pid) {
            Projects::get($a, $pid);
        }
        $pdo = Db::pdo();
        $f = $pid ? ' AND project_id=?' : '';
        $args = $pid ? [$a->userId, $pid] : [$a->userId];
        $st = $pdo->prepare("SELECT id, project_id, target, path, agent_name, intent, base_version, opened_at, expires_at, closed_at, outcome, result_version, reason
                             FROM edit_checkouts WHERE user_id=?$f AND (closed_at IS NULL OR outcome='expired') ORDER BY id DESC LIMIT 100");
        $st->execute($args);
        $rows = array_values(array_filter($st->fetchAll(), fn ($r) => $a->canProject($r['project_id'])));
        $q = $pdo->prepare("SELECT id, project_id, target, target_id, path, agent_name, problems, created_at, LEFT(content, 400) AS preview
                            FROM write_quarantine WHERE user_id=?$f AND decided_at IS NULL ORDER BY id DESC LIMIT 100");
        $q->execute($args);
        $quar = array_values(array_filter($q->fetchAll(), fn ($r) => $a->canProject($r['project_id'])));
        foreach ($quar as &$r) {
            $r['problems'] = json_decode((string)$r['problems'], true);
        }
        unset($r);
        return ['open' => array_values(array_filter($rows, fn ($r) => $r['closed_at'] === null)),
            'missed' => array_values(array_filter($rows, fn ($r) => $r['outcome'] === 'expired')),
            'quarantined' => $quar];
    }

    /** For get_pending_work (the user's view). */
    public static function pending(Actor $a, int $cap): array
    {
        try {
            $l = self::list($a, []);
        } catch (\Throwable) {
            return [[], []];
        }
        $since = Auth::now() - 14 * 24 * 3600 * 1000;
        $missed = array_values(array_filter($l['missed'], fn ($r) => (int)$r['closed_at'] >= $since));
        return [array_slice($missed, 0, $cap), array_slice($l['quarantined'], 0, $cap)];
    }

    /** resolve_quarantine: the user accepts (applied as their own write) or discards a refused AI write. */
    public static function resolve(Actor $a, array $in): array
    {
        $a->require('write');
        if ($a->isAgent()) {
            throw new HttpError(403, 'only a person can accept or discard a quarantined write');
        }
        $st = Db::pdo()->prepare('SELECT * FROM write_quarantine WHERE id=? AND user_id=? AND decided_at IS NULL');
        $st->execute([(int)($in['quarantine_id'] ?? 0), $a->userId]);
        $q = $st->fetch();
        if (!$q) {
            throw new HttpError(404, 'quarantined write not found or already decided');
        }
        $a->requireLevel($q['project_id'], 'editor');
        $decision = ($in['decision'] ?? '') === 'accept' ? 'accept' : (($in['decision'] ?? '') === 'discard' ? 'discard' : null);
        if ($decision === null) {
            throw new HttpError(400, 'decision must be accept or discard');
        }
        $result = null;
        if ($decision === 'accept') {
            $result = match ($q['target']) {
                'brief' => Projects::updateBrief($a, ['project_id' => $q['project_id'], 'brief' => $q['content']]),
                'description' => Projects::update($a, ['project_id' => $q['project_id'], 'description' => $q['content']]),
                default => FileStore::store($a, $q['project_id'], (string)$q['path'], (string)$q['content'], null,
                    "accepted write of {$q['agent_name']} (quarantine #{$q['id']})"),
            };
        }
        Db::pdo()->prepare('UPDATE write_quarantine SET decided_at=?, decision=?, decided_by=? WHERE id=?')
            ->execute([Auth::now(), $decision, $a->name, $q['id']]);
        History::log($a, $q['project_id'], null, 'quarantine_' . $decision, "#{$q['id']} {$q['target']} ({$q['agent_name']})");
        return ['ok' => true, 'decision' => $decision, 'result' => $result];
    }

    // ------------------------------------------------------------------ brief / description history and rollback

    /** project_text_history: versions of the brief or description, each checked for damage against the one before. */
    public static function history(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id');
        $p = Projects::get($a, $pid);
        $field = ($in['field'] ?? 'brief') === 'description' ? 'description' : 'brief';
        $limit = max(1, min(100, (int)($in['limit'] ?? 30)));
        $st = Db::pdo()->prepare("SELECT id, brief AS text, author, created_at FROM brief_versions WHERE project_id=? AND field=? ORDER BY created_at DESC, id DESC LIMIT $limit");
        $st->execute([$pid, $field]);
        $rows = array_reverse($st->fetchAll());
        $prev = null;
        $out = [];
        foreach ($rows as $r) {
            $problems = $prev === null ? [] : TextGuard::check($prev, (string)$r['text']);
            $out[] = ['version_id' => (int)$r['id'], 'author' => $r['author'], 'created_at' => (int)$r['created_at'],
                'chars' => mb_strlen((string)$r['text']), 'suspect' => array_column($problems, 'code'),
                'preview' => mb_substr((string)$r['text'], 0, empty($in['full']) ? 240 : 60000)];
            $prev = (string)$r['text'];
        }
        $out = array_map([Util::class, 'withTime'], $out);
        return ['project_id' => $pid, 'field' => $field, 'current_chars' => mb_strlen((string)($p[$field] ?? '')),
            'versions' => array_reverse($out)];
    }

    /** restore_project_text: put an earlier brief/description back (a new version; nothing is deleted). */
    public static function restore(Actor $a, array $in): array
    {
        $a->require('write');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $a->requireLevel($pid, 'manager');
        $st = Db::pdo()->prepare('SELECT * FROM brief_versions WHERE id=? AND project_id=?');
        $st->execute([(int)($in['version_id'] ?? 0), $pid]);
        $v = $st->fetch();
        if (!$v) {
            throw new HttpError(404, 'version not found');
        }
        $field = $v['field'] ?? 'brief';
        $p = Projects::get($a, $pid);
        if ($field === 'description') {
            Projects::update($a, ['project_id' => $pid, 'description' => $v['brief'], 'change_reason' => "restore version {$v['id']}"]);
        } else {
            Projects::updateBrief($a, ['project_id' => $pid, 'brief' => $v['brief'], 'base_brief_updated_at' => $p['brief_updated_at'],
                'confirm_restructure' => true, 'change_reason' => "restore of version {$v['id']} by {$a->name}"]);
        }
        History::log($a, $pid, null, 'project_text_restored', "$field ← #{$v['id']} ({$v['author']})");
        return ['ok' => true, 'field' => $field, 'restored_version_id' => (int)$v['id']];
    }

    /** Keep every description as a version too (before 2.3 only the brief had versions). */
    public static function versionDescription(Actor $a, string $pid, ?string $old, ?string $new): void
    {
        $pdo = Db::pdo();
        $st = $pdo->prepare("SELECT COUNT(*) FROM brief_versions WHERE project_id=? AND field='description'");
        $st->execute([$pid]);
        $now = Auth::now();
        if ((int)$st->fetchColumn() === 0 && trim((string)$old) !== '') {
            $pdo->prepare("INSERT INTO brief_versions (project_id, field, brief, author, created_at) VALUES (?, 'description', ?, ?, ?)")
                ->execute([$pid, (string)$old, '(before 2.3)', $now - 1]);
        }
        $pdo->prepare("INSERT INTO brief_versions (project_id, field, brief, author, created_at) VALUES (?, 'description', ?, ?, ?)")
            ->execute([$pid, (string)$new, $a->name, $now]);
    }

    // ------------------------------------------------------------------ tools

    public static function tools(): array
    {
        $s = fn (string $type, string $d, array $x = []) => ['type' => $type, 'description' => $d] + $x;
        $obj = fn (array $p, array $req = []) => ['type' => 'object', 'properties' => (object)$p] + ($req ? ['required' => $req] : []);
        $ref = ['file_id' => $s('string', 'File UUID.'), 'project_id' => $s('string', 'Project UUID.'), 'path' => $s('string', 'File path in the project (with project_id).')];
        return [
            'checkout_document' => [
                'description' => 'START HERE before you edit any project document, the project brief or the description. Holds it '
                    . 'for you (others cannot write it), returns the current text and base_version, and records that you owe '
                    . 'a write-back: until you save the COMPLETE edited version (write_file with base_version / '
                    . 'update_project_brief / update_project) or release_checkout with a reason, every answer reminds you and '
                    . 'finish_work_run / complete_task are refused. Edits that stay in your chat are invisible to the user and the other AIs.',
                'input' => $obj($ref + [
                    'target' => $s('string', 'file (default), brief or description.', ['enum' => ['file', 'brief', 'description']]),
                    'intent' => $s('string', 'What you are going to change (shown to the user).'),
                    'minutes' => $s('integer', 'How long you need (default 120, max 1440).'),
                    'task_id' => $s('string', 'The task this edit belongs to (optional).'),
                ]), 'read' => false,
                'run' => fn (Actor $a, array $i) => self::checkout($a, $i),
            ],
            'release_checkout' => [
                'description' => 'Give back a checkout WITHOUT saving: only when no change was needed or the user cancelled. '
                    . 'reason is required and is shown to the user.',
                'input' => $obj($ref + [
                    'checkout_id' => $s('integer', 'Checkout id (or give the file / target).'),
                    'target' => $s('string', 'file, brief or description.', ['enum' => ['file', 'brief', 'description']]),
                    'reason' => $s('string', 'Why nothing is saved.'),
                ], ['reason']), 'read' => false,
                'run' => fn (Actor $a, array $i) => self::release($a, $i),
            ],
            'list_writebacks' => [
                'description' => 'Write-back control: open checkouts (AIs editing now), missed write-backs (an AI checked out and '
                    . 'never saved) and quarantined writes (refused because they damaged the text; the user can accept or discard them).',
                'input' => $obj(['project_id' => $s('string', 'Project UUID (optional).')]), 'read' => true,
                'run' => fn (Actor $a, array $i) => self::list($a, $i),
            ],
            'resolve_quarantine' => [
                'description' => 'People only: accept (apply as your own write) or discard a quarantined AI write.',
                'input' => $obj(['quarantine_id' => $s('integer', 'Quarantine id.'),
                    'decision' => $s('string', 'accept or discard.', ['enum' => ['accept', 'discard']])], ['quarantine_id', 'decision']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => self::resolve($a, $i),
            ],
            'project_text_history' => [
                'description' => 'Versions of the project brief or description with author, size and "suspect" flags (spaces '
                    . 'removed, structure lost, large deletion, placeholder, broken encoding) to find a damaged version.',
                'input' => $obj(['project_id' => $s('string', 'Project UUID.'),
                    'field' => $s('string', 'brief (default) or description.', ['enum' => ['brief', 'description']]),
                    'limit' => $s('integer', 'Versions (default 30, max 100).'), 'full' => $s('boolean', 'Whole text instead of a preview.')], ['project_id']),
                'read' => true,
                'run' => fn (Actor $a, array $i) => self::history($a, $i),
            ],
            'restore_project_text' => [
                'description' => 'Roll the brief or description back to an earlier version (from project_text_history). It becomes '
                    . 'a new version; nothing is deleted. Manager level.',
                'input' => $obj(['project_id' => $s('string', 'Project UUID.'), 'version_id' => $s('integer', 'version_id from project_text_history.')],
                    ['project_id', 'version_id']),
                'read' => false,
                'run' => fn (Actor $a, array $i) => self::restore($a, $i),
            ],
        ];
    }

    /** Extra arguments on existing tools. */
    public static function patch(array $defs): array
    {
        $s = fn (string $type, string $d, array $x = []) => ['type' => $type, 'description' => $d] + $x;
        $guard = ['confirm_restructure' => $s('boolean', 'You deliberately shorten / restructure the text (needs change_reason).'),
            'change_reason' => $s('string', 'Why the text is shortened or restructured.')];
        $add = [
            'write_file' => ['base_version' => $s('integer', 'REQUIRED for AIs when the file exists: the version you read and edited '
                . '(from checkout_document / read_file / get_file_content). A newer version → 409, merge and retry.')] + $guard,
            'update_project_brief' => $guard,
            'update_project' => $guard,
            'lock_file' => ['intent' => $s('string', 'What you will change (a lock taken by an AI is a checkout: save back or release).')],
            'unlock_file' => ['no_change_reason' => $s('string', 'AIs: why you unlock without saving a new version.')],
            'finish_work_run' => ['no_writeback_reason' => $s('string', 'Only when your report mentions changes that did not need saving in TaskMAN.')],
            'finish_agent_job' => ['no_writeback_reason' => $s('string', 'Only when your result mentions changes that did not need saving in TaskMAN.')],
            'complete_task' => ['no_writeback_reason' => $s('string', 'Only when your result mentions changes that did not need saving in TaskMAN.')],
        ];
        foreach ($add as $tool => $props) {
            if (isset($defs[$tool])) {
                $defs[$tool]['input']['properties'] = (object)((array)$defs[$tool]['input']['properties'] + $props);
            }
        }
        if (isset($defs['write_file'])) {
            $defs['write_file']['description'] .= ' AIs: write the COMPLETE text (never "rest unchanged"), keep the Markdown structure '
                . 'and normal spacing; give base_version. Damaging writes are refused and quarantined.';
        }
        if (isset($defs['update_project_brief'])) {
            $defs['update_project_brief']['description'] .= ' Keep the Markdown headings, lists and normal spaces between words; '
                . 'never compress or abbreviate the text to make it shorter. Damaging rewrites are refused and quarantined.';
        }
        return $defs;
    }
}
