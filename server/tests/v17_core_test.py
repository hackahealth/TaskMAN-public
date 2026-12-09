"""1.7 server core: task access matrix, assignees (first/all), statuses, checklist, sync of the new tables with per-row
filtering, dashboard buckets/order/Eisenhower, query filters, timer and time totals, dependencies (cycles, delay risk)
and project folders/order. Runs on a fresh database or after the other suites."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split("USER=ok(")[0])
request('POST','/api/setup',{'setup_key':'setupkey123','username':'yaghoob','password':'secret123'})
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
sfx=uuid.uuid4().hex[:6]
DAY=86400000
def q(path,token=None): return ok(request('GET',path,token=token or USER))
def nid(): return str(uuid.uuid4())

P=ok(tool('create_project',{'name':'v17 core '+sfx}))['project_id']
P2=ok(tool('create_project',{'name':'v17 other '+sfx}))['project_id']
def member(name,role='member',projects=()):
    uid=ok(tool('save_user',{'username':name+sfx,'password':'pass'+name+'12345','role':role,'display_name':name.capitalize()+' '+sfx,
                             'projects':[{'project_id':p,'level':l} for p,l in projects]}))['user_id']
    tok=ok(request('POST','/api/login',{'username':name+sfx,'password':'pass'+name+'12345'}))['token']
    return uid,tok
ADM,adm=member('adm','admin')
MV,mv=member('mview',projects=[(P,'viewer')])
ME,me=member('medit',projects=[(P,'editor')])
MO,mo=member('mout')
OWNER=ok(request('GET','/api/me',token=USER))['user_id']
ag=ok(request('POST','/api/agents',{'name':'v17 restricted '+sfx,'kind':'gpt','scopes':['read','write'],'project_ids':[P]},USER))['token']
full=ok(request('POST','/api/agents',{'name':'v17 full '+sfx,'kind':'claude','scopes':['read','write']},USER))['token']

# ---------------- kinds and the access matrix
GT=ok(tool('create_task',{'title':'team general','kind':'general','visibility':'team'}))
assert GT['kind']=='general'; GT=GT['task_id']
GP=ok(tool('create_task',{'title':'private general','kind':'general','assignee_ids':[MV]}))['task_id']
IN=ok(tool('create_task',{'title':'inbox note'}))
assert IN['kind']=='inbox'; IN=IN['task_id']
AUTO=ok(tool('create_task',{'title':'assigned without kind','assignee_ids':[MO]}))
assert AUTO['kind']=='general', AUTO                                   # assigning someone else makes it a general task
PT=ok(tool('create_task',{'project_id':P,'title':'project task','assignee_ids':[MV]}))
assert PT['kind']=='project'; PT=PT['task_id']
assert tool('create_task',{'project_id':P,'title':'x','assignee_ids':[MO]})[0]==422      # MO cannot see P
assert tool('create_task',{'title':'x','kind':'general','assignee_ids':[MV,ME]})[0]==422  # private → one assignee
TT=ok(tool('create_task',{'title':'team two','kind':'general','visibility':'team','assignee_ids':[MV,ME],'assign_mode':'all'}))['task_id']

st=lambda t,tok: tool('get_task',{'task_id':t},tok)[0]
assert [st(GT,mo),st(GP,mo),st(IN,mo),st(PT,mo)]==[200,403,403,403]
assert [st(GT,mv),st(GP,mv),st(IN,mv),st(PT,mv)]==[200,200,403,200]
assert [st(GT,adm),st(GP,adm),st(IN,adm),st(PT,adm)]==[200,200,200,200]
assert [st(GT,ag),st(GP,ag),st(IN,ag),st(PT,ag)]==[403,403,403,200]                  # restricted token: no project-less tasks
assert tool('list_tasks',{},ag)[0]==403
assert st(AUTO['task_id'],mo)==200
# team task: any member may comment, only creator/assignee/admin edit
ok(tool('add_task_comment',{'task_id':GT,'body':'from mo'},mo))
assert tool('update_task',{'task_id':GT,'title':'hijack'},mo)[0]==403
assert tool('update_task',{'task_id':GT,'title':'renamed by admin'},adm)[0]==200
# private assignee edits; non-assignee viewer of the project cannot work on a project task
ok(tool('update_task',{'task_id':GP,'title':'private, edited by assignee'},mv))
assert tool('add_task_comment',{'task_id':GP,'body':'x'},mo)[0]==403
PT2=ok(tool('create_task',{'project_id':P,'title':'not assigned'}))['task_id']
assert tool('update_task',{'task_id':PT2,'status':'doing'},mv)[0]==403
# project viewer who is an assignee: status, checklist, comments, time — but not the title, not delete
ok(tool('update_task',{'task_id':PT,'status':'doing'},mv))
ok(tool('update_task',{'task_id':PT,'checklist':[{'t':'one'},{'t':'two','d':True}]},mv))
assert tool('update_task',{'task_id':PT,'title':'no'},mv)[0]==403
assert tool('delete_task',{'task_id':PT},mv)[0]==403
ok(tool('add_task_comment',{'task_id':PT,'body':'assignee note'},mv))
ok(tool('log_time',{'task_id':PT,'minutes':5,'note':'quick'},mv))
# members create their own general/inbox tasks; owner/admin see them, others do not
MT=ok(tool('create_task',{'title':'mo private','kind':'general'},mo))['task_id']
assert st(MT,USER)==200 and st(MT,adm)==200 and st(MT,mv)==403
MI=ok(tool('create_task',{'title':'mo inbox'},mo))
assert MI['kind']=='inbox' and st(MI['task_id'],mv)==403
ok(tool('delete_task',{'task_id':MI['task_id']},mo))                                     # creator may delete their own
assert tool('delete_task',{'task_id':GT},mo)[0]==403
tree=[t['id'] for t in ok(tool('list_tasks',{},mo))['tasks']]
assert GT in tree and MT in tree and GP not in tree and IN not in tree, tree
assert {t['id'] for t in ok(tool('list_tasks',{'kind':'general'}))['tasks']} >= {GT,GP,MT}
assert IN in [t['id'] for t in ok(tool('list_tasks',{'kind':'inbox'}))['tasks']]
d=ok(tool('get_task',{'task_id':PT},mv))
assert d['kind']=='project' and d['assignee_ids']==[MV] and d['my_access']=='work' and d['assignees'][0]['name'].startswith('Mview')
assert [c['t'] for c in d['checklist']]==['one','two'] and d['checklist'][1]['d'] and all(c['id'] for c in d['checklist'])
assert d['time_spent_sec']==300 and d['comments'][-1]['body']=='assignee note'

# ---------------- statuses, priority, checklist validation
S=ok(tool('create_task',{'project_id':P,'title':'status task','priority':3,'starred':True,'tags':['Site','urgent','site'],
                          'start_at':'2026-12-01','estimate_min':90}))['task_id']
d=ok(tool('get_task',{'task_id':S}))
assert d['priority']==3 and d['starred'] and d['tags']==['Site','urgent'] and d['estimate_min']==90 and d['start_at']
assert tool('update_task',{'task_id':S,'status':'blocked'})[0]==422
ok(tool('update_task',{'task_id':S,'status':'blocked','blocked_reason':'waiting for client'}))
assert ok(tool('get_task',{'task_id':S}))['blocked_reason']=='waiting for client'
ok(tool('update_task',{'task_id':S,'status':'doing'}))
assert 'blocked_reason' not in ok(tool('get_task',{'task_id':S}))                            # cleared when unblocked
ok(tool('update_task',{'task_id':S,'status':'cancelled'}))
assert ok(tool('get_task',{'task_id':S}))['status']=='cancelled'
assert tool('update_task',{'task_id':S,'status':'nope'})[0]==400
ok(tool('update_task',{'task_id':S,'priority':9}))
assert ok(tool('get_task',{'task_id':S}))['priority']==3
assert tool('update_task',{'task_id':S,'checklist':[{'d':True}]})[0]==400
assert tool('create_task',{'title':'x','kind':'bogus'})[0]==400

# ---------------- assign modes
ok(tool('update_task',{'task_id':TT,'status':'done'},mv))
r=ok(tool('get_task',{'task_id':TT}))
assert r['status']=='doing' and r['done_ids']==[MV], r                                 # "all": only MV's part
r=ok(tool('update_task',{'task_id':TT,'status':'done'},me))
assert r['status']=='done' and ok(tool('get_task',{'task_id':TT}))['done_ids']==[MV,ME]
ok(tool('update_task',{'task_id':TT,'status':'todo'}))                                    # reopen: everyone again
assert ok(tool('get_task',{'task_id':TT}))['done_ids']==[]
TF=ok(tool('create_task',{'title':'first wins','kind':'general','visibility':'team','assignee_ids':[MV,ME]}))['task_id']
ok(tool('update_task',{'task_id':TF,'status':'done'},me))
assert ok(tool('get_task',{'task_id':TF}))['status']=='done'
# REST assign endpoint
r=ok(request('POST',f'/api/tasks/{IN}/assign',{'assignee_ids':[ME],'watcher_ids':[MO]},USER))
assert r['kind']=='general' and r['assignee_ids']==[ME] and r['watcher_ids']==[MO]
assert st(IN,me)==200 and st(IN,mo)==200 and st(IN,mv)==403                              # watcher sees, others not
assert request('POST',f'/api/tasks/{IN}/assign',{'assignee_ids':[ME,MV]},USER)[0]==422   # still private
ok(tool('assign_task',{'task_id':PT,'assignee_ids':[MV,ME],'assign_mode':'all'}))
assert request('POST',f'/api/tasks/{PT}/assign',{'assignee_ids':[MO]},USER)[0]==422

# ---------------- sync: new tables, per-row filtering, assignee rights, old clients
pull=lambda tok: ok(request('GET','/api/sync?since=0',token=tok))['changes']
F=nid(); C=nid(); TE=nid(); LK=nid(); TPL=nid(); NEWT=nid(); OLD=nid()
r=ok(request('POST','/api/sync',{
    'project_folders':[{'id':F,'name':'Folder '+sfx,'sort_order':1,'updated_at':1}],
    'tasks':[{'id':NEWT,'title':'from app','kind':'general','visibility':'team','assignee_ids':[ME,MV],'checklist':'[{"t":"x"}]','tags':'a, b','priority':3,'updated_at':1},
             {'id':OLD,'project_id':P,'title':'1.6 client row','status':'todo','priority':1,'updated_at':1,'created_at':1}],
    'task_comments':[{'id':C,'task_id':GT,'body':'synced comment','author_id':999,'updated_at':1}],
    'time_entries':[{'id':TE,'task_id':GT,'started_at':1000000,'ended_at':1000000+1800*1000,'person_id':999,'updated_at':1}],
    'task_links':[{'id':LK,'task_id':NEWT,'depends_on_id':GT,'lag_days':1,'updated_at':1}],
    'task_templates':[{'id':TPL,'name':'Template '+sfx,'body':{'title':'T','checklist':[{'t':'a'}]},'updated_at':1}],
},USER))
assert r['accepted']==7, r
row=ok(request('GET',f'/api/sync/row/tasks/{NEWT}',token=USER))
assert row['kind']=='general' and json.loads(row['assignee_ids'])==[ME,MV] and row['tags']=='a,b' and row['created_by_id']==OWNER
assert json.loads(row['checklist'])[0]['id']
assert ok(request('GET',f'/api/sync/row/tasks/{OLD}',token=USER))['kind']=='project'
c=ok(request('GET',f'/api/sync/row/task_comments/{C}',token=USER))
assert c['author_id']==OWNER and c['project_id'] is None                                   # server sets the author
te=ok(request('GET',f'/api/sync/row/time_entries/{TE}',token=USER))
assert te['person_id']==OWNER and te['seconds']==1800
assert ok(tool('get_task',{'task_id':GT}))['time_spent_sec']==1800                          # recomputed
assert ok(request('GET',f'/api/sync/row/task_links/{LK}',token=USER))['lag_days']==1
# member pull: only the tasks (and children) they can see
pm=pull(mo)
ids={t['id'] for t in pm['tasks']}
assert GT in ids and NEWT in ids and IN in ids and GP not in ids and PT not in ids and OLD not in ids, ids
assert C in {x['id'] for x in pm['task_comments']} and all(x['task_id'] in ids for x in pm['task_comments'])
assert all(x['task_id'] in ids for x in pm['time_entries']) and all(x['task_id'] in ids for x in pm['task_links'])
assert F in {x['id'] for x in pm['project_folders']} and TPL in {x['id'] for x in pm['task_templates']}
pa=pull(ag)
assert {t['project_id'] for t in pa['tasks']}=={P} and TPL not in {x['id'] for x in pa['task_templates']}
assert all(x['task_id'] in {t['id'] for t in pa['tasks']} for x in pa['task_comments'])
pv=pull(mv)
assert PT in {t['id'] for t in pv['tasks']} and GP in {t['id'] for t in pv['tasks']}
# assignee (project viewer) pushes a status change: accepted; a title change: refused
cur=ok(request('GET',f'/api/sync/row/tasks/{PT}',token=mv))
r=ok(request('POST','/api/sync',{'tasks':[{**{k:cur[k] for k in ('project_id','title','priority')},'id':PT,'status':'review','base_rev':cur['rev'],'updated_at':cur['updated_at']+1}]},mv))
assert r['accepted']==1, r
cur=ok(request('GET',f'/api/sync/row/tasks/{PT}',token=mv))
assert cur['status']=='review'
r=ok(request('POST','/api/sync',{'tasks':[{'id':PT,'title':'renamed by viewer','base_rev':cur['rev'],'updated_at':cur['updated_at']+1}]},mv))
assert r['accepted']==0, r
# "all" mode through sync: MV pushes done on NEWT, only their part is recorded
cur=ok(request('GET',f'/api/sync/row/tasks/{NEWT}',token=mv))
ok(request('POST','/api/sync',{'tasks':[{'id':NEWT,'status':'done','base_rev':cur['rev'],'updated_at':cur['updated_at']+1}]},mv))
cur=ok(request('GET',f'/api/sync/row/tasks/{NEWT}',token=USER))
assert cur['status']=='done' and json.loads(cur['done_ids'])==[MV]                         # mode "first" (default) closes it
# comments/folders/time by members
r=ok(request('POST','/api/sync',{'task_comments':[{'id':nid(),'task_id':GP,'body':'sneaky','updated_at':1},
                                                  {'id':nid(),'task_id':GT,'body':'team comment','updated_at':1}],
                                 'project_folders':[{'id':nid(),'name':'member folder','updated_at':1}],
                                 'time_entries':[{'id':nid(),'task_id':GT,'started_at':1,'ended_at':60001,'updated_at':1}]},mo))
assert [x['accepted'] for x in r['results']['task_comments']]==[False,True] and not r['results']['project_folders'][0]['accepted']
assert not r['results']['time_entries'][0]['accepted']                                     # commenting is not working on it
# private task with two assignees via sync → refused with a reason; restricted token cannot create project-less tasks
r=ok(request('POST','/api/sync',{'tasks':[{'id':nid(),'title':'two on private','kind':'general','assignee_ids':[ME,MV],'updated_at':1}]},USER))
assert r['accepted']==0 and 'one assignee' in r['results']['tasks'][0]['reason'], r
assert ok(request('POST','/api/sync',{'tasks':[{'id':nid(),'title':'agent inbox','updated_at':1}]},ag))['accepted']==0
# cycle through sync
r=ok(request('POST','/api/sync',{'task_links':[{'id':nid(),'task_id':GT,'depends_on_id':NEWT,'updated_at':1}]},USER))
assert r['accepted']==0 and 'loop' in r['results']['task_links'][0]['reason'], r

# ---------------- dashboard
now=int(time.time()*1000)//DAY*DAY+12*3600000-DAY*0
sod=now//DAY*DAY
P3=ok(tool('create_project',{'name':'v17 dash '+sfx}))['project_id']
mk=lambda title,**kw: ok(tool('create_task',{'project_id':P3,'title':title,**kw}))['task_id']
over=mk('overdue',due_at=now-2*DAY,priority=1)
today=mk('today',due_at=sod+15*3600000,priority=1)
week=mk('week',due_at=now+3*DAY,priority=0)
do=mk('urgent important',due_at=now+DAY,priority=2)
urgent3=mk('urgent by priority',priority=3)
plan=mk('plan',due_at=now+5*DAY,priority=2)
star=mk('starred',starred=True,priority=1)
dele=mk('delegate',due_at=now+DAY,priority=1)
drop=mk('drop',priority=0)
rev=mk('in review',status='review')
blk=mk('blocked',status='blocked',blocked_reason='parts')
D=q(f'/api/dashboard?tz=UTC&now={now}&limit=500')
ids=lambda k: [t['id'] for t in D[k]]
assert over in ids('overdue') and today in ids('today') and week in ids('week') and over not in ids('today')
assert rev in ids('review') and blk in ids('blocked')
E={k:[t['id'] for t in v] for k,v in D['eisenhower'].items()}
assert do in E['do'] and urgent3 in E['do'] and over not in E['plan']
assert plan in E['plan'] and star in E['plan'] and dele in E['delegate'] and drop in E['drop'] and week in E['drop']
grp=next(g for g in D['important_by_project'] if g['project_id']==P3)
assert len(grp['tasks'])==5 and grp['name'].startswith('v17 dash')
order=[t['id'] for t in grp['tasks']]
assert order[0]==over and order[1]==urgent3, order                                        # overdue → priority desc
assert order.index(do)<order.index(plan)                                                  # same priority: due asc
it=next(t for t in D['overdue'] if t['id']==over)
assert it['overdue'] and it['project_name'].startswith('v17 dash') and 'tokens' in it and 'time_spent_sec' in it
assert D['counts']['overdue']==len(D['overdue']) and D['counts']['do']==len(D['eisenhower']['do'])
# delegated / general / workload
DL=ok(tool('create_task',{'title':'for mv','kind':'general','assignee_ids':[MV],'due_at':now}))['task_id']
D=q(f'/api/dashboard?tz=UTC&now={now}&limit=500')
assert DL in ids('delegated') and DL not in ids('today')                                    # it is MV's, not mine
assert next(w for w in D['workload'] if w['person_id']==MV)['open']>=2
Dm=q(f'/api/dashboard?tz=UTC&now={now}&limit=500',mv)
assert DL in [t['id'] for t in Dm['today']] and DL in [t['id'] for t in Dm['general']] and GP in [t['id'] for t in Dm['general']]
Da=q(f'/api/dashboard?scope=all&tz=UTC&now={now}&limit=500',mo)
alls={t['id'] for k in ('today','overdue','week','general','review','blocked') for t in Da[k]}
assert GP not in alls and PT not in alls
assert request('GET',f'/api/dashboard?person_id={MV}',token=mo)[0]==403
assert ok(tool('get_dashboard',{'scope':'me','person_id':MV,'tz':'UTC'}))['person_id']==MV
plan_r=ok(tool('plan_my_day',{'hours':2,'tz':'UTC'}))
assert plan_r['plan'] and (plan_r['planned_minutes']<=120 or len(plan_r['plan'])==1), plan_r
assert plan_r['plan'][0]['reason']=='عقب‌افتاده'                                          # overdue first
assert blk in [b['task_id'] for b in plan_r['blocked']]

# ---------------- query
Q=lambda s,tok=None: q('/api/tasks/query?'+s,tok)
r=Q(f'project_id={P3}&status=open&limit=3')
assert r['total']==11 and len(r['tasks'])==3
assert Q(f'project_id={P3}&status=open&limit=3&offset=9')['tasks'][0]['id'] in {over,today,week,do,urgent3,plan,star,dele,drop,rev,blk}
assert {t['id'] for t in Q(f'project_id={P3}&priority_min=3')['tasks']}=={urgent3}
assert {t['id'] for t in Q(f'project_id={P3}&starred=1')['tasks']}=={star}
assert {t['id'] for t in Q(f'project_id={P3}&status=blocked,review')['tasks']}=={rev,blk}
assert {t['id'] for t in Q(f'project_id={P3}&due_from={now}&due_to={now+DAY+1}')['tasks']}>={do,dele}
assert Q(f'project_id={P3}&q=delegat')['tasks'][0]['id']==dele
assert {t['id'] for t in Q(f'tag=urgent&project_id={P}')['tasks']}=={S}
assert GP in {t['id'] for t in Q('assignee=me&kind=general',mv)['tasks']}
assert GP not in {t['id'] for t in Q('kind=general',mo)['tasks']}
assert all(t['project_id'] is None for t in Q('project_id=none')['tasks'])
assert Q(f'project_id={P3}&sort=due')['tasks'][0]['id']==over
assert ok(tool('query_tasks',{'project_id':P3,'starred':True}))['total']==1

# ---------------- timer and time totals (+ AI tokens on the task)
TM=mk('timed task')
r=ok(request('POST',f'/api/tasks/{TM}/timer/start',{},USER))
assert r['entry']['running'] and ok(tool('get_task',{'task_id':TM}))['status']=='doing'
r=ok(request('POST',f'/api/tasks/{over}/timer/start',{},USER))
assert r['stopped'] and r['stopped']['task_id']==TM                                        # one running timer per person
assert q('/api/timer')['running']['task_id']==over
assert request('POST',f'/api/tasks/{TM}/timer/stop',{},USER)[0]==409
r=ok(request('POST',f'/api/tasks/{over}/timer/stop',{'note':'done for now'},USER))
assert not r['entry']['running'] and r['entry']['note']=='done for now'
ok(request('POST',f'/api/tasks/{TM}/time',{'seconds':600,'note':'manual'},USER))
ok(request('POST',f'/api/tasks/{TM}/time',{'started_at':now-3600000,'ended_at':now-1800000},USER))
assert request('POST',f'/api/tasks/{TM}/time',{'note':'nothing'},USER)[0]==400
ok(tool('report_usage',{'task_id':TM,'model':'claude-opus-5-5','input_tokens':100,'output_tokens':50},full))
T=q(f'/api/tasks/{TM}/time')
assert T['totals']['seconds']>=2400 and len(T['entries'])==3 and T['ai_tokens']['total']>=150, T
assert T['totals']['by_person'][0]['person_id']==OWNER
assert ok(tool('get_task',{'task_id':TM}))['time_spent_sec']==T['totals']['seconds']
ok(tool('start_timer',{'task_id':PT},mv)); ok(tool('stop_timer',{},mv))
assert request('POST',f'/api/tasks/{PT2}/timer/start',{},mv)[0]==403

# ---------------- dependencies, cycles, chained delay
U1=mk('upstream',due_at=now+5*DAY,estimate_min=60)
D1=mk('downstream',due_at=now+2*DAY,estimate_min=60)
r=ok(request('POST',f'/api/tasks/{D1}/links',{'depends_on_id':U1},USER))
assert r['delay_risk'] and r['delay_risk']>now+5*DAY, r                                   # waits for a task due later
L1=r['link_id']
D2=mk('second hop',due_at=now+7*DAY,estimate_min=60)
ok(tool('link_tasks',{'task_id':D2,'depends_on_id':D1,'lag_days':3}))
assert ok(tool('get_task',{'task_id':D2}))['delay_risk']                                   # D1 finishes ≥ day 5, +3 lag > day 7
assert request('POST',f'/api/tasks/{U1}/links',{'depends_on_id':D2},USER)[0]==422          # loop through the chain
assert request('POST',f'/api/tasks/{U1}/links',{'depends_on_id':U1},USER)[0]==422
links=ok(tool('get_task',{'task_id':D1}))['links']
assert links['depends_on'][0]['task_id']==U1 and links['blocking'][0]['task_id']==D2
ok(tool('update_task',{'task_id':U1,'status':'done'}))                                     # upstream done → risk clears down the chain
assert 'delay_risk' not in ok(tool('get_task',{'task_id':D1})) and 'delay_risk' not in ok(tool('get_task',{'task_id':D2}))
ok(tool('update_task',{'task_id':U1,'status':'todo'}))
assert ok(tool('get_task',{'task_id':D2}))['delay_risk']
ok(tool('update_task',{'task_id':U1,'due_at':now+DAY//2}))                                 # upstream planned earlier: fine again
assert 'delay_risk' not in ok(tool('get_task',{'task_id':D1})) and 'delay_risk' not in ok(tool('get_task',{'task_id':D2}))
ok(tool('update_task',{'task_id':U1,'due_at':now+10*DAY}))
assert ok(tool('get_task',{'task_id':D2}))['delay_risk']
ok(request('DELETE',f'/api/tasks/links/{L1}',token=USER))
assert 'delay_risk' not in ok(tool('get_task',{'task_id':D1})) and 'delay_risk' not in ok(tool('get_task',{'task_id':D2}))
ok(tool('link_tasks',{'task_id':D1,'depends_on_id':U1}))
ok(tool('unlink_tasks',{'task_id':D1,'depends_on_id':U1}))
assert 'delay_risk' not in ok(tool('get_task',{'task_id':D1}))
hist=ok(tool('get_history',{'task_id':D1}))['history']
assert any(h['action']=='delay_risk' for h in hist)
assert request('POST',f'/api/tasks/{PT}/links',{'depends_on_id':PT2},mv)[0]==403          # linking needs edit

# ---------------- project folders and order, people
F1=nid(); F2=nid()
r=ok(request('POST','/api/projects/order',{'folders':[{'id':F1,'name':'Clients','sort_order':1},{'id':F2,'name':'Sub','parent_id':F1}],
    'projects':[{'id':P2,'folder_id':F1,'sort_order':1,'pinned':True},{'id':P,'sort_order':2}]},USER))
assert r['folders']==2 and r['projects']==2
pl=[p['id'] for p in ok(tool('list_projects',{}))['projects']]
assert pl[0]==P2, pl                                                                      # pinned first
assert request('POST','/api/projects/order',{'folders':[{'id':F1,'parent_id':F2}]},USER)[0]==422
r=ok(request('POST','/api/projects/order',{'folders':[{'id':nid(),'name':'member'}],'projects':[{'id':P,'pinned':True}]},me))
assert r['projects']==0 and r['ignored']==2, r                                            # editor: silently ignored
PM=ok(tool('create_project',{'name':'v17 managed '+sfx}))['project_id']
ok(tool('set_project_access',{'user_id':ME,'project_id':PM,'level':'manager'}))
r=ok(request('POST','/api/projects/order',{'projects':[{'id':PM,'sort_order':-5,'folder_id':F1},{'id':P,'pinned':True}]},me))
assert r['projects']==1 and r['ignored']==1, r                                            # manager: own project only, no folder
rowm=ok(request('GET',f'/api/sync/row/projects/{PM}',token=USER))
assert rowm['sort_order']==-5 and rowm['folder_id'] is None
ok(tool('set_project_order',{'projects':[{'id':P,'sort_order':0,'pinned':True},{'id':P2,'pinned':False}]}))
pl=[p['id'] for p in ok(tool('list_projects',{}))['projects']]
assert pl[0]==P, pl
rowp=ok(request('GET',f'/api/sync/row/projects/{P2}',token=USER))
assert rowp['folder_id']==F1 and rowp['pinned']==0
assert F2 in {f['id'] for f in pull(me)['project_folders']}
pp=q('/api/people')
assert {OWNER,ADM,MV,ME,MO} <= {p['id'] for p in pp['people']} and all(p['initials'] for p in pp['people'])
pp=q(f'/api/people?project_id={P}')
assert MV in {p['id'] for p in pp['people']} and MO not in {p['id'] for p in pp['people']} and ADM in {p['id'] for p in pp['people']}

# chunked photo upload onto a member's own general task (no project), then a comment pointing at it
upid=uuid.uuid4().hex; img=b'\xff\xd8\xff\xe0fakejpeg'*10
bd='tm-'+uuid.uuid4().hex
body=(f'--{bd}\r\nContent-Disposition: form-data; name="upload_id"\r\n\r\n{upid}\r\n--{bd}\r\nContent-Disposition: form-data; name="index"\r\n\r\n0\r\n'
      f'--{bd}\r\nContent-Disposition: form-data; name="chunk"; filename="c"\r\nContent-Type: application/octet-stream\r\n\r\n').encode()+img+f'\r\n--{bd}--\r\n'.encode()
ok(request('POST','/api/upload/chunk',body,mo,content_type='multipart/form-data; boundary='+bd))
r=ok(request('POST','/api/upload/finish',{'upload_id':upid,'total':1,'name':'site.jpg','target':'attachment','task_id':MT,'kind':'photo','mime':'image/jpeg'},mo))
assert r['kind']=='photo', r
ok(tool('add_task_comment',{'task_id':MT,'kind':'photo','attachment_id':r['attachment_id'],'body':'photo'},mo))
assert request('GET',f"/api/attachments/{r['attachment_id']}",token=mv,raw=True)[0]==403
assert request('GET',f"/api/attachments/{r['attachment_id']}",token=mo,raw=True)[0]==200
assert r['attachment_id'] in {x['id'] for x in pull(mo)['attachments']}

# MCP tool list carries the new tools
names={t['name'] for t in q('/api/tools')['tools']}
assert {'get_dashboard','query_tasks','assign_task','add_task_comment','list_task_comments','log_time','start_timer','stop_timer',
        'link_tasks','unlink_tasks','set_project_order','plan_my_day'} <= names
assert {'from mo','synced comment','team comment'} <= {c['body'] for c in ok(tool('list_task_comments',{'task_id':GT}))['comments']}
print('V17 CORE OK')
