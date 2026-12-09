<?php

declare(strict_types=1);
namespace TaskMan;

final class MemoryGraphTools
{
    public static function tools(): array
    {
        $s=fn ($type,$description,$extra=[])=>['type'=>$type,'description'=>$description]+$extra;
        $obj=fn ($props,$required=[])=>['type'=>'object','properties'=>(object)$props,'required'=>$required,'additionalProperties'=>false];
        $uuid=$s('string','UUID',['format'=>'uuid']);
        $ref=$obj(['file_id'=>$uuid,'task_id'=>$uuid,'memory_id'=>$uuid,'comment_id'=>$uuid,'commitment_id'=>$uuid,'transmittal_id'=>$uuid,'source_hash'=>$s('string','Pinned server-computed content digest for comments, commitments and transmittals',['pattern'=>'^[a-f0-9]{64}$']),'version'=>$s('integer','Exact source version; comments/commitments use updated_at milliseconds and immutable transmittals created_at; omitted version is pinned on save',['minimum'=>1]),'page'=>$s('string','Page locator'),'sheet'=>$s('string','Sheet name'),'cell'=>$s('string','Cell range'),'section'=>$s('string','Section locator')]);
        $pid=['project_id'=>$uuid]; $page=$pid+['limit'=>$s('integer','Page size, maximum 200',['minimum'=>1,'maximum'=>200]),'offset'=>$s('integer','Page offset',['minimum'=>0])];
        return [
            'save_graph_relation'=>['description'=>'Create or version an evidence-backed relation inside one project. AI relations are proposed; only a person confirms. Exact source versions and page/sheet/cell references are retained.','input'=>$obj($pid+['relation_type'=>$s('string','Relationship',['enum'=>MemoryGraph::RELATIONS]),'source'=>$ref,'target'=>$ref,'evidence'=>$s('array','One to twenty same-project witnesses',['items'=>$ref,'minItems'=>1,'maxItems'=>20]),'state'=>$s('string','Knowledge state',['enum'=>['proposed','confirmed','disputed','superseded']]),'note'=>$s('string','Explanation'),'base_version'=>$s('integer','Latest edge version when editing')],['project_id','relation_type','source','target','evidence']),'read'=>false,'run'=>fn (Actor $a,array $i)=>MemoryGraph::save($a,$i)],
            'get_knowledge_graph'=>['description'=>'Read paginated project relations with live source freshness and usability; proposed or stale relations are never facts.','input'=>$obj($page,['project_id']),'read'=>true,'run'=>fn (Actor $a,array $i)=>MemoryGraph::graph($a,$i)],
            'set_graph_relation_state'=>['description'=>'Version-guarded review/dispute/supersede of a relation, including stale relations. Only a person can confirm or edit already-confirmed knowledge.','input'=>$obj($pid+['edge_id'=>$uuid,'base_version'=>$s('integer','Latest relation version'),'state'=>$s('string','Review state',['enum'=>['proposed','confirmed','disputed','superseded']])],['project_id','edge_id','base_version','state']),'read'=>false,'run'=>fn (Actor $a,array $i)=>MemoryGraph::setState($a,$i)],
            'knowledge_history'=>['description'=>'Read preserved versions of a graph relation or memory validity annotation in one project.','input'=>$obj($pid+['entity_id'=>$uuid],['project_id','entity_id']),'read'=>true,'run'=>fn (Actor $a,array $i)=>MemoryGraph::history($a,$i)],
            'get_change_impact'=>['description'=>'Traverse links from a project source, depth 1–5. Bounded traversal reports incomplete scans; affected links require human technical assessment.','input'=>$obj($pid+['source'=>$ref,'depth'=>$s('integer','Traversal depth',['minimum'=>1,'maximum'=>5])],['project_id','source']),'read'=>true,'run'=>fn (Actor $a,array $i)=>MemoryGraph::impact($a,$i)],
            'annotate_memory'=>['description'=>'Person only: version validity dates for a project memory. Does not confirm or change its content. base_version=0 creates; later edits require latest annotation version. Dates bind to the current memory version.','input'=>$obj(['memory_id'=>$uuid,'base_version'=>$s('integer','Annotation version, 0 to create'),'valid_from'=>$s('string','ISO date/time'),'valid_until'=>$s('string','Exclusive ISO date/time'),'review_after'=>$s('string','Review due ISO date/time'),'note'=>$s('string','Validity explanation')],['memory_id','base_version']),'read'=>false,'run'=>fn (Actor $a,array $i)=>MemoryGraph::annotate($a,$i)],
            'audit_project_memory'=>['description'=>'Read-only paginated evidence freshness and temporal validity audit. Returns hypotheses and reasons, never changes user decisions automatically.','input'=>$obj($page+['at'=>$s('string','Evaluate validity at this ISO date/time (default now)')],['project_id']),'read'=>true,'run'=>fn (Actor $a,array $i)=>MemoryGraph::audit($a,$i)],
            'get_mission_context'=>['description'=>'Bounded, mission-specific memory packet separating confirmed current facts from hypotheses, stale evidence and disputed claims. Omitted memories have retrieval references; incomplete scan is explicit.','input'=>$obj($pid+['mission'=>$s('string','Specific task or question'),'task_id'=>$uuid,'char_budget'=>$s('integer','Maximum memory entry characters',['minimum'=>1000,'maximum'=>16000])],['project_id','mission']),'read'=>true,'run'=>fn (Actor $a,array $i)=>MemoryGraph::context($a,$i)],
        ];
    }
}
