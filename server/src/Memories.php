<?php

declare(strict_types=1);

namespace TaskMan;

final class Memories
{
    public const KINDS = ['fact', 'decision', 'preference', 'note', 'summary', 'instruction'];

    public static function remember(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $a->require('write');
            Policy::module($a, 'memories');
            $pid = Util::id($in, 'project_id', false);
            if ($pid !== null) {
                Projects::get($a, $pid);
            } else {
                $a->requireProject(null);
            }
            $id = Sync::uuid();
            $tags = $in['tags'] ?? null;
            if (is_array($tags)) {
                $tags = implode(',', array_map('strval', $tags));
            }
            Sync::serverInsert('memories', [
                'id' => $id, 'user_id' => $a->userId, 'project_id' => $pid,
                'kind' => in_array($in['kind'] ?? '', self::KINDS, true) ? $in['kind'] : 'note',
                'content' => Util::str($in, 'content', 20000, true),
                'tags' => $tags === null ? null : mb_substr((string)$tags, 0, 255),
                'source' => $a->isAgent() ? 'agent' : 'user', 'author' => $a->name, 'pinned' => empty($in['pinned']) ? 0 : 1,
            ] + MemoryLedger::fields($a, $in));
            History::log($a, $pid, null, 'memory_added', mb_substr((string)$in['content'], 0, 200));
            if (($in['kind'] ?? '') === 'decision') {
                Insights::onDecision($a, $id, $pid, (string)$in['content']);
            }
            return ['memory_id' => $id];

        });
    }

    public static function update(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $a->require('write');
            Policy::module($a, 'memories');
            $m = self::get($a, Util::id($in, 'memory_id'));
            if (!isset($in['base_version']) || (int)$in['base_version'] !== (int)$m['version_no']) {
                throw new HttpError(409, 'read the latest memory and pass base_version');
            }
            MemoryLedger::snapshot($m);
            $f = MemoryLedger::fields($a, $in, $m);
            if (array_key_exists('content', $in)) {
                $f['content'] = Util::str($in, 'content', 20000, true);
            }
            if (isset($in['kind']) && in_array($in['kind'], self::KINDS, true)) {
                $f['kind'] = $in['kind'];
            }
            if (array_key_exists('pinned', $in)) {
                $f['pinned'] = empty($in['pinned']) ? 0 : 1;
            }
            if ($f) {
                $f['author'] = $a->name;
                Sync::serverUpdate('memories', $m['id'], $f);
                History::log($a, $m['project_id'], null, 'memory_updated', mb_substr($f['content'] ?? $m['content'], 0, 200));
            }
            return ['ok' => true];

        });
    }

    public static function forget(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a, $in) {
            $a->require('write');
            Policy::module($a, 'memories');
            $m = self::get($a, Util::id($in, 'memory_id'));
            MemoryLedger::snapshot($m);
            Sync::serverUpdate('memories', $m['id'], ['deleted' => 1,'version_no' => (int)$m['version_no'] + 1]);
            History::log($a, $m['project_id'], null, 'memory_removed', mb_substr($m['content'], 0, 200));
            return ['ok' => true];

        });
    }

    public static function get(Actor $a, string $id): array
    {
        $st = Db::pdo()->prepare('SELECT * FROM memories WHERE id = ? AND user_id = ? AND deleted = 0');
        $st->execute([$id, $a->userId]);
        $m = $st->fetch();
        if (!$m) {
            throw new HttpError(404, 'memory not found');
        }
        $a->requireProject($m['project_id']);
        return $m;
    }

    public static function page(Actor $a, array $in): array
    {
        $pid = Util::id($in, 'project_id', false);
        $limit = max(1, min(500, (int)($in['limit'] ?? 100)));
        $offset = max(0, (int)($in['offset'] ?? 0));
        $rows = self::list($a, $pid, $in['kind'] ?? null, $limit + 1, $offset);
        $more = count($rows) > $limit;
        return ['memories' => array_slice($rows, 0, $limit),'has_more' => $more,'next_offset' => $more ? $offset + $limit : null];
    }

    public static function list(Actor $a, ?string $projectId, ?string $kind, int $limit = 100, int $offset = 0): array
    {
        $a->require('read');
        Policy::module($a, 'memories');
        $a->requireProject($projectId);
        $sql = 'SELECT id, project_id, kind, content, tags, author, pinned, updated_at, version_no, state, evidence, supersedes, confirmed_by FROM memories
                 WHERE user_id = ? AND deleted = 0 AND ' . ($projectId === null ? 'project_id IS NULL' : 'project_id = ?');
        $args = $projectId === null ? [$a->userId] : [$a->userId, $projectId];
        if ($kind !== null) {
            $sql .= ' AND kind = ?';
            $args[] = $kind;
        }
        $sql .= ' ORDER BY pinned DESC, updated_at DESC, id DESC LIMIT ' . max(1, min(501, $limit)) . ' OFFSET ' . max(0, $offset);
        $st = Db::pdo()->prepare($sql);
        $st->execute($args);
        return array_map([Util::class, 'withTime'], $st->fetchAll());
    }
}
