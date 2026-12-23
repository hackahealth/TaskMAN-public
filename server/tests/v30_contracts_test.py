"""3.0 contracts: numbering, calculated due dates, versions, human-only steps, ACL, digest, tasks and backup."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split('USER=ok(')[0])
import concurrent.futures as futures, datetime
request('POST','/api/setup',{'setup_key':'setupkey123','username':'yaghoob','password':'secret123'})
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
sfx=uuid.uuid4().hex[:8]
p=ok(tool('create_project',{'name':'Contracts '+sfx}))['project_id']
q=ok(tool('create_project',{'name':'Contracts isolation '+sfx}))['project_id']
agent=ok(request('POST','/api/agents',{'name':'contract-model-'+sfx,'kind':'gpt','scopes':['read','write'],'project_ids':[p]},USER))['token']
TEHRAN=datetime.timezone(datetime.timedelta(hours=3,minutes=30))
def day(ms): return datetime.datetime.fromtimestamp(ms/1000,TEHRAN).strftime('%Y-%m-%d')
def save(tok=USER,**f): return ok(tool('save_contract',f,tok))
def obl(r,title): return next(o for o in r['obligations'] if title in o['title'])
def step(r,status,tok=USER): return tool('transition_contract',{'contract_id':r['contract']['id'],'base_version':r['contract']['version'],'status':status},tok)

# Creation: server number, starting obligations of the kind, client from the project parties.
company=ok(tool('save_company',{'name':'Client company '+sfx}))['company']['id']
ok(tool('set_project_parties',{'project_id':p,'parties':{'client':{'company_id':company}}}))
r=save(project_id=p,title='Design '+sfx,kind='design',amount='1500000000.5',currency='IRR',advance_pct='20',vat_pct=10)
c=r['contract']; cid=c['id']
assert '-CTR-' in c['number'] and c['status']=='draft' and c['version']==1 and c['amount']=='1500000000.5000'
assert c['company_id']==company and c['client_name']=='Client company '+sfx, c
assert 'user_id' not in c and len(r['obligations'])==8
assert all(o['due_at'] is None for o in r['obligations'])
with futures.ThreadPoolExecutor(max_workers=5) as pool:
    numbers=[x['contract']['number'] for x in pool.map(lambda n:save(project_id=q,title='Parallel %d %s'%(n,sfx)),range(5))]
assert len(set(numbers+[c['number']]))==6
manual=save(project_id=p,title='Client numbered',number='cl-'+sfx+'-1')['contract']
assert manual['number']=='CL-'+sfx.upper()+'-1'
assert tool('save_contract',{'project_id':q,'title':'Same number','number':'CL-'+sfx+'-1'})[0]==409

# Invalid input never reaches the database.
for bad in [{'amount':'-1'},{'amount':'1e5'},{'vat_pct':'101'},{'pay_days':-1},{'duration_months':'x'},{'kind':'none'},{'start_at':'2026-05-01','end_at':'2026-04-01'}]:
    assert tool('save_contract',{'project_id':p,'title':'bad',**bad})[0]==422,bad

# Due dates: sign / start / end bases, working days (Thursday and Friday off), Jalali months, extension.
r=save(contract_id=cid,base_version=1,sign_at='2026-03-25',start_at='2026-04-01',duration_months=6)
assert day(r['contract']['effective_end_at'])=='2026-10-03',day(r['contract']['effective_end_at']) # 1405/01/12 + 6 months - 1 day = 1405/07/11
assert day(obl(r,'پیش‌پرداخت')['due_at'])=='2026-04-01' # Wed + 5 working days: Sat Sun Mon Tue Wed
assert day(obl(r,'نماینده')['due_at'])=='2026-03-28'
assert day(obl(r,'اطلاعات پایه')['due_at'])=='2026-04-01'
assert day(obl(r,'مدارک نهایی')['due_at'])=='2026-10-03'
r=save(contract_id=cid,base_version=2,extension_days=10)
assert day(obl(r,'مدارک نهایی')['due_at'])=='2026-10-13'
r=save(contract_id=cid,base_version=3,end_at='2026-12-01')
assert day(r['contract']['effective_end_at'])=='2026-12-01'
r=save(contract_id=cid,base_version=4,end_at=None)
assert day(r['contract']['effective_end_at'])=='2026-10-13'
# Month ends: 31 of a 31-day month + 6 months falls on the last day of a 30-day month.
m=save(project_id=p,title='Month end',start_at='2026-04-20',duration_months=6)['contract'] # 1405/01/31 -> 1405/07/30 - 1
assert day(m['effective_end_at'])=='2026-10-21',day(m['effective_end_at'])

# Optimistic versions: one of two concurrent edits wins, history is immutable.
assert tool('save_contract',{'contract_id':cid,'title':'no version'})[0]==409
with futures.ThreadPoolExecutor(max_workers=2) as pool:
    res=list(pool.map(lambda t:tool('save_contract',{'contract_id':cid,'base_version':5,'title':t}),['A '+sfx,'B '+sfx]))
assert sorted(x[0] for x in res)==[200,409],res
h=ok(tool('contract_history',{'contract_id':cid}))['versions']
assert [v['version'] for v in h][::-1]==list(range(1,7)) or [int(v['version']) for v in h]==[6,5,4,3,2,1]
assert h[-1]['snapshot']['contract']['title']=='Design '+sfx and len(h[-1]['snapshot']['obligations'])==8

# An AI drafts, a person decides.
d=save(agent,project_id=p,title='Drafted by AI '+sfx)
assert step(d,'active',agent)[0]==403
r=ok(tool('get_contract',{'contract_id':cid}))
assert step(r,'completed')[0]==409
assert step(save(project_id=p,title='Unsigned'),'active')[0]==422
r=ok(step(r,'active'))
assert tool('save_contract',{'contract_id':cid,'base_version':r['contract']['version'],'amount':'1'},agent)[0]==403
assert tool('save_contract',{'contract_id':cid,'base_version':r['contract']['version'],'number':'X-'+sfx})[0]==409
o=obl(r,'پیش‌پرداخت')
def so(tok=USER,**f): return tool('save_contract_obligation',{'contract_id':cid,'base_version':ok(tool('get_contract',{'contract_id':cid}))['contract']['version'],**f},tok)
assert so(agent,obligation_id=o['id'],title='changed')[0]==403
assert so(agent,obligation_id=o['id'],delete=True)[0]==403
assert so(agent,title='new one')[0]==403
assert so(agent,obligation_id=o['id'],status='done')[0]==403
r=ok(so(agent,obligation_id=o['id'],note='Letter sent'))
assert obl(r,'پیش‌پرداخت')['note']=='Letter sent' and obl(r,'پیش‌پرداخت')['due_workdays'] is True

# People confirm with evidence from the same project only.
own=ok(tool('write_file',{'project_id':p,'path':'receipt-'+sfx+'.txt','content':'receipt '+sfx}))['file_id']
foreign=ok(tool('write_file',{'project_id':q,'path':'foreign-'+sfx+'.txt','content':'foreign '+sfx}))['file_id']
assert so(obligation_id=o['id'],status='done',evidence_file_id=foreign)[0]==422
r=ok(so(obligation_id=o['id'],status='done',evidence_file_id=own))
assert obl(r,'پیش‌پرداخت')['status']=='done' and obl(r,'پیش‌پرداخت')['done_at'] and not obl(r,'پیش‌پرداخت')['overdue']
r=ok(so(title='Fixed '+sfx,owner='us',clause='9-1',fixed_due_at='2026-01-10'))
fixed=obl(r,'Fixed '+sfx)
assert day(fixed['due_at'])=='2026-01-10' and fixed['overdue'] and fixed['sort_order'] in (9,'9')
tmp=ok(so(title='Temporary'))['obligation_id']
assert all(x['id']!=tmp for x in ok(so(obligation_id=tmp,delete=True))['obligations'])
assert so(obligation_id=str(uuid.uuid4()),note='x')[0]==404

# Deadlines, list counters and the daily report agree.
dl=ok(tool('list_contract_deadlines',{'project_id':p,'days':0}))['deadlines']
assert dl[0]['obligation_id']==fixed['id'] and dl[0]['overdue'] and dl==sorted(dl,key=lambda x:x['due_at'])
assert all(x['contract_id']==cid for x in dl) # drafts have no deadlines
row=next(x for x in ok(tool('list_contracts',{'project_id':p}))['contracts'] if x['id']==cid)
assert row['overdue_obligations']==sum(x['type']=='obligation' for x in dl) and 'scope' not in row
dig=ok(tool('get_daily_digest',{'project_id':p}))
assert dig['projects'][0]['contract_deadlines'] and c['number'] in dig['text']

# One task per obligation.
with futures.ThreadPoolExecutor(max_workers=2) as pool:
    ts=list(pool.map(lambda _:ok(tool('create_contract_obligation_task',{'contract_id':cid,'obligation_id':fixed['id']})),range(2)))
assert ts[0]['task_id']==ts[1]['task_id'] and sorted(t['created'] for t in ts)==[False,True]
assert int(ok(tool('get_task',{'task_id':ts[0]['task_id']})).get('task',{}).get('due_at') or 0) in (0,fixed['due_at'])

# From a won proposal.
offer=ok(tool('save_proposal',{'project_id':p,'title':'Offer '+sfx,'amount':'77','currency':'USD','client_name':'Offer client'}))['proposal']
assert tool('save_contract',{'proposal_id':offer['id']})[0]==409
for s in ['issued','sent','won']:
    offer=ok(tool('transition_proposal',{'proposal_id':offer['id'],'base_version':int(offer['version']),'status':s}))['proposal']
won=save(proposal_id=offer['id'])['contract']
assert won['title']=='Offer '+sfx and won['amount']=='77.0000' and won['currency']=='USD' and won['client_name']=='Offer client' and won['project_id']==p

# Kinds: workspace override, custom kind, hidden and reset.
key='k'+sfx
ok(tool('save_contract_kind',{'key':key,'title':'Custom','obligations':[{'title':'Only one','owner':'client','due_base':'start','due_days':2}]}))
assert [o['title'] for o in save(project_id=p,title='Custom kind',kind=key)['obligations']]==['Only one']
assert tool('save_contract_kind',{'key':key,'title':'x','obligations':[{'title':'t','owner':'nobody'}]})[0]==422
ok(tool('save_contract_kind',{'key':'om','hidden':True}))
assert tool('save_contract',{'project_id':p,'title':'hidden','kind':'om'})[0]==422
assert 'om' in [k['key'] for k in ok(tool('save_contract_kind',{'key':'om','reset':True}))['kinds']]
assert key not in [k['key'] for k in ok(tool('save_contract_kind',{'key':key,'reset':True}))['kinds']]
assert tool('save_contract_kind',{'key':'general','hidden':True})[0]==422

# Access: other projects, viewers and members without the contracts module.
other=ok(tool('list_contracts',{'project_id':q}))['contracts'][0]['id']
for name,args in [('get_contract',{}),('contract_history',{}),('save_contract',{'base_version':1,'title':'x'})]:
    assert tool(name,{'contract_id':other,**args},agent)[0]==403,name
assert {x['project_id'] for x in ok(tool('list_contracts',{},agent))['contracts']}=={p}
assert all(x['project_id']==p for x in ok(tool('list_contract_deadlines',{},agent))['deadlines'])
def member(label,level,modules):
    name='contract-'+label+'-'+sfx
    ok(tool('save_user',{'username':name,'password':'strong-pass-123','projects':[{'project_id':p,'level':level}],'permissions':{'create_project':False,'modules':modules,'agents':None}}))
    return ok(request('POST','/api/login',{'username':name,'password':'strong-pass-123'}))['token']
viewer=member('viewer','viewer',['projects','contracts'])
assert ok(tool('get_contract',{'contract_id':cid},viewer))['contract']['id']==cid
assert tool('save_contract',{'project_id':p,'title':'viewer'},viewer)[0]==403
nomod=member('nomod','editor',['projects','documents','tasks','reports'])
for name in ['list_contracts','list_contract_deadlines','list_contract_kinds']: assert tool(name,{},nomod)[0]==403,name
assert 'contract_deadlines' not in json.dumps(ok(tool('get_daily_digest',{'project_id':p},nomod))) or not ok(tool('get_daily_digest',{'project_id':p},nomod))['projects'][0]['contract_deadlines']

# A project archive restores contracts as independent copies.
archive=ok(request('GET',f'/api/projects/{p}/backup',token=USER,raw=True))
restored=ok(upload('/api/backups/restore','contracts.zip',archive,USER))['project_id']
copies=ok(tool('list_contracts',{'project_id':restored,'limit':100}))['contracts']
assert len(copies)==len(ok(tool('list_contracts',{'project_id':p,'limit':100}))['contracts'])
copy=next(x for x in copies if x['number'].startswith(c['number']+'-R-'))
full=ok(tool('get_contract',{'contract_id':copy['id']}))
assert copy['id']!=cid and obl(full,'پیش‌پرداخت')['evidence_file_id'] not in (None,own)

r=ok(step(ok(tool('get_contract',{'contract_id':cid})),'terminated'))
assert tool('save_contract',{'contract_id':cid,'base_version':r['contract']['version'],'title':'x'})[0]==409
assert so(obligation_id=fixed['id'],note='x')[0]==409
print('V30 CONTRACTS OK')
