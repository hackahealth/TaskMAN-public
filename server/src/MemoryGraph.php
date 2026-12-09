<?php

declare(strict_types=1);
namespace TaskMan;

/** Project-local, evidence-backed graph. Freshness is computed from sources, never voted into existence. */
final class MemoryGraph
{
    public const REFERENCE_KEYS = ['file_id','task_id','memory_id','comment_id','commitment_id','transmittal_id'];
    public const RELATIONS = ['depends_on','supports','contradicts','supersedes','responds_to','derived_from','references'];

    public static function tables(): array
    {
        return ["CREATE TABLE IF NOT EXISTS knowledge_edges (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL,
            relation_type VARCHAR(24) NOT NULL, source_ref TEXT NOT NULL, target_ref TEXT NOT NULL,
            evidence MEDIUMTEXT NOT NULL, note TEXT NULL, state VARCHAR(16) NOT NULL,
            identity_hash CHAR(64) NOT NULL, version_no INT NOT NULL DEFAULT 1,
            author VARCHAR(128) NOT NULL, confirmed_by VARCHAR(128) NULL,
            created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            UNIQUE KEY edge_identity (user_id,project_id,identity_hash), INDEX(project_id,updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS memory_annotations (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL,
            memory_id CHAR(36) NOT NULL, memory_version INT NOT NULL, version_no INT NOT NULL,
            valid_from BIGINT NULL, valid_until BIGINT NULL, review_after BIGINT NULL,
            note TEXT NULL, author VARCHAR(128) NOT NULL, updated_at BIGINT NOT NULL,
            UNIQUE KEY memory_annotation (user_id,memory_id), INDEX(project_id,updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS knowledge_versions (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL,
            entity_id CHAR(36) NOT NULL, version_no INT NOT NULL, snapshot MEDIUMTEXT NOT NULL,
            author VARCHAR(128) NOT NULL, created_at BIGINT NOT NULL,
            INDEX(project_id,entity_id,version_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"];
    }

    private static function access(Actor $a, string $pid, bool $write = false): void
    {
        $a->require($write ? 'write' : 'read');
        Policy::module($a, 'memories');
        Projects::get($a, $pid);
        if ($write) $a->requireLevel($pid, 'editor');
    }

    /** Validate a stable reference and pin omitted versions at creation, preserving optional locator metadata. */
    public static function reference(Actor $a, string $pid, array $ref): array
    {
        $keys = array_values(array_filter(self::REFERENCE_KEYS, fn ($k) => !empty($ref[$k])));
        if (count($keys) !== 1) throw new HttpError(422, 'reference needs exactly one supported typed source id');
        $key = $keys[0];
        $id = Util::id($ref, $key);
        if ($key === 'file_id') {
            Policy::module($a, 'documents');
            $row = FileStore::resolve($a, ['file_id' => $id]);
            if ($row['project_id'] !== $pid) throw new HttpError(403, 'graph reference belongs to another project');
            $v = FileStore::versionRow($row, isset($ref['version']) ? (int)$ref['version'] : null);
            $version = (int)$v['version_no'];
        } elseif ($key === 'task_id') {
            Policy::module($a, 'tasks');
            $row = Tasks::get($a, $id);
            if ($row['project_id'] !== $pid) throw new HttpError(403, 'graph reference belongs to another project');
            $version = (int)$row['rev'];
            if (isset($ref['version']) && (int)$ref['version'] !== $version) throw new HttpError(409, 'task reference must pin its current revision');
        } elseif ($key === 'memory_id') {
            $row = Memories::get($a, $id);
            if ($row['project_id'] !== $pid) throw new HttpError(403, 'graph reference belongs to another project');
            $version = (int)$row['version_no'];
            if (isset($ref['version']) && (int)$ref['version'] !== $version) {
                $history=Db::pdo()->prepare('SELECT 1 FROM memory_versions WHERE memory_id=? AND version_no=?');
                $history->execute([$id,(int)$ref['version']]);
                if (!$history->fetchColumn()) throw new HttpError(409, 'memory reference version does not exist');
                $version=(int)$ref['version'];
            }
        } else {
            Policy::module($a, 'documents');
            if ($key === 'comment_id') {
                $q=Db::pdo()->prepare('SELECT c.id,c.file_id,c.version_no,c.body,c.status,c.updated_at,c.created_at,f.project_id FROM file_comments c JOIN files f ON f.id=c.file_id AND f.user_id=c.user_id WHERE c.id=? AND c.user_id=? AND c.deleted=0 AND f.deleted=0');
                $q->execute([$id,$a->userId]); $row=$q->fetch();
            } elseif ($key === 'commitment_id') {
                $q=Db::pdo()->prepare('SELECT project_id,file_id,task_id,owed_by,party,text,due_at,status,updated_at,created_at FROM commitments WHERE id=? AND user_id=?');
                $q->execute([$id,$a->userId]); $row=$q->fetch();
            } else {
                // Transmittals are immutable issuance snapshots; their creation timestamp is their version.
                $q=Db::pdo()->prepare('SELECT project_id,number,to_party,subject,purpose,note,items,signers,created_at FROM transmittals WHERE id=? AND user_id=?');
                $q->execute([$id,$a->userId]); $row=$q->fetch();
            }
            if (!$row) throw new HttpError(404, 'graph source not found');
            if ($row['project_id'] !== $pid) throw new HttpError(403, 'graph reference belongs to another project');
            Projects::get($a,$pid);
            $version=max((int)($row['updated_at'] ?? 0),(int)$row['created_at']);
            $sourceHash=hash('sha256',json_encode($row,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            if (isset($ref['source_hash']) && !hash_equals($sourceHash,(string)$ref['source_hash'])) throw new HttpError(409,'source reference content changed');
            if (isset($ref['version']) && (int)$ref['version'] !== $version) throw new HttpError(409, 'source reference must pin its current timestamp version');
        }
        $out = [$key => $id, 'version' => $version];
        if (isset($sourceHash)) $out['source_hash']=$sourceHash;
        foreach (['page','sheet','cell','section'] as $locator) {
            if (isset($ref[$locator])) $out[$locator] = mb_substr((string)$ref[$locator], 0, 120);
        }
        return $out;
    }

    private static function freshness(Actor $a, string $pid, array $ref): array
    {
        try {
            $current = $ref;
            unset($current['version'],$current['source_hash']);
            $current = self::reference($a, $pid, $current);
            $sameVersion=(int)($ref['version'] ?? 0)===(int)$current['version'];
            $sameContent=!isset($ref['source_hash']) || (isset($current['source_hash']) && hash_equals((string)$ref['source_hash'],(string)$current['source_hash']));
            return ['status' => $sameVersion && $sameContent ? 'current' : 'stale', 'current_version' => $current['version']] + (isset($current['source_hash'])?['current_hash'=>$current['source_hash']]:[]);
        } catch (HttpError $e) {
            // No inaccessible source titles or contents are returned.
            return ['status' => 'unavailable'];
        }
    }

    private static function snapshot(Actor $a, string $pid, array $row): void
    {
        Db::pdo()->prepare('INSERT INTO knowledge_versions (id,user_id,project_id,entity_id,version_no,snapshot,author,created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([Sync::uuid(),$a->userId,$pid,$row['id'],$row['version_no'],json_encode($row, JSON_UNESCAPED_UNICODE),$a->name,Auth::now()]);
    }

    public static function save(Actor $a, array $in): array
    {
        $pid = Util::id($in, 'project_id'); self::access($a, $pid, true);
        return Atomic::run($a->userId, function () use ($a, $in, $pid) {
            $relation = Util::str($in, 'relation_type', 24, true);
            if (!in_array($relation, self::RELATIONS, true)) throw new HttpError(422, 'invalid relation type');
            $source = self::reference($a, $pid, (array)($in['source'] ?? []));
            $target = self::reference($a, $pid, (array)($in['target'] ?? []));
            if ($source === $target) throw new HttpError(422, 'a relation needs two different references');
            $evidence = $in['evidence'] ?? [];
            if (!is_array($evidence) || !$evidence || count($evidence) > 20) throw new HttpError(422, 'one to twenty evidence references required');
            $evidence = array_map(fn ($r) => self::reference($a, $pid, (array)$r), $evidence);
            $state = $in['state'] ?? ($a->isAgent() ? 'proposed' : 'confirmed');
            if (!in_array($state, ['proposed','confirmed','disputed','superseded'], true)) throw new HttpError(422, 'invalid relation state');
            if ($a->isAgent() && $state === 'confirmed') throw new HttpError(403, 'only a person can confirm graph knowledge');
            $hash = hash('sha256', json_encode([$relation,$source,$target]));
            $q = Db::pdo()->prepare('SELECT * FROM knowledge_edges WHERE user_id=? AND project_id=? AND identity_hash=? FOR UPDATE');
            $q->execute([$a->userId,$pid,$hash]); $old = $q->fetch();
            if ($old) {
                if ($a->isAgent() && $old['state']==='confirmed') throw new HttpError(403,'only a person may edit a confirmed relation');
                if (!isset($in['base_version']) || (int)$in['base_version'] !== (int)$old['version_no']) throw new HttpError(409, 'relation already exists; pass its latest base_version to update');
                self::snapshot($a, $pid, $old);
            }
            $id = $old['id'] ?? Sync::uuid(); $version = $old ? (int)$old['version_no'] + 1 : 1;
            Db::pdo()->prepare('INSERT INTO knowledge_edges (id,user_id,project_id,relation_type,source_ref,target_ref,evidence,note,state,identity_hash,version_no,author,confirmed_by,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE evidence=VALUES(evidence),note=VALUES(note),state=VALUES(state),version_no=VALUES(version_no),author=VALUES(author),confirmed_by=VALUES(confirmed_by),updated_at=VALUES(updated_at)')
                ->execute([$id,$a->userId,$pid,$relation,json_encode($source),json_encode($target),json_encode($evidence),Util::str($in,'note',4000),$state,$hash,$version,$a->name,$state === 'confirmed' ? $a->name : null,$old['created_at'] ?? Auth::now(),Auth::now()]);
            History::log($a,$pid,null,'graph_relation_saved',$relation.' '.$id.' v'.$version);
            return ['edge_id' => $id, 'version_no' => $version, 'state' => $state];
        });
    }

    /** Current authorized captions only; never trust client-provided titles as graph evidence. */
    private static function label(Actor $a,string $pid,array $ref): ?string
    {
        try {
            self::reference($a,$pid,array_diff_key($ref,array_flip(['version','source_hash'])));
            if (isset($ref['file_id'])) {
                $f=FileStore::resolve($a,['file_id'=>$ref['file_id']]);
                $label=trim(($f['doc_code'] ?? '').' · '.($f['doc_title'] ?: basename($f['path'])),' ·');
            } elseif (isset($ref['task_id'])) {
                $label=Tasks::get($a,$ref['task_id'])['title'];
            } elseif (isset($ref['memory_id'])) {
                $label=Memories::get($a,$ref['memory_id'])['content'];
            } elseif (isset($ref['comment_id'])) {
                $q=Db::pdo()->prepare('SELECT c.body FROM file_comments c JOIN files f ON f.id=c.file_id AND f.user_id=c.user_id WHERE c.id=? AND c.user_id=? AND c.deleted=0 AND f.deleted=0 AND f.project_id=?');
                $q->execute([$ref['comment_id'],$a->userId,$pid]); $label=$q->fetchColumn();
            } elseif (isset($ref['commitment_id'])) {
                $q=Db::pdo()->prepare('SELECT text FROM commitments WHERE id=? AND user_id=? AND project_id=?');
                $q->execute([$ref['commitment_id'],$a->userId,$pid]); $label=$q->fetchColumn();
            } else {
                $q=Db::pdo()->prepare('SELECT number,subject FROM transmittals WHERE id=? AND user_id=? AND project_id=?');
                $q->execute([$ref['transmittal_id'],$a->userId,$pid]); $t=$q->fetch();
                $label=$t ? trim($t['number'].' · '.($t['subject'] ?? ''),' ·') : null;
            }
            if (!is_string($label) || trim($label)==='') return null;
            return mb_substr(preg_replace('/\s+/u',' ',trim($label)) ?? '',0,180);
        } catch (HttpError) { return null; }
    }

    public static function graph(Actor $a, array $in): array
    {
        $pid = Util::id($in, 'project_id'); self::access($a,$pid);
        Policy::module($a, 'documents'); Policy::module($a, 'tasks');
        $limit = max(1,min(200,(int)($in['limit'] ?? 50))); $offset = max(0,(int)($in['offset'] ?? 0));
        $q = Db::pdo()->prepare('SELECT * FROM knowledge_edges WHERE user_id=? AND project_id=? ORDER BY updated_at DESC,id LIMIT '.($limit+1).' OFFSET '.$offset);
        $q->execute([$a->userId,$pid]); $rows=$q->fetchAll(); $more=count($rows)>$limit; $edges=[]; $labels=[];
        foreach (array_slice($rows,0,$limit) as $r) {
            foreach (['source_ref','target_ref','evidence'] as $field) $r[$field]=json_decode($r[$field],true);
            $r['freshness']=array_map(fn ($ref)=>self::freshness($a,$pid,$ref),[$r['source_ref'],$r['target_ref'],...$r['evidence']]);
            foreach (['source','target'] as $side) {
                $ref=$r[$side.'_ref'];
                $key=json_encode(array_intersect_key($ref,array_flip(self::REFERENCE_KEYS)));
                if (!array_key_exists($key,$labels)) $labels[$key]=self::label($a,$pid,$ref);
                $r[$side.'_label']=$labels[$key];
            }
            $r['usable']=$r['state']==='confirmed' && !array_filter($r['freshness'],fn ($s)=>$s['status']!=='current');
            $edges[]=$r;
        }
        return ['edges'=>$edges,'has_more'=>$more,'next_offset'=>$more?$offset+$limit:null,'limits'=>['edges'=>$limit], 'note'=>'Only confirmed relations with current references are usable; proposed relations are hypotheses.'];
    }

    public static function annotate(Actor $a, array $in): array
    {
        $m=Memories::get($a,Util::id($in,'memory_id')); $pid=$m['project_id'];
        if (!$pid) throw new HttpError(422,'annotations require a project memory'); self::access($a,$pid,true);
        if ($a->isAgent()) throw new HttpError(403,'only a person can set knowledge validity dates');
        return Atomic::run($a->userId,function () use ($a,$in,$m,$pid) {
            $m=Memories::get($a,$m['id']);
            $q=Db::pdo()->prepare('SELECT * FROM memory_annotations WHERE user_id=? AND memory_id=? FOR UPDATE'); $q->execute([$a->userId,$m['id']]); $old=$q->fetch();
            if ((int)($in['base_version'] ?? -1)!==(int)($old['version_no'] ?? 0)) throw new HttpError(409,'annotation changed; pass latest base_version (0 to create)');
            $from=Util::time($in['valid_from'] ?? null); $until=Util::time($in['valid_until'] ?? null); $review=Util::time($in['review_after'] ?? null);
            if ($from && $until && $until<=$from) throw new HttpError(422,'valid_until must follow valid_from');
            if ($old) self::snapshot($a,$pid,$old);
            $id=$old['id'] ?? Sync::uuid(); $version=(int)($old['version_no'] ?? 0)+1;
            Db::pdo()->prepare('INSERT INTO memory_annotations (id,user_id,project_id,memory_id,memory_version,version_no,valid_from,valid_until,review_after,note,author,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE memory_version=VALUES(memory_version),version_no=VALUES(version_no),valid_from=VALUES(valid_from),valid_until=VALUES(valid_until),review_after=VALUES(review_after),note=VALUES(note),author=VALUES(author),updated_at=VALUES(updated_at)')
                ->execute([$id,$a->userId,$pid,$m['id'],$m['version_no'],$version,$from,$until,$review,Util::str($in,'note',4000),$a->name,Auth::now()]);
            History::log($a,$pid,null,'memory_validity_updated',$m['id'].' v'.$version);
            return ['annotation_id'=>$id,'version_no'=>$version];
        });
    }

    public static function audit(Actor $a, array $in): array
    {
        $pid=Util::id($in,'project_id'); self::access($a,$pid);
        $limit=max(1,min(200,(int)($in['limit'] ?? 50))); $offset=max(0,(int)($in['offset'] ?? 0)); $at=Util::time($in['at'] ?? null) ?? Auth::now();
        $q=Db::pdo()->prepare('SELECT m.*,a.valid_from,a.valid_until,a.review_after,a.memory_version AS annotation_memory_version,a.version_no AS annotation_version FROM memories m LEFT JOIN memory_annotations a ON a.memory_id=m.id AND a.user_id=m.user_id WHERE m.user_id=? AND m.project_id=? AND m.deleted=0 ORDER BY m.pinned DESC,m.updated_at DESC,m.id LIMIT '.($limit+1).' OFFSET '.$offset);
        $q->execute([$a->userId,$pid]); $rows=$q->fetchAll(); $more=count($rows)>$limit; $memories=[];
        $dq=Db::pdo()->prepare("SELECT id,source_ref,target_ref,state FROM knowledge_edges WHERE user_id=? AND project_id=? AND relation_type='contradicts' AND state IN ('proposed','confirmed','disputed') ORDER BY updated_at DESC LIMIT 201");
        $dq->execute([$a->userId,$pid]); $disagreements=$dq->fetchAll(); $disagreementMore=count($disagreements)>200; $disagreements=array_slice($disagreements,0,200);
        foreach (array_slice($rows,0,$limit) as $m) {
            $reasons=[]; $refs=json_decode((string)($m['evidence'] ?? '[]'),true) ?: []; $checks=[];
            foreach ($refs as $ref) { $checks[]=self::freshness($a,$pid,$ref); }
            if (!$refs) $reasons[]='no_evidence';
            if (array_filter($checks,fn ($s)=>$s['status']!=='current')) $reasons[]='source_changed_or_unavailable';
            if ($m['annotation_memory_version'] && (int)$m['annotation_memory_version']!==(int)$m['version_no']) $reasons[]='validity_annotation_outdated';
            if ($m['valid_from'] && $at<(int)$m['valid_from']) $reasons[]='not_yet_valid';
            if ($m['valid_until'] && $at>=(int)$m['valid_until']) $reasons[]='expired';
            if ($m['review_after'] && $at>=(int)$m['review_after']) $reasons[]='review_due';
            if ($m['state']!=='confirmed') $reasons[]='state_'.$m['state'];
            $m['disagreements']=[];
            foreach ($disagreements as $d) {
                $left=json_decode($d['source_ref'],true); $right=json_decode($d['target_ref'],true);
                if (($left['memory_id'] ?? null)===$m['id'] || ($right['memory_id'] ?? null)===$m['id']) {
                    $m['disagreements'][]=['edge_id'=>$d['id'],'state'=>$d['state']];
                    if ($d['state']==='confirmed') $reasons[]='confirmed_contradiction';
                }
            }
            $m['evidence']=$refs; $m['source_checks']=$checks; $m['review_reasons']=$reasons; $m['usable']=!$reasons; $memories[]=$m;
        }
        return ['memories'=>$memories,'evaluated_at'=>$at,'has_more'=>$more,'next_offset'=>$more?$offset+$limit:null,'read_only'=>true,'disagreement_scan_has_more'=>$disagreementMore];
    }

    /** A bounded relevant packet. It exposes every omitted source through stable retrieval references. */
    public static function context(Actor $a, array $in): array
    {
        $pid=Util::id($in,'project_id'); self::access($a,$pid);
        $query=Util::str($in,'mission',2000,true); $budget=max(1000,min(16000,(int)($in['char_budget'] ?? 6000)));
        if (!empty($in['task_id'])) { $task=Tasks::get($a,Util::id($in,'task_id')); if ($task['project_id']!==$pid) throw new HttpError(403,'task belongs to another project'); }
        $terms=preg_split('/\s+/u',mb_strtolower(str_replace(['ي','ك'],['ی','ک'],$query)),-1,PREG_SPLIT_NO_EMPTY);
        $page=self::audit($a,['project_id'=>$pid,'limit'=>200]); $ranked=[];
        foreach ($page['memories'] as $m) {
            $body=mb_strtolower(str_replace(['ي','ك'],['ی','ک'],$m['content']));
            $score=count(array_filter($terms,fn ($t)=>mb_strlen($t)>1 && str_contains($body,$t)));
            if ($score || $m['pinned']) { $m['relevance_score']=$score; $ranked[]=$m; }
        }
        usort($ranked,fn ($x,$y)=>($y['relevance_score']<=>$x['relevance_score']) ?: ((int)$y['pinned']<=>(int)$x['pinned']));
        $facts=[]; $warnings=[]; $omitted=[]; $used=0;
        foreach ($ranked as $m) {
            $entry=['memory_id'=>$m['id'],'version'=>(int)$m['version_no'],'kind'=>$m['kind'],'state'=>$m['state'],'content'=>$m['content'],'evidence'=>$m['evidence'],'review_reasons'=>$m['review_reasons'],'disagreements'=>$m['disagreements']];
            $size=mb_strlen(json_encode($entry,JSON_UNESCAPED_UNICODE));
            if ($used+$size>$budget) { $omitted[]=['memory_id'=>$m['id'],'version'=>(int)$m['version_no'],'reason'=>'character_budget','retrieval'=>['tool'=>'memory_history','arguments'=>['memory_id'=>$m['id']]]]; continue; }
            $used+=$size; if ($m['usable']) $facts[]=$entry; else $warnings[]=$entry;
        }
        return ['facts'=>$facts,'hypotheses_and_warnings'=>$warnings,'omitted'=>$omitted,'scan_has_more'=>$page['has_more'],'scan_next_offset'=>$page['next_offset'],'characters_used'=>$used,'char_budget'=>$budget,'complete'=>!$omitted && !$page['has_more'],'rules'=>['Only facts are confirmed and current. Warnings are not facts.','This packet contains relevant memory, not all project documents. Fetch exact evidence before execution.']];
    }

    /** Review state independently of source freshness: stale relations can still be disputed or superseded. */
    public static function setState(Actor $a, array $in): array
    {
        $pid=Util::id($in,'project_id'); self::access($a,$pid,true);
        $id=Util::id($in,'edge_id'); $state=$in['state'] ?? '';
        if (!in_array($state,['proposed','confirmed','disputed','superseded'],true)) throw new HttpError(422,'invalid relation state');
        if ($a->isAgent() && $state==='confirmed') throw new HttpError(403,'only a person can confirm graph knowledge');
        return Atomic::run($a->userId,function () use ($a,$in,$pid,$id,$state) {
            $q=Db::pdo()->prepare('SELECT * FROM knowledge_edges WHERE user_id=? AND project_id=? AND id=? FOR UPDATE');
            $q->execute([$a->userId,$pid,$id]); $row=$q->fetch();
            if (!$row) throw new HttpError(404,'relation not found');
            if ($a->isAgent() && $row['state']==='confirmed') throw new HttpError(403,'only a person may edit a confirmed relation');
            if ((int)($in['base_version'] ?? -1)!==(int)$row['version_no']) throw new HttpError(409,'relation changed; pass latest base_version');
            self::snapshot($a,$pid,$row); $version=(int)$row['version_no']+1;
            Db::pdo()->prepare('UPDATE knowledge_edges SET state=?,confirmed_by=?,author=?,version_no=?,updated_at=? WHERE id=? AND user_id=?')->execute([$state,$state==='confirmed'?$a->name:null,$a->name,$version,Auth::now(),$id,$a->userId]);
            History::log($a,$pid,null,'graph_state_updated',$id.' '.$state);
            return ['edge_id'=>$id,'version_no'=>$version,'state'=>$state];
        });
    }

    public static function history(Actor $a, array $in): array
    {
        $pid=Util::id($in,'project_id'); self::access($a,$pid);
        $id=Util::id($in,'entity_id');
        $q=Db::pdo()->prepare('SELECT id,entity_id,version_no,snapshot,author,created_at FROM knowledge_versions WHERE user_id=? AND project_id=? AND entity_id=? ORDER BY version_no DESC LIMIT 100');
        $q->execute([$a->userId,$pid,$id]); $rows=$q->fetchAll();
        foreach ($rows as &$row) $row['snapshot']=json_decode($row['snapshot'],true);
        return ['versions'=>$rows,'limit'=>100];
    }

    /** Bounded breadth-first traversal; never hides incomplete traversal. */
    public static function impact(Actor $a, array $in): array
    {
        $pid=Util::id($in,'project_id'); self::access($a,$pid);
        $root=self::reference($a,$pid,(array)($in['source'] ?? []));
        $identity=static function (array $ref): string {
            foreach (self::REFERENCE_KEYS as $key) if (isset($ref[$key])) return $key.':'.$ref[$key];
            throw new HttpError(422,'invalid stored graph reference');
        };
        $seen=[$identity($root)=>true]; $results=[]; $page=self::graph($a,['project_id'=>$pid,'limit'=>200]);
        $depth=max(1,min(5,(int)($in['depth'] ?? 2)));
        for ($n=0;$n<$depth;$n++) {
            $next=[];
            foreach ($page['edges'] as $edge) {
                if ($edge['state']==='superseded') continue;
                $from=$identity($edge['source_ref']); $to=$identity($edge['target_ref']);
                if (isset($seen[$from]) && !isset($seen[$to])) { $next[$to]=true; $results[$edge['id']]=$edge; }
                if (isset($seen[$to]) && !isset($seen[$from])) { $next[$from]=true; $results[$edge['id']]=$edge; }
            }
            if (!$next) break; $seen+=$next;
        }
        return ['root'=>$root,'affected_edges'=>array_values($results),'depth_limit'=>$depth,'scan_has_more'=>$page['has_more'],'scan_next_offset'=>$page['next_offset'],'note'=>'Affected means linked, not proven to require a technical change. Review relation type, state and freshness.'];
    }
}
