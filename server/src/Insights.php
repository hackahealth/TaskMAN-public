<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Phase 4 helpers: ask a project, commitments, document dependencies, reply drafts, delay forecast,
 * decision conflicts and voice notes → tasks.
 */
final class Insights
{
    // ------------------------------------------------------------ ask the project

    /**
     * Passages that answer a question: document text (with code, revision, version), decisions and facts, tasks
     * and history, ranked by how many of the question's words they contain. The AI writes the answer from them
     * and cites the sources.
     */
    public static function ask(Actor $a, array $in): array
    {
        $a->require('read');
        $q = Util::str($in, 'question', 1000, true);
        $pid = Util::id($in, 'project_id', false);
        if ($pid !== null) {
            Projects::get($a, $pid);
        }
        $limit = max(1, min(30, (int)($in['limit'] ?? 12)));
        $terms = self::terms($q);
        if (!$terms) {
            throw new HttpError(400, 'the question has no searchable words');
        }
        $pdo = Db::pdo();
        $hits = [];
        // Document text: score by terms present, a passage around the best term.
        $or = implode(' OR ', array_fill(0, count($terms), 't.body LIKE ?'));
        $args = [$a->userId, ...array_map(fn ($t) => '%' . addcslashes($t, '%_\\') . '%', $terms)];
        $sql = "SELECT f.id, f.project_id, f.path, f.doc_code, f.doc_title, f.revision, f.version_no, f.category, t.body
                  FROM file_text t JOIN files f ON f.id = t.file_id AND f.version_no = t.version_no
                 WHERE t.user_id = ? AND f.deleted = 0 AND ($or)" . ($pid ? ' AND t.project_id = ?' : '') . ' LIMIT 200';
        $st = $pdo->prepare($sql);
        $st->execute($pid ? [...$args, $pid] : $args);
        foreach ($st->fetchAll() as $r) {
            if (!in_array('documents', Policy::permissions($a)['modules'], true)) {
                continue;
            }
            if (!$a->canProject($r['project_id'])) {
                continue;
            }
            $body = mb_strtolower((string)$r['body']);
            $found = array_values(array_filter($terms, fn ($t) => str_contains($body, $t)));
            $best = $found[0];
            foreach ($found as $t) {
                if (mb_substr_count($body, $t) < mb_substr_count($body, $best)) {
                    $best = $t; // the rarest word marks the most specific passage
                }
            }
            $hits[] = ['type' => 'document', 'score' => count($found) * 2 + ($r['doc_code'] ? 0.5 : 0),
                'source' => ['file_id' => $r['id'], 'project_id' => $r['project_id'], 'path' => $r['path'], 'doc_code' => $r['doc_code'],
                    'title' => $r['doc_title'], 'revision' => $r['revision'], 'version' => (int)$r['version_no'], 'category' => $r['category']],
                'passage' => TextIndex::snippet((string)$r['body'], $best, 700)];
        }
        $like = function (string $table, array $cols, string $select, float $weight) use ($a, $pdo, $terms, $pid, &$hits) {
            if (!in_array($table === 'memories' ? 'memories' : 'tasks', Policy::permissions($a)['modules'], true)) {
                return;
            }
            $conds = [];
            $args = [$a->userId];
            foreach ($terms as $t) {
                foreach ($cols as $c) {
                    $conds[] = "$c LIKE ?";
                    $args[] = '%' . addcslashes($t, '%_\\') . '%';
                }
            }
            $sql = "SELECT $select FROM $table WHERE user_id = ? AND deleted = 0" . ($table === 'tasks' ? ' AND ai_kind IS NULL' : " AND state='confirmed'") . " AND (" . implode(' OR ', $conds) . ')'
                . ($pid ? ' AND project_id = ?' : '') . ' ORDER BY updated_at DESC LIMIT 60';
            $st = $pdo->prepare($sql);
            $st->execute($pid ? [...$args, $pid] : $args);
            foreach ($st->fetchAll() as $r) {
                if (!$a->canProject($r['project_id'])) {
                    continue;
                }
                $text = (string)($r['text'] ?? '');
                $n = mb_strtolower(Search::normalize($text));
                $found = count(array_filter($terms, fn ($t) => str_contains($n, $t)));
                $src = $r;
                unset($src['text']);
                $hits[] = ['type' => $table === 'memories' ? 'memory' : 'task', 'score' => $found * $weight
                    + (($r['kind'] ?? '') === 'decision' ? 1 : 0), 'source' => Util::withTime($src), 'passage' => mb_substr($text, 0, 700)];
            }
        };
        // 2.2: memories come from the memory engine (ranked, current only; proposed ones are marked by state)
        if (in_array('memories', Policy::permissions($a)['modules'], true)) {
            foreach (MemoryEngine::recall($a, $q, ['project_id' => $pid, 'limit' => 10, 'max_chars' => 700, 'include_global' => true, 'all_projects' => $pid === null])['memories'] as $m) {
                $hits[] = ['type' => 'memory', 'score' => $m['score'] * max(2, count($terms)) * 2.4 + ($m['kind'] === 'decision' ? 1 : 0),
                    'source' => ['id' => $m['id'], 'project_id' => $m['project_id'] ?? $pid, 'kind' => $m['kind'], 'state' => $m['state'],
                        'author' => $m['author'], 'updated' => $m['updated']], 'passage' => $m['content']];
            }
        }
        $like(
            'tasks',
            ['title', 'description', 'result'],
            "id, project_id, title, status, updated_at, CONCAT(title, '\n', COALESCE(description, ''), '\n', COALESCE(result, '')) AS text",
            1.5
        );
        try {
            $hits = array_merge($hits, Semantic::search($a, $q, $pid, $limit));
        } catch (HttpError) { /* lexical results remain available */
        }
        usort($hits, fn ($x, $y) => $y['score'] <=> $x['score']);
        return ['question' => $q, 'terms' => $terms, 'sources' => array_slice($hits, 0, $limit),
            'instructions' => 'Answer in Persian from these sources only; cite each fact as [doc_code or path, rev, vN] or [memory/task]. '
                . 'Say clearly when the sources do not answer the question.'];
    }

