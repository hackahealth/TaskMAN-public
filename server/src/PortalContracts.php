<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * 3.0 stage 4: contracts, money and document requests in the client portal. Each part is a separate permission of the
 * portal user in a project (portal_access.sections); without it the answer is 403. Like PortalView, every answer is a
 * whitelist: drafts, internal notes and the names of our people or AIs are never part of it.
 */
final class PortalContracts
{
    public const SECTIONS = ['contract' => 'دیدن قرارداد و تعهدات', 'finance' => 'دیدن مالی', 'approve' => 'تأیید صورت‌وضعیت', 'requests' => 'درخواست سند'];
    private const STATUS = ['active' => 'در حال اجرا', 'suspended' => 'تعلیق', 'completed' => 'خاتمه‌یافته', 'terminated' => 'فسخ‌شده'];
    private const STATEMENT = ['submitted' => 'در انتظار تأیید شما', 'approved' => 'تأییدشده', 'rejected' => 'ردشده', 'invoiced' => 'فاکتور شده'];
    private const PAYMENT = ['paid' => 'تسویه', 'partial' => 'پرداخت جزئی', 'unpaid' => 'پرداخت‌نشده'];
    private const REQUEST = ['open' => 'در حال بررسی', 'offered' => 'پیشنهاد آماده است', 'countered' => 'در انتظار پاسخ ما', 'agreed' => 'توافق شد', 'declined' => 'پذیرفته نشد', 'cancelled' => 'پس گرفته شد'];

    /** Clean list for storage; approving needs seeing the money. */
    public static function clean(mixed $v): ?string
    {
        $v = (array)$v;
        if (in_array('approve', $v, true)) {
            $v[] = 'finance';
        }
        $v = array_values(array_intersect(array_keys(self::SECTIONS), $v));
        return $v ? json_encode($v) : null;
    }

    public static function sections(array $access): array
    {
        return json_decode((string)($access['sections'] ?? ''), true) ?: [];
    }

    private static function access(array $pu, string $pid, string $section): array
    {
        $acc = PortalAuth::access($pu, $pid);
        if (!in_array($section, self::sections($acc), true)) {
            throw new HttpError(403, 'به این بخش دسترسی ندارید.');
        }
        return $acc;
    }

    private static function date(?int $ms): ?string
    {
        return $ms === null ? null : Jalali::at($ms)->format('Y-m-d');
    }

    private static function actor(array $pu): Actor
    {
        return Portal::actor((int)$pu['user_id'], Portal::personName($pu));
    }

    /** Contracts of the project that left draft, with what this person may see of each. */
    public static function overview(array $pu, string $pid): array
    {
        $sections = self::sections(PortalAuth::access($pu, $pid));
        $terms = in_array('contract', $sections, true);
        $money = in_array('finance', $sections, true);
        if (!$terms && !$money) {
            throw new HttpError(403, 'به این بخش دسترسی ندارید.');
        }
        $a = self::actor($pu);
        $q = Db::pdo()->prepare("SELECT id FROM contracts WHERE user_id=? AND project_id=? AND status<>'draft' ORDER BY COALESCE(start_at,created_at) DESC");
        $q->execute([$pu['user_id'], $pid]);
        $out = [];
        foreach ($q->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            $d = Contracts::details($a, ['contract_id' => $id]);
            $c = $d['contract'];
            $row = ['id' => $id, 'number' => $c['number'], 'title' => $c['title'], 'status' => self::STATUS[$c['status']] ?? ''];
            if ($terms) {
                $row += ['scope' => $c['scope'], 'signed' => self::date($c['sign_at']), 'start' => self::date($c['start_at']), 'end' => self::date($c['effective_end_at']),
                    'obligations' => array_values(array_map(fn ($o) => ['title' => $o['title'], 'clause' => $o['clause'], 'owner' => $o['owner'] === 'client' ? 'شما' : ($o['owner'] === 'us' ? 'ما' : 'طرفین'),
                        'due' => self::date($o['due_at']), 'done' => $o['status'] === 'done', 'overdue' => $o['overdue']], array_filter($d['obligations'], fn ($o) => $o['status'] !== 'na')))];
            }
            if ($money) {
                $row['finance'] = self::money($a, $id);
            }
            $out[] = $row;
        }
        return ['contracts' => $out, 'can_approve' => in_array('approve', $sections, true)];
    }

