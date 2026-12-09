"""Workflow v2: exact-output human approval, permission precedence, independent bulk review and retry-safe commitments."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split('USER=ok(')[0])
request('POST','/api/setup',{'setup_key':'setupkey123','username':'yaghoob','password':'secret123'})
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
suffix=uuid.uuid4().hex[:8]
P=ok(tool('create_project',{'name':'Workflow v2 '+suffix}))['project_id']
A=ok(request('POST','/api/agents',{'name':'Workflow-A-'+suffix,'kind':'gpt','scopes':['read','write'],'project_ids':[P]},USER))['token']
B=ok(request('POST','/api/agents',{'name':'Workflow-B-'+suffix,'kind':'claude','scopes':['read','write'],'project_ids':[P]},USER))['token']
ok(tool('save_workflow_policy',{'project_id':P,'default_ai_permission':'any'}))
def task(title): return ok(tool('create_task',{'project_id':P,'title':title}))['task_id']
def complete(t,result='Completed exact output for review.',**kw): return tool('complete_task',{'task_id':t,'result':result,**kw},A)

T=task('permission default')
assert ok(tool('get_ai_suggestion',{'task_id':T}))['permit']['mode']=='any'
ok(tool('set_ai_permission',{'task_id':T,'mode':'none'}))
ok(tool('save_workflow_policy',{'project_id':P,'default_ai_permission':'any'}))
assert tool('claim_task',{'task_id':T},A)[0]==403
ok(tool('save_workflow_policy',{'project_id':P,'default_ai_permission':'none'}))
N=task('project denied')
assert tool('claim_task',{'task_id':N},A)[0]==403
assert tool('save_workflow_policy',{'project_id':P,'default_ai_permission':'any'},A)[0]==403
ok(tool('save_workflow_policy',{'project_id':P,'default_ai_permission':'any'}))

T=task('exact output confirmation')
result='Output version one: independently checked.'
digest=hashlib.sha256(result.encode()).hexdigest()
assert tool('confirm_task_output',{'task_id':T,'result_sha256':digest,'note':'approved'},A)[0]==403
C=ok(tool('confirm_task_output',{'task_id':T,'result_sha256':digest,'note':'I approve this exact result.'}))['confirmation_id']
assert complete(T,result+' changed',approval_mode='user_confirmed',execution_source='interactive',confirmation_id=C)[0]==409
assert complete(T,result,approval_mode='user_confirmed',execution_source='scheduled',confirmation_id=C)[0]==422
assert ok(complete(T,result,approval_mode='user_confirmed',execution_source='interactive',confirmation_id=C))['status']=='done'
assert complete(T,result,approval_mode='user_confirmed',execution_source='interactive',confirmation_id=C)[0]==409

T2=task('autonomous review')
assert ok(complete(T2,approval_mode='autonomous',execution_source='scheduled'))['status']=='review'
r=ok(tool('bulk_review_tasks',{'task_ids':[T2],'verdict':'approve'},A))
assert r['results'][0]['ok'] is False,r
assert ok(tool('bulk_review_tasks',{'task_ids':[T2],'verdict':'approve'}))['results'][0]['status']=='done'

F=ok(tool('write_file',{'project_id':P,'path':'workflow-source.txt','content':'A documented commitment source.'}))['file_id']
args={'file_id':F,'version':1,'items':[{'text':'Deliver exact source-bound task '+suffix,'owed_by':'us'}]}
with futures.ThreadPoolExecutor(max_workers=2) as pool:
    outputs=list(pool.map(lambda _:ok(tool('record_commitments',args)),range(2)))
assert outputs[0]['commitment_ids']==outputs[1]['commitment_ids'],outputs
ok(tool('write_file',{'project_id':P,'path':'workflow-source.txt','content':'A revised commitment source.'}))
args['version']=2
new=ok(tool('record_commitments',args))
assert new['commitment_ids']!=outputs[0]['commitment_ids']
assert tool('record_commitments',{**args,'version':999})[0]==404
print('WORKFLOW V2 OK')

# Approval is invalidated by task edits and by a different artifact version.
T3=task('changed task after approval')
C=ok(tool('confirm_task_output',{'task_id':T3,'result_sha256':digest,'note':'I approve this result.'}))['confirmation_id']
ok(tool('update_task',{'task_id':T3,'description':'New acceptance requirement.'}))
assert complete(T3,result,approval_mode='user_confirmed',execution_source='interactive',confirmation_id=C)[0]==409
T4=task('changed artifact after approval')
C=ok(tool('confirm_task_output',{'task_id':T4,'result_sha256':digest,'note':'I approve artifact v2.','artifacts':[{'file_id':F,'version':2}]}))['confirmation_id']
ok(tool('write_file',{'project_id':P,'path':'workflow-source.txt','content':'A third artifact version.'}))
assert complete(T4,result,approval_mode='user_confirmed',execution_source='interactive',confirmation_id=C)[0]==409
print('WORKFLOW V2 OUTPUT BINDING OK')