    /** For bots: the best passages as a short message. */
    public static function askText(Actor $a, string $question): string
    {
        $r = self::ask($a, ['question' => $question, 'limit' => 5]);
        if (!$r['sources']) {
            return 'چیزی در اسناد و تصمیم‌ها پیدا نشد.';
        }
        $lines = ["🔎 «{$question}»"];
        foreach ($r['sources'] as $h) {
            $s = $h['source'];
            $ref = $h['type'] === 'document'
                ? '📄 ' . ($s['doc_code'] ?: $s['path']) . ($s['revision'] ? " rev {$s['revision']}" : '') . " v{$s['version']}"
                : ($h['type'] === 'memory' ? '🧠 ' . ($s['kind'] === 'decision' ? 'تصمیم' : 'حافظه') : '✅ تسک');
            $lines[] = '';
            $lines[] = $ref;
            $lines[] = mb_substr(trim(preg_replace('/\s+/u', ' ', $h['passage']) ?? ''), 0, 350);
        }
        return implode("\n", $lines);
    }

    /** App: send a question to the default AI as a task; the answer comes back as the task's result. */
    public static function askAi(Actor $a, array $in): array
    {
        $a->require('write');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $q = Util::str($in, 'question', 2000, true);
        $id = Ai::spawnTask(
            $a,
            $pid,
            'ask',
            'پرسش: ' . mb_substr($q, 0, 150),
            "سؤال کاربر: $q\n\n1. ask_project با همین سؤال (project_id=$pid) را صدا بزن.\n"
            . "2. فقط از منابع برگشتی جواب بده و هر نکته را با [کد سند، ریویژن، نسخه] ارجاع بده.\n"
            . '3. جواب را در result با complete_task بنویس (input_tokens / output_tokens هم بده).',
            null,
            2
        );
        return ['task_id' => $id];
    }

