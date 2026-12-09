"""1.7 cross-group integration: core task writes fire the scheduling listeners (recurrence), templates and time entries
reach apps through sync, the dashboard sees the generated instance, health answers."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split("USER=ok(")[0])
request('POST','/api/setup',{'setup_key':'setupkey123','username':'yaghoob','password':'secret123'})
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
DAY=86400000
now=int(time.time()*1000)
pid=ok(tool('create_project',{'name':'Integration 1.7','code':'I17'}))['project_id']
# recurring task closed through the normal update_task path (what the app and the bots use)
tid=ok(tool('create_task',{'project_id':pid,'title':'گزارش هفتگی','due_at':now+DAY}))['task_id']
ok(tool('set_recurrence',{'task_id':tid,'recurrence':{'freq':'weekly','every':1,'weekdays':[2],'mode':'calendar'}}))
cur=ok(request('GET','/api/sync?since=0',token=USER))['cursor']
ok(tool('update_task',{'task_id':tid,'status':'done'}))
pull=ok(request('GET','/api/sync?since=%d'%cur,token=USER))['changes']
nxt=[t for t in pull['tasks'] if t.get('recur_from_id')==tid and t['id']!=tid]
assert len(nxt)==1 and nxt[0]['status']=='todo' and nxt[0]['due_at']>now, nxt
ok(tool('update_task',{'task_id':tid,'status':'done'}))   # again: never a second instance
allt=ok(request('GET','/api/sync?since=0',token=USER))['changes']['tasks']
assert len([t for t in allt if t.get('recur_from_id')==tid and t['id']!=tid])==1
# template saved on the server reaches apps through sync
tp=ok(tool('save_template',{'name':'چک‌لیست ماهانه','body':{'title':'بازدید ماهانه','checklist':[{'id':'a','t':'ایمنی','d':False}]}}))
tpl_id=tp.get('template_id') or tp.get('id')
pull=ok(request('GET','/api/sync?since=0',token=USER))['changes']
assert any(r['id']==tpl_id for r in pull.get('task_templates',[])), 'template not in sync'
# a time entry pushed by the app updates the task total
te=str(uuid.uuid4()); t2=nxt[0]['id']
r=ok(request('POST','/api/sync',{'time_entries':[{'id':te,'task_id':t2,'started_at':now-3600000,'ended_at':now,'seconds':3600,'updated_at':now,'created_at':now}]},USER))
assert r['accepted']==1, r
row=ok(request('GET','/api/sync/row/tasks/'+t2,token=USER))
assert int(row['time_spent_sec'])==3600, row['time_spent_sec']
# the generated instance shows up on the dashboard
d=ok(request('GET','/api/dashboard?scope=all',token=USER))
ids={t['id'] for b in ('today','overdue','week') for t in d[b]} | {t['id'] for g in d['important_by_project'] for t in g['tasks']}
assert t2 in ids, 'instance missing from dashboard'
h=ok(request('GET','/api/health',token=USER))
assert h['checks'] and all(c['status'] in ('ok','warn','error') for c in h['checks'])
print('V17 INTEGRATION OK')
