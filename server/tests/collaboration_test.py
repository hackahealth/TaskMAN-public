"""Regression coverage for private previews, handoffs, authorization, concurrency and portable restore."""
import concurrent.futures as futures
import hashlib
import http.client
import io
import json
import os
import threading
import time
import urllib.parse
import uuid
import zipfile
from http.server import BaseHTTPRequestHandler, HTTPServer

BASE = urllib.parse.urlparse(os.environ.get('B', 'http://127.0.0.1:8080'))
def request(method, path, body=None, token=None, raw=False, content_type=None):
    conn = http.client.HTTPConnection(BASE.hostname, BASE.port, timeout=90)
    headers = {}
    if token: headers['Authorization'] = 'Bearer ' + token
    if body is not None and not isinstance(body, bytes):
        body = json.dumps(body).encode(); headers['Content-Type'] = 'application/json'
    if content_type: headers['Content-Type'] = content_type
    conn.request(method, path, body, headers)
    r = conn.getresponse(); data = r.read(); status=r.status; h=dict(r.getheaders()); conn.close()
    if not raw:
        try: data=json.loads(data)
        except Exception: pass
    return status, data, h

def ok(result):
    status, data, _ = result
    assert status == 200, (status, data)
    return data

def tool(name, body=None, token=None): return request('POST', '/api/tools/'+name, body or {}, token or USER)
def upload(path, name, data, token, fields=None):
    boundary='tm-'+uuid.uuid4().hex; chunks=[]
    for k,v in (fields or {}).items(): chunks += [f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()]
    chunks += [f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{name}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode(),data,b'\r\n',f'--{boundary}--\r\n'.encode()]
    return request('POST',path,b''.join(chunks),token,content_type='multipart/form-data; boundary='+boundary)

USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
pid=ok(tool('create_project',{'name':'Collaboration acceptance'}))['project_id']
other=ok(tool('create_project',{'name':'Private project'}))['project_id']
A=ok(request('POST','/api/agents',{'name':'Memory-A','kind':'gpt','scopes':['read','write'],'project_ids':[pid]},USER))
B=ok(request('POST','/api/agents',{'name':'Memory-B','kind':'local','scopes':['read','write'],'project_ids':[pid]},USER))
a,b=A['token'],B['token']

# Explicit connection and module grants apply to the person behind OAuth/agent sessions.
member=ok(tool('save_user',{'username':'memory-user','password':'memorypass123','projects':[{'project_id':pid,'level':'viewer'}], 'permissions':{'create_project':False,'modules':['projects','tasks','documents','memories','ai','reports'],'agents':[A['agent_id']]}}))['user_id']
mt=ok(request('POST','/api/login',{'username':'memory-user','password':'memorypass123'}))['token']
assert tool('create_project',{'name':'not allowed'},mt)[0]==403
assert tool('search',{'query':'secret'},mt)[0]==403
assert tool('create_task',{'project_id':pid,'title':'viewer write'},mt)[0]==403
assert [x['id'] for x in ok(tool('list_connected_models',token=mt))['agents']]==[A['agent_id']]

# A task in another project never leaks its history through a guessed task ID.
secret=ok(tool('create_task',{'project_id':other,'title':'private task'}))['task_id']
assert tool('get_history',{'task_id':secret},mt)[0]==403
assert tool('get_history',{'task_id':secret},a)[0]==403
sid=str(uuid.uuid4())
r=ok(request('POST','/api/sync',{'projects':[{'id':sid,'name':'bad','created_at':1,'updated_at':1}]},a));assert r['accepted']==0

# A creator grant does not require an admin role and grants management of the new project.
ok(tool('save_user',{'user_id':member,'permissions':{'create_project':True,'modules':['projects','tasks','documents','memories','ai','reports'],'agents':[A['agent_id']]}}))
created=ok(tool('create_project',{'name':'Member-created'},mt))['project_id']
assert created in ok(request('GET','/api/me',token=mt))['levels']

# Race two model claims. Exactly one owns the lease.
tid=ok(tool('create_task',{'project_id':pid,'title':'handoff task'}))['task_id']
with futures.ThreadPoolExecutor(2) as pool:
    claims=list(pool.map(lambda t:tool('claim_task',{'task_id':tid,'model':'test-model','doing':'checking'},t),[a,b]))
