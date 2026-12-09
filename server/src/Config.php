<?php
declare(strict_types=1);

namespace TaskMan;

final class Config
{
    private static ?array $cfg = null;

    public static function get(string $key): mixed
    {
        if (self::$cfg === null) {
            $file = dirname(__DIR__) . '/config.php';
            if (!is_file($file)) {
                throw new HttpError(500, 'config.php missing on server');
            }
            self::$cfg = require $file;
        }
        return self::$cfg[$key] ?? null;
    }
}
