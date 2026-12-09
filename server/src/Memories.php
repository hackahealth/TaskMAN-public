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
            $content = Util::str($in, 'content', 20000, true);
            $kind = in_array($in['kind'] ?? '', self::KINDS, true) ? $in['kind'] : 'note';
            $topic = isset($in['topic']) ? mb_substr(trim((string)$in['topic']), 0, 128) : null;
            $tags = $in['tags'] ?? null;
            if (is_array($tags)) {
                $tags = implode(',', array_map('strval', $tags));
            }
            // 2.2: a live confirmation by the user (approval_mode user_confirmed) makes the memory confirmed knowledge.
            if ($a->isAgent() && !empty($in['user_confirmed']) && !isset($in['state'])) {
                $in['state'] = 'confirmed';
                $liveConfirm = true;
            }
            $plan = ($in['on_duplicate'] ?? 'auto') === 'keep_both' ? ['action' => 'insert', 'existing' => null, 'similar' => [], 'conflicts' => []]
                : MemoryEngine::beforeSave($a, $pid, $kind, $content, $topic === '' ? null : $topic);
            if ($plan['action'] === 'duplicate') {
                $old = $plan['existing'];
                Db::pdo()->prepare('UPDATE memories SET recall_count = recall_count + 1, last_recalled_at = ? WHERE id = ?')->execute([Auth::now(), $old['id']]);
                return ['memory_id' => $old['id'], 'action' => 'duplicate', 'deduplicated' => true, 'state' => $old['state'],
                    'note' => 'این مطلب از قبل در حافظه بود؛ دوباره ذخیره نشد.'];
            }
            $id = Sync::uuid();
            if ($plan['action'] === 'replace' && empty($in['supersedes'])) {
                $in['supersedes'] = $plan['existing']['id'];
            }
            if (!empty($liveConfirm)) {
                $fields = MemoryLedger::fields($a, $in, null, true);
                $fields['confirmed_by'] = $a->name . ' (تأیید زندهٔ کاربر)';
            } else {
                $fields = MemoryLedger::fields($a, $in);
            }
            Sync::serverInsert('memories', [
                'id' => $id, 'user_id' => $a->userId, 'project_id' => $pid,
                'kind' => $kind, 'content' => $content,
                'tags' => $tags === null ? null : mb_substr((string)$tags, 0, 255),
                'source' => $a->isAgent() ? 'agent' : 'user', 'author' => $a->name, 'pinned' => empty($in['pinned']) ? 0 : 1,
                'topic' => $topic === '' ? null : $topic,
                'expires_at' => isset($in['expires_at']) ? Util::time($in['expires_at']) : null,
            ] + $fields);
            $row = ['id' => $id, 'user_id' => $a->userId, 'project_id' => $pid, 'content' => $content, 'tags' => $tags, 'topic' => $topic];
            MemoryEngine::index($row);
            if (!empty($fields['supersedes'])) {
                MemoryEngine::markReplaced($fields['supersedes'], $id);
            }
            History::log($a, $pid, null, 'memory_added', mb_substr($content, 0, 200));
            if ($kind === 'decision' && !$a->isAgent() && $plan['conflicts']) {
                // People saving from the app are not in a conversation: a reviewer task checks the similar decisions.
                Insights::onDecision($a, $id, $pid, $content);
            }
            $out = ['memory_id' => $id, 'action' => $plan['action'] === 'replace' ? 'replaced' : 'created', 'state' => $fields['state']];
            if (!empty($fields['supersedes'])) {
                $out['replaces'] = $fields['supersedes'];
                $out['note'] = 'جایگزین حافظهٔ قدیمی‌تر شد؛ نسخهٔ قبلی در تاریخچه می‌ماند و دیگر در یادآوری نمی‌آید.';
            }
            if ($plan['similar']) {
                $out['similar'] = $plan['similar'];
            }
            if ($plan['conflicts']) {
                $out['possible_conflicts'] = $plan['conflicts'];
                $out['check'] = 'Similar earlier decisions exist. If the new one changes one of them, call update_memory or remember with supersedes; if they contradict, flag_conflict.';
            }
            return $out;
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
                if (array_key_exists('topic', $in)) {
                    $f['topic'] = $in['topic'] === null ? null : mb_substr(trim((string)$in['topic']), 0, 128);
                }
                if (array_key_exists('expires_at', $in)) {
                    $f['expires_at'] = $in['expires_at'] === null ? null : Util::time($in['expires_at']);
                }
                Sync::serverUpdate('memories', $m['id'], $f);
                MemoryEngine::index(['id' => $m['id'], 'user_id' => $m['user_id'], 'project_id' => $m['project_id'],
                    'content' => $f['content'] ?? $m['content'], 'tags' => $m['tags'], 'topic' => $f['topic'] ?? $m['topic'] ?? null]);
                if (!empty($f['supersedes'])) {
                    MemoryEngine::markReplaced($f['supersedes'], $m['id']);
                }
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
            Db::pdo()->prepare('DELETE FROM memory_terms WHERE memory_id = ?')->execute([$m['id']]);
            // what this memory had replaced becomes current again
            Db::pdo()->prepare('UPDATE memories SET replaced_by = NULL WHERE replaced_by = ? AND user_id = ?')->execute([$m['id'], $a->userId]);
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
        $sql = 'SELECT id, project_id, kind, content, tags, topic, author, pinned, updated_at, version_no, state, evidence, supersedes, replaced_by, confirmed_by, expires_at FROM memories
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