    private static function money(Actor $a, string $id): array
    {
        $x = Finance::account($a, ['contract_id' => $id]);
        return ['currency' => $x['currency'], 'totals' => $x['totals'], 'advance' => array_intersect_key($x['advance'], ['received' => 1, 'recovered' => 1]),
            'statements' => array_values(array_map(fn ($s) => self::statementRow($s), array_filter($x['statements'], fn ($s) => $s['status'] !== 'draft'))),
            'invoices' => array_values(array_map(fn ($i) => ['id' => $i['id'], 'number' => $i['number'], 'proforma' => $i['kind'] === 'proforma', 'date' => self::date($i['date_at']), 'due' => self::date($i['due_at']),
                'payable' => $i['totals']['payable'], 'balance' => $i['balance'], 'status' => $i['status'] === 'cancelled' ? 'ابطال‌شده' : (self::PAYMENT[$i['payment']] ?? 'پیش‌فاکتور'), 'overdue' => $i['overdue']],
                array_filter($x['invoices'], fn ($i) => $i['status'] !== 'draft'))),
            'receipts' => array_values(array_map(fn ($r) => ['number' => $r['number'], 'date' => self::date($r['date_at']), 'amount' => $r['amount'], 'advance' => $r['is_advance'],
                'status' => $r['effective'] ? 'دریافت شد' : (in_array($r['cheque_status'], ['bounced', 'returned'], true) ? 'چک وصول نشد' : 'چک در انتظار وصول')], array_filter($x['receipts'], fn ($r) => !$r['voided'])))];
    }

    private static function statementRow(array $s): array
    {
        return ['id' => $s['id'], 'seq' => $s['seq'], 'number' => $s['number'], 'version' => $s['version'], 'date' => self::date($s['date_at']), 'from' => self::date($s['from_at']), 'to' => self::date($s['to_at']),
            'waiting' => $s['status'] === 'submitted', 'status' => self::STATEMENT[$s['status']] ?? '', 'current' => $s['totals']['current'], 'net' => $s['totals']['net'],
            'answer' => $s['client_at'] === null ? null : ['by' => $s['client_name'], 'note' => $s['client_note'], 'date' => self::date($s['client_at'])]];
    }

    /** The statement or invoice when this user may see it; drafts do not exist for the portal. */
    private static function paper(array $pu, string $table, string $id, string $section): array
    {
        $q = Db::pdo()->prepare("SELECT * FROM `$table` WHERE id=? AND user_id=? AND status<>'draft'");
        $q->execute([$id, $pu['user_id']]);
        $r = $q->fetch() ?: throw new HttpError(404, 'پیدا نشد.');
        self::access($pu, $r['project_id'], $section);
        return $r;
    }

    public static function statement(array $pu, string $id): array
    {
        $r = self::paper($pu, 'contract_statements', $id, 'finance');
        $s = Finance::statement(self::actor($pu), ['statement_id' => $id])['statement'];
        $keep = array_flip(['title', 'doc_code', 'cbs_code', 'value', 'pct', 'previous_pct', 'cumulative', 'previous', 'current']);
        return self::statementRow($s) + ['contract' => $s['contract_number'], 'currency' => $s['currency'], 'vat_pct' => $s['vat_pct'], 'retention_pct' => $s['retention_pct'], 'other_label' => $s['other_label'], 'note' => $s['note'],
            'totals' => array_diff_key($s['totals'], ['advance_remaining' => 1]), 'lines' => array_map(fn ($l) => array_intersect_key($l, $keep), $s['lines']),
            'extras' => array_map(fn ($e) => ['title' => $e['title'], 'amount' => $e['amount']], $s['extras']),
            'can_answer' => $s['status'] === 'submitted' && in_array('approve', self::sections(PortalAuth::access($pu, $r['project_id'])), true)];
    }

    public static function answerStatement(array $pu, string $id, array $b): array
    {
        $s = self::paper($pu, 'contract_statements', $id, 'approve');
        $ok = ($b['approve'] ?? null) === true;
        $note = Util::str($b, 'note', 2000);
        if (!$ok && $note === null) {
            throw new HttpError(422, 'دلیل رد را بنویسید.');
        }
        $uid = (int)$pu['user_id'];
        Atomic::run($uid, function () use ($pu, $id, $ok, $note, $b) {
            $s = self::paper($pu, 'contract_statements', $id, 'approve');
            if ($s['status'] !== 'submitted' || (int)($b['version'] ?? 0) !== (int)$s['version']) {
                throw new HttpError(409, 'این صورت‌وضعیت تغییر کرده است؛ صفحه را تازه کنید.');
            }
            Finance::moveStatement(self::actor($pu), $s, $ok ? 'approved' : 'rejected', Portal::personName($pu), $note);
        });
        Portal::log($uid, $s['project_id'], (int)$pu['id'], 'statement', null, ($ok ? 'تأیید ' : 'رد ') . $s['number']);
        Portal::notifyTeam($uid, ($ok ? '✅ تأیید' : '⛔ رد') . ' صورت‌وضعیت ' . $s['number'] . ' در درگاه: ' . Portal::personName($pu) . ($note !== null ? "\n" . $note : ''));
        return self::statement($pu, $id);
    }

    public static function link(array $pu, string $kind, string $id): array
    {
        self::paper($pu, $kind === 'invoices' ? 'invoices' : 'contract_statements', $id, 'finance');
        $exp = Auth::now() + 15 * 60 * 1000;
        return ['url' => "api/$kind/$id/print?u={$pu['id']}&e=$exp&s=" . PortalView::sign("$kind:$id:{$pu['id']}", $exp)];
    }

