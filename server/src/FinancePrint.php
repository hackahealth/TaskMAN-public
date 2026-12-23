<?php

declare(strict_types=1);

namespace TaskMan;

/** Printable statement and invoice (HTML → print / PDF in the browser), with the amount in Persian words. */
final class FinancePrint
{
    private const ONES = ['', 'یک', 'دو', 'سه', 'چهار', 'پنج', 'شش', 'هفت', 'هشت', 'نه', 'ده', 'یازده', 'دوازده', 'سیزده', 'چهارده', 'پانزده', 'شانزده', 'هفده', 'هجده', 'نوزده'];
    private const TENS = ['', '', 'بیست', 'سی', 'چهل', 'پنجاه', 'شصت', 'هفتاد', 'هشتاد', 'نود'];
    private const HUNDREDS = ['', 'یکصد', 'دویست', 'سیصد', 'چهارصد', 'پانصد', 'ششصد', 'هفتصد', 'هشتصد', 'نهصد'];
    private const SCALES = ['', ' هزار', ' میلیون', ' میلیارد', ' هزار میلیارد'];

    public static function words(int $n): string
    {
        if ($n === 0) {
            return 'صفر';
        }
        $parts = [];
        for ($s = 0; $n > 0; $s++, $n = intdiv($n, 1000)) {
            if ($g = $n % 1000) {
                $t = $g % 100;
                $w = array_filter([self::HUNDREDS[intdiv($g, 100)], $t < 20 ? self::ONES[$t] : self::TENS[intdiv($t, 10)], $t < 20 ? '' : self::ONES[$t % 10]]);
                array_unshift($parts, implode(' و ', $w) . self::SCALES[$s]);
            }
        }
        return implode(' و ', $parts);
    }

