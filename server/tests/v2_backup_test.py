"""Portable v2 archives: remap sources, keep history, revoke live capabilities and require QA again."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split('USER=ok(')[0])
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
sfx=uuid.uuid4().hex[:8]
P=ok(tool('create_project',{'name':'v2 backup '+sfx}))['project_id']
F=ok(tool('write_file',{'project_id':P,'path':'source.md','content':'The exact source version for backup '+sfx}))['file_id']
R=ok(tool('write_file',{'project_id':P,'path':'render.svg','content':'<svg xmlns="http://www.w3.org/2000/svg"/>'}))['file_id']
ok(tool('set_file_presentation',{'file_id':F,'pinned':True,'workspace_role':'working_draft'}))
std={'language':'fa','font':{'fa':'Vazirmatn','en':'Arial','size':11},'qa':{'required':True}}
ok(tool('save_project_standards',{'project_id':P,'base_version':0,'data':std}))
qa=ok(tool('get_document_qa',{'file_id':F}))
checks={k:{'status':'pass','evidence':'Reviewed original exact source'} for k in ['sources','identity','fonts','bidi','layout','visual']}
ok(tool('record_document_qa',{'file_id':F,'version':1,'sha256':qa['sha256'],'standard_version':1,'checks':checks,'render_file_id':R}))
M=ok(tool('remember',{'project_id':P,'kind':'fact','content':'Source-bound backup fact','evidence':[{'file_id':F,'version':1}]}))['memory_id']
edge=ok(tool('save_graph_relation',{'project_id':P,'relation_type':'supports','source':{'file_id':F,'version':1},'target':{'memory_id':M},'evidence':[{'file_id':F,'version':1}]}))['edge_id']
ok(tool('annotate_memory',{'memory_id':M,'base_version':0,'valid_until':'2099-01-01T00:00:00Z'}))
T=ok(tool('create_task',{'project_id':P,'title':'Audited completed output'}))['task_id']
ok(tool('complete_task',{'task_id':T,'result':'Exact checked output for portable audit.'}))
confirm=ok(tool('confirm_task_output',{'task_id':T,'result_sha256':hashlib.sha256(b'Exact checked output for portable audit.').hexdigest(),'note':'No portable approval capability.'}))['confirmation_id']
J=ok(tool('enqueue_ai_job',{'project_id':P,'kind':'custom','prompt':'Read the source','idempotency_key':'backup-'+sfx}))['job_id']
held=ok(tool('claim_ai_job',{'job_id':J}))['job'];assert held['lease_token']
proposal=ok(tool('save_proposal',{'project_id':P,'title':'Backup proposal '+sfx}))['proposal']
ok(tool('set_file_info',{'file_id':F,'doc_code':proposal['number'],'proposal_id':proposal['id']}))
for state in ['issued','sent','won']:
    proposal=ok(tool('transition_proposal',{'proposal_id':proposal['id'],'base_version':proposal['version'],'status':state}))['proposal']
converted=ok(tool('convert_proposal',{'proposal_id':proposal['id'],'base_version':proposal['version']}))['project_id']

archive=ok(request('GET',f'/api/projects/{P}/backup',token=USER,raw=True))
with zipfile.ZipFile(io.BytesIO(archive)) as z:
    payload=json.loads(z.read('project.json')); manifest=json.loads(z.read('manifest.json'))
    assert 'ai_engine_connections' not in payload
    assert not payload['ai_engine_jobs'][0]['lease_token']
    keys=[x['k'] for x in payload['project_settings']]
    assert 'task_output:'+T in keys
    assert not any(k.startswith('output_confirmation:') for k in keys)
    blobs={n:z.read(n) for n in z.namelist() if n.startswith('blobs/')}
restored=ok(upload('/api/backups/restore','v2.zip',archive,USER))['project_id'];assert restored!=P
files=ok(tool('list_files',{'project_id':restored}))['files'];newF=next(x['id'] for x in files if x['path']=='source.md')
assert newF!=F
presentation=ok(tool('browse_files',{'project_id':restored,'view':'flat','pinned':True,'workspace_role':'working_draft'}))
assert presentation['total_files']==1 and presentation['documents'][0]['id']==newF
assert not ok(tool('get_document_qa',{'file_id':newF}))['passed']
graph=ok(tool('get_knowledge_graph',{'project_id':restored}))['edges'];assert len(graph)==1
assert graph[0]['source_ref']['file_id']==newF and graph[0]['target_ref']['memory_id']!=M
jobs=ok(tool('list_ai_jobs',{'project_id':restored}))['jobs'];assert len(jobs)==1 and jobs[0]['status']=='cancelled' and not jobs[0]['connection_id']
assert ok(tool('dispatch_ai_job',{'job_id':jobs[0]['id']}))['job'] is None
restored_archive=ok(request('GET',f'/api/projects/{restored}/backup',token=USER,raw=True))
with zipfile.ZipFile(io.BytesIO(restored_archive)) as z:
    rp=json.loads(z.read('project.json'))
    assert rp['ai_engine_attempts'][0]['status']=='expired' and rp['ai_engine_attempts'][0]['connection_id'] is None
    taskrow=next(t for t in rp['tasks'] if t['title']=='Audited completed output')
    assert taskrow['ai_permit'] is None and taskrow['ai_permit_src']=='user'
    output=next(json.loads(s['v']) for s in rp['project_settings'] if s['k']=='task_output:'+taskrow['id'])
    assert output['restored_requires_review'] and output['result_sha256']==hashlib.sha256(b'Exact checked output for portable audit.').hexdigest()
newp=ok(tool('list_proposals',{'project_id':restored}))['proposals'][0]
assert newp['number']!=proposal['number'] and newp['converted_project_id'] is None
assert next(f for f in rp['files'] if f['id']==newF)['doc_code']==newp['number']
with zipfile.ZipFile(io.BytesIO(restored_archive)) as z:
    numbered=json.loads(z.read('project.json'))['numbered_documents']
    assert numbered[0]['number']==newp['number'] and numbered[0]['file_id']==newF and numbered[0]['proposal_id']==newp['id']
history=ok(tool('proposal_history',{'proposal_id':newp['id']}))['versions']
assert history[0]['snapshot']['number']==newp['number'] and history[0]['snapshot']['converted_project_id'] is None
conv1=ok(tool('convert_proposal',{'proposal_id':newp['id'],'base_version':newp['version']}))
conv2=ok(tool('convert_proposal',{'proposal_id':newp['id'],'base_version':newp['version']}))
assert conv1['project_id']==conv2['project_id'] and conv1['project_id']!=converted

# Re-signed edited archives still cannot inject rows into an unrelated project or restore approval grants.
def changed_archive(data):
    out=io.BytesIO();raw=json.dumps(data).encode();meta=dict(manifest,project_sha256=hashlib.sha256(raw).hexdigest())
    with zipfile.ZipFile(out,'w') as z:
        z.writestr('manifest.json',json.dumps(meta));z.writestr('project.json',raw)
        for n,b in blobs.items():z.writestr(n,b)
    return out.getvalue()
bad=json.loads(json.dumps(payload));bad['tasks'][0]['project_id']=converted
assert upload('/api/backups/restore','bad.zip',changed_archive(bad),USER)[0]==400
bad=json.loads(json.dumps(payload));bad['file_versions'][0]['sha256']='0'*64
assert upload('/api/backups/restore','bad.zip',changed_archive(bad),USER)[0]==400
print('V2 BACKUP OK')
