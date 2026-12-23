<?php

declare(strict_types=1);

namespace TaskMan;

/** Exact money arithmetic on integers (hundredths of the currency unit); no floats, no bcmath. */
final class Money
{
    public const MAX = 9999999999999999; // 99,999,999,999,999.99

    /** Decimal text (or a database DECIMAL) → hundredths; more than two decimals are rounded half up. */
    public static function of(mixed $v): int
    {
        if ($v === null || $v === '') {
            return 0;
        }
        return self::parse((string)$v, 2, 'amount');
    }

    /** Decimal text → integer with $scale decimals. */
    public static function parse(mixed $v, int $scale, string $name): int
    {
        if (!is_scalar($v) || !preg_match('/^(-?)(\d{1,20})(?:\.(\d{1,4}))?$/D', trim((string)$v), $m)) {
            throw new HttpError(422, "$name must be a plain decimal number");
        }
        if (strlen(ltrim($m[2], '0')) > 14) {
            throw new HttpError(422, "$name is too large");
        }
        $dec = str_pad($m[3] ?? '', 4, '0');
        $n = (int)($m[2] . substr($dec, 0, $scale)) + ((int)($dec[$scale] ?? '0') >= 5 ? 1 : 0);
        return $m[1] === '-' ? -$n : $n;
    }

    public static function text(int $n): string
    {
        $a = abs($n);
        $s = intdiv($a, 100) . ($a % 100 ? '.' . str_pad((string)($a % 100), 2, '0', STR_PAD_LEFT) : '');
        return ($n < 0 ? '-' : '') . $s;
    }

    /** $a × $num ÷ $den, rounded half away from zero, then to the smallest unit of the currency (whole Rial / Toman). */
    public static function share(int $a, int $num, int $den, ?string $currency = null): int
    {
        if ($den === 0 || $num === 0 || $a === 0) {
            return 0;
        }
        $neg = (($a < 0) xor ($num < 0) xor ($den < 0));
        [$a, $num, $den] = [abs($a), abs($num), abs($den)];
        // whole Rials are rounded in one step: rounding twice could move a result by one unit
        $unit = in_array(strtoupper((string)$currency), ['IRR', 'IRT'], true) ? 100 : 1;
        $rest = ($a % $den) * $num;
        $whole = intdiv($a, $den) * $num;
        $sum = is_int($rest) && is_int($whole) ? $whole + intdiv($rest, $den) : null;
        if (!is_int($sum) || $sum > self::MAX) {
            throw new HttpError(422, 'the amount is too large');
        }
        $frac = $rest % $den; // the exact result is $sum + $frac / $den
        $left = $sum % $unit;
        $up = 2 * $left * $den + 2 * $frac >= $unit * $den;
        $out = $sum - $left + ($up ? $unit : 0);
        return $neg ? -$out : $out;
    }

    /** Percentage with two decimals, e.g. "9.5". */
    public static function pct(int $a, mixed $pct, ?string $currency = null): int
    {
        return self::share($a, self::parse($pct ?? 0, 2, 'percentage'), 10000, $currency);
    }
}
