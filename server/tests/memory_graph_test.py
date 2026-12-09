"""V2 graph: isolation, human verification, version freshness, temporal validity and bounded context."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split('USER=ok(')[0])
request('POST','/api/setup',{'setup_key':'setupkey123','username':'yaghoob','password':'secret123'})
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
p=ok(tool('create_project',{'name':'Memory graph acceptance'}))['project_id']
other=ok(tool('create_project',{'name':'Memory graph isolated'}))['project_id']
a=ok(request('POST','/api/agents',{'name':'graph model','kind':'gpt','scopes':['read','write'],'project_ids':[p]},USER))['token']
f=ok(tool('write_file',{'project_id':p,'path':'voltage.txt','content':'Transformer voltage: 20 kV'}))['file_id']
g=ok(tool('write_file',{'project_id':other,'path':'secret.txt','content':'Private equipment'}))['file_id']
m=ok(tool('remember',{'project_id':p,'content':'Transformer uses 20 kV','kind':'fact','evidence':[{'file_id':f}]}))['memory_id']
ref={'file_id':f,'version':1,'page':'1'}
edge={'project_id':p,'relation_type':'supports','source':ref,'target':{'memory_id':m},'evidence':[ref]}
e=ok(tool('save_graph_relation',edge,a)); assert e['state']=='proposed'
assert tool('save_graph_relation',{**edge,'state':'confirmed','base_version':1},a)[0]==403
assert tool('save_graph_relation',{**edge,'target':{'file_id':g}},a)[0] in (403,404)
assert tool('get_knowledge_graph',{'project_id':other},a)[0]==403
assert tool('save_graph_relation',edge)[0]==409
ok(tool('save_graph_relation',{**edge,'base_version':1,'state':'confirmed'}))
r=ok(tool('get_knowledge_graph',{'project_id':p})); assert r['edges'][0]['usable']
assert r['edges'][0]['source_ref']['page']=='1'
assert tool('annotate_memory',{'memory_id':m,'base_version':0},a)[0]==403
ok(tool('annotate_memory',{'memory_id':m,'base_version':0,'valid_until':'2001-01-01T00:00:00Z'}))
aud=ok(tool('audit_project_memory',{'project_id':p})); assert 'expired' in aud['memories'][0]['review_reasons']
assert tool('annotate_memory',{'memory_id':m,'base_version':0})[0]==409
ok(tool('annotate_memory',{'memory_id':m,'base_version':1,'valid_from':'2000-01-01T00:00:00Z','valid_until':'2099-01-01T00:00:00Z'}))
packet=ok(tool('get_mission_context',{'project_id':p,'mission':'Transformer voltage'})); assert packet['facts'][0]['memory_id']==m
ok(tool('write_file',{'project_id':p,'path':'voltage.txt','content':'Transformer voltage: 33 kV'}))
r=ok(tool('get_knowledge_graph',{'project_id':p})); assert not r['edges'][0]['usable']
assert any(x['status']=='stale' for x in r['edges'][0]['freshness'])
packet=ok(tool('get_mission_context',{'project_id':p,'mission':'Transformer voltage'})); assert not packet['facts']
assert 'source_changed_or_unavailable' in packet['hypotheses_and_warnings'][0]['review_reasons']
impact=ok(tool('get_change_impact',{'project_id':p,'source':{'file_id':f}})); assert len(impact['affected_edges'])==1
# Stale relations remain reviewable with version guards; AI cannot rewrite confirmed knowledge.
assert tool('set_graph_relation_state',{'project_id':p,'edge_id':e['edge_id'],'base_version':2,'state':'superseded'},a)[0]==403
ok(tool('set_graph_relation_state',{'project_id':p,'edge_id':e['edge_id'],'base_version':2,'state':'disputed'}))
assert tool('set_graph_relation_state',{'project_id':p,'edge_id':e['edge_id'],'base_version':2,'state':'superseded'})[0]==409
assert len(ok(tool('knowledge_history',{'project_id':p,'entity_id':e['edge_id']}))['versions'])==2
# Disagreement stays visible; another model's unsupported confirmation is never consensus.
m2=ok(tool('remember',{'project_id':p,'kind':'fact','content':'Transformer may use 11 kV','evidence':[{'file_id':f,'version':2}]},a))['memory_id']
ok(tool('save_graph_relation',{'project_id':p,'relation_type':'contradicts','source':{'memory_id':m2},'target':{'memory_id':m},'evidence':[{'file_id':f,'version':2}]},a))
assert any(x['relation_type']=='contradicts' and x['state']=='proposed' for x in ok(tool('get_knowledge_graph',{'project_id':p}))['edges'])
# Original EDMS graph scope: comments, commitments and transmittals retain typed identities.
comment=ok(tool('add_document_comment',{'file_id':f,'body':'Check the revised voltage'}))['comment_id']
commitment=ok(tool('record_commitments',{'file_id':f,'items':[{'text':'Provide revised transformer datasheet','owed_by':'them'}]}))['commitment_ids'][0]
transmittal=ok(tool('create_transmittal',{'project_id':p,'file_ids':[f],'subject':'Updated voltage package','purpose':'for_review','set_status':False}))['transmittal_id']
newrefs=[{'comment_id':comment},{'commitment_id':commitment},{'transmittal_id':transmittal}]
newedges=[]
for ref in newrefs:
    saved=ok(tool('save_graph_relation',{'project_id':p,'relation_type':'references','source':ref,'target':{'memory_id':m},'evidence':[{'file_id':f,'version':2}]}))
    newedges.append(saved['edge_id'])
all_edges=ok(tool('get_knowledge_graph',{'project_id':p}))['edges']
pinned={edge['id']:edge for edge in all_edges if edge['id'] in newedges}
assert len(pinned)==3 and all(edge['usable'] for edge in pinned.values())
assert 'Check the revised voltage' in pinned[newedges[0]]['source_label']
assert 'Provide revised transformer datasheet' in pinned[newedges[1]]['source_label']
assert 'Updated voltage package' in pinned[newedges[2]]['source_label']
assert all(edge['target_label']=='Transformer uses 20 kV' for edge in pinned.values())
assert all(len(edge['source_label'])<=180 for edge in pinned.values())
assert 'Private equipment' not in json.dumps(all_edges)

assert all(int(edge['source_ref']['version'])>1000000000000 and len(edge['source_ref']['source_hash'])==64 for edge in pinned.values())
for ref in newrefs:
    assert tool('save_graph_relation',{'project_id':p,'relation_type':'supports','source':{**ref,'source_hash':'0'*64},'target':{'memory_id':m},'evidence':[{'file_id':f,'version':2}]})[0]==409
    assert tool('save_graph_relation',{'project_id':other,'relation_type':'references','source':ref,'target':{'file_id':g},'evidence':[{'file_id':g,'version':1}]})[0]==403
    bad={**ref,'version':1}
    assert tool('save_graph_relation',{'project_id':p,'relation_type':'supports','source':bad,'target':{'memory_id':m},'evidence':[{'file_id':f,'version':2}]})[0]==409
    impacted=ok(tool('get_change_impact',{'project_id':p,'source':ref,'depth':1}))
    assert any(edge['source_ref'].keys()>=ref.keys() for edge in impacted['affected_edges'])
# Engineering captions use document code/title and task title, while refs remain stable evidence.
ok(tool('set_file_info',{'file_id':f,'doc_code':'EL-GRAPH-001','doc_title':'Transformer voltage basis'}))
captiontask=ok(tool('create_task',{'project_id':p,'title':'Review revised transformer voltage'}))['task_id']
captionlink=ok(tool('save_graph_relation',{'project_id':p,'relation_type':'depends_on','source':{'task_id':captiontask},'target':{'file_id':f,'version':2},'evidence':[{'file_id':f,'version':2}]}))['edge_id']
captionrow=next(x for x in ok(tool('get_knowledge_graph',{'project_id':p}))['edges'] if x['id']==captionlink)
assert captionrow['source_label']=='Review revised transformer voltage'
assert 'EL-GRAPH-001' in captionrow['target_label'] and 'Transformer voltage basis' in captionrow['target_label']
assert 'source_label' not in captionrow['source_ref']  # Captions cannot change pinned graph identity.
# Module grants apply before resolving each typed source, even for a project editor.
username='graph-memory-only-'+uuid.uuid4().hex[:8]
ok(tool('save_user',{'username':username,'password':'strong-pass-123','projects':[{'project_id':p,'level':'editor'}],
    'permissions':{'create_project':False,'modules':['projects','memories'],'agents':None}}))
memonly=ok(request('POST','/api/login',{'username':username,'password':'strong-pass-123'}))['token']
for ref in newrefs:
    assert tool('save_graph_relation',{'project_id':p,'relation_type':'supports','source':ref,'target':{'memory_id':m},'evidence':[ref]},memonly)[0]==403
# State/text edits produce a new timestamp version, making previously pinned relations stale.
ok(tool('set_document_comment_status',{'comment_id':comment,'status':'resolved'}))
ok(tool('update_commitment',{'commitment_id':commitment,'status':'done'}))
current={edge['id']:edge for edge in ok(tool('get_knowledge_graph',{'project_id':p}))['edges']}
assert not current[newedges[0]]['usable'] and current[newedges[0]]['freshness'][0]['status']=='stale'
assert not current[newedges[1]]['usable'] and current[newedges[1]]['freshness'][0]['status']=='stale'
assert current[newedges[2]]['usable']  # Immutable transmittal snapshot did not change.
# Content is omitted, not silently truncated, when the character budget is exhausted.
for n in range(3): ok(tool('remember',{'project_id':p,'kind':'note','content':'Transformer '+('detail '*350),'evidence':[{'file_id':f,'version':2}]}))
packet=ok(tool('get_mission_context',{'project_id':p,'mission':'Transformer','char_budget':1000}))
assert packet['omitted'] and not packet['complete'] and packet['characters_used']<=1000
# Captions disappear when their source becomes inaccessible/deleted, rather than leaking cached data.
captionfile=ok(tool('write_file',{'project_id':p,'path':'caption-private.txt','content':'temporary'}))['file_id']
ok(tool('set_file_info',{'file_id':captionfile,'doc_title':'Private source caption'}))
captionedge=ok(tool('save_graph_relation',{'project_id':p,'relation_type':'references','source':{'file_id':captionfile},'target':{'memory_id':m},'evidence':[{'file_id':f,'version':2}]}))['edge_id']
assert next(x for x in ok(tool('get_knowledge_graph',{'project_id':p}))['edges'] if x['id']==captionedge)['source_label']=='Private source caption'
ok(tool('delete_file',{'file_id':captionfile}))
hidden=next(x for x in ok(tool('get_knowledge_graph',{'project_id':p}))['edges'] if x['id']==captionedge)
assert hidden['source_label'] is None and hidden['freshness'][0]['status']=='unavailable'
print('MEMORY GRAPH OK')
