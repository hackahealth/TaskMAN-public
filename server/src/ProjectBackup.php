<?php

declare(strict_types=1);

namespace TaskMan;

/** Portable project archives: JSON + checksummed bytes; restore always creates a separate project. */
final class ProjectBackup
{
    private const DIRECT = ['projects','tasks','contacts','history','memories','files','agent_jobs','brief_versions','transmittals','commitments','ai_usage','file_text','doc_events','agent_runs','workspace_events','project_members','doc_signers','doc_issues','comment_replies','doc_generations','knowledge_edges','memory_annotations','knowledge_versions','proposals','proposal_versions','contracts','contract_versions','contract_obligations','contract_items','contract_hours','contract_statements','invoices','receipts','doc_requests','doc_revisions','ai_engine_jobs','numbered_documents'];
    private const CHILD = ['file_versions' => 'file_id','file_comments' => 'file_id','memory_versions' => 'memory_id','run_events' => 'run_id','doc_links' => 'file_id','ai_engine_attempts'=>'job_id'];
    private static function rows(string $table, string $where, array $args): array
    {
        $q = Db::pdo()->prepare("SELECT * FROM `$table` WHERE $where");
        $q->execute($args);
        return $q->fetchAll();
    }
    public static function download(Actor $a, string $pid): never
    {
        $a->requireAdmin();
        Projects::get($a, $pid);
        $tmp = tempnam(sys_get_temp_dir(), 'taskman-backup-');
        $stage = sys_get_temp_dir().'/tm-backup-stage-'.bin2hex(random_bytes(12));
        mkdir($stage, 0700);
        $staged = [];
        $z = new \ZipArchive();
        $z->open($tmp, \ZipArchive::OVERWRITE);
        try {
            $manifest = Atomic::run($a->userId, function () use ($a, $pid, $z, $stage, &$staged) {
                $data = [];
                foreach (self::DIRECT as $table) {
                    $data[$table] = self::rows($table, $table === 'projects' ? 'id=?' : 'project_id=?', [$pid]);
                }
                $files = array_column($data['files'], 'id');
                if ($files) {
                    $q=Db::pdo()->prepare('SELECT * FROM numbered_documents WHERE user_id=? AND file_id IN ('.implode(',',array_fill(0,count($files),'?')).')');
                    $q->execute([$a->userId,...$files]);
                    $known=array_column($data['numbered_documents'],'id');
                    foreach ($q->fetchAll() as $number) if (!in_array($number['id'],$known,true)) $data['numbered_documents'][]=$number;
                }
                $proposalIds=array_column($data['proposals'],'id');
                foreach ($data['numbered_documents'] as &$number) {
                    // A single-project archive contains its local identity only, never an external hub link.
                    $number['project_id']=$pid;
                    if (!in_array($number['proposal_id'],$proposalIds,true)) $number['proposal_id']=null;
                    if (!in_array($number['file_id'],$files,true)) $number['file_id']=null;
                }
                unset($number);
                $mems = array_column($data['memories'], 'id');
                $runs = array_column($data['agent_runs'], 'id');
                foreach (self::CHILD as $table => $col) {
                    $ids = match($col) {
                        'file_id' => $files,'memory_id' => $mems,'run_id' => $runs,'job_id'=>array_column($data['ai_engine_jobs'],'id')
                    };
                    $data[$table] = $ids ? self::rows($table, "`$col` IN (".implode(',', array_fill(0, count($ids), '?')).')', $ids) : [];
                }
                // Lease secrets are live capabilities and never belong in a portable archive.
                foreach ($data['ai_engine_jobs'] as &$job) { $job['lease_token']=null; $job['lease_until']=null; $job['claimed_by']=null; }
                unset($job);
                $taskIds = array_column($data['tasks'], 'id');
                $data['attachments'] = $taskIds ? self::rows('attachments', 'user_id=? AND task_id IN ('.implode(',', array_fill(0, count($taskIds), '?')).')', [$a->userId,...$taskIds]) : [];
                $blobManifest = [];
                foreach ($data['file_versions'] as $v) {
                    $path = Blobs::path($a->userId, $v);
                    $name = 'blobs/file-'.$v['id'];
                    $copy = $stage.'/'.bin2hex(random_bytes(12));
                    if (!copy($path, $copy)) {
                        throw new HttpError(500, 'cannot stage backup bytes');
                    }$staged[] = $copy;
                    $hash = hash_file('sha256', $copy);
                    if (!hash_equals($v['sha256'], $hash) || filesize($copy) !== (int)$v['size']) {
                        throw new HttpError(409, 'file version checksum mismatch');
                    }
                    $z->addFile($copy, $name);
                    $blobManifest[$name] = ['sha256' => $hash,'bytes' => filesize($copy)];
                }
                foreach ($data['attachments'] as $att) {
                    if (empty($att['stored_path'])) {
                        continue;
                    }$path = rtrim((string)Config::get('storage_dir'), '/').'/'.$att['stored_path'];
                    if (!is_file($path)) {
                        throw new HttpError(409, 'an attachment is unavailable; backup was not completed');
                    }$name = 'blobs/attachment-'.$att['id'];
                    $copy = $stage.'/'.bin2hex(random_bytes(12));
                    if (!copy($path, $copy)) {
                        throw new HttpError(500, 'cannot stage attachment');
                    }$staged[] = $copy;
                    $z->addFile($copy, $name);
                    $blobManifest[$name] = ['sha256' => hash_file('sha256', $copy),'bytes' => filesize($copy)];
                }
                // project standards (every version), letter numbering: kept in settings under keys that carry the project id
                $q = Db::pdo()->prepare('SELECT k, v FROM settings WHERE user_id = ? AND (k = ? OR k LIKE ? OR k = ?)');
                $q->execute([$a->userId, 'standards:'.$pid, 'standard:'.$pid.':%', 'letterseq:'.$pid]);
                $data['project_settings'] = $q->fetchAll();
                foreach (['filemeta:'.$pid,'workflow_v2:'.$pid,'docrules:'.$pid,'client_codes:'.$pid] as $key) {
                    $q=Db::pdo()->prepare('SELECT k,v FROM settings WHERE user_id=? AND k=?');
                    $q->execute([$a->userId,$key]);array_push($data['project_settings'],...$q->fetchAll());
                }
                foreach ($files as $fid) {
                    $q=Db::pdo()->prepare('SELECT k,v FROM settings WHERE user_id=? AND (k LIKE ? OR (k LIKE ? AND JSON_UNQUOTE(JSON_EXTRACT(v,\'$.file_id\'))=?))');
                    $q->execute([$a->userId,'docqa:'.$fid.':%','docqah:%',$fid]);array_push($data['project_settings'],...$q->fetchAll());
                }
                foreach ($taskIds as $tid) { // execution contracts of the project's tasks, every version
                    $q = Db::pdo()->prepare('SELECT k, v FROM settings WHERE user_id = ? AND (k = ? OR k LIKE ?)');
                    $q->execute([$a->userId, 'contract:'.$tid, 'contract:'.$tid.':%']);
                    array_push($data['project_settings'], ...$q->fetchAll());
                    $q=Db::pdo()->prepare('SELECT k,v FROM settings WHERE user_id=? AND k=?');
                    $q->execute([$a->userId,'task_output:'.$tid]);
                    array_push($data['project_settings'],...$q->fetchAll());
                }
                $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $z->addFromString('project.json', $payload);
                return ['format' => 'TaskMAN-project','version' => 1,'source_owner' => $a->userId,'project_id' => $pid,'created_at' => Auth::now(),'project_sha256' => hash('sha256', $payload),'blobs' => $blobManifest,'notes' => 'Connection credentials and workspace login secrets are excluded. Restore uses existing workspace identities only. Client portal publication is not re-enabled automatically.'];
            });
            $z->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_UNICODE));
            if (!$z->close()) {
                throw new HttpError(500, 'backup archive could not be completed');
            }
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="TaskMAN-project-'.$pid.'.zip"');
            header('Content-Length: '.filesize($tmp));
            readfile($tmp);
        } finally {
            @unlink($tmp);
            foreach ($staged as $copy) {
                @unlink($copy);
            }@rmdir($stage);
        }
        exit;
    }
    public static function restore(Actor $a): array
    {
        $a->requireAdmin();
        $upload = $_FILES['file'] ?? null;
        if (!$upload || $upload['error'] !== UPLOAD_ERR_OK) {
            throw new HttpError(400, 'upload a project archive');
        }
        $z = new \ZipArchive();
        if ($z->open($upload['tmp_name']) !== true) {
            throw new HttpError(400, 'invalid archive');
        }
        $total = 0;
        for ($i = 0;$i < $z->numFiles;$i++) {
            $s = $z->statIndex($i);
            $total += $s['size'];
            if ($s['size'] > 512 * 1024 * 1024 || $total > 1024 * 1024 * 1024) {
                throw new HttpError(413, 'archive is too large');
            }
        }
        $manifest = json_decode($z->getFromName('manifest.json') ?: '', true);
        $payload = $z->getFromName('project.json');
        $data = json_decode($payload ?: '', true);
        if (($manifest['format'] ?? '') !== 'TaskMAN-project' || ($manifest['version'] ?? 0) !== 1 || !is_array($data) || !hash_equals($manifest['project_sha256'] ?? '', hash('sha256', $payload ?: ''))) {
            throw new HttpError(400, 'invalid project manifest');
        }
        $sourceProject = $manifest['project_id'] ?? null;
        if (!Sync::validId($sourceProject) || count($data['projects'] ?? []) !== 1 || ($data['projects'][0]['id'] ?? null) !== $sourceProject) {
            throw new HttpError(400, 'archive must contain exactly its declared project');
        }
        foreach (self::DIRECT as $table) {
            if (isset($data[$table]) && !is_array($data[$table])) throw new HttpError(400, 'invalid archive table');
            foreach ($data[$table] ?? [] as $row) {
                if (!is_array($row) || ($table !== 'projects' && ($row['project_id'] ?? null) !== $sourceProject)) {
                    throw new HttpError(400, 'archive row belongs to another project');
                }
            }
        }
        $parents = ['file_id' => array_column($data['files'] ?? [], 'id'), 'memory_id' => array_column($data['memories'] ?? [], 'id'),
            'run_id' => array_column($data['agent_runs'] ?? [], 'id'), 'job_id' => array_column($data['ai_engine_jobs'] ?? [], 'id')];
        foreach (self::CHILD as $table => $col) {
            foreach ($data[$table] ?? [] as $row) {
                if (!is_array($row) || !in_array($row[$col] ?? null, $parents[$col], true)) throw new HttpError(400, 'archive child has no included parent');
            }
        }
        foreach ($data['attachments'] ?? [] as $row) {
            if (!is_array($row) || !in_array($row['task_id'] ?? null, array_column($data['tasks'] ?? [], 'id'), true)) throw new HttpError(400, 'archive attachment has no included task');
        }
        foreach ($manifest['blobs'] ?? [] as $name => $meta) {
            $b = $z->getFromName($name);
            if ($b === false || strlen($b) !== $meta['bytes'] || !hash_equals($meta['sha256'], hash('sha256', $b))) {
                throw new HttpError(400, 'archive content checksum mismatch');
            }
        }
        $newFiles = [];
        try {
            return Atomic::run($a->userId, function () use ($a, $z, $manifest, $data, &$newFiles) {
                $map = [];
                foreach ($data as $rows) {
                    foreach ($rows as $row) {
                        if (Sync::validId($row['id'] ?? null)) {
                            $map[$row['id']] = Sync::uuid();
                        }
                    }
                }
                $oldPid = $manifest['project_id'];
                $pid = $map[$oldPid] ?? null;
                if (!$pid) {
                    throw new HttpError(400, 'missing project');
                }
                $proposalNumbers=[];
                foreach ($data['proposals'] ?? [] as $proposal) $proposalNumbers[$proposal['id']]=mb_substr($proposal['number'],0,53).'-R-'.substr($map[$proposal['id']],0,8);
                $numberMap=[];
                foreach ($data['numbered_documents'] ?? [] as $number) {
                    $numberMap[NumberedDocuments::normalize($number['number'])]=$proposalNumbers[$number['proposal_id']] ?? mb_substr($number['number'],0,117).'-R-'.substr($map[$number['id']],0,8);
                }
                // Legacy file numbers also get independent identities even if they predate the reservation registry.
                foreach ($data['files'] ?? [] as $file) if (NumberedDocuments::managed((string)($file['doc_code'] ?? ''))) {
                    $code=NumberedDocuments::normalize($file['doc_code']);
                    $numberMap[$code] ??= mb_substr($file['doc_code'],0,117).'-R-'.substr($map[$file['id']],0,8);
                }
                $sameOwner = (int)$manifest['source_owner'] === $a->userId;
                foreach ([...self::DIRECT,...array_keys(self::CHILD),'attachments'] as $table) {
                    $columns = array_column(Db::pdo()->query("SHOW COLUMNS FROM `$table`")->fetchAll(), 'Field');
                    foreach ($data[$table] ?? [] as $original) {
                        $row = array_intersect_key($original, array_flip($columns));
                        if (isset($row['id']) && !Sync::validId((string)$row['id'])) {
                            unset($row['id']);
                        }
                        foreach ($row as $k => $v) {
                            if (is_string($v)) {
                                $row[$k] = strtr($v, $map);
                            }
                        }
                        if (array_key_exists('user_id', $row)) {
                            $row['user_id'] = $a->userId;
                        }
                        if ($table === 'projects') {
                            $row['name'] .= ' (بازیابی)';
                            $row['portal_enabled'] = 0;
                            unset($row['portal_enabled']);
                        }
                        if ($table === 'project_members') {
                            if (!$sameOwner) {
                                continue;
                            }$check = Db::pdo()->prepare('SELECT 1 FROM users WHERE id=? AND owner_id=?');
                            $check->execute([$row['member_id'],$a->userId]);
                            if (!$check->fetchColumn()) {
                                continue;
                            }
                        }
                        if ($table === 'agent_jobs') {
                            $row['enabled'] = 0;
                            $row['claimed_by'] = null;
                            $row['claimed_until'] = null;
                            $row['connection_id'] = null;
                            $row['requested_by'] = $a->personId();
                        }
                        if ($table === 'tasks') {
                            $row['ai_permit']=null; $row['ai_permit_agent']=null; $row['ai_permit_src']='user';
                            $row['claimed_until']=null; $row['assignee_name']=null; $row['assignee_type']=null;
                        }
                        if ($table === 'ai_engine_jobs') {
                            $row['status']='cancelled';
                            foreach (['connection_id','lease_until','lease_token','claimed_by','active_attempt_id'] as $key) $row[$key]=null;
                            $row['requested_by']=$a->personId();
                        }
                        if ($table === 'ai_engine_attempts') {
                            $row['connection_id']=null;
                            if ($row['status']==='running') $row['status']='expired';
                        }
                        if ($table === 'knowledge_edges') {
                            $row['identity_hash']=hash('sha256',json_encode([$row['relation_type'],json_decode($row['source_ref'],true),json_decode($row['target_ref'],true)]));
                        }
                        if ($table === 'numbered_documents') {
                            $row['number']=$numberMap[NumberedDocuments::normalize($original['number'])];
                            $row['proposal_id']=isset($map[$original['proposal_id'] ?? '']) ? $map[$original['proposal_id']] : null;
                            $row['file_id']=isset($map[$original['file_id'] ?? '']) ? $map[$original['file_id']] : null;
                        }
                        if ($table === 'proposals') {
                            $row['number']=$proposalNumbers[$original['id']];
                            // The associated project is not part of this single-project archive.
                            $row['converted_project_id']=null;
                        }
                        if ($table === 'contracts') {
                            $row['number']=mb_substr($original['number'],0,53).'-R-'.substr($row['id'],0,8);
                            if ($row['proposal_id'] === $original['proposal_id']) $row['proposal_id']=null; // proposal of another project
                            if (!$sameOwner) $row['company_id']=null;
                        }
                        if ($table === 'invoices' || $table === 'receipts') {
                            // numbers are unique in the workspace, and the original papers may still be there
                            if ($original['number'] !== null) $row['number']=mb_substr($original['number'],0,53).'-R-'.substr($row['id'],0,8);
                            if (!$sameOwner) $row['company_id']=null;
                        }
                        if ($table === 'proposal_versions') {
                            $snapshot=json_decode($row['snapshot'],true);
                            if (is_array($snapshot)) {
                                $snapshot['restored_original_number']=$snapshot['number'] ?? null;
                                $snapshot['number']=mb_substr((string)($snapshot['number'] ?? ''),0,53).'-R-'.substr((string)$snapshot['id'],0,8);
                                $snapshot['converted_project_id']=null;
                                $snapshot['user_id']=$a->userId;
                                $row['snapshot']=json_encode($snapshot,JSON_UNESCAPED_UNICODE);
                            }
                        }
                        if ($table === 'agent_runs') {
                            $ag = Db::pdo()->prepare('SELECT id FROM agents WHERE id=? AND user_id=?');
                            $ag->execute([$row['agent_id'],$a->userId]);
                            if (!$sameOwner || !$ag->fetchColumn()) {
                                continue;
                            }$row['status'] = $row['status'] === 'running' ? 'interrupted' : $row['status'];
                            $row['member_id'] = null;
                        }
                        if ($table === 'files') {
                            if (isset($numberMap[NumberedDocuments::normalize((string)($original['doc_code'] ?? ''))])) $row['doc_code']=$numberMap[NumberedDocuments::normalize($original['doc_code'])];
                            $row['locked_by'] = null;
                            $row['locked_until'] = null;
                        }
                        if ($table === 'file_versions') {
                            $blob = 'blobs/file-'.$original['id'];
                            $bytes = $z->getFromName($blob);
                            if ($bytes === false) {
                                throw new HttpError(400, 'missing version bytes');
                            }
                            if (strlen($bytes) !== (int)$row['size'] || !hash_equals((string)$row['sha256'], hash('sha256',$bytes))) throw new HttpError(400,'file version checksum mismatch');
                            $row['stored_path'] = Sync::uuid().'.bin';
                            $dest = Blobs::dir($a->userId).'/'.$row['stored_path'];
                            if (file_put_contents($dest, $bytes) !== strlen($bytes)) {
                                throw new HttpError(500, 'cannot restore file bytes');
                            }
                            $newFiles[] = $dest;
                            foreach (['store_id','store_key','move_to'] as $k) {
                                if (array_key_exists($k, $row)) {
                                    $row[$k] = null;
                                }
                            }if (array_key_exists('cached', $row)) {
                                $row['cached'] = 1;
                            }
                        }
                        if ($table === 'attachments' && !empty($original['stored_path'])) {
                            $bytes = $z->getFromName('blobs/attachment-'.$original['id']);
                            if ($bytes === false) throw new HttpError(400,'missing attachment bytes');
                            $row['stored_path'] = 'restore-'.Sync::uuid().'.bin';
                            $dest = rtrim((string)Config::get('storage_dir'), '/').'/'.$row['stored_path'];
                            if (file_put_contents($dest, $bytes) !== strlen($bytes)) {
                                throw new HttpError(500, 'cannot restore attachment bytes');
                            }
                            $newFiles[] = $dest;
                        }
                        if (isset($row['rev'])) {
                            $row['rev'] = Db::nextRev();
                        }
                        $names = array_keys($row);
                        $sql = "INSERT INTO `$table` (`".implode('`,`', $names).'`) VALUES ('.implode(',', array_fill(0, count($names), '?')).')';
                        Db::pdo()->prepare($sql)->execute(array_values($row));
                    }
                }
                foreach ($data['files'] ?? [] as $file) if (NumberedDocuments::managed((string)($file['doc_code'] ?? ''))) {
                    $code=$numberMap[NumberedDocuments::normalize($file['doc_code'])];
                    $q=Db::pdo()->prepare('SELECT id FROM numbered_documents WHERE user_id=? AND number=?');$q->execute([$a->userId,$code]);
                    if (!$q->fetchColumn()) Db::pdo()->prepare('INSERT INTO numbered_documents(id,user_id,project_id,number,file_id,created_at,updated_at) VALUES(?,?,?,?,?,?,?)')
                        ->execute([Sync::uuid(),$a->userId,$pid,$code,$map[$file['id']],Auth::now(),Auth::now()]);
                }
                foreach ($data['project_settings'] ?? [] as $row) {
                    $k = (string)($row['k'] ?? '');
                    // only this project's own standard keys; anything else in a (possibly edited) archive is ignored
                    $own = preg_match('/^(standards:|letterseq:|standard:|docrules:|client_codes:)'.preg_quote($oldPid, '/').'(:\d{1,9})?$/D', $k)
                        || in_array($k,['filemeta:'.$oldPid,'workflow_v2:'.$oldPid],true)
                        || (preg_match('/^docqa:([0-9a-f-]{36}):\d+$/D',$k,$qm) && in_array($qm[1],array_column($data['files']??[],'id'),true))
                        || (str_starts_with($k,'docqah:') && in_array(json_decode((string)($row['v']??''),true)['file_id']??'',array_column($data['files']??[],'id'),true))
                        || (preg_match('/^task_output:([0-9a-f-]{36})$/D', $k, $tm) && in_array($tm[1], array_column($data['tasks'] ?? [], 'id'), true))
                        || (preg_match('/^contract:([0-9a-f-]{36})(:\d{1,9})?$/D', $k, $cm) && in_array($cm[1], array_column($data['tasks'] ?? [], 'id'), true));
                    if (!$own || json_decode((string)($row['v'] ?? ''), true) === null) {
                        continue;
                    }
                    $value=strtr((string)$row['v'],$map);
                    if ($k === 'workflow_v2:'.$oldPid) $value=json_encode(['default_ai_permission'=>'none','restored_requires_review'=>true]);
                    if (str_starts_with($k,'task_output:')) {
                        $audit=json_decode($value,true);$audit['restored_requires_review']=true;
                        $value=json_encode($audit,JSON_UNESCAPED_UNICODE);
                    }
                    if (str_starts_with($k,'docqa:') || str_starts_with($k,'docqah:')) {
                        $qa=json_decode($value,true);$qa['passed']=false;$qa['restored_requires_review']=true;
                        $value=json_encode($qa,JSON_UNESCAPED_UNICODE);
                    }
                    Db::pdo()->prepare('REPLACE INTO settings (user_id, k, v) VALUES (?, ?, ?)')->execute([$a->userId, strtr($k, $map), $value]);
                }
                History::log($a, $pid, null, 'project_restored', 'Archive restored into a new project; original project was not changed.');
                return ['project_id' => $pid,'ok' => true];
            });
        } catch (\Throwable $e) {
            foreach ($newFiles as $file) {
                @unlink($file);
            }throw $e;
        } finally {
            $z->close();
        }
    }
}
