<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 2.2: a document that is generated, revised, coded, issued or sent keeps four places in step —
 *   MDL (the files row: code, title, revision, status, version), MDR (doc_events), project status (activity → brief
 *   marked stale) and project memory (one current fact per document, topic "doc:{code}", older facts become history).
 * Runs inside Documents::event, so every path (UI, API, AIs, automations) does it. check_document_sync reports and
 * repairs mismatches; re-running is idempotent (the memory slot is replaced, never duplicated).
 */
final class DocSync
{
    private const EVENTS = ['issued', 'issue_requested', 'issue_rejected', 'status', 'revision', 'transmittal', 'portal_issue',
        'linked', 'code', 'new_version', 'info', 'generated', 'promoted'];
    private const STATUS_FA = ['draft' => 'پیش‌نویس', 'for_review' => 'برای بررسی', 'ifr' => 'برای بررسی', 'ifa' => 'برای تأیید',
        'ifc' => 'برای ساخت', 'issued' => 'صادرشده', 'approved' => 'تأییدشده', 'rejected' => 'ردشده', 'superseded' => 'منسوخ', 'void' => 'باطل'];

    public static function onEvent(Actor $a, array $f, string $event, ?string $transmittal, ?int $version): void
    {
        if (!in_array($event, self::EVENTS, true) || empty($f['id'])) {
            return;
        }
        try {
            $q = Db::pdo()->prepare('SELECT id, user_id, project_id, path, doc_code, doc_title, revision, doc_status, version_no FROM files WHERE id = ? AND deleted = 0');
            $q->execute([$f['id']]);
            $row = $q->fetch();
            if (!$row || $row['project_id'] === null || ((string)$row['doc_code'] === '' && $event !== 'generated')) {
                return;
            }
            self::writeFact((int)$row['user_id'], $row, $event, $transmittal, $version ?? (int)$row['version_no'], $a->name);
            History::log($a, $row['project_id'], null, 'doc_register', self::label($row) . ' ← ' . $event);
        } catch (\Throwable $e) {
            // never break the document operation itself; check_document_sync shows what is behind
            error_log('TaskMAN doc sync: ' . $e->getMessage());
        }
    }

    private static function label(array $row): string
    {
        return (string)($row['doc_code'] ?: basename((string)$row['path']));
    }

    public static function factText(array $row, string $event, ?string $transmittal, int $version): string
    {
        $status = (string)($row['doc_status'] ?? '');
        $statusFa = self::STATUS_FA[strtolower($status)] ?? ($status !== '' ? $status : 'بدون وضعیت');
        $ev = ['issued' => 'صادر شد', 'issue_requested' => 'درخواست صدور ثبت شد', 'issue_rejected' => 'صدور رد شد',
            'portal_issue' => 'در درگاه کارفرما منتشر شد', 'transmittal' => 'با ترانسمیتال ارسال شد', 'generated' => 'تولید شد'][$event] ?? 'به‌روز شد';
        return 'سند ' . self::label($row) . ($row['doc_title'] ? ' «' . $row['doc_title'] . '»' : '')
            . ' — ریویژن ' . ($row['revision'] ?: '—') . '، نسخهٔ فایل v' . $version . '، وضعیت ' . $statusFa
            . '؛ ' . $ev . ' در ' . date('Y-m-d') . ($transmittal ? '، ترانسمیتال ' . $transmittal : '') . '. (ثبت خودکار دفتر مدارک)';
    }

