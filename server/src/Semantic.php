<?php

declare(strict_types=1);

namespace TaskMan;

/** Optional OpenAI-compatible local embeddings; lexical retrieval always remains available. */
final class Semantic
{
    private static function settings(int $uid): array
    {
        $q = Db::pdo()->prepare('SELECT v FROM meta WHERE k=?');
        $q->execute(['semantic_'.$uid]);
        return json_decode((string)$q->fetchColumn(), true) ?: [];
    }
    /** 2.2: shared with the memory engine. */
    public static function config(int $uid): array
    {
        return self::settings($uid);
    }
    public static function embedTexts(array $cfg, array $texts): array
    {
        return self::embed($cfg, $texts);
    }
    public static function configure(Actor $a, array $in): array
    {
        $a->requireAdmin();
        $old = self::settings($a->userId);
        if (isset($in['url'])) {
            $url = rtrim((string)$in['url'], '/');
            if ($url !== '' && !preg_match('#^https?://[^\s]+$#', $url)) {
                throw new HttpError(400, 'invalid embeddings endpoint');
            }
            $p = ['url' => $url,'model' => Util::str($in, 'model', 128) ?? '','key' => isset($in['api_key']) ? (string)$in['api_key'] : ($old['key'] ?? '')];
            Db::pdo()->prepare('REPLACE INTO meta(k,v) VALUES (?,?)')->execute(['semantic_'.$a->userId,json_encode($p)]);
            $old = $p;
        }
        return ['url' => $old['url'] ?? '','model' => $old['model'] ?? '','has_key' => !empty($old['key']),'enabled' => !empty($old['url'])];
    }
    private static function embed(array $cfg, array $texts): array
    {
        $ch = curl_init($cfg['url'].'/embeddings');
        curl_setopt_array($ch, [CURLOPT_POST => true,CURLOPT_RETURNTRANSFER => true,CURLOPT_TIMEOUT => 25,CURLOPT_HTTPHEADER => ['Content-Type: application/json',...(!empty($cfg['key']) ? ['Authorization: Bearer '.$cfg['key']] : [])],CURLOPT_POSTFIELDS => json_encode(['model' => $cfg['model'],'input' => $texts])]);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $r = json_decode((string)$raw, true);
        if ($status !== 200 || !isset($r['data']) || count($r['data']) !== count($texts)) {
            throw new HttpError(502, 'embedding model is unavailable');
        }
        usort($r['data'], fn ($a, $b) => ($a['index'] ?? 0) <=> ($b['index'] ?? 0));
        return array_map(fn ($x) => $x['embedding'], $r['data']);
    }
    public static function index(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a, 'documents');
        $pid = Util::id($in, 'project_id');
        Projects::get($a, $pid);
        $a->requireLevel($pid, 'editor');
        $cfg = self::settings($a->userId);
        if (empty($cfg['url'])) {
            throw new HttpError(409, 'configure a local embedding model first');
        }
        $fingerprint = hash('sha256', $cfg['url'].'|'.$cfg['model']);
        $q = Db::pdo()->prepare('SELECT f.id,f.version_no,t.body FROM files f JOIN file_text t ON t.file_id=f.id AND t.version_no=f.version_no WHERE f.user_id=? AND f.project_id=? AND f.deleted=0 AND t.body<>\'\' AND NOT EXISTS (SELECT 1 FROM knowledge_chunks c WHERE c.file_id=f.id AND c.version_no=f.version_no AND c.model_hash=?) ORDER BY f.path LIMIT 3');
        $q->execute([$a->userId,$pid,$fingerprint]);
        $files = $q->fetchAll();
        $n = 0;
        foreach ($files as $f) {
            $chunks = mb_str_split(mb_substr($f['body'], 0, 100000), 1800);
            $vectors = self::embed($cfg, $chunks);
            Atomic::run($a->userId, function () use ($a, $pid, $f, $chunks, $vectors, $fingerprint, &$n) {
                $q = Db::pdo()->prepare('DELETE FROM knowledge_chunks WHERE file_id=? AND model_hash=?');
                $q->execute([$f['id'],$fingerprint]);
                $q = Db::pdo()->prepare('INSERT INTO knowledge_chunks(user_id,project_id,file_id,version_no,chunk_no,body,embedding_json,model_hash) VALUES (?,?,?,?,?,?,?,?)');
                foreach ($chunks as $i => $text) {
                    $q->execute([$a->userId,$pid,$f['id'],$f['version_no'],$i,$text,json_encode($vectors[$i]),$fingerprint]);
                    $n++;
                }
            });
        }
        return ['indexed_files' => count($files),'chunks' => $n,'more' => count($files) === 3];
    }
    public static function search(Actor $a, string $question, ?string $pid, int $limit): array
    {
        if (!in_array('documents', Policy::permissions($a)['modules'], true)) {
            return [];
        }
        $cfg = self::settings($a->userId);
        if (empty($cfg['url'])) {
            return [];
        }
        $v = self::embed($cfg, [$question])[0];
        $fingerprint = hash('sha256', $cfg['url'].'|'.$cfg['model']);
        $sql = 'SELECT c.*,f.path,f.doc_code,f.revision FROM knowledge_chunks c JOIN files f ON f.id=c.file_id AND f.version_no=c.version_no AND f.deleted=0 WHERE c.user_id=? AND c.model_hash=?';
        $args = [$a->userId,$fingerprint];
        if ($pid) {
            $sql .= ' AND c.project_id=?';
            $args[] = $pid;
        }
        if ($a->projectIds !== null) {
            if (!$a->projectIds) {
                return [];
            }$sql .= ' AND c.project_id IN ('.implode(',', array_fill(0, count($a->projectIds), '?')).')';
            array_push($args, ...$a->projectIds);
        }
        $q = Db::pdo()->prepare($sql.' ORDER BY c.id DESC LIMIT 20000');
        $q->execute($args);
        $hits = [];
        while ($c = $q->fetch()) {
            $b = json_decode($c['embedding_json'], true);
            if (!is_array($b) || count($v) !== count($b)) {
                continue;
            }$dot = 0;
            $aa = 0;
            $bb = 0;
            foreach ($v as $i => $x) {
                $dot += $x * $b[$i];
                $aa += $x * $x;
                $bb += $b[$i] * $b[$i];
            }$score = $dot / sqrt(max(1e-12, $aa * $bb));
            if ($score < 0.2) {
                continue;
            }$hits[] = ['type' => 'document','score' => $score * 3,'retrieval' => 'semantic','source' => ['file_id' => $c['file_id'],'project_id' => $c['project_id'],'path' => $c['path'],'doc_code' => $c['doc_code'],'revision' => $c['revision'],'version' => (int)$c['version_no'],'chunk' => (int)$c['chunk_no']],'passage' => $c['body']];
        }
        usort($hits, fn ($x, $y) => $y['score'] <=> $x['score']);
        return array_slice($hits, 0, $limit);
    }
}
