<?php

declare(strict_types=1);

namespace TaskMan;

/**
 * Persian (Jalali / Solar Hijri) calendar: conversion to and from Gregorian (the 33-year arithmetic rule used by most
 * Iranian software; matches the official calendar for 1300–1500), month lengths, leap years, Saturday-first weekdays
 * and Persian formatting. Pure PHP, no intl.
 */
final class Jalali
{
    public const TZ = 'Asia/Tehran';
    public const MONTHS = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];
    /** 0 = Saturday … 6 = Friday (the week starts on Saturday). */
    public const WEEKDAYS = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];

    /** @return array{0:int,1:int,2:int} [jy, jm, jd] */
    public static function fromGregorian(int $gy, int $gm, int $gd): array
    {
        $gdm = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $gy2 = $gm > 2 ? $gy + 1 : $gy;
        $days = 355666 + 365 * $gy + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400) + $gd + $gdm[$gm - 1];
        $jy = -1595 + 33 * intdiv($days, 12053);
        $days %= 12053;
        $jy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $jy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        if ($days < 186) {
            return [$jy, 1 + intdiv($days, 31), 1 + $days % 31];
        }
        return [$jy, 7 + intdiv($days - 186, 30), 1 + ($days - 186) % 30];
    }

    /** @return array{0:int,1:int,2:int} [gy, gm, gd] */
    public static function toGregorian(int $jy, int $jm, int $jd): array
    {
        $jy += 1595;
        $days = -355668 + 365 * $jy + intdiv($jy, 33) * 8 + intdiv($jy % 33 + 3, 4) + $jd
            + ($jm < 7 ? ($jm - 1) * 31 : ($jm - 7) * 30 + 186);
        $gy = 400 * intdiv($days, 146097);
        $days %= 146097;
        if ($days > 36524) {
            $days--;
            $gy += 100 * intdiv($days, 36524);
            $days %= 36524;
            if ($days >= 365) {
                $days++;
            }
        }
        $gy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $gy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        $gd = $days + 1;
        $leap = ($gy % 4 === 0 && $gy % 100 !== 0) || $gy % 400 === 0;
        $len = [31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        $gm = 0;
        while ($gm < 12 && $gd > $len[$gm]) {
            $gd -= $len[$gm];
            $gm++;
        }
        return [$gy, $gm + 1, $gd];
    }

    public static function isLeap(int $jy): bool
    {
        return in_array((($jy % 33) + 33) % 33, [1, 5, 9, 13, 17, 22, 26, 30], true);
    }

    public static function monthLength(int $jy, int $jm): int
    {
        if ($jm <= 6) {
            return 31;
        }
        if ($jm <= 11) {
            return 30;
        }
        return self::isLeap($jy) ? 30 : 29;
    }

    /** Add months to a Jalali (year, month); returns [jy, jm]. */
    public static function addMonths(int $jy, int $jm, int $n): array
    {
        $i = $jy * 12 + ($jm - 1) + $n;
        return [intdiv($i, 12), $i % 12 + 1];
    }

    /** Saturday-first weekday (0 = Saturday … 6 = Friday) of a date. */
    public static function weekday(\DateTimeInterface $d): int
    {
        return ((int)$d->format('w') + 1) % 7;
    }

    public static function tz(?string $name = null): \DateTimeZone
    {
        try {
            return new \DateTimeZone($name ?: self::TZ);
        } catch (\Throwable) {
            return new \DateTimeZone(self::TZ);
        }
    }

    public static function at(int $ms, ?string $tz = null): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . intdiv($ms, 1000)))->setTimezone(self::tz($tz));
    }

    public static function ms(\DateTimeInterface $d): int
    {
        return $d->getTimestamp() * 1000;
    }

    /** Jalali [y, m, d] of a moment (ms) in a timezone. */
    public static function ofMs(int $ms, ?string $tz = null): array
    {
        $d = self::at($ms, $tz);
        return self::fromGregorian((int)$d->format('Y'), (int)$d->format('n'), (int)$d->format('j'));
    }

    /** A local date-time for a Jalali date at hour:minute in a timezone. */
    public static function make(int $jy, int $jm, int $jd, int $h = 0, int $i = 0, ?string $tz = null): \DateTimeImmutable
    {
        [$gy, $gm, $gd] = self::toGregorian($jy, $jm, $jd);
        return (new \DateTimeImmutable('now', self::tz($tz)))->setDate($gy, $gm, $gd)->setTime($h, $i);
    }

    /** "1403/12/30" (Latin digits) or with Persian digits. */
    public static function format(int $ms, bool $time = false, ?string $tz = null, bool $persianDigits = true): string
    {
        [$y, $m, $d] = self::ofMs($ms, $tz);
        $s = sprintf('%04d/%02d/%02d', $y, $m, $d) . ($time ? ' ' . self::at($ms, $tz)->format('H:i') : '');
        return $persianDigits ? self::digits($s) : $s;
    }

    /** "سه‌شنبه ۲۴ آبان" */
    public static function human(int $ms, ?string $tz = null): string
    {
        [, $m, $d] = self::ofMs($ms, $tz);
        return self::WEEKDAYS[self::weekday(self::at($ms, $tz))] . ' ' . self::digits((string)$d) . ' ' . self::MONTHS[$m - 1];
    }

    public static function digits(string $s): string
    {
        return strtr($s, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }

    /** Start of the local day (ms) that contains $ms. */
    public static function dayStart(int $ms, ?string $tz = null): int
    {
        return self::ms(self::at($ms, $tz)->setTime(0, 0));
    }
}