assert sorted(x[0] for x in claims)==[200,409], claims
winner=a if claims[0][0]==200 else b
assert tool('complete_task',{'task_id':tid},winner)[0]==422
ok(tool('complete_task',{'task_id':tid,'result':'Implemented and checked the change.','remaining':'Confirm with team'},winner))
runs=ok(tool('list_work_runs',{'project_id':pid}))['runs']
assert any(r['task_id']==tid and r['report'] and r['status']=='completed' for r in runs)

# Full checkpoints and final reports survive model switches and are not shortened.
run=ok(tool('start_work_run',{'project_id':pid,'goal':'Continue after interruption','model':'model-A'},a))['run_id']
checkpoint='Detailed checkpoint '*500
ok(tool('checkpoint_work_run',{'run_id':run,'report':checkpoint},a))
assert tool('checkpoint_work_run',{'run_id':run,'report':'cannot change another run'},b)[0]==403
ok(tool('finish_work_run',{'run_id':run,'report':'Complete durable report '*300,'status':'blocked','next_step':'Read the source document'},a))
handoff=ok(tool('get_handoff',{'project_id':pid},b))
assert handoff['context_manifest']['totals']['tasks']>=1
assert any(r['next_step']=='Read the source document' and r['events'][0]['details']==checkpoint.strip() for r in handoff['handoff']['runs'])

# Two simultaneous brief updates cannot silently overwrite each other.
ok(tool('update_project_brief',{'project_id':pid,'brief':'initial'}))
base=ok(tool('get_project_context',{'project_id':pid}))['brief_updated_at']
with futures.ThreadPoolExecutor(2) as pool:
    results=list(pool.map(lambda t:tool('update_project_brief',{'project_id':pid,'brief':'new '+t[:8],'base_brief_updated_at':base},t),[a,b]))
assert sorted(x[0] for x in results)==[200,409],results

# Memory history keeps complete previous text, state and evidence.
f=ok(tool('write_file',{'project_id':pid,'path':'docs/source.txt','content':'Approved transformer voltage 220 kV.'}))
mid=ok(tool('remember',{'project_id':pid,'kind':'decision','content':'Use 220 kV transformer','evidence':[{'file_id':f['file_id'],'version':1}]},a))['memory_id']
mem=next(m for m in ok(tool('list_memories',{'project_id':pid}))['memories'] if m['id']==mid)
assert mem['state']=='proposed'
assert tool('update_memory',{'memory_id':mid,'base_version':1,'state':'confirmed'},a)[0]==403
ok(tool('update_memory',{'memory_id':mid,'base_version':1,'state':'confirmed','content':'Confirmed 220 kV transformer'}))
assert tool('update_memory',{'memory_id':mid,'base_version':1,'content':'stale'},a)[0]==409
history=ok(tool('memory_history',{'memory_id':mid}));assert json.loads(history['versions'][0]['snapshot'])['content']=='Use 220 kV transformer'

# Virtual folders never mutate paths or create copies.
ok(tool('set_file_info',{'file_id':f['file_id'],'doc_code':'EL-001','discipline':'Electrical'}))
browse=ok(tool('browse_files',{'project_id':pid}));assert browse['view']=='mdl' and browse['folders']
ok(tool('set_file_view',{'project_id':pid,'view':'daily','date_basis':'uploaded','timezone':'Asia/Tehran'}))
assert ok(tool('browse_files',{'project_id':pid}))['view']=='daily'
assert ok(tool('read_file',{'file_id':f['file_id']}))['path']=='docs/source.txt'

# Concurrent file writes have different version numbers and consistent bytes/hashes.
with futures.ThreadPoolExecutor(2) as pool:
    updates=list(pool.map(lambda x:ok(tool('write_file',{'project_id':pid,'path':'docs/source.txt','content':x})),['new content A','new content B']))
assert sorted(x['version'] for x in updates)==[2,3],updates
for v in updates:
    data=ok(request('GET',f"/api/files/{f['file_id']}/download?version={v['version']}",token=USER,raw=True))
    assert hashlib.sha256(data).hexdigest()==v['sha256']

# Version-bound private preview; session revocation invalidates an existing ticket.
pt=ok(tool('create_preview',{'file_id':f['file_id'],'version':1},a))
preview_path=urllib.parse.urlsplit(pt['preview_url']).path
assert b'220 kV' in ok(request('GET',preview_path,raw=True))
assert tool('create_preview',{'file_id':f['file_id']},mt)[0]==200
ok(tool('save_user',{'user_id':member,'permissions':{'create_project':False,'modules':['projects'],'agents':[]}}))
assert tool('create_preview',{'file_id':f['file_id']},mt)[0]==403

