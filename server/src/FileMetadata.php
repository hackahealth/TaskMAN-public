<?php

declare(strict_types=1);
namespace TaskMan;

/** Additive file presentation metadata, independent of paths and document identity. */
final class FileMetadata
{
    public static function project(int $uid, string $pid): array
    {
        return (array)(Settings::get($uid, 'filemeta:'.$pid) ?? []);
    }
    public static function decorate(array $f, array $metadata): array
    {
        return $f + ($metadata[$f['id']] ?? []) + ['pinned' => false, 'workspace_role' => 'official'];
    }
    public static function save(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a, $in);
        $a->requireLevel($f['project_id'], 'editor');
        $set = [];
        if (array_key_exists('pinned', $in)) {
            if (!is_bool($in['pinned'])) throw new HttpError(422, 'pinned must be boolean');
            $set['pinned'] = $in['pinned'];
        }
        if (array_key_exists('workspace_role', $in)) {
            if (!in_array($in['workspace_role'], ['official','working_draft'], true)) throw new HttpError(422, 'invalid workspace_role');
            $set['workspace_role'] = $in['workspace_role'];
        }
        if (!$set) throw new HttpError(422, 'pinned or workspace_role required');
        return Atomic::run($a->userId, function () use ($a, $f, $set) {
            $all = self::project($a->userId, $f['project_id']);
            $all[$f['id']] = $set + ($all[$f['id']] ?? []);
            Settings::set($a->userId, 'filemeta:'.$f['project_id'], $all);
            History::log($a, $f['project_id'], null, 'file_metadata_updated', $f['path'].' '.json_encode($set));
            return ['file_id'=>$f['id']] + $all[$f['id']];
        });
    }
    public static function duplicates(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $st = Db::pdo()->prepare('SELECT id, path, version_no, sha256, size, doc_code FROM files WHERE user_id=? AND project_id=? AND deleted=0 AND version_no>0 AND sha256 IS NOT NULL ORDER BY sha256, path');
        $st->execute([$a->userId,$pid]);
        $groups = [];
        foreach ($st->fetchAll() as $f) $groups[$f['sha256']][] = $f;
        $groups = array_values(array_filter($groups, fn($g)=>count($g)>1));
        $offset = max(0,(int)($in['offset']??0));
        $limit = max(1,min(100,(int)($in['limit']??20)));
        return ['groups'=>array_slice($groups,$offset,$limit), 'total'=>count($groups), 'has_more'=>$offset+$limit<count($groups),
            'note'=>'Same bytes may represent different logical documents. No file is deleted or merged.'];
    }
}
