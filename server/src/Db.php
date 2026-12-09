<?php
declare(strict_types=1);

namespace TaskMan;

use PDO;

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $c = Config::get('db');
            self::$pdo = new PDO($c['dsn'], $c['user'], $c['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        }
        return self::$pdo;
    }

    /** Allocate the next server revision number (monotonic, used as pull cursor). */
    public static function nextRev(): int
    {
        $pdo = self::pdo();
        // A current read locks the counter before the write in long-running snapshot
        // transactions (MariaDB may otherwise report ER_CHECKREAD / 1020).
        if ($pdo->inTransaction()) {
            $pdo->query('SELECT rev FROM rev_counter WHERE id = 1 FOR UPDATE')->fetchColumn();
        }
        $pdo->exec('UPDATE rev_counter SET rev = LAST_INSERT_ID(rev + 1) WHERE id = 1');
        return (int)$pdo->query('SELECT LAST_INSERT_ID()')->fetchColumn();
    }
}