    /** Words of a question without short/stop words, normalized. */
    private static function terms(string $q): array
    {
        $stop = ['چه', 'چی', 'کی', 'کجا', 'چرا', 'آیا', 'است', 'بود', 'شد', 'های', 'ها', 'برای', 'با', 'از', 'به', 'در', 'که', 'این', 'آن',
            'را', 'تا', 'یا', 'و', 'هم', 'چطور', 'چگونه', 'کدام', 'what', 'the', 'is', 'of', 'and', 'for', 'to', 'in', 'a', 'an', 'which'];
        $words = preg_split('/[\s\p{P}]+/u', mb_strtolower(Search::normalize($q))) ?: [];
        $out = [];
        foreach ($words as $w) {
            if (mb_strlen($w) >= 2 && !in_array($w, $stop, true) && !in_array($w, $out, true)) {
                $out[] = $w;
            }
        }
        return array_slice($out, 0, 8);
    }

    // ------------------------------------------------------------ commitments

    /** Record commitments found in a letter / minutes. Ours (owed_by=us) also become tasks. */
    public static function recordCommitments(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
        $a->require('write');
        $fileId = Util::id($in, 'file_id', false);
        $pid = Util::id($in, 'project_id', false);
        if ($fileId !== null) {
            $f = FileStore::resolve($a, ['file_id' => $fileId]);
            $pid = $f['project_id'];
            $version = isset($in['version']) ? (int)$in['version'] : (int)$f['version_no'];
            FileStore::versionRow($f, $version);
        }
        if ($pid === null) {
            throw new HttpError(400, 'give file_id or project_id');
        }
        Projects::get($a, $pid);
        $items = $in['items'] ?? null;
        if (!is_array($items) || !$items) {
            throw new HttpError(400, "'items' must be a non-empty array of {text, owed_by: us|them, party?, due_at?}");
        }
        $pdo = Db::pdo();
        $ids = [];
        foreach (array_slice($items, 0, 50) as $it) {
            if (!is_array($it)) {
                continue;
            }
            $text = Util::str($it, 'text', 1000, true);
            $owed = ($it['owed_by'] ?? 'us') === 'them' ? 'them' : 'us';
            $due = Util::time($it['due_at'] ?? null);
            $event = hash('sha256', json_encode([$pid, $fileId, $version ?? null, Search::normalize($text), $owed, $due, $it['party'] ?? null]));
            $key = 'cmt:'.substr($event, 0, 60);
            if ($existing = Settings::get($a->userId, $key)) {
                $ids[] = $existing;
                continue;
            }
            $taskId = null;
            if ($owed === 'us') {
                $taskId = Tasks::create($a, ['project_id' => $pid, 'title' => mb_substr($text, 0, 300), 'due_at' => $due,
                    'description' => 'تعهد ثبت‌شده' . ($fileId ? ' از سند ' . ($f['doc_code'] ?: $f['path']) : '')
                        . (!empty($it['party']) ? ' — طرف: ' . $it['party'] : '')])['task_id'];
            }
            $id = Sync::uuid();
            $now = Auth::now();
            $pdo->prepare('INSERT INTO commitments (id, user_id, project_id, file_id, task_id, owed_by, party, text, due_at, status, author,
                           created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$id, $a->userId, $pid, $fileId, $taskId, $owed, Util::str($it, 'party', 255), $text, $due, 'open', $a->name,
                    $now, $now]);
            Settings::set($a->userId, $key, $id);
            $ids[] = $id;
        }
        History::log($a, $pid, null, 'commitments', count($ids) . ' تعهد ثبت شد');
        return ['commitment_ids' => $ids];
        });
    }

    public static function listCommitments(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $status = (string)($in['status'] ?? 'open');
        $st = Db::pdo()->prepare('SELECT c.*, f.path, f.doc_code FROM commitments c LEFT JOIN files f ON f.id = c.file_id
                                   WHERE c.user_id = ? AND c.project_id = ?' . ($status === 'all' ? '' : ' AND c.status = ?')
            . ' ORDER BY c.status = \'open\' DESC, c.due_at IS NULL, c.due_at LIMIT 500');
        $st->execute($status === 'all' ? [$a->userId, $pid] : [$a->userId, $pid, $status]);
        $now = Auth::now();
        return ['commitments' => array_map(fn ($r) => Util::withTime($r + ['overdue' => $r['status'] === 'open' && $r['due_at'] !== null
            && (int)$r['due_at'] < $now]), $st->fetchAll())];
    }

    public static function updateCommitment(Actor $a, array $in): array
    {
        $a->require('write');
        $id = Util::id($in, 'commitment_id');
        $st = Db::pdo()->prepare('SELECT * FROM commitments WHERE id = ? AND user_id = ?');
        $st->execute([$id, $a->userId]);
        $c = $st->fetch();
        if (!$c) {
            throw new HttpError(404, 'commitment not found');
        }
        Projects::get($a, $c['project_id']);
        $f = ['updated_at' => Auth::now()];
        if (isset($in['status'])) {
            if (!in_array($in['status'], ['open', 'done', 'cancelled'], true)) {
                throw new HttpError(400, 'status must be open, done or cancelled');
            }
            $f['status'] = $in['status'];
        }
        if (array_key_exists('due_at', $in)) {
            $f['due_at'] = Util::time($in['due_at']);
        }
        if (array_key_exists('text', $in)) {
            $f['text'] = Util::str($in, 'text', 1000, true);
        }
        $set = implode(', ', array_map(fn ($k) => "`$k` = ?", array_keys($f)));
        Db::pdo()->prepare("UPDATE commitments SET $set WHERE id = ?")->execute([...array_values($f), $id]);
        History::log($a, $c['project_id'], $c['task_id'], 'commitment', mb_substr($c['text'], 0, 120) . ' ← ' . ($f['status'] ?? 'ویرایش'));
        return ['ok' => true];
    }

    // ------------------------------------------------------------ document dependencies

    /** Replace the list of documents this one depends on (e.g. a drawing on a calculation). */
    public static function setLinks(Actor $a, array $in): array
    {
        $a->require('write');
        $f = FileStore::resolve($a, $in);
        $deps = array_values(array_unique(array_map('strtolower', array_filter((array)($in['depends_on'] ?? []), [Sync::class, 'validId']))));
        $deps = array_values(array_diff($deps, [$f['id']]));
        $pdo = Db::pdo();
        if ($deps) {
            $q = implode(',', array_fill(0, count($deps), '?'));
            $st = $pdo->prepare("SELECT COUNT(*) FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0 AND id IN ($q)");
            $st->execute([$a->userId, $f['project_id'], ...$deps]);
            if ((int)$st->fetchColumn() !== count($deps)) {
                throw new HttpError(404, 'dependencies must be documents of the same project');
            }
        }
        $pdo->prepare('DELETE FROM doc_links WHERE file_id = ?')->execute([$f['id']]);
        $ins = $pdo->prepare('INSERT INTO doc_links (file_id, depends_on, user_id, created_at) VALUES (?, ?, ?, ?)');
        foreach ($deps as $d) {
            $ins->execute([$f['id'], $d, $a->userId, Auth::now()]);
        }
        Documents::event($a, $f, 'links', null, count($deps) . ' وابستگی');
        return ['ok' => true, 'depends_on' => $deps];
    }

    public static function links(Actor $a, string $fileId): array
    {
        $q = function (string $sql) use ($a, $fileId): array {
            $st = Db::pdo()->prepare($sql);
            $st->execute([$fileId, $a->userId]);
            return $st->fetchAll();
        };
        return [
            'depends_on' => $q('SELECT f.id, f.path, f.doc_code, f.doc_title, f.revision FROM doc_links l JOIN files f ON f.id = l.depends_on
                                 WHERE l.file_id = ? AND l.user_id = ? AND f.deleted = 0'),
            'dependents' => $q('SELECT f.id, f.path, f.doc_code, f.doc_title, f.revision, f.needs_review FROM doc_links l
                                  JOIN files f ON f.id = l.file_id WHERE l.depends_on = ? AND l.user_id = ? AND f.deleted = 0'),
        ];
    }

    /** A new version of a document: everything that depends on it needs a re-check. */
    public static function flagDependents(Actor $a, array $f, int $ver): void
    {
        $st = Db::pdo()->prepare('SELECT f.* FROM doc_links l JOIN files f ON f.id = l.file_id WHERE l.depends_on = ? AND l.user_id = ?
                                    AND f.deleted = 0');
        $st->execute([$f['id'], $a->userId]);
        $name = $f['doc_code'] ?: $f['path'];
        foreach ($st->fetchAll() as $d) {
            $reason = mb_substr("ریویژن جدید $name (v$ver)", 0, 255);
            Sync::serverUpdate('files', $d['id'], ['needs_review' => 1, 'needs_review_reason' => $reason]);
            Documents::event($a, $d, 'needs_review', null, null, $reason);
        }
    }

    // ------------------------------------------------------------ letter reply drafts

    public static function askReplyDraft(Actor $a, array $f): void
    {
        $name = $f['doc_code'] ?: ($f['doc_title'] ?: $f['path']);
        Ai::spawnTask(
            $a,
            $f['project_id'],
            'letter_reply',
            "پیش‌نویس پاسخ نامه: $name",
            "نامهٔ واردهٔ «{$name}»" . ($f['party'] ? " از {$f['party']}" : '') . " باز است و پاسخ می‌خواهد"
            . ($f['reply_due'] ? ' تا ' . date('Y-m-d', intdiv((int)$f['reply_due'], 1000)) : '') . ".\n\n"
            . "1. نامه را بخوان (get_document / read_file با file_id={$f['id']}) و با ask_project اسناد و تصمیم‌های مرتبط را پیدا کن.\n"
            . "2. پیش‌نویس پاسخ رسمی فارسی بنویس و با save_reply_draft ذخیره کن (به اسناد با کد و ریویژن ارجاع بده).\n"
            . '3. complete_task. کاربر پیش‌نویس را می‌بیند، ویرایش و تأیید می‌کند.',
            $f['id'],
            2,
            $f['reply_due'] ? (int)$f['reply_due'] : null
        );
    }

    public static function saveReplyDraft(Actor $a, array $in): array
    {
        $a->require('write');
        $f = FileStore::resolve($a, $in);
        $draft = Util::str($in, 'draft', 60000, true);
        Sync::serverUpdate('files', $f['id'], ['reply_draft' => $draft]);
        Documents::event($a, $f, 'reply_draft', null, null, mb_substr($draft, 0, 300));
        return ['ok' => true];
    }

    /** User: approve (optionally edited) draft → an outgoing letter file; the incoming letter is closed. */
    public static function approveReplyDraft(Actor $a, array $in): array
    {
        $a->require('write');
        if ($a->isAgent()) {
            throw new HttpError(403, 'only the user approves a reply');
        }
        $f = FileStore::resolve($a, $in);
        $text = Util::str($in, 'text', 60000) ?? (string)$f['reply_draft'];
        if (trim($text) === '') {
            throw new HttpError(400, 'there is no draft to approve');
        }
        $name = $f['doc_code'] ?: pathinfo($f['path'], PATHINFO_FILENAME);
        $path = 'letters/out/' . date('Y-m-d') . ' پاسخ ' . preg_replace('/[\\\\\/:*?"<>|]+/u', ' ', (string)$name) . '.md';
        // Signed by the project's letter signers (names chosen by the owner, never the AI).
        $lang = preg_match('/[\x{0600}-\x{06FF}]/u', $text) ? 'fa' : 'en';
        $sig = Signers::signatureBlock($a->userId, Signers::forKind($a->userId, $f['project_id'], 'letter'), $lang);
        if ($sig !== '' && !str_contains($text, $sig)) {
            $text = rtrim($text) . "\n\n" . $sig . "\n";
        }
        $res = FileStore::store($a, $f['project_id'], $path, $text, 'text/markdown', 'پاسخ تأییدشده');
        Documents::setInfo($a, ['file_id' => $res['file_id'], 'category' => 'letter', 'direction' => 'out', 'party' => $f['party'],
            'doc_date' => Auth::now(), 'doc_title' => 'پاسخ ' . ($f['doc_title'] ?: $name)]);
        Documents::setInfo($a, ['file_id' => $f['id'], 'letter_state' => 'closed', 'note' => "پاسخ: $path"]);
        Sync::serverUpdate('files', $f['id'], ['reply_draft' => null]);
        return ['ok' => true, 'reply_file_id' => $res['file_id'], 'path' => $path];
    }

    // ------------------------------------------------------------ delay forecast

    /**
     * S-curve and forecast from the MDL: planned vs actual issued documents per week (cumulative), and per discipline
     * the rate of the last 8 weeks and the forecast finish date.
     */
    public static function forecast(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $mdl = Documents::mdlAll($a, ['project_id' => $pid])['documents'];
        $now = Auth::now();
        $week = 7 * 86400000;
        $plans = [];
        $actuals = [];
        $disc = [];
        foreach ($mdl as $d) {
            if ($d['doc_status'] === 'void') {
                continue;
            }
            $issued = $d['first_issued_at'] ?? null;
            if ($issued === null && in_array($d['doc_status'], ['issued', 'for_review', 'commented', 'approved'], true)) {
                $issued = (int)$d['updated_at'];
            }
            if ($d['planned_at']) {
                $plans[] = (int)$d['planned_at'];
            }
            if ($issued) {
                $actuals[] = (int)$issued;
            }
            $k = $d['discipline'] ?: '—';
            $disc[$k] ??= ['discipline' => $k, 'total' => 0, 'issued' => 0, 'late' => 0, 'recent' => 0, 'last_planned' => null];
            $disc[$k]['total']++;
            if ($issued) {
                $disc[$k]['issued']++;
                if ($issued > $now - 8 * $week) {
                    $disc[$k]['recent']++;
                }
            }
            if ($d['late']) {
                $disc[$k]['late']++;
            }
            if ($d['planned_at']) {
                $disc[$k]['last_planned'] = max((int)$disc[$k]['last_planned'], (int)$d['planned_at']);
            }
        }
        $all = array_merge($plans, $actuals);
        $series = [];
        if ($all) {
            $start = min($all) - (min($all) % $week);
            $end = max(max($all), $now) + $week;
            sort($plans);
            sort($actuals);
            for ($t = $start, $i = 0; $t <= $end && $i < 260; $t += $week, $i++) {
                $series[] = ['week' => date('Y-m-d', intdiv($t, 1000)),
                    'planned' => count(array_filter($plans, fn ($p) => $p <= $t + $week)),
                    'actual' => $t <= $now ? count(array_filter($actuals, fn ($x) => $x <= $t + $week)) : null];
            }
        }
        $rows = [];
        foreach ($disc as $d) {
            $remaining = $d['total'] - $d['issued'];
            $rate = $d['recent'] / 8; // documents per week
            $d['remaining'] = $remaining;
            $d['rate_per_week'] = round($rate, 2);
            $d['forecast_finish'] = $remaining === 0 ? null : ($rate > 0 ? date('Y-m-d', intdiv((int)($now + $remaining / $rate * $week), 1000)) : null);
            $d['last_planned'] = $d['last_planned'] ? date('Y-m-d', intdiv($d['last_planned'], 1000)) : null;
            $d['behind'] = $d['forecast_finish'] !== null && $d['last_planned'] !== null && $d['forecast_finish'] > $d['last_planned'];
            $d['stalled'] = $remaining > 0 && $rate === 0.0;
            unset($d['recent']);
            $rows[] = $d;
        }
        usort($rows, fn ($x, $y) => [$y['late'], $y['remaining']] <=> [$x['late'], $x['remaining']]);
        $total = count($mdl);
        $done = count($actuals);
        $planNow = count(array_filter($plans, fn ($p) => $p <= $now));
        return ['project_id' => $pid, 'total' => $total, 'issued' => $done, 'planned_by_now' => $planNow,
            'progress' => $total ? round($done / $total, 3) : null, 'planned_progress' => $total ? round($planNow / $total, 3) : null,
            'series' => $series, 'disciplines' => $rows];
    }

    // ------------------------------------------------------------ decision conflicts

    /** A new decision: if earlier decisions of the project share many words, an AI checks them for a conflict. */
    public static function onDecision(Actor $a, string $memoryId, ?string $pid, string $content): void
    {
        $words = fn (string $s) => array_unique(array_filter(
            preg_split('/[\s\p{P}]+/u', mb_strtolower(Search::normalize($s))) ?: [],
            fn ($w) => mb_strlen($w) >= 3
        ));
        $mine = $words($content);
        if (count($mine) < 2) {
            return;
        }
        $st = Db::pdo()->prepare("SELECT id, content, created_at FROM memories WHERE user_id = ? AND deleted = 0 AND kind = 'decision'
                                     AND id <> ? AND " . ($pid === null ? 'project_id IS NULL' : 'project_id = ?') . ' ORDER BY created_at DESC LIMIT 300');
        $st->execute($pid === null ? [$a->userId, $memoryId] : [$a->userId, $memoryId, $pid]);
        $similar = [];
        foreach ($st->fetchAll() as $m) {
            $other = $words((string)$m['content']);
            $common = count(array_intersect($mine, $other));
            $union = count(array_unique(array_merge($mine, $other)));
            if ($union > 0 && $common >= 2 && $common / $union >= 0.2) {
                $similar[] = $m + ['overlap' => round($common / $union, 2)];
            }
        }
        if (!$similar) {
            return;
        }
        usort($similar, fn ($x, $y) => $y['overlap'] <=> $x['overlap']);
        $list = implode("\n", array_map(fn ($m) => "- ({$m['id']}, " . date('Y-m-d', intdiv((int)$m['created_at'], 1000)) . ') '
            . mb_substr($m['content'], 0, 400), array_slice($similar, 0, 5)));
        Ai::spawnTask(
            $a,
            $pid,
            'conflicts',
            'بررسی تناقض تصمیم: ' . mb_substr($content, 0, 80),
            "تصمیم جدید ($memoryId):\n$content\n\nتصمیم‌های قبلی مشابه:\n$list\n\n"
            . "اگر تصمیم جدید با یکی از این‌ها در تضاد است، flag_conflict با memory_id و other_memory_id و توضیح بده "
            . '(برای کاربر هشدار ساخته می‌شود). اگر تضادی نیست فقط complete_task با نتیجهٔ «تناقضی نیست».',
            null
        );
    }

    /** AI found a conflict: a high-priority task for the user (shown in the daily report). */
    public static function flagConflict(Actor $a, array $in): array
    {
        $a->require('write');
        $ids = [Util::id($in, 'memory_id'), Util::id($in, 'other_memory_id')];
        $st = Db::pdo()->prepare('SELECT id, project_id, content FROM memories WHERE id = ? AND user_id = ? AND deleted = 0');
        $mems = [];
        foreach ($ids as $id) {
            $st->execute([$id, $a->userId]);
            $m = $st->fetch();
            if (!$m) {
                throw new HttpError(404, "memory $id not found");
            }
            $a->requireProject($m['project_id']);
            $mems[] = $m;
        }
        $note = Util::str($in, 'note', 2000, true);
        $tid = Ai::spawnTask(
            $a,
            $mems[0]['project_id'],
            'conflict_alert',
            'تناقض تصمیم‌ها: ' . mb_substr($mems[0]['content'], 0, 60),
            "**تصمیم جدید:** {$mems[0]['content']}\n\n**تصمیم قبلی:** {$mems[1]['content']}\n\n**توضیح {$a->name}:** $note\n\n"
            . 'یکی را تأیید و دیگری را اصلاح یا حذف کنید.',
            null,
            2
        );
        if ($tid !== null) {
            // Only the user resolves a conflict between decisions.
            Sync::serverUpdate('tasks', $tid, ['ai_permit' => null, 'ai_permit_agent' => null, 'ai_permit_src' => 'user']);
        }
        return ['ok' => true, 'task_id' => $tid];
    }

    // ------------------------------------------------------------ voice notes

    /** A voice note on a task: an AI transcribes it, writes the text into the task and splits it into sub-tasks. */
    public static function onVoice(Actor $a, array $task, string $attachmentId, string $name): void
    {
        Ai::spawnTask(
            $a,
            $task['project_id'],
            'voice',
            'متنی کردن ویس: ' . mb_substr($task['title'], 0, 80) . " ($name)",
            "ویس «{$name}» روی تسک «{$task['title']}» ({$task['id']}) ضبط شده.\n\n"
            . "1. read_attachment با attachment_id=$attachmentId (فایل صوتی base64) را بگیر و متن فارسی آن را بنویس.\n"
            . "2. متن را با update_task در توضیحات همان تسک ({$task['id']}) اضافه کن"
            . ($task['project_id'] === null ? '؛ اگر پروژه مشخص است با assign_project منتقلش کن' : '') . ".\n"
            . "3. کارهای قابل پیگیری را با create_subtasks زیر همان تسک بساز (mark_parent_processed=true).\n"
            . '4. complete_task با خلاصه. اگر نمی‌توانی صدا را بشنوی، به مدلی که می‌تواند (مثلاً Gemini) واگذار کن.',
            null
        );
    }
}
