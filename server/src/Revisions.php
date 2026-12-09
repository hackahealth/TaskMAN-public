<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * What happens when a document gets a new version:
 *  - the text of the two versions is compared and an AI task «مقایسهٔ ریویژن» is created (summary + open comments);
 *  - documents that depend on it are flagged «نیاز به بازنگری»;
 *  - a new letter or minutes gets a task to extract commitments.
 */
final class Revisions
{
    public static function onNewVersion(Actor $a, string $fileId, int $ver): void
    {
        $st = Db::pdo()->prepare('SELECT * FROM files WHERE id = ? AND user_id = ?');
        $st->execute([$fileId, $a->userId]);
        $f = $st->fetch();
        if (!$f) {
            return;
        }
        $name = $f['doc_code'] ?: $f['path'];
        if ((int)$f['needs_review'] === 1) {
            Sync::serverUpdate('files', $fileId, ['needs_review' => 0, 'needs_review_reason' => null]);
        }
        Insights::flagDependents($a, $f, $ver);
        $metadata = FileMetadata::project($a->userId, $f['project_id']);
        if (($metadata[$fileId]['workspace_role'] ?? 'official') === 'working_draft') return;
        $new = TextIndex::text($fileId, $ver);
        if ($ver > 1 && $new !== null && $new !== '') {
            $old = TextIndex::text($fileId, $ver - 1);
            if ($old !== null && $old !== '' && preg_replace('/\s+/u', '', $old) !== preg_replace('/\s+/u', '', $new)) {
                $d = self::diff($old, $new);
                Documents::event($a, $f, 'revision_diff', 'v' . ($ver - 1), 'v' . $ver,
                    sprintf('+%d / −%d خط', $d['added'], $d['removed']), null, $ver);
                $open = self::openComments($fileId);
                Ai::spawnTask($a, $f['project_id'], 'revision_diff', "مقایسهٔ ریویژن: $name v" . ($ver - 1) . " → v$ver",
                    "سند «{$name}» نسخهٔ جدید گرفت (+{$d['added']} / −{$d['removed']} خط).\n\n"
                    . "1. get_revision_diff با file_id={$fileId} و version={$ver} را بخوان.\n"
                    . "2. تغییرات مهم را به فارسی خلاصه کن و با record_revision_summary ثبت کن.\n"
                    . ($open ? "3. این کامنت‌های باز را بررسی کن و آن‌هایی که در این نسخه رفع شده‌اند را در resolved_comment_ids بده: "
                        . implode('، ', array_map(fn($c) => "«" . mb_substr($c['body'], 0, 80) . "» ($c[id])", $open)) . "\n" : '')
                    . "4. complete_task با نتیجه (و input_tokens / output_tokens).", $fileId);
            }
        }
        if ($ver >= 1 && in_array($f['category'], ['letter', 'minutes'], true) && $new !== null && $new !== '') {
            Ai::spawnTask($a, $f['project_id'], 'commitments', "استخراج تعهدات: $name v$ver",
                "از متن «{$name}» (read_file با version={$ver}) تعهدها و مهلت‌ها را پیدا کن: چه کسی، چه کاری، تا کی.\n"
                . "همه را با record_commitments (file_id={$fileId}, version={$ver}) ثبت کن؛ owed_by=us برای کارهایی که ما باید انجام دهیم "
                . "(برایشان تسک ساخته می‌شود) و them برای تعهد طرف مقابل. سپس complete_task.", $fileId);
        }
    }

