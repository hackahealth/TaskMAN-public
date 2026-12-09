<?php

declare(strict_types=1);
namespace TaskMan;

final class DocumentV2Tools
{
    public static function tools(): array
    {
        $obj=static fn(array $p,array $r=[])=>['type'=>'object','properties'=>(object)$p,'required'=>$r,'additionalProperties'=>false];
        $str=static fn(string $d)=>['type'=>'string','description'=>$d];
        $fid=$str('Project file UUID.');
        $version=['type'=>'integer','minimum'=>1];
        $check=$obj(['status'=>['type'=>'string','enum'=>['pass','fail','not_checked']],'evidence'=>$str('Specific observations and source references, not a claim of automated visual proof.')],['status']);
        $checks=[];foreach(DocumentQa::CHECKS as $name)$checks[$name]=$check;
        return [
            'set_file_presentation'=>['description'=>'Pin a project file or explicitly mark official / working_draft. Never infers role from extension.',
                'input'=>$obj(['file_id'=>$fid,'pinned'=>['type'=>'boolean'],'workspace_role'=>['type'=>'string','enum'=>['official','working_draft']]],['file_id']),
                'read'=>false,'run'=>fn(Actor $a,array $i)=>FileMetadata::save($a,$i)],
            'find_duplicate_files'=>['description'=>'Read-only project SHA-256 duplicate report. Equal bytes do not merge document identities.',
                'input'=>$obj(['project_id'=>$str('Project UUID.'),'limit'=>['type'=>'integer'],'offset'=>['type'=>'integer']],['project_id']),
                'read'=>true,'run'=>fn(Actor $a,array $i)=>FileMetadata::duplicates($a,$i)],
            'get_document_qa'=>['description'=>'Quality attestation of an exact version/hash and current immutable standard. A changed standard invalidates the prior pass.',
                'input'=>$obj(['file_id'=>$fid,'version'=>$version],['file_id']),
                'read'=>true,'run'=>fn(Actor $a,array $i)=>DocumentQa::get($a,$i)],
            'record_document_qa'=>['description'=>'Record six evidence-backed quality checks; visual pass needs a render file. AI submissions remain unapproved; only a person can certify all six.',
                'input'=>$obj(['file_id'=>$fid,'version'=>$version,'sha256'=>$str('Exact reviewed file SHA-256.'),'standard_version'=>['type'=>'integer'],'checks'=>$obj($checks),
                    'render_file_id'=>$fid,'render_version'=>$version],['file_id','sha256','standard_version','checks']),
                'read'=>false,'run'=>fn(Actor $a,array $i)=>DocumentQa::record($a,$i)],
        ];
    }
}