    /** One current memory per document (topic slot); the previous one becomes history. */
    private static function writeFact(int $uid, array $row, string $event, ?string $transmittal, int $version, string $author): void
    {
        $pdo = Db::pdo();
        $topic = 'doc:' . mb_substr(self::label($row), 0, 120);
        $content = self::factText($row, $event, $transmittal, $version);
        $old = $pdo->prepare('SELECT id, version_no, content, created_at FROM memories WHERE user_id = ? AND project_id = ? AND topic = ? AND deleted = 0 AND replaced_by IS NULL ORDER BY updated_at DESC LIMIT 1');
        $old->execute([$uid, $row['project_id'], $topic]);
        $prev = $old->fetch();
        if ($prev && $prev['content'] === $content) {
            return;
        }
        if ($prev && (int)$prev['created_at'] > Auth::now() - 15000) {
            // several register events of one operation (status + revision …) make one fact
            Sync::serverUpdate('memories', $prev['id'], ['content' => $content]);
            MemoryEngine::index(['id' => $prev['id'], 'user_id' => $uid, 'project_id' => $row['project_id'], 'content' => $content, 'tags' => 'MDL MDR', 'topic' => $topic]);
            return;
        }
        $id = Sync::uuid();
        Sync::serverInsert('memories', ['id' => $id, 'user_id' => $uid, 'project_id' => $row['project_id'], 'kind' => 'fact',
            'content' => $content, 'tags' => 'MDL,MDR', 'source' => 'system', 'author' => $author, 'pinned' => 0, 'topic' => $topic,
            'state' => 'confirmed', 'version_no' => 1, 'confirmed_by' => 'دفتر مدارک (خودکار)',
            'evidence' => json_encode([['file_id' => $row['id'], 'version' => $version]]), 'supersedes' => $prev['id'] ?? null]);
        MemoryEngine::index(['id' => $id, 'user_id' => $uid, 'project_id' => $row['project_id'], 'content' => $content, 'tags' => 'MDL MDR', 'topic' => $topic]);
        if ($prev) {
            MemoryEngine::markReplaced($prev['id'], $id);
        }
    }

    /** Compare MDL, MDR and memory for every coded document of a project; repair=true rewrites the memory facts. */
    public static function check(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $pdo = Db::pdo();
        $docs = $pdo->prepare("SELECT id, user_id, project_id, path, doc_code, doc_title, revision, doc_status, version_no FROM files
                                WHERE project_id = ? AND deleted = 0 AND doc_code IS NOT NULL AND doc_code <> '' AND doc_parent_id IS NULL AND version_no > 0 ORDER BY doc_code LIMIT 2000");
        $docs->execute([$pid]);
        $ev = $pdo->prepare('SELECT event, version_no, revision, transmittal, created_at FROM doc_events WHERE file_id = ? ORDER BY id DESC LIMIT 1');
        $mem = $pdo->prepare('SELECT content FROM memories WHERE user_id = ? AND project_id = ? AND topic = ? AND deleted = 0 AND replaced_by IS NULL LIMIT 1');
        $issues = [];
        $ok = 0;
        $repaired = 0;
        foreach ($docs->fetchAll() as $d) {
            $problems = [];
            $ev->execute([$d['id']]);
            $last = $ev->fetch();
            if (!$last) {
                $problems[] = 'no MDR entry';
            } elseif ($last['version_no'] !== null && (int)$last['version_no'] !== (int)$d['version_no']) {
                $problems[] = 'MDR last entry is for v' . $last['version_no'] . ', MDL has v' . $d['version_no'];
            }
            $mem->execute([$a->userId, $pid, 'doc:' . mb_substr((string)$d['doc_code'], 0, 120)]);
            $fact = (string)$mem->fetchColumn();
            if ($fact === '') {
                $problems[] = 'no memory fact';
            } elseif (!str_contains($fact, 'v' . $d['version_no'] . '،') || !str_contains($fact, 'ریویژن ' . ($d['revision'] ?: '—'))) {
                $problems[] = 'memory fact is behind the MDL';
            }
            if ($problems) {
                if (!empty($in['repair'])) {
                    $a->require('write');
                    $a->requireLevel($pid, 'editor');
                    if (!$last) {
                        Documents::event($a, $d, 'info', null, 'register', 'ثبت در دفتر مدارک (همگام‌سازی ۲.۲)');
                    } else {
                        self::writeFact($a->userId, $d, (string)$last['event'], $last['transmittal'], (int)$d['version_no'], $a->name);
                    }
                    $repaired++;
                }
                $issues[] = ['file_id' => $d['id'], 'doc_code' => $d['doc_code'], 'revision' => $d['revision'], 'version' => (int)$d['version_no'],
                    'status' => $d['doc_status'], 'problems' => $problems];
            } else {
                $ok++;
            }
        }
        return ['project_id' => $pid, 'in_sync' => $ok, 'out_of_sync' => count($issues), 'documents' => array_slice($issues, 0, 300),
            'repaired' => $repaired, 'complete' => !$issues || !empty($in['repair'])];
    }
}
