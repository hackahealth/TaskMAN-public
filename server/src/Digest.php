<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Daily report: per project, what needs attention today — letters past or near their reply date, open review
 * comments, overdue and stuck tasks, AI work waiting for review, commitments due, late MDL documents, documents to
 * re-check and decision conflicts. Sent each morning to Bale / Telegram and shown in the app.
 */
final class Digest
{
    public static function build(Actor $a, array $in = []): array
    {
        $a->require('read');
        $pdo = Db::pdo();
        $now = Auth::now();
        $soon = $now + 3 * 86400000;
        $pid = Util::id($in, 'project_id', false);
        $st = $pdo->prepare("SELECT id, name, code FROM projects WHERE user_id = ? AND deleted = 0 AND status <> 'archived'"
            . ($pid ? ' AND id = ?' : '') . ' ORDER BY updated_at DESC');
        $st->execute($pid ? [$a->userId, $pid] : [$a->userId]);
        $projects = [];
        $q = function (string $sql, array $args) use ($pdo): array {
            $s = $pdo->prepare($sql);
            $s->execute($args);
            return $s->fetchAll();
        };
        $withContracts = in_array('contracts', Policy::permissions($a)['modules'], true);
        $withFinance = $withContracts && in_array('finance', Policy::permissions($a)['modules'], true);
        foreach ($st->fetchAll() as $p) {
            if (!$a->canProject($p['id'])) {
                continue;
            }
            $args = [$a->userId, $p['id']];
            $letters = $q("SELECT id, path, doc_code, doc_title, party, reply_due FROM files WHERE user_id = ? AND project_id = ?
                             AND deleted = 0 AND category = 'letter' AND letter_state = 'open' AND reply_due IS NOT NULL AND reply_due < ?
                           ORDER BY reply_due", [...$args, $soon]);
            $comments = (int)$q("SELECT COUNT(*) AS c FROM file_comments c JOIN files f ON f.id = c.file_id
                                  WHERE c.user_id = ? AND f.project_id = ? AND c.deleted = 0 AND c.status = 'open'", $args)[0]['c'];
            $overdue = $q("SELECT id, title, due_at, assignee_name FROM tasks WHERE user_id = ? AND project_id = ? AND deleted = 0
                             AND status NOT IN ('done', 'review') AND due_at IS NOT NULL AND due_at < ? ORDER BY due_at LIMIT 20",
                [...$args, $now]);
            $dueSoon = $q("SELECT id, title, due_at FROM tasks WHERE user_id = ? AND project_id = ? AND deleted = 0
                             AND status NOT IN ('done', 'review') AND due_at >= ? AND due_at < ? ORDER BY due_at LIMIT 20",
                [...$args, $now, $soon]);
            $stuck = $q("SELECT id, title, assignee_name, updated_at FROM tasks WHERE user_id = ? AND project_id = ? AND deleted = 0
                           AND status = 'doing' AND updated_at < ? ORDER BY updated_at LIMIT 20", [...$args, $now - 7 * 86400000]);
            $review = $q("SELECT id, title, done_by FROM tasks WHERE user_id = ? AND project_id = ? AND deleted = 0 AND status = 'review'
                          ORDER BY updated_at LIMIT 20", $args);
            $commit = $q("SELECT id, text, owed_by, party, due_at FROM commitments WHERE user_id = ? AND project_id = ? AND status = 'open'
                            AND due_at IS NOT NULL AND due_at < ? ORDER BY due_at LIMIT 20", [...$args, $soon]);
            $late = $q("SELECT id, doc_code, doc_title, planned_at FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0
                          AND planned_at IS NOT NULL AND planned_at < ? AND (doc_status IS NULL OR doc_status IN ('planned', 'draft'))
                        ORDER BY planned_at LIMIT 20", [...$args, $now]);
            $recheck = $q('SELECT id, doc_code, path, needs_review_reason FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0
                             AND needs_review = 1 LIMIT 20', $args);
            $conflicts = $q("SELECT id, title FROM tasks WHERE user_id = ? AND project_id = ? AND deleted = 0 AND status <> 'done'
                               AND ai_kind = 'conflict_alert' LIMIT 10", $args);
            $contracts = $withContracts ? Contracts::deadlines($a, ['project_id' => $p['id'], 'days' => 3])['deadlines'] : [];
            $dues = $withFinance ? Finance::dues($a, ['project_id' => $p['id'], 'days' => 3])['dues'] : [];
            $item = [
                'project_id' => $p['id'], 'name' => $p['name'], 'code' => $p['code'],
                'letters_due' => array_map(fn($r) => Util::withTime($r + ['overdue' => (int)$r['reply_due'] < $now]), $letters),
                'open_comments' => $comments, 'tasks_overdue' => array_map([Util::class, 'withTime'], $overdue),
                'tasks_due_soon' => array_map([Util::class, 'withTime'], $dueSoon), 'tasks_stuck' => array_map([Util::class, 'withTime'], $stuck),
                'awaiting_review' => $review, 'commitments_due' => array_map([Util::class, 'withTime'], $commit),
                'late_documents' => array_map([Util::class, 'withTime'], $late), 'documents_to_recheck' => $recheck,
                'decision_conflicts' => $conflicts, 'contract_deadlines' => array_slice($contracts, 0, 20), 'finance_dues' => array_slice($dues, 0, 20),
            ];
            $count = count($letters) + count($overdue) + count($dueSoon) + count($stuck) + count($review) + count($commit)
                + count($late) + count($recheck) + count($conflicts) + count($contracts) + count($dues);
            if ($count > 0 || $comments > 0) {
                $item['attention'] = $count;
                $projects[] = $item;
            }
        }
        usort($projects, fn($x, $y) => $y['attention'] <=> $x['attention']);
        $inbox = 0;
        if ($a->canProject(null)) {
            $s = $pdo->prepare("SELECT COUNT(*) FROM tasks WHERE user_id = ? AND deleted = 0 AND project_id IS NULL AND parent_id IS NULL
                                  AND status <> 'done'");
            $s->execute([$a->userId]);
            $inbox = (int)$s->fetchColumn();
        }
        $out = ['date' => date('Y-m-d'), 'inbox' => $inbox, 'projects' => $projects];
        if (!$a->isAgent()) {
            // 1.7: the person's own section (tasks assigned to them, or theirs without an assignee)
            $brief = fn ($t) => Util::withTime(['id' => $t['id'], 'title' => $t['title'], 'project_id' => $t['project_id'],
                'project_name' => $t['project_name'], 'due_at' => $t['due_at'] === null ? null : (int)$t['due_at'], 'priority' => (int)$t['priority']]);
            $out['me'] = ['today' => array_map($brief, Bot::myTasks($a, 'today')), 'overdue' => array_map($brief, Bot::myTasks($a, 'overdue'))];
        }
        $out['text'] = self::text($out);
        return $out;
    }

    /** The report as a short message (bots). */
    public static function text(array $d): string
    {
        $fa = fn($n) => strtr((string)$n, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶',
            '7' => '۷', '8' => '۸', '9' => '۹']);
        $day = fn($ms) => $ms ? date('m/d', intdiv((int)$ms, 1000)) : '';
        $lines = ['📋 گزارش روزانهٔ TaskMAN — ' . $fa($d['date'])];
        if (!empty($d['me']) && ($d['me']['today'] || $d['me']['overdue'])) {
            $lines[] = '👤 کارهای من: امروز ' . $fa(count($d['me']['today'])) . '، عقب‌افتاده ' . $fa(count($d['me']['overdue']));
        }
        if ($d['inbox'] > 0) {
            $lines[] = '📥 صندوق ورودی: ' . $fa($d['inbox']) . ' مورد بدون پروژه';
        }
        if (!$d['projects']) {
            $lines[] = '✅ امروز مورد فوری‌ای نیست.';
        }
        foreach (array_slice($d['projects'], 0, 12) as $p) {
            $lines[] = '';
            $lines[] = '🔹 ' . $p['name'] . ($p['code'] ? " ({$p['code']})" : '');
            foreach (array_slice($p['letters_due'], 0, 5) as $l) {
                $lines[] = ($l['overdue'] ? '⛔ مهلت پاسخ گذشته: ' : '✉️ پاسخ نامه تا ' . $fa($day($l['reply_due'])) . ': ')
                    . ($l['doc_code'] ?: ($l['doc_title'] ?: basename((string)$l['path']))) . ($l['party'] ? " — {$l['party']}" : '');
            }
            foreach (array_slice($p['tasks_overdue'], 0, 5) as $t) {
                $lines[] = '⏰ عقب‌افتاده: ' . $t['title'] . ' (' . $fa($day($t['due_at'])) . ')';
            }
            foreach (array_slice($p['tasks_due_soon'], 0, 5) as $t) {
                $lines[] = '📅 نزدیک: ' . $t['title'] . ' (' . $fa($day($t['due_at'])) . ')';
            }
            foreach (array_slice($p['commitments_due'], 0, 5) as $c) {
                $lines[] = ($c['owed_by'] === 'us' ? '🤝 تعهد ما: ' : '🕓 تعهد طرف مقابل: ') . mb_substr($c['text'], 0, 90)
                    . ' (' . $fa($day($c['due_at'])) . ')';
            }
            foreach (array_slice($p['contract_deadlines'] ?? [], 0, 5) as $c) {
                $lines[] = ($c['overdue'] ? '⛔ سررسید گذشتهٔ قرارداد ' : '📑 سررسید قرارداد ') . $c['number'] . ': ' . mb_substr($c['title'], 0, 90)
                    . ' (' . $fa($day($c['due_at'])) . ')';
            }
            foreach (array_slice($p['finance_dues'] ?? [], 0, 5) as $c) {
                $lines[] = ($c['type'] === 'cheque' ? '🏦 سررسید چک ' : '💰 مهلت فاکتور ') . $c['number'] . ($c['client_name'] ? ' – ' . $c['client_name'] : '') . ': ' . $fa(number_format((float)$c['amount']))
                    . ' (' . $fa($day($c['due_at'])) . ')';
            }
            if ($p['awaiting_review']) {
                $lines[] = '🔍 در انتظار بازبینی: ' . $fa(count($p['awaiting_review'])) . ' کار AI';
            }
            if ($p['tasks_stuck']) {
                $lines[] = '🧊 بی‌حرکت بیش از یک هفته: ' . $fa(count($p['tasks_stuck'])) . ' تسک';
            }
            if ($p['late_documents']) {
                $lines[] = '📄 اسناد عقب از برنامهٔ MDL: ' . $fa(count($p['late_documents']));
            }
            if ($p['documents_to_recheck']) {
                $lines[] = '♻️ نیاز به بازنگری (به‌خاطر ریویژن سند مرتبط): ' . $fa(count($p['documents_to_recheck']));
            }
            foreach ($p['decision_conflicts'] as $c) {
                $lines[] = '⚠️ ' . $c['title'];
            }
            if ($p['open_comments'] > 0) {
                $lines[] = '💬 کامنت‌های باز اسناد: ' . $fa($p['open_comments']);
            }
        }
        return implode("\n", $lines);
    }

    /** 1.7 personal morning message: my tasks for today and my overdue ones; null when there is nothing. */
    public static function personal(Actor $a): ?string
    {
        $today = Bot::myTasks($a, 'today', 15);
        $late = Bot::myTasks($a, 'overdue', 15);
        if (!$today && !$late) {
            return null;
        }
        $tz = Notify::prefs($a->userId, $a->personId())['timezone'];
        $name = preg_replace('/ via .*$/u', '', $a->name) ?? $a->name;
        $lines = ["☀️ صبح بخیر $name — " . Jalali::human(Auth::now(), $tz)];
        $item = function (array $t, bool $time) use ($tz): string {
            $when = $t['due_at'] ? ' — ' . ($time ? Jalali::digits(Jalali::at((int)$t['due_at'], $tz)->format('H:i')) : Jalali::human((int)$t['due_at'], $tz)) : '';
            return '• ' . $t['title'] . ($t['project_name'] ? " [{$t['project_name']}]" : '') . $when . ((int)$t['priority'] >= 3 ? ' 🔥' : '');
        };
        if ($today) {
            $lines[] = '';
            $lines[] = '📅 امروز:';
            foreach ($today as $t) {
                $lines[] = $item($t, true);
            }
        }
        if ($late) {
            $lines[] = '';
            $lines[] = '⏰ عقب‌افتاده:';
            foreach ($late as $t) {
                $lines[] = $item($t, false);
            }
        }
        $lines[] = '';
        $lines[] = 'فهرست شماره‌دار: /today و /overdue';
        return implode("\n", $lines);
    }

    /** Cron: send the personal morning message to each person whose chosen time (default 08:00, their timezone) has come. */
    public static function sendPersonalDue(int $owner): int
    {
        $st = Db::pdo()->prepare('SELECT id, bale_chat_id, telegram_chat_id FROM users WHERE (id = ? OR owner_id = ?) AND disabled = 0');
        $st->execute([$owner, $owner]);
        $sent = 0;
        foreach ($st->fetchAll() as $u) {
            $pid = (int)$u['id'];
            $p = Notify::prefs($owner, $pid);
            $reach = !empty($u['bale_chat_id']) || !empty($u['telegram_chat_id']) || ($p['email'] !== '' && in_array('email', (array)$p['channels'], true));
            if (empty($p['digest']) || !$reach) {
                continue;
            }
            $now = Jalali::at(Auth::now(), $p['timezone']);
            $day = $now->format('Y-m-d');
            if ($now->format('H:i') < $p['digest_time'] || Settings::get($owner, "digest_personal.$pid") === $day) {
                continue;
            }
            Settings::set($owner, "digest_personal.$pid", $day);
            try {
                $text = self::personal(Auth::forPerson($pid, 'گزارش'));
                if ($text !== null && Notify::toPeople($owner, [$pid], $text)['sent'] > 0) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                error_log('TaskMAN personal digest: ' . $e->getMessage());
            }
        }
        return $sent;
    }

    /** Send today's report to every linked chat of the workspace (each person sees only their projects). */
    public static function sendAll(int $owner): int
    {
        $cfg = (array)Settings::get($owner, 'digest');
        $sent = 0;
        foreach (Members::audience($owner) as $u) {
            $a = Auth::forPerson((int)$u['id'], 'گزارش');
            $text = self::build($a)['text'];
            foreach ((array)$cfg['channels'] as $ch) {
                $chat = $u[$ch . '_chat_id'] ?? null;
                if ($chat && Bot::send($owner, $ch, (string)$chat, $text)) {
                    $sent++;
                }
            }
        }
        return $sent;
    }
}
