"""Compact context must never silently truncate instructions or expose another project."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split("USER=ok(")[0])
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
pid=ok(tool('create_project',{'name':'Context packet acceptance'}))['project_id']
other=ok(tool('create_project',{'name':'Context private'}))['project_id']
a=ok(request('POST','/api/agents',{'name':'Context restricted','kind':'gpt','scopes':['read'],'project_ids':[pid]},USER))['token']
long='دستور دقیق ' * 100
id=ok(tool('create_task',{'project_id':pid,'title':'Context task','description':long}))['task_id']
for i in range(3): ok(tool('create_task',{'parent_id':id,'title':str(i)}))
r=ok(tool('get_task_context',{'task_id':id,'text_chars':256,'limit':1},a))
assert not r['instructions_complete'] and 'description' not in r['task']
assert r['omitted'][0]['field']=='description' and r['omitted'][0]['arguments']['task_id']==id
assert len(r['subtasks'])==1 and r['subtasks_has_more']
r=ok(tool('get_task_context',{'task_id':id,'text_chars':8000},a))
assert r['instructions_complete'] and r['task']['description']==long.strip()
secret=ok(tool('create_task',{'project_id':other,'title':'secret'}))['task_id']
assert tool('get_task_context',{'task_id':secret},a)[0]==403
assert 'history' not in r and 'memories' not in r
data={'language':'fa','font':{'fa':'Vazirmatn'},'issue_stages':[{'id':'comment','codes':{'contractor':'IFC','consultant':'IFC','client':'IFC'}}]}
saved=ok(tool('save_project_standards',{'project_id':pid,'base_version':0,'data':data}))
assert saved['version']==1
assert tool('save_project_standards',{'project_id':pid,'base_version':0,'data':data})[0]==409
assert tool('save_project_standards',{'project_id':pid,'base_version':1,'data':data},a)[0]==403
data['language']='en'
ok(tool('save_project_standards',{'project_id':pid,'base_version':1,'data':data}))
assert ok(tool('get_project_standards',{'project_id':pid,'version':1}))['data']['language']=='fa'
assert tool('get_project_standards',{'project_id':other},a)[0]==403
packet=ok(tool('get_task_context',{'task_id':id},a))
assert packet['standards']['version']==2 and 'data' not in packet['standards']
print('TASK CONTEXT + STANDARDS OK')
