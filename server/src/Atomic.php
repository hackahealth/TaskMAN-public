<?php

declare(strict_types=1);

namespace TaskMan;

final class Atomic
{
    private static array $rollback = [];
    public static function onRollback(callable $cleanup): void
    {
        self::$rollback[] = $cleanup;
    }
    public static function run(int $owner, callable $f): mixed
    {
        $pdo = Db::pdo();
        if ($pdo->inTransaction()) {
            return $f();
        }
        $key = 'taskman:workspace:'.$owner;
        $q = $pdo->prepare('SELECT GET_LOCK(?,10)');
        $q->execute([$key]);
        if ((int)$q->fetchColumn() !== 1) {
            throw new HttpError(409, 'workspace busy; retry');
        }
        self::$rollback = [];
        $pdo->beginTransaction();
        try {
            $out = $f();
            $pdo->commit();
            return $out;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            } foreach (array_reverse(self::$rollback) as $cleanup) {
                $cleanup();
            } throw $e;
        } finally {
            self::$rollback = [];
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
        }
    }
}