    private static function fa(string $s): string
    {
        return strtr($s, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }

    private static function money(string $v): string
    {
        [$i, $d] = explode('.', ltrim($v, '-')) + [1 => ''];
        $s = self::fa(number_format((int)$i) . ($d === '' ? '' : '.' . $d));
        return str_starts_with($v, '-') ? "($s)" : $s;
    }

    private static function day(?int $ms): string
    {
        return $ms === null ? '—' : self::fa(vsprintf('%04d/%02d/%02d', Jalali::ofMs($ms)));
    }

    private static function unit(string $currency): string
    {
        return ['IRR' => 'ریال', 'IRT' => 'تومان'][$currency] ?? $currency;
    }

    private static function h(mixed $s): string
    {
        return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    }

    private static function page(string $title, string $seller, string $body, bool $wide): never
    {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><title>' . self::h($title) . '</title><style>'
            . '@page{size:A4 ' . ($wide ? 'landscape' : 'portrait') . ';margin:12mm}body{font-family:Vazirmatn,Tahoma,sans-serif;margin:24px;color:#111;font-size:12px}h1{font-size:18px;margin:4px 0 12px}'
            . 'table{border-collapse:collapse;width:100%;margin-top:12px}td,th{border:1px solid #999;padding:5px 6px;text-align:right}th{background:#eee}tr{break-inside:avoid}'
            . '.n{white-space:nowrap}.kv{width:auto;min-width:50%}.meta td{border:none;padding:2px 0}.sign{margin-top:40px;display:flex;gap:120px}@media print{button{display:none}body{margin:0}}'
            . '</style></head><body><button onclick="print()">چاپ / ذخیره PDF</button><div>' . self::h($seller) . '</div><h1>' . self::h($title) . '</h1>' . $body . '</body></html>';
        exit;
    }

    private static function seller(Actor $a, string $pid): string
    {
        return (string)(Portal::config(Projects::get($a, $pid))['brand']['company'] ?? '');
    }

    /** Totals table: [label, amount text, is a deduction]. */
    private static function sums(array $rows, string $net, string $currency): string
    {
        $out = '';
        foreach ($rows as [$label, $v, $minus]) {
            if ($v !== '0') {
                $out .= '<tr><td>' . self::h($label) . '</td><td class="n">' . ($minus ? '(' . self::money($v) . ')' : self::money($v)) . '</td></tr>';
            }
        }
        $words = str_contains($net, '.') || str_starts_with($net, '-') ? '' : '<tr><td colspan="2">به حروف: ' . self::words((int)$net) . ' ' . self::h(self::unit($currency)) . '</td></tr>';
        return '<table class="kv">' . $out . '<tr><th>خالص قابل پرداخت (' . self::h(self::unit($currency)) . ')</th><th class="n">' . self::money($net) . '</th></tr>' . $words . '</table>';
    }

    public static function statement(Actor $a, string $id): never
    {
        $s = Finance::statement($a, ['statement_id' => $id])['statement'];
        $t = $s['totals'];
        $rows = '';
        $n = 0;
        foreach ($s['lines'] as $l) {
            $rows .= '<tr><td>' . self::fa((string)++$n) . '</td><td dir="ltr">' . self::h($l['doc_code']) . '</td><td>' . self::h($l['title']) . '</td><td dir="ltr">' . self::h($l['cbs_code']) . '</td><td class="n">'
                . self::money($l['value']) . '</td><td>' . self::fa((string)$l['previous_pct']) . '</td><td>' . self::fa((string)$l['pct']) . '</td><td class="n">' . self::money($l['cumulative'])
                . '</td><td class="n">' . self::money($l['previous']) . '</td><td class="n">' . self::money($l['current']) . '</td></tr>';
        }
        foreach ($s['extras'] as $l) {
            $rows .= '<tr><td>' . self::fa((string)++$n) . '</td><td></td><td>' . self::h($l['title']) . '</td><td dir="ltr">' . self::h($l['cbs_code']) . '</td><td colspan="5"></td><td class="n">' . self::money($l['amount']) . '</td></tr>';
        }
        $answer = $s['client_at'] === null ? '' : '<br>' . ($s['status'] === 'rejected' ? 'رد' : 'تأیید') . ': ' . self::h($s['client_name']) . ' – ' . self::day($s['client_at']) . ($s['client_note'] ? '<br>' . self::h($s['client_note']) : '');
        self::page('صورت‌وضعیت ' . $s['number'] . ($s['status'] === 'draft' ? ' (پیش‌نویس)' : ''), self::seller($a, $s['project_id']),
            '<table class="meta"><tr><td>قرارداد: <span dir="ltr">' . self::h($s['contract_number']) . '</span> – ' . self::h($s['contract_title']) . '</td><td>کارفرما: ' . self::h($s['client'] ?: '—') . '</td></tr>'
            . '<tr><td>دوره: ' . self::day($s['from_at']) . ' تا ' . self::day($s['to_at']) . '</td><td>تاریخ: ' . self::day($s['date_at']) . '</td></tr></table>'
            . '<table><tr><th>#</th><th>کد سند</th><th>شرح</th><th>CBS</th><th>ارزش</th><th>٪ قبلی</th><th>٪ تجمعی</th><th>تجمعی</th><th>قبلی</th><th>این دوره</th></tr>' . $rows
            . '<tr><th colspan="7">جمع کل با ردیف‌های اضافه</th><th class="n">' . self::money($t['cumulative']) . '</th><th class="n">' . self::money($t['previous']) . '</th><th class="n">' . self::money($t['current']) . '</th></tr></table>'
            . self::sums([['کارکرد این دوره', $t['current'], false], ['مالیات بر ارزش افزوده ' . self::fa((string)$s['vat_pct']) . '٪', $t['vat'], false], ['استهلاک پیش‌پرداخت', $t['advance'], true],
                ['حسن انجام کار ' . self::fa((string)$s['retention_pct']) . '٪', $t['retention'], true], [$s['other_label'] ?: 'سایر کسورات', $t['other'], true]], $t['net'], $s['currency'])
            . ($s['note'] ? '<p>' . nl2br(self::h($s['note'])) . '</p>' : '') . '<div class="sign"><div>تهیه‌کننده:<br><br>امضا:</div><div>کارفرما:' . $answer . '<br><br>امضا:</div></div>', true);
    }

    public static function invoice(Actor $a, string $id): never
    {
        $i = Finance::invoice($a, ['invoice_id' => $id])['invoice'];
        $t = $i['totals'];
        $rows = '';
        foreach ($i['items'] as $n => $l) {
            $rows .= '<tr><td>' . self::fa((string)($n + 1)) . '</td><td>' . self::h($l['title']) . '</td><td>' . self::h($l['unit']) . '</td><td>' . self::fa(self::h($l['qty'])) . '</td><td class="n">' . self::money($l['price'])
                . '</td><td class="n">' . self::money($l['total']) . '</td></tr>';
        }
        $sums = [['جمع', $t['subtotal'], false], ['تخفیف', $t['discount'], true], ['مالیات بر ارزش افزوده ' . self::fa((string)$i['vat_pct']) . '٪', $t['vat'], false], ['جمع کل', $t['total'], false]];
        foreach ($i['deductions'] as $d) {
            $sums[] = [$d['label'], $d['amount'], true];
        }
        self::page(($i['kind'] === 'proforma' ? 'پیش‌فاکتور ' : 'فاکتور ') . ($i['number'] ?? '(پیش‌نویس)') . ($i['status'] === 'cancelled' ? ' – ابطال‌شده' : ''), self::seller($a, $i['project_id']),
            '<table class="meta"><tr><td>خریدار: ' . self::h($i['client_name'] ?: '—') . '</td><td>تاریخ: ' . self::day($i['date_at']) . '</td></tr><tr><td>'
            . ($i['contract_number'] ? 'قرارداد: <span dir="ltr">' . self::h($i['contract_number']) . '</span>' : '') . '</td><td>' . ($i['due_at'] ? 'مهلت پرداخت: ' . self::day($i['due_at']) : '') . '</td></tr></table>'
            . '<table><tr><th>#</th><th>شرح</th><th>واحد</th><th>مقدار</th><th>فی</th><th>مبلغ</th></tr>' . $rows . '</table>' . self::sums($sums, $t['payable'], $i['currency'])
            . ($i['note'] ? '<p>' . nl2br(self::h($i['note'])) . '</p>' : '') . '<div class="sign"><div>مهر و امضای فروشنده:</div><div>مهر و امضای خریدار:</div></div>', false);
    }
}
