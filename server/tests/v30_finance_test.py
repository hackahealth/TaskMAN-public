"""3.0 finance: progress statements, invoices, receipts and cheques, advance and retention, customer balance."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split('USER=ok(')[0])
import threading
request('POST','/api/setup',{'setup_key':'setupkey123','username':'yaghoob','password':'secret123'})
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
sfx=uuid.uuid4().hex[:6].upper()
p=ok(tool('create_project',{'name':'Finance '+sfx}))['project_id']
other=ok(tool('create_project',{'name':'Isolation '+sfx}))['project_id']
agent=ok(request('POST','/api/agents',{'name':'fin-model-'+sfx,'kind':'gpt','scopes':['read','write'],'project_ids':[p]},USER))['token']
T=lambda n,**k: ok(tool(n,k))
def fails(want,n,tok=USER,/,**k):
    r=tool(n,k,tok); assert r[0]==want,(n,k,r)
client='Client '+sfx
c=T('save_contract',project_id=p,title='Plant '+sfx,kind='design',client_name=client,amount='1000000',currency='IRR',advance_pct=20,retention_pct=10,vat_pct=10,pay_days=10,sign_at='2026-12-01',start_at='2026-12-05')['contract']; cid=c['id']
r=T('save_contract_pricing',contract_id=cid,base_version=c['version'],pricing='unit')
r=T('save_contract_items',contract_id=cid,base_version=r['version'],items=[{'title':'A','unit_rate':'600000','manual_pct':50},{'title':'B','unit_rate':'400000'}]); ia,ib=r['item_ids']
fails(409,'save_statement',contract_id=cid)
v=T('transition_contract',contract_id=cid,base_version=r['version'],status='active')['contract']['version']
def progress(a,b):
    global v
    v=T('save_contract_items',contract_id=cid,base_version=v,items=[{'id':ia,'manual_pct':a},{'id':ib,'manual_pct':b}])['version']
def st(s,to,**k): return T('transition_statement',statement_id=s['id'],base_version=s['version'],status=to,**k)['statement']
def inv(i,to): return T('transition_invoice',invoice_id=i['id'],base_version=i['version'],status=to)
def acc(): return T('get_contract_account',contract_id=cid)

# An advance paid by cheque counts only after the cheque clears.
fails(403,'save_receipt',agent,contract_id=cid,amount='1',is_advance=True)
fails(422,'save_receipt',contract_id=cid,amount='200000',method='cheque')
fails(422,'save_receipt',contract_id=cid,amount='200000.5')
adv=T('save_receipt',contract_id=cid,amount='200000',method='cheque',cheque_due_at='2026-12-20',ref='CH-1',is_advance=True)['receipt']
assert adv['cheque_status']=='pending' and acc()['advance']['received']=='0' and acc()['totals']['pending']=='200000'
assert T('save_statement',contract_id=cid)['statement']['totals']['advance']=='0'
adv=T('set_receipt_status',receipt_id=adv['id'],base_version=adv['version'],status='cleared')['receipt']
fails(409,'set_receipt_status',receipt_id=adv['id'],base_version=1,status='bounced')
assert acc()['advance']['remaining']=='200000' and acc()['advance']['target']=='200000'
fails(409,'save_contract',contract_id=cid,base_version=v,currency='USD')

# Statement 1: 300,000 done; the draft follows progress, a submitted one is frozen.
s1=T('get_statement',statement_id=acc()['statements'][0]['id'])['statement']; t=s1['totals']
assert (t['current'],t['vat'],t['advance'],t['retention'],t['net'])==('300000','30000','60000','30000','240000'),t
fails(409,'save_statement',contract_id=cid)
s1=T('save_statement',statement_id=s1['id'],base_version=s1['version'],advance='200001')['statement']
fails(422,'transition_statement',statement_id=s1['id'],base_version=s1['version'],status='submitted')
s1=T('save_statement',statement_id=s1['id'],base_version=s1['version'],advance=None)['statement']
fails(403,'transition_statement',agent,statement_id=s1['id'],base_version=s1['version'],status='submitted')
s1=st(s1,'submitted'); progress(100,25)
assert T('get_statement',statement_id=s1['id'])['statement']['totals']['current']=='300000'
fails(409,'save_invoice',statement_id=s1['id'])
s1=st(s1,'approved',client_note='LT-1')
i1=T('save_invoice',statement_id=s1['id'])['invoice']; assert i1['number'] is None and i1['totals']['payable']=='240000' and i1['totals']['total']=='330000',i1
fails(409,'save_invoice',statement_id=s1['id'])
fails(409,'save_invoice',invoice_id=i1['id'],base_version=i1['version'],vat_pct=0)
fails(409,'transition_statement',statement_id=s1['id'],base_version=s1['version'],status='draft')
fails(403,'transition_invoice',agent,invoice_id=i1['id'],base_version=i1['version'],status='issued')
i1=inv(i1,'issued')['invoice']; assert '-INV-' in i1['number'] and i1['payment']=='unpaid' and i1['due_at'],i1
assert T('get_statement',statement_id=s1['id'])['statement']['status']=='invoiced'
fails(409,'save_invoice',invoice_id=i1['id'],base_version=i1['version'],note='x')

# Payments: never above the open amount, only for the same customer, partial and full.
fails(422,'save_receipt',contract_id=cid,amount='300000',allocations=[{'invoice_id':i1['id'],'amount':'240001'}])
fails(422,'save_receipt',contract_id=cid,amount='100',allocations=[{'invoice_id':i1['id'],'amount':'101'}])
fails(422,'save_receipt',project_id=p,client_name='Somebody else',amount='100',allocations=[{'invoice_id':i1['id'],'amount':'100'}])
q1=T('save_receipt',contract_id=cid,amount='40000',allocations=[{'invoice_id':i1['id'],'amount':'40000'}])['receipt']
q2=T('save_receipt',contract_id=cid,amount='200000',method='cheque',cheque_due_at='2026-12-01',allocations=[{'invoice_id':i1['id'],'amount':'200000'}])['receipt']
def pay(): x=T('get_invoice',invoice_id=i1['id'])['invoice']; return x['payment'],x['balance'],x['available']
assert pay()==('partial','200000','0'),pay()
fails(422,'save_receipt',contract_id=cid,amount='1',allocations=[{'invoice_id':i1['id'],'amount':'1'}])
assert [d['type'] for d in T('list_finance_dues',project_id=p,days=0)['dues']]==['cheque']
def cheque(x,to): return T('set_receipt_status',receipt_id=x['id'],base_version=x['version'],status=to)['receipt']
q2=cheque(q2,'bounced'); assert pay()==('partial','200000','200000')
q3=T('save_receipt',contract_id=cid,amount='200000',allocations=[{'invoice_id':i1['id'],'amount':'200000'}])['receipt']; assert pay()[0]=='paid'
fails(422,'set_receipt_status',receipt_id=q2['id'],base_version=q2['version'],status='deposited')
q3=cheque(q3,'void'); q2=cheque(q2,'cleared'); assert pay()==('paid','0','0')
fails(409,'transition_invoice',invoice_id=i1['id'],base_version=i1['version'],status='cancelled')
fails(409,'set_receipt_status',receipt_id=adv['id'],base_version=adv['version'],status='void') # already deducted

# Statement 2: cumulative minus previous, extra work, rejection and correction.
s2=T('save_statement',contract_id=cid,extras=[{'title':'Extra visit','amount':'50000'}])['statement']; t=s2['totals']
assert (t['previous'],t['current'],t['cumulative'],t['advance'],t['net'])==('300000','450000','750000','90000','360000'),t
s2=st(s2,'submitted'); fails(422,'transition_statement',statement_id=s2['id'],base_version=s2['version'],status='rejected')
s2=st(s2,'rejected',client_note='B is not done'); progress(100,0); s2=st(s2,'draft')
assert s2['totals']['current']=='350000'; progress(100,25)
s2=st(st(T('get_statement',statement_id=s2['id'])['statement'],'submitted'),'approved')
i2=inv(T('save_invoice',statement_id=s2['id'])['invoice'],'issued')['invoice']
i2=inv(i2,'cancelled')['invoice']; s2=T('get_statement',statement_id=s2['id'])['statement']; assert s2['status']=='approved'
i2b=inv(T('save_invoice',statement_id=s2['id'])['invoice'],'issued')['invoice']; assert i2b['number']!=i2['number']

# An item deleted after it was accepted keeps its accepted amount; extras are not counted again.
v=T('save_contract_items',contract_id=cid,base_version=v,delete_ids=[ib],items=[{'title':'C','unit_rate':'300000','manual_pct':100}])['version']
s3=T('save_statement',contract_id=cid)['statement']; t=s3['totals']
assert (t['previous'],t['current'],t['cumulative'],t['advance'])==('750000','300000','1050000','50000') and [l['current'] for l in s3['lines'] if l.get('removed')]==['0'],s3
s3=st(st(s3,'submitted'),'approved'); i3=inv(T('save_invoice',statement_id=s3['id'])['invoice'],'issued')['invoice']
a=acc(); assert a['advance']['remaining']=='0' and a['totals']['retention_held']=='105000' and a['totals']['invoiced']=='1050000' and a['totals']['not_invoiced']=='0',a['totals']

# Ledger: contract amount once, then only VAT and the 50,000 above the contract, minus cleared money.
def bal(): return next(x for x in T('list_customer_balances')['customers'] if x['name']==client)
b=bal(); assert (b['debit'],b['credit'],b['balance'],b['pending'])==('1155000','440000','715000','0'),b
L=T('get_customer_ledger',customer=b['customer'],currency='IRR'); assert L['balance']=='715000' and L['lines'][-1]['balance']=='715000' and [l['debit'] for l in L['lines'] if l['type']=='invoice']==['30000','45000','80000'],L

# Invoice without a contract, proforma, rounding, another currency.
fails(422,'save_invoice',project_id=p,client_name=client,items=[])
fails(422,'save_invoice',project_id=p,client_name=client,items=[{'title':'x','price':'10'}],discount='11')
d=T('save_invoice',project_id=p,client_name=client,currency='USD',items=[{'title':'Study','qty':'1.5','price':'10.33'}],vat_pct=9,discount='0.5')['invoice']
assert (d['totals']['subtotal'],d['totals']['vat'],d['totals']['total'])==('15.50','1.35','16.35'),d
d=inv(d,'issued')['invoice']; assert {x['currency'] for x in T('list_customer_balances')['customers'] if x['name']==client}=={'IRR','USD'}
f=inv(T('save_invoice',project_id=p,client_name=client,kind='proforma',items=[{'title':'Offer','price':'1000'}])['invoice'],'issued')['invoice']
assert '-PI-' in f['number'] and bal()['balance'] in ('715000','16.35')
draft=T('save_invoice',project_id=p,client_name=client,items=[{'title':'x','price':'5'}])['invoice']; inv(draft,'deleted'); fails(404,'get_invoice',invoice_id=draft['id'])

# Two payments at the same moment cannot both take the same open amount.
res=[]; go=lambda: res.append(tool('save_receipt',{'contract_id':cid,'amount':i3['balance'],'allocations':[{'invoice_id':i3['id'],'amount':i3['balance']}]})[0])
th=[threading.Thread(target=go) for _ in range(4)]; [x.start() for x in th]; [x.join() for x in th]
assert sorted(res)==[200,422,422,422],res

# Printing, access, backup.
for path in ('statements/'+s2['id'],'invoices/'+i1['id']):
    page=ok(request('GET',f'/api/{path}.html',token=USER,raw=True)); page=page.decode() if isinstance(page,bytes) else page
    assert 'به حروف' in page and '۲۴۰٬۰۰۰'.replace('٬',',') in page if 'inv' in path else 'Extra visit' in page,path
    assert request('GET',f'/api/{path}.html')[0]==401
iso=ok(request('POST','/api/agents',{'name':'iso-'+sfx,'kind':'gpt','scopes':['read','write'],'project_ids':[other]},USER))['token']
for n,k in [('get_contract_account',{'contract_id':cid}),('get_statement',{'statement_id':s1['id']}),('get_invoice',{'invoice_id':i1['id']}),('list_invoices',{'project_id':p})]: assert tool(n,k,iso)[0] in (403,404),n
assert T('list_invoices',project_id=p)['invoices'] and ok(tool('list_customer_balances',{},iso))['customers']==[]
name='fin-nomod-'+sfx.lower()
T('save_user',username=name,password='strong-pass-123',projects=[{'project_id':p,'level':'editor'}],permissions={'create_project':False,'modules':['projects','contracts','reports'],'agents':None})
nomod=ok(request('POST','/api/login',{'username':name,'password':'strong-pass-123'}))['token']
for n,k in [('get_contract_account',{'contract_id':cid}),('get_statement',{'statement_id':s1['id']}),('list_receipts',{}),('list_customer_balances',{}),('list_finance_dues',{}),('save_invoice',{'contract_id':cid})]: assert tool(n,k,nomod)[0]==403,n
assert request('GET',f"/api/invoices/{i1['id']}.html",token=nomod)[0]==403
assert not (ok(tool('get_daily_digest',{'project_id':p},nomod))['projects'] or [{}])[0].get('finance_dues')
archive=ok(request('GET',f'/api/projects/{p}/backup',token=USER,raw=True))
new=ok(upload('/api/backups/restore','finance.zip',archive,USER))['project_id']
copy=T('list_contracts',project_id=new)['contracts'][0]; x=T('get_contract_account',contract_id=copy['id']); y=acc()
assert x['totals']==y['totals'] and x['advance']==y['advance'] and len(x['receipts'])==len(y['receipts']) and x['invoices'][0]['id']!=y['invoices'][0]['id']
assert [i['payment'] for i in x['invoices']]==[i['payment'] for i in y['invoices']]
print('PASS v30 finance')
