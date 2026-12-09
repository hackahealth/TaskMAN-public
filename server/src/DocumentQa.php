<?php

declare(strict_types=1);
namespace TaskMan;

/** Evidence-based quality attestation for an exact file version and immutable project standard. */
final class DocumentQa
{
    public const CHECKS = ['sources','identity','fonts','bidi','layout','visual'];
    public static function get(Actor $a, array $in): array
    {
        $a->require('read');
        Policy::module($a, 'documents');
        $f = FileStore::resolve($a,$in);
        $v = FileStore::versionRow($f,isset($in['version'])?(int)$in['version']:null);
        $std = ProjectStandards::get($a,['project_id'=>$f['project_id']]);
        $qa = Settings::get($a->userId,'docqa:'.$f['id'].':'.$v['version_no']);
        return ['file_id'=>$f['id'],'version'=>(int)$v['version_no'],'sha256'=>$v['sha256'],'standard_version'=>(int)$std['version'],
            'required'=>!empty($std['data']['qa']['required']), 'record'=>$qa,
            'passed'=>is_array($qa) && $qa['sha256']===$v['sha256'] && $qa['standard_version']===(int)$std['version'] && $qa['passed']];
    }
    public static function record(Actor $a, array $in): array
    {
        $a->require('write');
        Policy::module($a,'documents');
        $f = FileStore::resolve($a,$in);
        $a->requireLevel($f['project_id'],'editor');
        $v = FileStore::versionRow($f,isset($in['version'])?(int)$in['version']:null);
        if (($in['sha256']??'')!==$v['sha256']) throw new HttpError(409,'file hash changed; review exact bytes first');
        $std = ProjectStandards::get($a,['project_id'=>$f['project_id']]);
        if ((int)($in['standard_version']??-1)!==(int)$std['version']) throw new HttpError(409,'project standard changed');
        $checks = $in['checks']??[];
        if (!is_array($checks) || array_diff(array_keys($checks),self::CHECKS)) throw new HttpError(422,'unknown QA check');
        foreach ($checks as $name=>$check) {
            if (!is_array($check) || !in_array($check['status']??'', ['pass','fail','not_checked'],true)) throw new HttpError(422,'each check needs status');
            if (($check['status']??'')!=='not_checked' && trim((string)($check['evidence']??''))==='') throw new HttpError(422,'checked items require evidence');
            if (strlen(json_encode($check))>4000) throw new HttpError(422,'QA evidence too large');
        }
        // A model may submit checks for review but cannot certify visual evidence itself.
        $allPass = count($checks)===count(self::CHECKS) && !array_filter($checks,fn($c)=>$c['status']!=='pass');
        $passed = $allPass && !$a->isAgent();
        $render = null;
        if (($checks['visual']['status']??'')==='pass') {
            $ref = $in['render_file_id']??null;
            if (!$ref) throw new HttpError(422,'visual pass requires render_file_id');
            $render = FileStore::resolve($a,['file_id'=>$ref]);
            if ($render['project_id']!==$f['project_id']) throw new HttpError(403,'render belongs to another project');
            if ($render['id']===$f['id']) throw new HttpError(422,'render must be a separate preview artifact');
            if (!in_array(strtolower(pathinfo($render['path'], PATHINFO_EXTENSION)), ['png','jpg','jpeg','webp','svg','pdf'], true)) throw new HttpError(422,'render must be an image or PDF artifact');
            $rv=FileStore::versionRow($render,isset($in['render_version'])?(int)$in['render_version']:null);
            $render=['file_id'=>$render['id'],'version'=>(int)$rv['version_no'],'sha256'=>$rv['sha256']];
        }
        return Atomic::run($a->userId,function()use($a,$f,$v,$std,$checks,$passed,$render){
            $out=['file_id'=>$f['id'],'version'=>(int)$v['version_no'],'sha256'=>$v['sha256'],'standard_version'=>(int)$std['version'],
                'checks'=>$checks,'render'=>$render,'passed'=>$passed,'reviewer'=>$a->name,'reviewer_type'=>$a->type(),'at'=>Auth::now()];
            $key='docqa:'.$f['id'].':'.$v['version_no'];
            $old=Settings::get($a->userId,$key);
            if($old) Settings::set($a->userId,'docqah:'.Sync::uuid(),$old);
            Settings::set($a->userId,$key,$out);
            History::log($a,$f['project_id'],null,'document_qa_recorded',$f['path'].' v'.$v['version_no'].' '.($passed?'passed':'needs review'));
            return $out;
        });
    }
    public static function requirePassed(Actor $a,string $fileId,int $version): void
    {
        $f=FileStore::resolve($a,['file_id'=>$fileId]);
        $std=ProjectStandards::get($a,['project_id'=>$f['project_id']]);
        if(empty($std['data']['qa']['required'])) return;
        $qa=self::get($a,['file_id'=>$fileId,'version'=>$version]);
        if($qa['required'] && !$qa['passed']) throw new HttpError(409,'document QA is required for this exact file version and project standard');
    }
}
