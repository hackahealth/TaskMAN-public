"""V2 proposals: global numbering, immutable versions, optimistic edits, ACL and one-time human conversion."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split('USER=ok(')[0])
import concurrent.futures as futures
request('POST','/api/setup',{'setup_key':'setupkey123','username':'yaghoob','password':'secret123'})
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
sfx=uuid.uuid4().hex[:8]
p=ok(tool('create_project',{'name':'Proposal hub '+sfx}))['project_id']
q=ok(tool('create_project',{'name':'Proposal isolation '+sfx}))['project_id']
a=ok(request('POST','/api/agents',{'name':'proposal-model-'+sfx,'kind':'gpt','scopes':['read','write'],'project_ids':[p]},USER))['token']
def save(pid=p,**fields): return ok(tool('save_proposal',{'project_id':pid,'title':'Solar offer '+sfx,'kind':'PF',**fields}))['proposal']
def get(pid=p,tok=USER): return ok(tool('list_proposals',{'project_id':pid,'limit':100},tok))['proposals']
# Existing file codes predate the offer registry. The allocator must skip them globally.
flegacy=ok(tool('write_file',{'project_id':q,'path':'legacy-offer-'+sfx+'.txt','content':'Legacy financial proposal '+sfx}))['file_id']
legacycode='TAPIK-PF-'+str(time.gmtime().tm_year)+'-LEGACY-'+sfx
ok(tool('set_file_info',{'file_id':flegacy,'doc_code':legacycode}))
first=save();assert first['number']!=legacycode
# A second file in another project cannot reuse that legacy code, even with restricted token.
fcollision=ok(tool('write_file',{'project_id':p,'path':'collision-'+sfx+'.txt','content':'Second distinct offer '+sfx}))['file_id']
collision=tool('set_file_info',{'file_id':fcollision,'doc_code':legacycode},a)
assert collision[0]==409 and 'legacy-offer' not in json.dumps(collision[1])
# File rows are server-managed and cannot bypass document numbering through offline sync.
rows=ok(request('GET','/api/sync?since=0',token=USER))['changes']['files']
collisionrow=next(x for x in rows if x['id']==fcollision)
synced=ok(request('POST','/api/sync',{'files':[{'id':fcollision,'project_id':p,'base_rev':collisionrow['rev'],'doc_code':legacycode}]},USER))
assert synced['accepted']==0, synced
assert not synced['results'], synced
# Reserve the allocator's next candidate as an existing file; the next generated offer skips it.
nextnum=first['number'].rsplit('-',1)[0]+'-'+str(int(first['number'].rsplit('-',1)[1])+1).zfill(5)
fnext=ok(tool('write_file',{'project_id':q,'path':'next-number-'+sfx+'.txt','content':'Existing numbered document '+sfx}))['file_id']
ok(tool('set_file_info',{'file_id':fnext,'doc_code':nextnum}))
assert save()['number']!=nextnum
# Numbers are assigned under the owner transaction, across hubs and parallel requests.
with futures.ThreadPoolExecutor(max_workers=6) as pool:
    offers=list(pool.map(lambda n:save(p if n%2 else q,amount='1234567890.1234'),range(6)))
assert len({r['number'] for r in offers})==6
assert all(r['number'].startswith('TAPIK-PF-') and int(r['version'])==1 for r in offers)
assert save(kind='PR')['number'].startswith('TAPIK-PR-')
r=save(amount='500.1200',currency='IRR',client_name='Customer '+sfx,description='Design and supply')
rid=r['id']
canonical=ok(tool('write_file',{'project_id':p,'path':'canonical-'+sfx+'.txt','content':'Canonical offer '+sfx}))['file_id']
assert tool('set_file_info',{'file_id':canonical,'doc_code':r['number']})[0]==409
ok(tool('set_file_info',{'file_id':canonical,'doc_code':r['number'],'proposal_id':rid}))
assert tool('set_file_info',{'file_id':fcollision,'doc_code':r['number'],'proposal_id':rid})[0]==409
assert tool('plan_document',{'project_id':q,'doc_code':r['number'],'proposal_id':rid})[0] in (403,422)
# Planned rows are a canonical placeholder; linking the real file transfers the reservation atomically.
plannedproposal=save()
planned=ok(tool('plan_document',{'project_id':p,'doc_code':plannedproposal['number'],'proposal_id':plannedproposal['id']}))['file_id']
real=ok(tool('write_file',{'project_id':p,'path':'planned-real-'+sfx+'.txt','content':'Final planned offer '+sfx}))['file_id']
merged=ok(tool('set_file_info',{'file_id':real,'doc_code':plannedproposal['number']}))
assert merged['merged_planned']==planned

assert tool('save_proposal',{'id':rid,'base_version':0,'title':'stale'})[0]==409
# Same base edited concurrently: exactly one success, previous document remains immutable.
with futures.ThreadPoolExecutor(max_workers=2) as pool:
    results=list(pool.map(lambda title:tool('save_proposal',{'id':rid,'base_version':1,'title':title}),['offer A','offer B']))
assert sorted(x[0] for x in results)==[200,409],results
r=next(x[1]['proposal'] for x in results if x[0]==200)
assert int(r['version'])==2 and r['amount']=='500.1200'
h=ok(tool('proposal_history',{'proposal_id':rid}))['versions']
assert [int(x['version']) for x in h]==[2,1]
assert h[-1]['snapshot']['title']=='Solar offer '+sfx
# Both documented identifier fields update the same draft; conflicting identities/hubs fail.
aliased=ok(tool('save_proposal',{'proposal_id':rid,'base_version':2,'amount':None}))['proposal']
assert aliased['id']==rid and int(aliased['version'])==3 and aliased['amount'] is None
assert tool('save_proposal',{'id':rid,'proposal_id':offers[0]['id'],'base_version':3})[0]==422
assert tool('save_proposal',{'id':rid,'project_id':q,'base_version':3})[0]==422
r=aliased
assert tool('save_proposal',{'project_id':p,'title':'invalid','amount':'1e5'})[0]==422
assert tool('save_proposal',{'project_id':p,'title':'negative','amount':'-1'})[0]==422
# Agent cannot enter human issue/accept states or convert even with the correct proposal id.
assert tool('transition_proposal',{'proposal_id':rid,'base_version':3,'status':'issued'},a)[0]==403
assert tool('convert_proposal',{'proposal_id':rid,'base_version':3},a)[0]==403
assert tool('convert_proposal',{'proposal_id':rid,'base_version':3})[0]==409
for status in ['issued','sent','negotiating','won']:
    r=ok(tool('transition_proposal',{'proposal_id':rid,'base_version':int(r['version']),'status':status}))['proposal']
assert tool('save_proposal',{'id':rid,'base_version':r['version'],'title':'mutating issued terms'})[0]==409
assert tool('transition_proposal',{'proposal_id':rid,'base_version':r['version'],'status':'draft'})[0]==409
# Two concurrent conversion attempts create exactly one project; retry with the original version is idempotent.
with futures.ThreadPoolExecutor(max_workers=2) as pool:
    converted=list(pool.map(lambda _:ok(tool('convert_proposal',{'proposal_id':rid,'base_version':int(r['version'])})),range(2)))
assert len({x['project_id'] for x in converted})==1
assert sum(bool(x.get('already_converted')) for x in converted)==1
newpid=converted[0]['project_id']
assert ok(tool('convert_proposal',{'proposal_id':rid,'base_version':int(r['version'])}))['project_id']==newpid
context=ok(tool('get_project_context',{'project_id':newpid}))
assert context['project']['client_name']=='Customer '+sfx
assert r['number'] in context['project']['description']
assert any(x['id']==rid and x['converted_project_id']==newpid for x in get())
# Restricted agent cannot list another hub, read history or mutate by guessing ids.
secret=next(x for x in offers if x['project_id']==q)
assert tool('list_proposals',{'project_id':q},a)[0]==403
assert tool('proposal_history',{'proposal_id':secret['id']},a)[0]==403
assert tool('save_proposal',{'id':secret['id'],'base_version':1,'title':'hijack'},a)[0]==403
assert all(x['project_id']==p for x in ok(tool('list_proposals',{},a))['proposals'])
# Viewers may read, never write; editors still need the explicit project-creation permission to convert.
def member(label,level,create):
    username='proposal-'+label+'-'+sfx
    ok(tool('save_user',{'username':username,'password':'strong-pass-123','projects':[{'project_id':p,'level':level}],
        'permissions':{'create_project':create,'modules':['projects','documents'],'agents':None}}))
    return ok(request('POST','/api/login',{'username':username,'password':'strong-pass-123'}))['token']
viewer=member('viewer','viewer',False)
assert ok(tool('list_proposals',{'project_id':p},viewer))['proposals']
assert tool('save_proposal',{'project_id':p,'title':'viewer edit'},viewer)[0]==403
editor=member('editor','editor',False)
r2=save()
for status in ['issued','sent','won']:
    r2=ok(tool('transition_proposal',{'proposal_id':r2['id'],'base_version':int(r2['version']),'status':status}))['proposal']
assert tool('convert_proposal',{'proposal_id':r2['id'],'base_version':int(r2['version'])},editor)[0]==403
assert next(x for x in get() if x['id']==r2['id'])['converted_project_id'] is None
# Pagination is bounded and explicit.
page=ok(tool('list_proposals',{'project_id':p,'limit':1}));assert len(page['proposals'])==1 and page['has_more'] and page['next_offset']==1
print('PROPOSAL HUB OK')
