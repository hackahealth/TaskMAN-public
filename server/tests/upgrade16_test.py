"""1.6: issue workflow (ordered stages, person approval, valid-for-use), generated letters/documents, model routing, backup."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split("USER=ok(")[0])
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
pid=ok(tool('create_project',{'name':'Upgrade 1.6 acceptance','code':'U16','type':'engineering'}))['project_id']
other=ok(tool('create_project',{'name':'Upgrade 1.6 private'}))['project_id']
ag=ok(request('POST','/api/agents',{'name':'U16 writer','kind':'gpt','scopes':['read','write'],'project_ids':[pid]},USER))
A=ag['token']
std={'language':'fa','font':{'fa':'Vazirmatn','en':'Calibri','size':11},'page':{'size':'A4','margin_mm':20},
     'letter':{'number_pattern':'{code}-L-{seq:000}'},
     'issue_stages':[{'id':'comment','label':'Issued for comment','codes':{'contractor':'IFC','consultant':'IFC','client':'IFR'}},
                     {'id':'construction','label':'Approved for construction','valid_for_use':True,'codes':{'contractor':'AFC','consultant':'AFC','client':'AFC'}}]}
ok(tool('save_project_standards',{'project_id':pid,'base_version':0,'data':std}))

# --- issue workflow
f=ok(tool('write_file',{'project_id':pid,'path':'el/sld.md','content':'single line v1'}))['file_id']
ok(tool('set_file_info',{'file_id':f,'doc_code':'U16-EL-001','revision':'00'}))
assert tool('request_issue',{'file_id':f,'stage_id':'nope'})[0]==422
assert tool('request_issue',{'file_id':f,'stage_id':'construction'},A)[0]==409          # previous stage not approved
assert tool('request_issue',{'file_id':f,'stage_id':'construction','exception_reason':'x'},A)[0]==403  # an AI cannot skip
r=ok(tool('request_issue',{'file_id':f,'stage_id':'comment'},A))
assert r['status']=='pending' and {'parties':['contractor','consultant'],'code':'IFC'} in r['code_columns']
assert tool('request_issue',{'file_id':f,'stage_id':'comment'},A)[0]==409               # same version, same stage
assert tool('decide_issue',{'issue_id':r['issue_id'],'decision':'approved'},A)[0]==403  # only a person approves
with futures.ThreadPoolExecutor(2) as pool:
    res=sorted(x[0] for x in pool.map(lambda _:tool('decide_issue',{'issue_id':r['issue_id'],'decision':'approved'}),[1,2]))
assert res==[200,409],res
# the standard changes afterwards: history keeps the codes it was issued with
std2=dict(std); std2['issue_stages']=[dict(std['issue_stages'][0],codes={'contractor':'IFX','consultant':'IFX','client':'IFX'}),std['issue_stages'][1]]
ok(tool('save_project_standards',{'project_id':pid,'base_version':1,'data':std2}))
r2=ok(tool('request_issue',{'file_id':f,'stage_id':'construction'},A))
ok(tool('decide_issue',{'issue_id':r2['issue_id'],'decision':'approved','note':'ok'}))
ok(tool('write_file',{'project_id':pid,'path':'el/sld.md','content':'single line v2 not issued'}))
s=ok(tool('issue_status',{'file_id':f}))
first=next(i for i in s['issues'] if i['stage_id']=='comment')
assert first['codes']['client']=='IFR' and first['standard_version']==1 and first['decided_by']
d=s['documents'][0]
assert d['latest_version']==2 and d['valid_for_use']['version']==1 and not d['latest_is_valid_for_use']
assert tool('issue_status',{'project_id':other},A)[0]==403
# skipping a stage: a person with a reason
g=ok(tool('write_file',{'project_id':pid,'path':'el/cable.md','content':'cable'}))['file_id']
r3=ok(tool('request_issue',{'file_id':g,'stage_id':'construction','exception_reason':'client waived the comment stage'}))
ok(tool('decide_issue',{'issue_id':r3['issue_id'],'decision':'rejected','note':'not yet'}))
assert not [x for x in ok(tool('issue_status',{'file_id':g}))['documents'] if x['valid_for_use']]
# comment replies
c=ok(tool('add_document_comment',{'file_id':f,'body':'cable size?'}))['comment_id']
ok(tool('reply_document_comment',{'comment_id':c,'body':'240 mm2, see calc','owner':'EL lead','due':'2026-12-01','resolve':True},A))
rep=ok(tool('list_comment_replies',{'comment_id':c}))['replies']
assert rep[0]['owner']=='EL lead' and rep[0]['due_at']
assert ok(tool('get_document',{'file_id':f}))['comments'][0]['status']=='resolved'
# transmittal carries the exact version
tr=ok(tool('create_transmittal',{'project_id':pid,'file_ids':[f],'purpose':'for_information','set_status':False}))
assert tr['documents']==1
# --- generated documents
g1=ok(tool('generate_document',{'project_id':pid,'kind':'letter','fields':{'to':'شرکت کارفرما','subject':'ارسال نقشه تک‌خطی','body':'با سلام\nنقشه پیوست است.','attachments':['U16-EL-001']},'sources':[{'file_id':f,'version':1}]},A))
assert g1['number']=='U16-L-001' and not g1['draft'] and g1['path'].endswith('.docx'), g1
docx=ok(request('GET',f"/api/files/{g1['file_id']}/download",token=USER,raw=True))
with zipfile.ZipFile(io.BytesIO(docx)) as z:
    xml=z.read('word/document.xml').decode(); styles=z.read('word/styles.xml').decode()
assert 'ارسال نقشه تک‌خطی' in xml and '<w:bidi/>' in xml and 'U16-L-001' in xml and 'Vazirmatn' in styles
assert any('Vazirmatn' in w for w in g1['warnings'])                                   # no silent font replacement
m=ok(tool('generation_manifest',{'file_id':g1['file_id']}))['generations'][0]
assert m['standard_version']==2 and m['sources']==[{'file_id':f,'path':'el/sld.md','version':1}] and m['missing']==[]
info=ok(tool('get_document',{'file_id':g1['file_id']}))['file']
assert info['category']=='letter' and info['direction']=='out' and info['doc_code']=='U16-L-001'
g2=ok(tool('generate_document',{'project_id':pid,'kind':'letter','language':'en','fields':{'subject':'No recipient'}},A))
assert g2['draft'] and set(g2['missing'])=={'to','body'} and g2['number']=='U16-L-002' and '-draft' in g2['path']
with zipfile.ZipFile(io.BytesIO(ok(request('GET',f"/api/files/{g2['file_id']}/download",token=USER,raw=True)))) as z:
    xml=z.read('word/document.xml').decode()
assert 'MISSING: to' in xml and 'DRAFT' in xml and '<w:bidi/>' not in xml
g3=ok(tool('generate_document',{'project_id':pid,'kind':'document','format':'pdf','language':'en','fields':{'doc_code':'U16-GN-002','title':'Design basis','revision':'00',
    'sections':[{'heading':'Scope','body':'Seven megawatt plant.'}],'revisions':[{'rev':'00','date':'2026-11-12','description':'First issue','by':'YT'}]}}))
pdf=ok(request('GET',f"/api/files/{g3['file_id']}/download",token=USER,raw=True)); assert pdf[:5]==b'%PDF-'
assert 'Design basis' in ok(tool('read_file',{'file_id':g3['file_id']}))['text']
assert tool('generate_document',{'project_id':other,'kind':'letter','fields':{}},A)[0]==403
assert tool('generate_document',{'project_id':pid,'kind':'letter','fields':{'to':'x','subject':'y','body':'z'},'sources':[{'file_id':ok(tool('write_file',{'project_id':other,'path':'s.md','content':'s'}))['file_id']}]})[0]==403
# custom DOCX template
t=io.BytesIO()
with zipfile.ZipFile(t,'w') as z:
    z.writestr('[Content_Types].xml','<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>')
    z.writestr('_rels/.rels','<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>')
    z.writestr('word/document.xml','<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>To {{to}} / {{subject}} / {{number}} / {{unknown}}</w:t></w:r></w:p><w:p><w:r><w:t>{{bo</w:t></w:r><w:r><w:t>dy}}</w:t></w:r></w:p></w:body></w:document>')
tpl=ok(upload('/api/files/upload','tpl/letter.docx',t.getvalue(),USER,{'project_id':pid,'path':'tpl/letter.docx'}))['file_id']
std3=dict(std2); std3['templates']={'letter':tpl}
ok(tool('save_project_standards',{'project_id':pid,'base_version':2,'data':std3}))
g4=ok(tool('generate_document',{'project_id':pid,'kind':'letter','fields':{'to':'A & B <Co>','subject':'S','body':'B'}}))
with zipfile.ZipFile(io.BytesIO(ok(request('GET',f"/api/files/{g4['file_id']}/download",token=USER,raw=True)))) as z:
    xml=z.read('word/document.xml').decode()
assert 'To A &amp; B &lt;Co&gt; / S / U16-L-003' in xml and any('unknown' in w for w in g4['warnings']) and any('split' in w for w in g4['warnings'])

# --- model routing
aid=ag['agent_id']
priv=ok(request('POST','/api/agents',{'name':'U16 elsewhere','kind':'claude','scopes':['read','write'],'project_ids':[other]},USER))
agents={'U16 elsewhere':priv['agent_id']}
P=lambda **k:dict({'agent_id':aid,'model':'m','quality':80,'evidence':'20 reviewed tasks, 2026-11','capabilities':['code','tools','reasoning'],'privacy':'cloud','price_in':3,'price_out':15,'price_checked':'2026-11-12'},**k)
assert tool('save_model_routing_catalog',{'base_version':0,'profiles':[P(id='a',evidence='')]})[0]==422       # score without evidence
assert tool('save_model_routing_catalog',{'base_version':0,'profiles':[P(id='a')]},A)[0]==403                # an AI cannot edit
profiles=[P(id='strong',model='big',quality=92,price_in=15,price_out=75),P(id='cheap',model='small',quality=72,price_in=0.5,price_out=2),
          P(id='weak',model='tiny',quality=30,price_in=0.1,price_out=0.2),P(id='new',model='untested',quality=None,evidence=''),
          P(id='foreign',agent_id=agents['U16 elsewhere'],quality=99),P(id='stopped',quality=95,paused=True),
          P(id='onprem',model='local',quality=75,privacy='local',price_in=0,price_out=0)]
c=ok(tool('save_model_routing_catalog',{'base_version':0,'currency':'usd','profiles':profiles})); assert c['version']==1 and c['currency']=='USD'
assert tool('save_model_routing_catalog',{'base_version':0,'profiles':profiles})[0]==409
task=ok(tool('create_task',{'project_id':pid,'title':'Fix the PHP API bug in upload','description':'debug and refactor the code'}))['task_id']
rec=ok(tool('recommend_task_models',{'task_id':task},A))
assert rec['kind']=='task_code' and rec['options']['precise']['profile_id']=='strong' and rec['options']['economic']['profile_id']=='onprem'
why={e['profile_id']:e['reason'] for e in rec['excluded']}
assert 'unevaluated' in why['new'] and 'no access' in why['foreign'] and why['stopped']=='paused' and 'weak' not in why
assert 'weak' not in [rec['options'][k]['profile_id'] for k in rec['options']]
rec=ok(tool('recommend_task_models',{'task_id':task,'confidential':True}))
assert [e['profile_id'] for e in rec['eligible']]==['onprem']
rec=ok(tool('recommend_task_models',{'task_id':task,'max_cost':0.05}))
assert 'strong' in [e['profile_id'] for e in rec['excluded']]
assert ok(tool('get_task',{'task_id':task})).get('assignee_name') in (None,'')                              # nothing assigned
assert tool('recommend_task_models',{'task_id':ok(tool('create_task',{'project_id':other,'title':'secret'}))['task_id']},A)[0]==403
ok(tool('report_usage',{'project_id':pid,'model':'big','input_tokens':1000,'output_tokens':200},A))
u={m['model']:m for m in ok(tool('model_usage',{'project_id':pid}))['models']}
assert u['big']['reported']['input']==1000

# --- execution contract
src=[{'file_id':f,'version':1}]
c1=ok(tool('save_task_contract',{'task_id':task,'base_version':0,'data':{'goal':'Upload works for 1 GB files','acceptance_criteria':['upload_test passes'],'steps':['reproduce','fix'],'missing_inputs':['server php.ini limits'],'sources':src}},A))
assert c1['version']==1 and tool('save_task_contract',{'task_id':task,'base_version':0,'data':{'goal':'x'}},A)[0]==409
assert tool('save_task_contract',{'task_id':task,'base_version':1,'data':{'goal':''}},A)[0]==422
ok(tool('save_task_contract',{'task_id':task,'base_version':1,'data':{'goal':'Upload works for 2 GB files'}}))
pk=ok(tool('get_task_context',{'task_id':task},A))
assert pk['contract']['version']==2 and ok(tool('get_task_contract',{'task_id':task,'version':1}))['data']['sources'][0]['path']=='el/sld.md'

# --- backup / restore keeps standards, issues, replies and manifests, remapped to the new project
archive=ok(request('GET',f'/api/projects/{pid}/backup',token=USER,raw=True))
new=ok(upload('/api/backups/restore','project.zip',archive,USER))['project_id']
rs=ok(tool('get_project_standards',{'project_id':new})); assert rs['version']==3
assert ok(tool('get_project_standards',{'project_id':new,'version':1}))['data']['issue_stages'][0]['codes']['client']=='IFR'
nf=next(x for x in ok(tool('list_files',{'project_id':new}))['files'] if x['path']=='el/sld.md')['id']; assert nf!=f
ns=ok(tool('issue_status',{'file_id':nf})); assert len(ns['issues'])==2 and ns['documents'][0]['valid_for_use']['version']==1
nt=rs['data']['templates']['letter']; assert nt!=tpl and ok(tool('read_file',{'file_id':nt}))['path']=='tpl/letter.docx'
nl=next(x for x in ok(tool('list_files',{'project_id':new}))['files'] if x['path']==g1['path'])['id']
assert ok(tool('generation_manifest',{'file_id':nl}))['generations'][0]['sources'][0]['file_id']==nf
assert ok(tool('generate_document',{'project_id':new,'kind':'letter','fields':{'to':'x','subject':'y','body':'z'}}))['number']=='U16-L-004'
ntask=next(x for x in ok(tool('list_tasks',{'project_id':new}))['tasks'] if x['title'].startswith('Fix the PHP'))['id']
assert ok(tool('get_task_contract',{'task_id':ntask,'version':1}))['data']['sources'][0]['file_id']==nf
assert ok(tool('get_project_standards',{'project_id':pid}))['version']==3                                    # the original is untouched
# a tampered archive cannot write other settings
bad=io.BytesIO()
with zipfile.ZipFile(io.BytesIO(archive)) as src, zipfile.ZipFile(bad,'w') as dst:
    data=json.loads(src.read('project.json')); data['project_settings'].append({'k':'ai_rules','v':'{"hacked":true}'})
    payload=json.dumps(data,ensure_ascii=False); man=json.loads(src.read('manifest.json')); man['project_sha256']=hashlib.sha256(payload.encode()).hexdigest()
    for n in src.namelist():
        dst.writestr(n, payload if n=='project.json' else json.dumps(man) if n=='manifest.json' else src.read(n))
ok(upload('/api/backups/restore','project.zip',bad.getvalue(),USER))
assert 'hacked' not in json.dumps(ok(tool('get_settings')))
print('UPGRADE 1.6 OK')
