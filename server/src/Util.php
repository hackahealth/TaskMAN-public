<?php
declare(strict_types=1);

namespace TaskMan;

final class Util
{
    /** Adds human-readable ISO times next to *_at millisecond fields (helps AIs). */
    public static function withTime(array $row): array
    {
        foreach ($row as $k => $v) {
            if (is_string($k) && str_ends_with($k, '_at') && is_numeric($v) && (int)$v > 0) {
                $row[substr($k, 0, -3) . '_time'] = date('Y-m-d H:i', intdiv((int)$v, 1000));
            }
        }
        return $row;
    }

    public static function str(array $a, string $k, int $max = 0, bool $required = false): ?string
    {
        $v = $a[$k] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                throw new HttpError(400, "'$k' is required");
            }
            return null;
        }
        if (!is_scalar($v)) {
            throw new HttpError(400, "'$k' must be a string");
        }
        $v = trim((string)$v);
        return $max > 0 ? mb_substr($v, 0, $max) : $v;
    }

    public static function id(array $a, string $k, bool $required = true): ?string
    {
        $v = $a[$k] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                throw new HttpError(400, "'$k' is required");
            }
            return null;
        }
        if (!Sync::validId($v)) {
            throw new HttpError(400, "'$k' must be a UUID");
        }
        return strtolower((string)$v);
    }

    /** Accepts ms timestamp, seconds timestamp, or a date string. */
    public static function time(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            $n = (int)$v;
            return $n < 100000000000 ? $n * 1000 : $n;
        }
        $t = strtotime((string)$v);
        if ($t === false) {
            throw new HttpError(400, 'invalid date: ' . $v);
        }
        return $t * 1000;
    }
}