# XLSX exposes separate worksheets and escapes active markup.
z=io.BytesIO()
with zipfile.ZipFile(z,'w') as book:
    book.writestr('xl/workbook.xml','<workbook><sheets><sheet name="First" r:id="r1"/><sheet name="Second" r:id="r2"/></sheets></workbook>')
    book.writestr('xl/_rels/workbook.xml.rels','<Relationships><Relationship Id="r1" Target="worksheets/sheet1.xml"/><Relationship Id="r2" Target="worksheets/sheet2.xml"/></Relationships>')
    book.writestr('xl/worksheets/sheet1.xml','<worksheet><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>&lt;script&gt;bad&lt;/script&gt;</t></is></c><c r="C1"><v>42</v></c></row></sheetData></worksheet>')
    book.writestr('xl/worksheets/sheet2.xml','<worksheet><sheetData><row r="1"><c r="A1"><v>99</v></c></row></sheetData></worksheet>')
xf=ok(upload('/api/files/upload','book.xlsx',z.getvalue(),USER,{'project_id':pid}))
xurl=ok(tool('create_preview',{'file_id':xf['file_id']}))['preview_url'];xp=urllib.parse.urlsplit(xurl).path
html=ok(request('GET',xp,raw=True));assert b'First' in html and b'Second' in html and b'<script>' not in html
assert b'99' in ok(request('GET',xp+'?sheet=1',raw=True))

# Per-row sync conflicts are visible and do not change the current server record.
row=ok(request('GET','/api/sync?since=0',token=USER))['changes']['tasks']
current=next(t for t in row if t['id']==tid)
conflict=ok(request('POST','/api/sync',{'tasks':[{'id':tid,'project_id':pid,'title':'stale title','updated_at':9999999999999,'base_rev':current['rev']-1}]},USER))
assert not conflict['results']['tasks'][0]['accepted']
# Editors cannot delete through sync.
ok(tool('set_project_access',{'user_id':member,'project_id':pid,'level':'editor'}))
ok(tool('save_user',{'user_id':member,'permissions':{'create_project':False,'modules':['projects','tasks'],'agents':[]}}))
r=ok(request('POST','/api/sync',{'tasks':[{'id':tid,'project_id':pid,'deleted':1,'updated_at':9999999999999,'base_rev':current['rev']}]},mt));assert not r['results']['tasks'][0]['accepted']

# Backup is checksummed and restore creates a separate project with all file versions.
archive=ok(request('GET',f'/api/projects/{pid}/backup',token=USER,raw=True))
with zipfile.ZipFile(io.BytesIO(archive)) as backup:
    manifest=json.loads(backup.read('manifest.json'));assert manifest['format']=='TaskMAN-project';assert len(manifest['blobs'])>=4
restored=ok(upload('/api/backups/restore','project.zip',archive,USER))['project_id'];assert restored!=pid
restored_files=ok(tool('list_files',{'project_id':restored}))['files'];rf=next(x for x in restored_files if x['path']=='docs/source.txt')
assert len(ok(tool('file_history',{'file_id':rf['id']}))['versions'])==3
assert b'220 kV' in ok(request('GET',f"/api/files/{rf['id']}/download?version=1",token=USER,raw=True))
assert tool('get_project_changes',{'project_id':pid})[0]==200
assert request('GET',f'/api/projects/{pid}/backup',token=mt)[0]==403

