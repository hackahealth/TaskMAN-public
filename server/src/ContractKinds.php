<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Contract kinds: a title and the obligations a new contract of that kind starts with. Built-in kinds can be changed,
 * hidden or extended per workspace (setting contract_kinds); existing contracts keep the obligations they already have.
 */
final class ContractKinds
{
    public const OWNERS = ['us', 'client', 'both'];
    public const BASES = ['none', 'sign', 'start', 'end'];

    /** Obligations of every built-in kind: [clause, title, owner, base, days, workdays]. */
    private const BASE = [
        ['', 'امضا و مبادله قرارداد', 'both', 'none', 0, false],
        ['', 'پرداخت پیش‌پرداخت قرارداد', 'client', 'sign', 5, true],
        ['', 'معرفی نماینده / رابط کارفرما', 'client', 'sign', 3, false],
        ['', 'صورت‌جلسه / ابلاغ شروع کار', 'both', 'sign', 7, false],
    ];
    private const BUILTIN = [
        'general' => ['قرارداد عمومی', []],
        'design' => ['طراحی و مهندسی', [
            ['', 'تحویل اطلاعات پایه (نقشه سایت، نقشه‌برداری، ژئوتکنیک، مشخصات تجهیزات)', 'client', 'start', 0, false],
            ['', 'ارسال مدارک طبق فهرست مدارک (MDR)', 'us', 'none', 0, false],
            ['', 'بررسی و اعلام نظر روی مدارک در مهلت قراردادی', 'client', 'none', 0, false],
            ['', 'تحویل مدارک نهایی (IFC / As-Built)', 'us', 'end', 0, false],
        ]],
        'procurement' => ['مهندسی خرید', [
            ['', 'تحویل درخواست خرید (MR) / مشخصات مورد نیاز', 'client', 'start', 0, false],
            ['', 'ارزیابی فنی پیشنهادها (TBE)', 'us', 'none', 0, false],
            ['', 'بررسی و تأیید مدارک سازنده (VDR)', 'us', 'none', 0, false],
        ]],
        'om' => ['بهره‌برداری، تعمیر و نگهداری', [
            ['', 'تحویل مدارک و نقشه‌های چون‌ساخت و دستورالعمل تجهیزات', 'client', 'start', 0, false],
            ['', 'تأمین دسترسی و مجوز ورود به سایت', 'client', 'start', 0, false],
            ['', 'ارائه برنامه نگهداری پیشگیرانه سالانه', 'us', 'start', 15, false],
            ['', 'گزارش ماهانه عملکرد', 'us', 'none', 0, false],
        ]],
        'commissioning' => ['راه‌اندازی و تحویل', [
            ['', 'تحویل نقشه‌ها، مدارک چون‌ساخت و دیتاشیت تجهیزات', 'client', 'start', 0, false],
            ['', 'ارائه برنامه و روش اجرایی راه‌اندازی', 'us', 'start', 10, false],
            ['', 'تحویل گزارش نهایی راه‌اندازی', 'us', 'end', 0, false],
        ]],
    ];

    /** One obligation in canonical form, or an exception naming what is wrong. */
    public static function obligation(array $o): array
    {
        $owner = $o['owner'] ?? 'us';
        $base = $o['due_base'] ?? 'none';
        if (!in_array($owner, self::OWNERS, true)) {
            throw new HttpError(422, 'owner must be us, client or both');
        }
        if (!in_array($base, self::BASES, true)) {
            throw new HttpError(422, 'due_base must be none, sign, start or end');
        }
        $days = $o['due_days'] ?? 0;
        if (filter_var($days, FILTER_VALIDATE_INT) === false || abs((int)$days) > 3650) {
            throw new HttpError(422, 'due_days must be a whole number between -3650 and 3650');
        }
        return ['clause' => Util::str($o, 'clause', 32), 'title' => Util::str($o, 'title', 500, true), 'owner' => $owner,
            'due_base' => $base, 'due_days' => (int)$days, 'due_workdays' => !empty($o['due_workdays'])];
    }

    /** All usable kinds of a workspace: key => {key, title, builtin, obligations}. */
    public static function all(int $uid): array
    {
        $out = [];
        foreach (self::BUILTIN as $key => [$title, $rows]) {
            $out[$key] = ['key' => $key, 'title' => $title, 'builtin' => true, 'obligations' => array_map(
                fn (array $r) => array_combine(['clause', 'title', 'owner', 'due_base', 'due_days', 'due_workdays'], $r),
                [...self::BASE, ...$rows]
            )];
        }
        foreach ((array)Settings::get($uid, 'contract_kinds') as $key => $k) {
            if (!is_array($k)) {
                continue;
            }
            if (!empty($k['hidden'])) {
                unset($out[$key]);
                continue;
            }
            $out[$key] = ['key' => (string)$key, 'title' => (string)$k['title'], 'builtin' => isset(self::BUILTIN[$key]),
                'obligations' => (array)$k['obligations']];
        }
        return $out;
    }

    public static function listing(Actor $a): array
    {
        $a->require('read');
        Policy::module($a, 'contracts');
        return ['kinds' => array_values(self::all($a->userId))];
    }

    /** Owner/admin: add or change a kind, hide it, or reset a built-in kind to its original text. */
    public static function save(Actor $a, array $in): array
    {
        $a->require('write');
        $a->requireAdmin();
        Policy::module($a, 'contracts');
        $key = (string)($in['key'] ?? '');
        if (!preg_match('/^[a-z][a-z0-9_]{1,31}$/D', $key)) {
            throw new HttpError(422, 'key must be 2-32 lowercase Latin letters, digits or _');
        }
        return Atomic::run($a->userId, function () use ($a, $in, $key) {
            $saved = (array)Settings::get($a->userId, 'contract_kinds');
            if (!empty($in['reset'])) {
                unset($saved[$key]);
            } elseif (!empty($in['hidden'])) {
                if ($key === 'general') {
                    throw new HttpError(422, 'the general kind cannot be hidden');
                }
                $saved[$key] = ['hidden' => true];
            } else {
                $old = self::all($a->userId)[$key] ?? null;
                $rows = $in['obligations'] ?? $old['obligations'] ?? [];
                if (!is_array($rows) || !array_is_list($rows) || count($rows) > 100) {
                    throw new HttpError(422, 'obligations must be a list of at most 100 items');
                }
                $saved[$key] = ['title' => Util::str($in + ['title' => $old['title'] ?? null], 'title', 255, true),
                    'obligations' => array_map(fn ($o) => self::obligation((array)$o), $rows)];
            }
            Settings::set($a->userId, 'contract_kinds', $saved);
            History::log($a, null, null, 'settings', 'نوع قرارداد: ' . $key);
            return self::listing($a);
        });
    }
}
