<?php
declare(strict_types=1);

namespace TaskMan;

final class Phone
{
    /** Normalize to the last 10 digits (Iranian mobile/landline without 0 / +98). */
    public static function key(?string $raw): string
    {
        if ($raw === null) {
            return '';
        }
        $raw = strtr($raw, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $d = preg_replace('/\D+/', '', $raw) ?? '';
        return strlen($d) > 10 ? substr($d, -10) : $d;
    }

    /** Returns project_id of the contact whose phone matches, or null. */
    public static function projectFor(int $uid, ?string $raw): ?string
    {
        $k = self::key($raw);
        if (strlen($k) < 6) {
            return null;
        }
        $st = Db::pdo()->prepare('SELECT project_id, phone FROM contacts WHERE user_id = ? AND deleted = 0');
        $st->execute([$uid]);
        foreach ($st->fetchAll() as $r) {
            if (self::key($r['phone']) === $k) {
                return $r['project_id'];
            }
        }
        return null;
    }
}
