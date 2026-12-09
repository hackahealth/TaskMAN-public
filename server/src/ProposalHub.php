<?php
declare(strict_types=1);
namespace TaskMan;

/** Pre-project offers retain their identity and source project after conversion. */
final class ProposalHub
{
    public const STATUSES = ['draft','issued','sent','negotiating','won','rejected','expired'];
    public static function tables(): array
    {
        return ["CREATE TABLE IF NOT EXISTS proposals (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL,
            number VARCHAR(64) NOT NULL, kind VARCHAR(2) NOT NULL, title VARCHAR(255) NOT NULL,
            client_name VARCHAR(255) NULL, description MEDIUMTEXT NULL, amount DECIMAL(24,4) NULL,
            currency VARCHAR(12) NULL, valid_until BIGINT NULL, status VARCHAR(16) NOT NULL DEFAULT 'draft',
            version INT NOT NULL DEFAULT 1, converted_project_id CHAR(36) NULL,
            created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL,
            UNIQUE KEY proposal_number(user_id,number), INDEX(project_id,updated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS proposal_versions (
            id CHAR(36) PRIMARY KEY, user_id INT NOT NULL, project_id CHAR(36) NOT NULL,
            proposal_id CHAR(36) NOT NULL, version INT NOT NULL, snapshot MEDIUMTEXT NOT NULL,
            created_at BIGINT NOT NULL, UNIQUE KEY proposal_version(proposal_id,version)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"];
    }
    private static function access(Actor $a, string $pid, bool $write = false): void
    {
        $a->require($write ? 'write' : 'read');
        Policy::module($a, 'documents');
        Projects::get($a, $pid);
        if ($write) $a->requireLevel($pid, 'editor');
    }
    private static function get(Actor $a, string $id, bool $write = false): array
    {
        $q = Db::pdo()->prepare('SELECT * FROM proposals WHERE id=? AND user_id=?');
        $q->execute([$id,$a->userId]);
        $r = $q->fetch();
        if (!$r) throw new HttpError(404, 'proposal not found');
        self::access($a, $r['project_id'], $write);
        return $r;
    }
    private static function snapshot(Actor $a, string $id): array
    {
        $r = self::get($a, $id);
        Db::pdo()->prepare('INSERT INTO proposal_versions (id,user_id,project_id,proposal_id,version,snapshot,created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([Sync::uuid(),$a->userId,$r['project_id'],$id,$r['version'],json_encode($r, JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),Auth::now()]);
        History::log($a,$r['project_id'],null,'proposal_updated',$r['number'].' v'.$r['version'].' '.$r['status']);
        return ['proposal' => Util::withTime($r)];
    }
    private static function version(array $in, array $r): void
    {
        if (!isset($in['base_version']) || (int)$in['base_version'] !== (int)$r['version']) throw new HttpError(409,'proposal changed; reload before saving');
    }
    public static function save(Actor $a, array $in): array
    {
        return Atomic::run($a->userId, function () use ($a,$in) {
            $id = Util::id($in,'id',false);
            $proposalId = Util::id($in,'proposal_id',false);
            if ($id && $proposalId && $id !== $proposalId) throw new HttpError(422,'id and proposal_id must identify the same proposal');
            $id = $id ?? $proposalId;
            $old = $id ? self::get($a,$id,true) : null;
            $pid = $old ? $old['project_id'] : Util::id($in,'project_id');
            if ($old && isset($in['project_id']) && Util::id($in,'project_id') !== $pid) throw new HttpError(422,'a proposal retains its original hub project');
            self::access($a,$pid,true);
            if ($old) {
                self::version($in,$old);
                if ($old['status'] !== 'draft') throw new HttpError(409,'only draft proposals can be edited');
            }
            $kind = $old['kind'] ?? ($in['kind'] ?? 'PF');
            if (!in_array($kind,['PF','PR'],true)) throw new HttpError(422,'kind must be PF or PR');
            $amount = array_key_exists('amount',$in) ? $in['amount'] : ($old['amount'] ?? null);
            if ($amount !== null && (!is_scalar($amount) || !preg_match('/^\d{1,20}(\.\d{1,4})?$/D',(string)$amount))) throw new HttpError(422,'amount must be a nonnegative decimal with at most four decimal places');
            $fields = [
                'title'=>Util::str($in + ($old ?? []),'title',255,true),
                'client_name'=>Util::str($in + ($old ?? []),'client_name',255),
                'description'=>Util::str($in + ($old ?? []),'description',20000),
                'amount'=>$amount,'currency'=>Util::str($in + ($old ?? []),'currency',12),
                'valid_until'=>array_key_exists('valid_until',$in) ? Util::time($in['valid_until']) : ($old['valid_until'] ?? null),
                'updated_at'=>Auth::now(),
            ];
            if ($old) {
                $fields['version'] = (int)$old['version']+1;
                $sql = implode(',',array_map(fn($k)=>"`$k`=?",array_keys($fields)));
                Db::pdo()->prepare("UPDATE proposals SET $sql WHERE id=? AND user_id=?")->execute([...array_values($fields),$id,$a->userId]);
            } else {
                $id = Sync::uuid();
                $number=self::allocate($a,$kind);
                NumberedDocuments::proposal($a,$pid,$id,$number);
                $fields += ['id'=>$id,'user_id'=>$a->userId,'project_id'=>$pid,'number'=>$number,'kind'=>$kind,'created_at'=>Auth::now()];
                $cols=implode(',',array_map(fn($k)=>"`$k`",array_keys($fields)));
                Db::pdo()->prepare('INSERT INTO proposals ('.$cols.') VALUES ('.implode(',',array_fill(0,count($fields),'?')).')')->execute(array_values($fields));
            }
            return self::snapshot($a,$id);
        });
    }
    public const FORMATS = ['gregorian','jalali_yymm'];
    public const DEFAULT_PREFIX = 'TAPIK';

    /**
     * Workspace proposal numbering: settings proposal_number_format (gregorian | jalali_yymm) and proposal_prefix.
     * Without an explicit choice, a workspace that already has proposals keeps the Gregorian scheme and a new one uses
     * Jalali year+month; the first allocation persists that choice so later reads never flip.
     */
    public static function numbering(int $uid): array
    {
        $format=Settings::get($uid,'proposal_number_format');
        $explicit=in_array($format,self::FORMATS,true);
        if (!$explicit) {
            $q=Db::pdo()->prepare('SELECT 1 FROM proposals WHERE user_id=? LIMIT 1'); $q->execute([$uid]);
            $format=$q->fetchColumn() ? 'gregorian' : 'jalali_yymm';
        }
        $prefix=Settings::get($uid,'proposal_prefix');
        $prefix=is_string($prefix) && self::validPrefix($prefix) ? $prefix : self::DEFAULT_PREFIX;
        return ['format'=>$format,'prefix'=>$prefix,'explicit'=>$explicit];
    }
    public static function validPrefix(string $p): bool
    {
        return (bool)preg_match('/^[A-Z][A-Z0-9]{1,11}$/D',$p);
    }
    /** True when a code uses this workspace's own proposal prefix (TAPIK is always recognised by NumberedDocuments). */
    public static function ownPrefix(int $uid, string $code): bool
    {
        $prefix=self::numbering($uid)['prefix'];
        return (bool)preg_match('/^'.preg_quote($prefix,'/').'-(PF|PR)-.+$/D',$code);
    }
    /** Period of a number at time $ms: [sequence settings key, number stem without sequence]. */
    public static function period(string $format, string $prefix, string $kind, int $ms): array
    {
        if ($format==='jalali_yymm') {
            [$jy,$jm]=Jalali::ofMs($ms);
            $yymm=str_pad((string)($jy%100),2,'0',STR_PAD_LEFT).str_pad((string)$jm,2,'0',STR_PAD_LEFT);
            return ['proposal_sequence:'.$prefix.':'.$kind.':j'.$jy.'-'.str_pad((string)$jm,2,'0',STR_PAD_LEFT),$prefix.'-'.$kind.'-'.$yymm];
        }
        $y=date('Y',intdiv($ms,1000));
        // 2.0 key kept for the default prefix so upgraded workspaces continue their yearly sequence
        return ['proposal_sequence:'.($prefix===self::DEFAULT_PREFIX ? '' : $prefix.':').$kind.':'.$y,$prefix.'-'.$kind.'-'.$y];
    }
    /** Full number: Gregorian keeps 5 digits; Jalali uses 2 digits per month and grows to 3+ after 99. */
    public static function format(string $format, string $stem, int $seq): string
    {
        return $stem.'-'.str_pad((string)$seq,$format==='jalali_yymm' ? 2 : 5,'0',STR_PAD_LEFT);
    }
    /** Next free number; call inside the owner transaction (Atomic::run) so sequence and reservation commit together. */
    public static function allocate(Actor $a, string $kind, ?int $now=null): string
    {
        $n=self::numbering($a->userId);
        if (!$n['explicit']) Settings::set($a->userId,'proposal_number_format',$n['format']);
        [$key,$stem]=self::period($n['format'],$n['prefix'],$kind,$now ?? Auth::now());
        $seq=(int)(Settings::get($a->userId,$key) ?? 0);
        do {
            $seq++;
            $number=self::format($n['format'],$stem,$seq);
        } while (!NumberedDocuments::available($a,$number));
        Settings::set($a->userId,$key,$seq);
        return $number;
    }
    public static function numberingInfo(Actor $a, array $in=[]): array
    {
        $a->require('read'); Policy::module($a,'documents');
        $n=self::numbering($a->userId);
        $now=Auth::now(); $next=[];
        foreach (['PF','PR'] as $kind) {
            [$key,$stem]=self::period($n['format'],$n['prefix'],$kind,$now);
            $next[$kind]=self::format($n['format'],$stem,(int)(Settings::get($a->userId,$key) ?? 0)+1);
        }
        return $n+['formats'=>self::FORMATS,'next_candidates'=>$next,
            'note'=>'Candidates only: numbers already used by a file or proposal are skipped at creation time.'];
    }
    public static function saveNumbering(Actor $a, array $in): array
    {
        $a->require('write'); $a->requireAdmin(); Policy::module($a,'documents');
        return Atomic::run($a->userId,function() use($a,$in) {
            $changed=[];
            if (array_key_exists('format',$in)) {
                if (!in_array($in['format'],self::FORMATS,true)) throw new HttpError(422,'format must be gregorian or jalali_yymm');
                Settings::set($a->userId,'proposal_number_format',$in['format']); $changed[]='format';
            }
            if (array_key_exists('prefix',$in)) {
                $prefix=strtoupper(trim((string)$in['prefix']));
                if (!self::validPrefix($prefix)) throw new HttpError(422,'prefix must be 2-12 Latin letters/digits starting with a letter');
                Settings::set($a->userId,'proposal_prefix',$prefix); $changed[]='prefix';
            }
            if ($changed) History::log($a,null,null,'settings','شماره‌گذاری پیشنهادها: '.implode(', ',$changed));
            return ['ok'=>true,'changed'=>$changed]+self::numberingInfo($a);
        });
    }
    public static function listing(Actor $a, array $in): array
    {
        $a->require('read'); Policy::module($a,'documents');
        $pid=Util::id($in,'project_id',false);
        if ($pid) self::access($a,$pid);
        $limit=max(1,min(100,(int)($in['limit'] ?? 30))); $offset=max(0,(int)($in['offset'] ?? 0));
        $sql='SELECT r.* FROM proposals r JOIN projects p ON p.id=r.project_id AND p.deleted=0 WHERE r.user_id=?';
        $args=[$a->userId];
        if ($pid) { $sql.=' AND r.project_id=?'; $args[]=$pid; }
        elseif ($a->projectIds !== null) {
            if (!$a->projectIds) return ['proposals'=>[],'has_more'=>false,'next_offset'=>null];
            $sql.=' AND r.project_id IN ('.implode(',',array_fill(0,count($a->projectIds),'?')).')';
            array_push($args,...$a->projectIds);
        }
        $q=Db::pdo()->prepare($sql." ORDER BY r.updated_at DESC,r.id LIMIT ".($limit+1)." OFFSET $offset"); $q->execute($args);$rows=$q->fetchAll();
        $more=count($rows)>$limit;
        return ['proposals'=>array_map([Util::class,'withTime'],array_slice($rows,0,$limit)),'has_more'=>$more,'next_offset'=>$more ? $offset+$limit : null];
    }
    public static function history(Actor $a,array $in): array
    {
        $r=self::get($a,Util::id($in,'proposal_id'));
        $limit=max(1,min(100,(int)($in['limit'] ?? 30)));$offset=max(0,(int)($in['offset'] ?? 0));
        $q=Db::pdo()->prepare('SELECT version,snapshot,created_at FROM proposal_versions WHERE proposal_id=? AND user_id=? ORDER BY version DESC LIMIT '.($limit+1).' OFFSET '.$offset);
        $q->execute([$r['id'],$a->userId]);$rows=$q->fetchAll();$more=count($rows)>$limit;
        foreach ($rows as &$row) $row['snapshot']=json_decode($row['snapshot'],true);
        return ['versions'=>array_slice($rows,0,$limit),'has_more'=>$more,'next_offset'=>$more ? $offset+$limit : null];
    }
    public static function transition(Actor $a,array $in): array
    {
        return Atomic::run($a->userId,function() use($a,$in) {
            $r=self::get($a,Util::id($in,'proposal_id'),true);self::version($in,$r);
            $to=$in['status'] ?? '';
            $allowed=['draft'=>['issued'],'issued'=>['sent','rejected','expired'],'sent'=>['negotiating','won','rejected','expired'],'negotiating'=>['won','rejected','expired']];
            if (!in_array($to,$allowed[$r['status']] ?? [],true)) throw new HttpError(409,'invalid proposal status transition');
            if ($a->isAgent() && in_array($to,['issued','sent','won'],true)) throw new HttpError(403,'issuing, marking sent or accepting an offer requires a human');
            Db::pdo()->prepare('UPDATE proposals SET status=?,version=version+1,updated_at=? WHERE id=?')->execute([$to,Auth::now(),$r['id']]);
            return self::snapshot($a,$r['id']);
        });
    }
    public static function convert(Actor $a,array $in): array
    {
        return Atomic::run($a->userId,function() use($a,$in) {
            $r=self::get($a,Util::id($in,'proposal_id'),true);
            if ($a->isAgent()) throw new HttpError(403,'conversion requires a human');
            if ($r['converted_project_id']) { Projects::get($a,$r['converted_project_id']);return ['project_id'=>$r['converted_project_id'],'already_converted'=>true]; }
            self::version($in,$r);
            if ($r['status']!=='won') throw new HttpError(409,'only a won proposal can become a project');
            $p=Projects::create($a,['name'=>Util::str($in,'project_name',255) ?: $r['title'],'client_name'=>$r['client_name'],'description'=>'پیشنهاد مرجع: '.$r['number'].' — '.$r['description']]);
            Db::pdo()->prepare('UPDATE proposals SET converted_project_id=?,version=version+1,updated_at=? WHERE id=?')->execute([$p['project_id'],Auth::now(),$r['id']]);
            self::snapshot($a,$r['id']);
            return $p+['proposal_id'=>$r['id']];
        });
    }
    public static function tools(): array
    {
        $s=fn($type,$desc,$extra=[])=>['type'=>$type,'description'=>$desc]+$extra;
        $p=['project_id'=>$s('string','Source proposal-hub project UUID'),'proposal_id'=>$s('string','Proposal UUID'),'base_version'=>$s('integer','Version read before editing')];
        $page=['limit'=>$s('integer','Page size, max 100'),'offset'=>$s('integer','Page offset')];
        $def=fn($description,$properties,$required,$read,$method)=>['description'=>$description,'input'=>['type'=>'object','properties'=>(object)$properties,'required'=>$required,'additionalProperties'=>false],'read'=>$read,'run'=>fn(Actor $a,array $i)=>self::$method($a,$i)];
        return [
            'list_proposals'=>$def('List accessible pre-project proposals with stable numbers.',['project_id'=>$p['project_id']]+$page,[],true,'listing'),
            'save_proposal'=>$def('Create a proposal or edit a draft using its base version. Numbers are assigned by the server and are unique workspace-wide; the format comes from proposal_numbering (default for new workspaces: PREFIX-PF-<Jalali yymm>-NN, e.g. TAPIK-PF-0509-01; workspaces that already had proposals keep PREFIX-PF-<Gregorian year>-00001).',$p+['id'=>$s('string','Existing proposal UUID; alias of proposal_id'),'title'=>$s('string','Proposal title'),'kind'=>$s('string','PF or PR',['enum'=>['PF','PR']]),'amount'=>$s(['string','null'],'Exact decimal amount; null clears a draft amount'),'currency'=>$s('string','Currency'),'valid_until'=>$s(['string','integer','null'],'Expiry date or milliseconds'),'client_name'=>$s('string','Client name'),'description'=>$s('string','Scope and terms')],[],false,'save'),
            'proposal_numbering'=>$def('Read the workspace proposal numbering format (gregorian or jalali_yymm), prefix and next candidate numbers.',[],[],true,'numberingInfo'),
            'save_proposal_numbering'=>$def('Owner/admin: choose the proposal number format for new proposals (gregorian = PREFIX-PF-2026-00001, jalali_yymm = PREFIX-PF-0509-01 with a per-month sequence) and the prefix (default TAPIK). Existing numbers never change.',['format'=>$s('string','Number format',['enum'=>self::FORMATS]),'prefix'=>$s('string','2-12 Latin letters/digits, e.g. TAPIK')],[],false,'saveNumbering'),
            'proposal_history'=>$def('Read immutable proposal versions.',['proposal_id'=>$p['proposal_id']]+$page,['proposal_id'],true,'history'),
            'transition_proposal'=>$def('Change proposal status; issuing/sent/won require a human.',$p+['status'=>$s('string','Target status',['enum'=>self::STATUSES])],['proposal_id','base_version','status'],false,'transition'),
            'convert_proposal'=>$def('Create one project from a won proposal, retaining source history. Human only; retries return the same project.',$p+['project_name'=>$s('string','New project name')],['proposal_id','base_version'],false,'convert'),
        ];
    }
}
