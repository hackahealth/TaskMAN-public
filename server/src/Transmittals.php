<?php
declare(strict_types=1);

namespace TaskMan;

/**
 * Transmittals: a numbered sheet that sends a set of documents (code, title, revision) to a party for a purpose.
 * Creating one logs a «transmittal» event on every document (MDR) and can set their status; the sheet opens as a
 * printable page (save as PDF from the browser).
 */
final class Transmittals
{
    public const PURPOSES = [
        'for_review' => 'جهت بررسی', 'for_approval' => 'جهت تأیید', 'for_information' => 'جهت اطلاع',
        'for_construction' => 'جهت اجرا', 'as_built' => 'چون‌ساخت',
    ];
    private const STATUS_FOR = ['for_review' => 'for_review', 'for_approval' => 'for_review', 'for_information' => 'issued',
        'for_construction' => 'issued', 'as_built' => 'issued'];

    public static function create(Actor $a, array $in): array
    {
        $a->require('write');
        $pid = Util::id($in, 'project_id');
        $p = Projects::get($a, $pid);
        $purpose = (string)($in['purpose'] ?? 'for_review');
        if (!isset(self::PURPOSES[$purpose])) {
            throw new HttpError(400, 'purpose must be one of ' . implode(', ', array_keys(self::PURPOSES)));
        }
        $ids = array_values(array_unique(array_filter((array)($in['file_ids'] ?? []), [Sync::class, 'validId'])));
        if (!$ids) {
            throw new HttpError(400, "give 'file_ids': the documents to send");
        }
        $due = Util::time($in['reply_due'] ?? null);
        $pdo = Db::pdo();
        $in2 = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT * FROM files WHERE user_id = ? AND project_id = ? AND deleted = 0 AND version_no > 0 AND id IN ($in2)");
        $st->execute([$a->userId, $pid, ...array_map('strtolower', $ids)]);
        $files = $st->fetchAll();
        if (count($files) !== count($ids)) {
            throw new HttpError(404, 'some documents were not found in this project (or are only planned)');
        }
        // A transmittal is an issuance record even when set_status=false.
        foreach ($files as $qualityFile) DocumentQa::requirePassed($a,$qualityFile['id'],(int)$qualityFile['version_no']);
        $st = $pdo->prepare('SELECT COUNT(*) FROM transmittals WHERE user_id = ? AND project_id = ?');
        $st->execute([$a->userId, $pid]);
        $seq = (int)$st->fetchColumn() + 1;
        $prefix = strtoupper((string)($p['code'] ?: substr($pid, 0, 6)));
        $number = Util::str($in, 'number', 64) ?? sprintf('TR-%s-%03d', $prefix, $seq);
        $items = [];
        foreach ($files as $f) {
            $items[] = ['file_id' => $f['id'], 'doc_code' => $f['doc_code'], 'client_doc_code' => $f['client_doc_code'],
                'title' => $f['doc_title'] ?: basename($f['path']), 'revision' => $f['revision'], 'version' => (int)$f['version_no'],
                'path' => $f['path']];
        }
        usort($items, fn($x, $y) => [(string)$x['doc_code'], $x['path']] <=> [(string)$y['doc_code'], $y['path']]);
        // Names on the sheet: the transmittal signers of the project (never the AI that made it), and per document its preparer.
        $names = Signers::namesForProject($a->userId, $pid, $files);
        foreach ($items as &$it) {
            $it['signers'] = $names[$it['file_id']] ?? null;
        }
        unset($it);
        $sign = Signers::forKind($a->userId, $pid, 'transmittal');
        $signers = array_map(fn($s) => $s ? ['name' => $s['name'], 'title' => $s['title']] : null, $sign);
        $id = Sync::uuid();
        $pdo->prepare('INSERT INTO transmittals (id, user_id, project_id, number, to_party, subject, purpose, note, items, author, created_at,
                                                 signers)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $a->userId, $pid, $number, Util::str($in, 'to_party', 255), Util::str($in, 'subject', 255), $purpose,
                Util::str($in, 'note', 5000), json_encode($items, JSON_UNESCAPED_UNICODE), $a->name, Auth::now(),
                json_encode($signers, JSON_UNESCAPED_UNICODE)]);
        $setStatus = !array_key_exists('set_status', $in) || !empty($in['set_status']);
        foreach ($files as $f) {
            $info = ['file_id' => $f['id'], 'transmittal' => $number, 'note' => self::PURPOSES[$purpose]
                . (($to = Util::str($in, 'to_party', 255)) ? " — به $to" : '')];
            if ($setStatus && !in_array($f['doc_status'], ['approved'], true)) {
                $info['doc_status'] = self::STATUS_FOR[$purpose];
            }
            Documents::setInfo($a, $info);
            DocRevisions::sent($a, $f, $purpose, $number, $due);
        }
        History::log($a, $pid, null, 'transmittal', "$number: " . count($files) . ' سند ' . self::PURPOSES[$purpose]);
        $out = ['transmittal_id' => $id, 'number' => $number, 'documents' => count($files),
            'print_url' => Http::$baseUrl . "/api/transmittals/$id.html"];
        if (!empty($in['portal']) && $a->isAgent()) {
            $out['portal'] = 'not issued on the client portal: only the user does that (portal_publish from the app)';
        } elseif (!empty($in['portal'])) {
            try {
                $out['portal'] = PortalAdmin::publish($a, ['project_id' => $pid, 'transmittal_id' => $id,
                    'notify' => !array_key_exists('notify', $in) || !empty($in['notify'])]);
            } catch (HttpError $e) {
                $out['portal'] = ['error' => $e->getMessage()];
            }
        }
        return $out;
    }

    public static function list(Actor $a, array $in): array
    {
        $a->require('read');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $st = Db::pdo()->prepare('SELECT id, number, to_party, subject, purpose, items, author, created_at, portal_at FROM transmittals
                                   WHERE user_id = ? AND project_id = ? ORDER BY created_at DESC LIMIT 200');
        $st->execute([$a->userId, $pid]);
        return ['transmittals' => array_map(function ($r) {
            $r['documents'] = count(json_decode((string)$r['items'], true) ?: []);
            unset($r['items']);
            $r['purpose_label'] = self::PURPOSES[$r['purpose']] ?? $r['purpose'];
            return Util::withTime($r);
        }, $st->fetchAll()), 'purposes' => self::PURPOSES];
    }

    public static function get(Actor $a, string $id): array
    {
        $a->require('read');
        $st = Db::pdo()->prepare('SELECT * FROM transmittals WHERE id = ? AND user_id = ?');
        $st->execute([$id, $a->userId]);
        $t = $st->fetch();
        if (!$t) {
            throw new HttpError(404, 'transmittal not found');
        }
        $p = Projects::get($a, $t['project_id']);
        $t['items'] = json_decode((string)$t['items'], true) ?: [];
        $t['project'] = ['id' => $p['id'], 'name' => $p['name'], 'code' => $p['code'], 'client_name' => $p['client_name']];
        $t['purpose_label'] = self::PURPOSES[$t['purpose']] ?? $t['purpose'];
        $t['signers'] = json_decode((string)($t['signers'] ?? ''), true) ?: null;
        $t['signer_labels'] = Signers::labels($a->userId);
        return Util::withTime($t);
    }

    /** Printable RTL sheet (the browser saves it as PDF). */
    public static function html(Actor $a, string $id): never
    {
        $t = self::get($a, $id);
        $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        $rows = '';
        $lb = $t['signer_labels'];
        foreach ($t['items'] as $n => $it) {
            $rows .= '<tr><td>' . ($n + 1) . '</td><td dir="ltr">' . $h($it['doc_code'] ?: '—') . '</td><td dir="ltr">'
                . $h($it['client_doc_code'] ?: '') . '</td><td>' . $h($it['title']) . '</td><td dir="ltr">' . $h($it['revision'] ?: '—')
                . '</td><td>' . $h($it['signers']['author'] ?? '') . '</td><td>' . $h($it['signers']['approver'] ?? '') . '</td></tr>';
        }
        // Signature boxes: the project's transmittal signers (names chosen by the owner).
        $boxes = '';
        foreach (Signers::ROLES as $r) {
            $s = $t['signers'][$r] ?? null;
            if ($s && ($s['name'] ?? '') !== '') {
                $boxes .= '<div><b>' . $h($lb[$r]) . ':</b><br>' . $h($s['name']) . ($s['title'] ? '<br><small>' . $h($s['title']) . '</small>' : '')
                    . '<br><br>امضا:</div>';
            }
        }
        if ($boxes === '') {
            $boxes = '<div>ارسال‌کننده:<br><br>امضا:</div>';
        }
        $date = date('Y-m-d', intdiv((int)$t['created_at'], 1000));
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><title>' . $h($t['number']) . '</title>'
            . '<style>body{font-family:Vazirmatn,Tahoma,sans-serif;margin:32px;color:#111}h1{font-size:20px;margin:0 0 4px}'
            . 'table{border-collapse:collapse;width:100%;margin-top:16px}td,th{border:1px solid #999;padding:6px 8px;font-size:13px;text-align:right}'
            . 'th{background:#eee}.meta td{border:none;padding:3px 0}.sign{margin-top:48px;display:flex;gap:80px}'
            . '@media print{button{display:none}}</style></head><body>'
            . '<button onclick="print()">چاپ / ذخیره PDF</button>'
            . '<h1>ترنسمیتال ' . $h($t['number']) . '</h1><table class="meta">'
            . '<tr><td>پروژه: ' . $h($t['project']['name']) . ($t['project']['code'] ? ' (' . $h($t['project']['code']) . ')' : '') . '</td>'
            . '<td>تاریخ: <span dir="ltr">' . $h($date) . '</span></td></tr>'
            . '<tr><td>به: ' . $h($t['to_party'] ?: ($t['project']['client_name'] ?: '—')) . '</td><td>هدف: ' . $h($t['purpose_label']) . '</td></tr>'
            . ($t['subject'] ? '<tr><td colspan="2">موضوع: ' . $h($t['subject']) . '</td></tr>' : '')
            . '</table><table><tr><th>#</th><th>کد سند</th><th>کد کارفرما</th><th>عنوان</th><th>ریویژن</th><th>' . $h($lb['author']) . '</th><th>' . $h($lb['approver']) . '</th></tr>'
            . $rows . '</table>' . ($t['note'] ? '<p>' . nl2br($h($t['note'])) . '</p>' : '')
            . '<div class="sign">' . $boxes . '<div><b>تحویل‌گیرنده:</b><br><br><br>امضا:</div></div></body></html>';
        exit;
    }
}