# Revoked sessions immediately invalidate already-issued preview tickets.
C=ok(request('POST','/api/agents',{'name':'Memory-C','kind':'local','scopes':['read','write'],'project_ids':[pid]},USER))
c=C['token']; dl=ok(tool('get_download_link',{'file_id':f['file_id']},c))['download_url']; ticket=ok(tool('create_preview',{'file_id':f['file_id']},c))['preview_url']
agents=ok(request('GET','/api/agents',token=USER))['agents']; ct=next(x for x in agents if x['id']==C['agent_id'])['tokens'][0]['id']
ok(request('POST',f'/api/tokens/{ct}/revoke',{},USER))
assert request('GET',urllib.parse.urlsplit(ticket).path,raw=True)[0]==401
assert request('GET',urllib.parse.urlsplit(dl).path,raw=True)[0]==401
assert tool('get_download_link',{'file_id':f['file_id']},mt)[0]==403
# Explicit connection selection for scheduled jobs and live budget limits.
job=ok(tool('save_agent_job',{'project_id':pid,'name':'Specific connection job','kind':'custom','prompt':'Check handoff reports','agent_id':B['agent_id']}))['job_id']
assert ok(tool('claim_due_job',{},a))['job'] is None
assert ok(tool('claim_due_job',{},b))['job']['id']==job
assert tool('finish_agent_job',{'job_id':job,'status':'ok','result':'Attempt by wrong runner'},a)[0]==409
ok(tool('finish_agent_job',{'job_id':job,'status':'ok','result':'Scheduled report is preserved in its own run'},b))
D=ok(request('POST','/api/agents',{'name':'Budgeted-local','kind':'local','scopes':['read','write'],'project_ids':[pid]},USER));d=D['token']
ok(tool('set_connection_limits',{'agent_id':D['agent_id'],'max_parallel':1,'daily_tokens':0,'paused':False}))
rr=ok(tool('start_work_run',{'project_id':pid,'goal':'Budget acceptance'},d))['run_id']
assert tool('start_work_run',{'project_id':pid,'goal':'Too many parallel runs'},d)[0]==429
ok(tool('set_connection_limits',{'agent_id':D['agent_id'],'paused':True}))
assert tool('create_task',{'project_id':pid,'title':'Paused model'},d)[0]==403
ok(tool('finish_work_run',{'run_id':rr,'report':'Stopped safely after the connection was paused','status':'interrupted'},d))
# All memories remain reachable beyond the bounded handoff context.
for n in range(42): ok(tool('remember',{'project_id':pid,'kind':'fact','content':f'Acceptance fact {n}'}))
ctx=ok(tool('get_handoff',{'project_id':pid}));assert ctx['context_manifest']['has_more']['memories']
page1=ok(tool('list_memories',{'project_id':pid,'limit':20}));page2=ok(tool('list_memories',{'project_id':pid,'limit':20,'offset':20}))
assert page1['has_more'] and not ({x['id'] for x in page1['memories']} & {x['id'] for x in page2['memories']})
# Imported JSON from a model without tools is also attributed and requires its own report.
assert request('POST','/api/batch',{'model':'Offline Gemini','operations':[]},USER)[0]==400
report='An offline model proposed a decision and provided this durable report.'
imported=ok(request('POST','/api/batch',{'model':'Offline Gemini','project_id':pid,'report':report,'operations':[{'tool':'remember','args':{'project_id':pid,'content':'Imported knowledge is a proposal','kind':'decision'}}]},USER))
assert imported['completed']==1
im=next(m for m in ok(tool('list_memories',{'project_id':pid}))['memories'] if m['content']=='Imported knowledge is a proposal')
assert im['state']=='proposed'
assert any(r['report']==report for r in ok(tool('list_work_runs',{'project_id':pid}))['runs'])
# Durable reports link to the exact output version and reject a cross-project artifact.
ar=ok(tool('start_work_run',{'project_id':pid,'goal':'Artifact handoff'},a))['run_id']
assert tool('finish_work_run',{'run_id':ar,'report':'This must not link a private task','artifacts':[{'task_id':secret}]},a)[0]==403
ok(tool('finish_work_run',{'run_id':ar,'report':'The source document is the delivered output','artifacts':[{'file_id':f['file_id'],'version':1,'title':'Document output'}]},a))
# A documents-only account has a project selector, but no task/memory/report data or indirect handoff leak.
ok(tool('set_project_access',{'user_id':member,'project_id':pid,'level':'viewer'}))
ok(tool('save_user',{'user_id':member,'permissions':{'create_project':False,'modules':['documents'],'agents':[]}}))
assert any(p['id']==pid for p in ok(tool('list_projects',token=mt))['projects'])
snapshot=ok(request('GET','/api/sync?since=0',token=mt))['changes']
assert snapshot['projects'] and snapshot['files'] and not snapshot['tasks'] and not snapshot['memories'] and not snapshot['history']
assert tool('list_work_runs',{'project_id':pid},mt)[0]==403
assert tool('get_history',{'project_id':pid},mt)[0]==403
limited=ok(tool('get_handoff',{'project_id':pid},mt))
assert limited['open_tasks']==[] and limited['memories']==[] and limited['recent_activity']==[] and limited['handoff']['runs']==[]
print('COLLABORATION OK')