    /** @return list<array{id:string,body:string}> */
    private static function openComments(string $fileId): array
    {
        $st = Db::pdo()->prepare("SELECT id, body FROM file_comments WHERE file_id = ? AND status = 'open' AND deleted = 0
                                   ORDER BY created_at LIMIT 30");
        $st->execute([$fileId]);
        return $st->fetchAll();
    }

    /** Line diff: lists of [op, line] with op ' ', '+', '-' plus counts. Large inputs fall back to a set comparison. */
    public static function diff(string $old, string $new): array
    {
        $a = preg_split('/\R/u', $old) ?: [];
        $b = preg_split('/\R/u', $new) ?: [];
        $pre = 0;
        while ($pre < count($a) && $pre < count($b) && $a[$pre] === $b[$pre]) {
            $pre++;
        }
        $suf = 0;
        while ($suf < count($a) - $pre && $suf < count($b) - $pre && $a[count($a) - 1 - $suf] === $b[count($b) - 1 - $suf]) {
            $suf++;
        }
        $ma = array_slice($a, $pre, count($a) - $pre - $suf);
        $mb = array_slice($b, $pre, count($b) - $pre - $suf);
        $ops = [];
        $n = count($ma);
        $m = count($mb);
        if ($n * $m <= 1_500_000) {
            // LCS table, row by row (ints only).
            $L = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
            for ($i = $n - 1; $i >= 0; $i--) {
                for ($j = $m - 1; $j >= 0; $j--) {
                    $L[$i][$j] = $ma[$i] === $mb[$j] ? $L[$i + 1][$j + 1] + 1 : max($L[$i + 1][$j], $L[$i][$j + 1]);
                }
            }
            $i = $j = 0;
            while ($i < $n && $j < $m) {
                if ($ma[$i] === $mb[$j]) {
                    $ops[] = [' ', $ma[$i]];
                    $i++;
                    $j++;
                } elseif ($L[$i + 1][$j] >= $L[$i][$j + 1]) {
                    $ops[] = ['-', $ma[$i++]];
                } else {
                    $ops[] = ['+', $mb[$j++]];
                }
            }
            for (; $i < $n; $i++) {
                $ops[] = ['-', $ma[$i]];
            }
            for (; $j < $m; $j++) {
                $ops[] = ['+', $mb[$j]];
            }
        } else {
            $inB = array_count_values($mb);
            $inA = array_count_values($ma);
            foreach ($ma as $l) {
                $ops[] = [isset($inB[$l]) ? ' ' : '-', $l];
            }
            foreach ($mb as $l) {
                if (!isset($inA[$l])) {
                    $ops[] = ['+', $l];
                }
            }
        }
        $added = count(array_filter($ops, fn($o) => $o[0] === '+' && trim($o[1]) !== ''));
        $removed = count(array_filter($ops, fn($o) => $o[0] === '-' && trim($o[1]) !== ''));
        return ['ops' => $ops, 'added' => $added, 'removed' => $removed, 'same_before' => $pre, 'same_after' => $suf];
    }

    /** Tool get_revision_diff: changed lines between two versions (default: previous → latest) and the open comments. */
    public static function get(Actor $a, array $in): array
    {
        $a->require('read');
        $f = FileStore::resolve($a, $in);
        $to = (int)($in['to_version'] ?? $f['version_no']);
        $from = (int)($in['from_version'] ?? $to - 1);
        if ($from < 1 || $to <= $from) {
            throw new HttpError(400, 'need two versions: from_version < to_version');
        }
        $old = TextIndex::text($f['id'], $from);
        $new = TextIndex::text($f['id'], $to);
        if ($old === null || $new === null || $old === '' || $new === '') {
            throw new HttpError(422, 'no readable text for one of the versions (drawings / images cannot be compared as text)');
        }
        $d = self::diff($old, $new);
        $lines = [];
        $ctx = 2;
        $ops = $d['ops'];
        $keep = [];
        foreach ($ops as $k => $o) {
            if ($o[0] !== ' ') {
                for ($x = max(0, $k - $ctx); $x <= min(count($ops) - 1, $k + $ctx); $x++) {
                    $keep[$x] = true;
                }
            }
        }
        $last = -2;
        foreach (array_keys($keep) as $k) {
            if ($k !== $last + 1) {
                $lines[] = '@@';
            }
            $lines[] = $ops[$k][0] . ' ' . $ops[$k][1];
            $last = $k;
        }
        $total = count($lines);
        $lines = array_slice($lines, 0, 600);
        return ['file_id' => $f['id'], 'path' => $f['path'], 'doc_code' => $f['doc_code'], 'from_version' => $from,
            'to_version' => $to, 'added' => $d['added'], 'removed' => $d['removed'],
            'diff' => implode("\n", $lines) . ($total > 600 ? "\n… (" . ($total - 600) . ' more lines)' : ''),
            'open_comments' => self::openComments($f['id'])];
    }

    /** Tool record_revision_summary: the AI's summary of a revision, and the comments the new version resolves. */
    public static function recordSummary(Actor $a, array $in): array
    {
        $a->require('write');
        $f = FileStore::resolve($a, $in);
        $summary = Util::str($in, 'summary', 20000, true);
        $ver = (int)($in['version'] ?? $f['version_no']);
        Documents::event($a, $f, 'revision_summary', null, 'v' . $ver, mb_substr($summary, 0, 1000), null, $ver);
        History::log($a, $f['project_id'], null, 'revision_summary', ($f['doc_code'] ?: $f['path']) . " v$ver — $summary");
        $resolved = 0;
        foreach ((array)($in['resolved_comment_ids'] ?? []) as $cid) {
            if (is_string($cid) && Sync::validId($cid)) {
                try {
                    Documents::setCommentStatus($a, ['comment_id' => $cid, 'status' => 'resolved',
                        'note' => "رفع‌شده در v$ver (به گفتهٔ {$a->name})"]);
                    $resolved++;
                } catch (HttpError) {
                    // a comment of another document or already closed: skip
                }
            }
        }
        return ['ok' => true, 'resolved_comments' => $resolved];
    }
}
