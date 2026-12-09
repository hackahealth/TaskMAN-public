<?php

declare(strict_types=1);

namespace TaskMan;

/** 2.1 schema (version 16): document parts, implicit work runs. Idempotent. */
final class Schema21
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
        // A file that is a part of another document (native DXF/DWG/DOCX/XLSX or one sheet) points at the primary file.
        $add('files', 'doc_parent_id', 'CHAR(36) NULL');
        $add('files', 'part_kind', 'VARCHAR(12) NULL'); // native | sheet | attachment
        $add('files', 'sheet_no', 'INT NULL');
        // Runs opened automatically by a single write (no start_work_run) are bookkeeping, not unfinished work.
        $add('agent_runs', 'implicit', 'TINYINT NOT NULL DEFAULT 0');
        $st = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'files' AND INDEX_NAME = 'files_doc_parent'");
        if ((int)$st->fetchColumn() === 0) {
            $pdo->exec('CREATE INDEX files_doc_parent ON files (doc_parent_id)');
        }
    }
}
