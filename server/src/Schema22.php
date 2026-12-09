<?php

declare(strict_types=1);

namespace TaskMan;

/** 2.2 schema (version 17): memory engine, company bank, project parties, file-read sessions. Idempotent. */
final class Schema22
{
    public static function migrate(): void
    {
        $pdo = Db::pdo();
        $add = static function (string $table, string $col, string $def) use ($pdo): void {
            $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
            $st->execute([$table, $col]);
            if ((int)$st->fetchColumn() === 0) {
                $pdo->exec("ALTER TABLE $table ADD COLUMN $col $def");
            }
        };
        $index = static function (string $table, string $name, string $cols) use ($pdo): void {
            $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
            $st->execute([$table, $name]);
            if ((int)$st->fetchColumn() === 0) {
                $pdo->exec("CREATE INDEX $name ON $table ($cols)");
            }
        };
        foreach (MemoryEngine::COLUMNS as $col => $def) {
            $add('memories', $col, $def);
        }
        foreach (MemoryEngine::tables() as $sql) {
            $pdo->exec($sql);
        }
        $index('memories', 'mem_hash', 'user_id, project_id, norm_hash');
        $index('memories', 'mem_topic', 'user_id, project_id, topic');
        $index('memories', 'mem_unindexed', 'user_id, term_count');
        $index('files', 'files_recent', 'project_id, updated_at');
        foreach (Companies::tables() as $sql) {
            $pdo->exec($sql);
        }
    }
}
