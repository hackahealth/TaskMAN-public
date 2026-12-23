"""3.0 portal: separate contract/finance/approve/request permissions, statement approval, document request negotiation."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split('USER=ok(')[0])
request('POST','/api/setup',{'setup_key':'setupkey123','username':'yaghoob','password':'secret123'})
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
sfx=uuid.uuid4().hex[:6].upper(); AI='portal-model-'+sfx
p=ok(tool('create_project',{'name':'Portal '+sfx,'code':'P'+sfx}))['project_id']
other=ok(tool('create_project',{'name':'Isolation '+sfx}))['project_id']
agent=ok(request('POST','/api/agents',{'name':AI,'kind':'gpt','scopes':['read','write'],'project_ids':[p]},USER))['token']
T=lambda n,**k: ok(tool(n,k))
def fails(want,n,tok=USER,/,**k):
    r=tool(n,k,tok); assert r[0]==want,(n,k,r)
SEEN=[]
def P(method,path,body=None,tok=None):
    r=request(method,'/portal/api/'+path,body,tok); SEEN.append(json.dumps(r[1],ensure_ascii=False)); return r
def person(name,pid=p,**k):
    r=T('portal_save_user',email=name+sfx.lower()+'@example.ir',first_name=name,password='portal-pass-1',project_id=pid,role='viewer',**k)
    return r['portal_user_id'],ok(P('POST','login',{'email':name+sfx.lower()+'@example.ir','password':'portal-pass-1'}))['session']
_,plain=person('plain'); _,terms=person('terms',sections=['contract']); _,money=person('money',sections=['finance'])
bid,boss=person('boss',sections=['approve','contract','requests']); _,out=person('out',other,sections=['contract','finance','approve','requests'])
c=T('save_contract',project_id=p,title='Plant '+sfx,kind='design',client_name='Client '+sfx,amount='1000000',currency='IRR',vat_pct=10,scope='SCOPE-TEXT',sign_at='2026-12-01',start_at='2026-12-05')['contract']; cid=c['id']
r=T('save_contract_pricing',contract_id=cid,base_version=c['version'],pricing='unit')
r=T('save_contract_items',contract_id=cid,base_version=r['version'],items=[{'title':'A','unit_rate':'1000000','manual_pct':50}])

# What each person sees; a draft contract does not exist for the portal.
CT=f'projects/{p}/contracts'
assert P('GET',CT,None,plain)[0]==403 and P('GET',CT,None,out)[0]==404 and P('GET',CT)[0]==401
assert ok(P('GET',CT,None,boss))['contracts']==[]
T('transition_contract',contract_id=cid,base_version=r['version'],status='active')
x=ok(P('GET',CT,None,terms))['contracts'][0]; assert x['scope']=='SCOPE-TEXT' and 'finance' not in x and x['obligations'],x
x=ok(P('GET',CT,None,money)); assert 'scope' not in x['contracts'][0] and x['contracts'][0]['finance']['totals']['amount']=='1000000' and not x['can_approve'],x
assert ok(P('GET',f'projects/{p}',None,boss))['sections']==['contract','finance','approve','requests'], 'approving includes seeing the money'

# Statement: hidden as a draft, answered once, only by the person with the permission and only at the version seen.
s=T('save_statement',contract_id=cid)['statement']; SP='statements/'+s['id']
assert P('GET',SP,None,boss)[0]==404 and P('POST',SP+'/answer',{'approve':True,'version':s['version']},boss)[0]==404
s=T('transition_statement',statement_id=s['id'],base_version=s['version'],status='submitted'); assert 'mail' in s; s=s['statement']
x=ok(P('GET',SP,None,boss)); assert x['can_answer'] and x['totals']['net']=='550000' and x['lines'][0]['current']=='500000',x
assert not ok(P('GET',SP,None,money))['can_answer']
for tok,want in ((plain,403),(terms,403),(out,404)): assert P('GET',SP,None,tok)[0]==want
yes={'approve':True,'version':x['version']}
for tok,want in ((plain,403),(money,403),(out,404)): assert P('POST',SP+'/answer',yes,tok)[0]==want
assert P('POST',SP+'/answer',{'approve':False,'version':x['version']},boss)[0]==422
assert P('POST',SP+'/answer',{'approve':'false','version':x['version']},boss)[0]==422, 'only a real true approves'
assert P('POST',SP+'/answer',{**yes,'version':x['version']-1},boss)[0]==409
x=ok(P('POST',SP+'/answer',{'approve':False,'note':'fix A','version':x['version']},boss)); assert x['answer']['note']=='fix A' and not x['can_answer']
s=T('get_statement',statement_id=s['id'])['statement']; assert s['status']=='rejected' and s['client_name']=='boss',s
for to in ('draft','submitted'): s=T('transition_statement',statement_id=s['id'],base_version=s['version'],status=to)['statement']
ok(P('POST',SP+'/answer',{'approve':True,'version':s['version']},boss))
assert P('POST',SP+'/answer',{'approve':True,'version':s['version']},boss)[0]==409
s=T('get_statement',statement_id=s['id'])['statement']; assert s['status']=='approved',s
i=T('save_invoice',statement_id=s['id'])['invoice']
assert P('POST',f"invoices/{i['id']}/link",{},money)[0]==404 and not ok(P('GET',CT,None,money))['contracts'][0]['finance']['invoices']
i=T('transition_invoice',invoice_id=i['id'],base_version=i['version'],status='issued')['invoice']
assert ok(P('GET',CT,None,money))['contracts'][0]['finance']['invoices'][0]['number']==i['number']
import os,urllib.request,urllib.error
B=os.environ.get('B','http://127.0.0.1:8080')
def page(u):
    try: r=urllib.request.urlopen(B+'/portal/'+u); return r.status,r.read().decode()
    except urllib.error.HTTPError as e: return e.code,e.read().decode()
assert P('POST',f"invoices/{i['id']}/link",{},terms)[0]==403
u=ok(P('POST',f"invoices/{i['id']}/link",{},money))['url']; k,h=page(u); assert k==200 and i['number'] in h; SEEN.append(h)
assert page(u[:-1]+('0' if u[-1]!='0' else '1'))[0]==403 and page(u.replace('/invoices/','/statements/'))[0]==403
k,h=page(ok(P('POST',SP+'/link',{},money))['url']); assert k==200; SEEN.append(h)

# Document request: offer, counter-offer, agreement, then the MDL and the contract.
RQ=f'projects/{p}/requests'
assert P('GET',RQ,None,money)[0]==403 and P('POST',RQ,{'title':'x'},out)[0]==404 and P('POST',RQ,{'title':' '},boss)[0]==422
q=ok(P('POST',RQ,{'title':'Shading study','description':'east side','needed_at':'2027-02-01','contract_id':'junk'},boss))['requests'][0]; assert q['number']=='DRQ-001' and q['state']=='open',q
A=lambda b,tok=boss: P('POST','requests/'+q['id']+'/answer',b,tok)
assert A({'action':'accept','version':1})[0]==409 and A({'action':'offer','amount':'1','version':1})[0]==422
fails(403,'answer_document_request',agent,request_id=q['id'],base_version=1,action='offer',amount='100')
fails(422,'answer_document_request',request_id=q['id'],base_version=1,action='offer',amount='-1')
fails(422,'answer_document_request',request_id=q['id'],base_version=1,action='decline')
fails(409,'add_requested_document',request_id=q['id'],doc_code='X-1')
v=T('answer_document_request',request_id=q['id'],base_version=1,action='offer',amount='90000',days=10)['request']['version']
assert A({'action':'counter','amount':'70000','version':1})[0]==409 and A({'action':'counter','amount':'70000','version':v},out)[0]==404
q=ok(A({'action':'counter','amount':'70000','note':'less','version':v}))['requests'][0]; assert q['state']=='countered' and q['terms'][-1]['days']==10 and q['terms'][0]['by'] is None,q
assert A({'action':'accept','version':q['version']})[0]==409, 'the client cannot accept its own counter-offer'
v=T('answer_document_request',request_id=q['id'],base_version=q['version'],action='accept')['request']; assert v['status']=='agreed'
assert A({'action':'cancel','version':v['version']})[0]==409
fails(403,'add_requested_document',agent,request_id=q['id'],doc_code='X-1')
d=T('add_requested_document',request_id=q['id'],doc_code=f'P{sfx}-SH-001',discipline='EL',type='drawing'); assert d['contract_item'] and d['request']['file_id'],d
fails(409,'add_requested_document',request_id=q['id'],doc_code='X-2')
it=T('get_contract_pricing',contract_id=cid)['items']; assert any(z['file_id']==d['request']['file_id'] and z['unit_rate']=='70000' for z in it),it
assert any(z['code']==f'P{sfx}-SH-001' for z in ok(P('GET',f'projects/{p}/documents',None,boss))['documents'])
assert T('list_document_requests',project_id=p)['requests'][0]['status']=='agreed'; fails(403,'list_document_requests',agent,project_id=other)
ok(P('POST',RQ,{'title':'Second'},boss)); q=ok(P('GET',RQ,None,boss))['requests'][0]; assert ok(A({'action':'cancel','version':q['version']}))['requests'][0]['state']=='cancelled'

# Permissions stay when omitted, end when removed; nothing about our side leaks.
T('portal_save_user',id=bid,project_id=p,role='reviewer'); assert P('GET',RQ,None,boss)[0]==200
T('portal_save_user',id=bid,project_id=p,role='reviewer',sections=[]); assert P('GET',RQ,None,boss)[0]==403 and P('GET',SP,None,boss)[0]==403
assert 'junk' not in str(T('portal_list_users',project_id=p))
for text in SEEN:
    for w in ('yaghoob',AI,'taskman','"agent','model','token'): assert w.lower() not in text.lower(),('LEAK',w,text[:400])
print('PASS v30 portal')