    public static function printed(string $kind, string $id): never
    {
        $pu = PortalView::signedUser("$kind:$id");
        self::paper($pu, $kind === 'invoices' ? 'invoices' : 'contract_statements', $id, 'finance');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'");
        $kind === 'invoices' ? FinancePrint::invoice(self::actor($pu), $id) : FinancePrint::statement(self::actor($pu), $id);
    }

    // ------------------------------------------------------------------ document requests

    private static function requestRow(array $r): array
    {
        return ['id' => $r['id'], 'number' => $r['number'], 'title' => $r['title'], 'description' => $r['description'], 'needed' => self::date($r['needed_at']), 'date' => self::date($r['created_at']), 'by' => $r['requested_by'],
            'currency' => $r['currency'], 'state' => $r['status'], 'status' => self::REQUEST[$r['status']], 'version' => $r['version'],
            // our side is shown as the company, never as a person or an AI
            'terms' => array_map(fn ($t) => ['ours' => $t['side'] === 'us', 'by' => $t['side'] === 'us' ? null : $t['by'], 'action' => $t['action'], 'amount' => $t['amount'] ?? null, 'days' => $t['days'] ?? null,
                'note' => $t['note'], 'date' => self::date($t['at'])], $r['terms'])];
    }

    public static function requests(array $pu, string $pid): array
    {
        self::access($pu, $pid, 'requests');
        return ['requests' => array_map([self::class, 'requestRow'], DocRequests::rows((int)$pu['user_id'], $pid))];
    }

    public static function newRequest(array $pu, string $pid, array $b): array
    {
        self::access($pu, $pid, 'requests');
        $uid = (int)$pu['user_id'];
        if (trim((string)($b['title'] ?? '')) === '') {
            throw new HttpError(422, 'عنوان سند را بنویسید.');
        }
        $b = array_intersect_key($b, ['title' => 1, 'description' => 1, 'needed_at' => 1]);
        Atomic::run($uid, fn () => DocRequests::create($uid, $pid, $b, Portal::personName($pu)));
        Portal::log($uid, $pid, (int)$pu['id'], 'request', null, (string)$b['title']);
        Portal::notifyTeam($uid, '📄 درخواست سند تازه از ' . Portal::personName($pu) . ': ' . mb_substr((string)$b['title'], 0, 200));
        return self::requests($pu, $pid);
    }

    public static function answerRequest(array $pu, string $id, array $b): array
    {
        $uid = (int)$pu['user_id'];
        $r = Atomic::run($uid, function () use ($uid, $pu, $id, $b) {
            $r = DocRequests::find($uid, $id);
            self::access($pu, $r['project_id'], 'requests');
            DocRequests::step($r, 'client', array_intersect_key($b, ['action' => 1, 'amount' => 1, 'days' => 1, 'note' => 1]) + ['base_version' => $b['version'] ?? 0], Portal::personName($pu));
            return $r;
        });
        $what = ['accept' => 'پیشنهاد را پذیرفت', 'counter' => 'پیشنهاد متقابل داد', 'cancel' => 'درخواست را پس گرفت'][$b['action']];
        Portal::log($uid, $r['project_id'], (int)$pu['id'], 'request', null, $r['title'] . ': ' . $what);
        Portal::notifyTeam($uid, '📄 ' . Portal::personName($pu) . ' برای «' . $r['title'] . '» ' . $what . '.');
        return self::requests($pu, $r['project_id']);
    }

    // ------------------------------------------------------------------ e-mail

    /** Tells the portal users of a project that have one of these sections. The text carries no amounts. */
    public static function notify(int $uid, string $pid, array $sections, string $subject, string $text): array
    {
        if (!Smtp::configured($uid)) {
            return ['emailed' => 0, 'errors' => ['e-mail is not set up']];
        }
        $q = Db::pdo()->prepare('SELECT u.*,a.sections FROM portal_access a JOIN portal_users u ON u.id=a.portal_user_id WHERE a.project_id=? AND u.user_id=? AND u.disabled=0 AND a.sections IS NOT NULL');
        $q->execute([$pid, $uid]);
        $p = Portal::projectRow($uid, $pid);
        $brand = $p ? Portal::config($p)['brand']['company'] : null;
        $url = Portal::url($uid);
        $n = 0;
        $errors = [];
        foreach ($q->fetchAll() as $u) {
            if (!array_intersect($sections, self::sections($u))) {
                continue;
            }
            $err = Smtp::send($uid, (string)$u['email'], $subject . ' — ' . $p['name'], 'سلام ' . Portal::personName($u) . "\n$text\n\n$url\n",
                PortalAuth::mailHtml($brand ?: PortalAuth::info()['title'], '<p>سلام ' . htmlspecialchars(Portal::personName($u)) . '</p><p>' . htmlspecialchars($subject) . '</p><p>' . htmlspecialchars($text)
                    . '</p><p><a href="' . htmlspecialchars($url) . '">ورود به درگاه</a></p>'), $brand ?: null);
            $err === null ? $n++ : $errors[] = $u['email'] . ': ' . $err;
        }
        return ['emailed' => $n, 'errors' => $errors];
    }
}
