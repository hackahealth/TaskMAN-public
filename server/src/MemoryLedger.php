<?php

declare(strict_types=1);

namespace TaskMan;

final class MemoryLedger
{
    public static function snapshot(array $m): void
    {
        Db::pdo()->prepare('INSERT IGNORE INTO memory_versions (memory_id,version_no,snapshot,author,created_at) VALUES (?,?,?,?,?)')->execute([$m['id'],$m['version_no'] ?? 1,json_encode($m, JSON_UNESCAPED_UNICODE),$m['author'] ?? 'unknown',Auth::now()]);
    }
    public static function fields(Actor $a, array $in, ?array $m = null, bool $liveConfirmed = false): array
    {
        $state = $in['state'] ?? ($a->isAgent() ? 'proposed' : ($m['state'] ?? 'confirmed'));
        if (!in_array($state, ['proposed','confirmed','superseded','disputed'], true)) {
            throw new HttpError(400, 'invalid memory state');
        }
        if ($a->isAgent() && $state === 'confirmed' && !$liveConfirmed) {
            throw new HttpError(403, 'a person must confirm durable knowledge');
        }
        $out = ['state' => $state,'version_no' => $m ? (int)$m['version_no'] + 1 : 1];
        if ($state === 'confirmed') {
            $out['confirmed_by'] = $a->name;
        }
        if (isset($in['evidence'])) {
            $refs = (array)$in['evidence'];
            foreach ($refs as &$ref) {
                if (!is_array($ref)) {
                    throw new HttpError(400, 'evidence must contain source references');
                }
                if (!empty($ref['file_id'])) {
                    Policy::module($a, 'documents');
                    $f = FileStore::resolve($a, $ref);
                    if ($f['project_id'] !== ($in['project_id'] ?? $m['project_id'] ?? null)) {
                        throw new HttpError(403, 'evidence must belong to the same project');
                    }
                    $v=FileStore::versionRow($f, isset($ref['version']) ? (int)$ref['version'] : null);
                    $ref['version']=(int)$v['version_no'];
                } elseif (!empty($ref['task_id'])) {
                    Policy::module($a, 'tasks');
                    $t = Tasks::get($a, Util::id($ref, 'task_id'));
                    if ($t['project_id'] !== ($in['project_id'] ?? $m['project_id'] ?? null)) {
                        throw new HttpError(403, 'evidence must belong to the same project');
                    }
                    if (isset($ref['version']) && (int)$ref['version']!==(int)$t['rev']) throw new HttpError(409,'task evidence must use the current revision');
                    $ref['version']=(int)$t['rev'];
                } else {
                    throw new HttpError(400, 'evidence needs file_id or task_id');
                }
            }
            unset($ref);
            $out['evidence'] = json_encode($refs, JSON_UNESCAPED_UNICODE);
        }
        if (isset($in['supersedes'])) {
            $id = Util::id($in, 'supersedes');
            $q = Db::pdo()->prepare('SELECT * FROM memories WHERE id=? AND user_id=? AND deleted=0');
            $q->execute([$id,$a->userId]);
            $old = $q->fetch();
            if (!$old || $old['project_id'] !== ($in['project_id'] ?? $m['project_id'] ?? null) || $id === ($m['id'] ?? null)) {
                throw new HttpError(400, 'invalid superseded memory');
            }
            $out['supersedes'] = $id;
            if ($state === 'confirmed') {
                self::snapshot($old);
                Sync::serverUpdate('memories', $id, ['state' => 'superseded','version_no' => (int)$old['version_no'] + 1]);
            }
        }
        return $out;
    }
    public static function history(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'memories');
        $m = Memories::get($a, Util::id($in, 'memory_id'));
        $q = Db::pdo()->prepare('SELECT version_no,snapshot,author,created_at FROM memory_versions WHERE memory_id=? ORDER BY version_no DESC LIMIT 100');
        $q->execute([$m['id']]);
        return ['current' => $m,'versions' => $q->fetchAll()];
    }
}
