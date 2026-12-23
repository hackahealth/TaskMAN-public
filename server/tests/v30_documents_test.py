"""3.0 documents: revision register, review results, two numbers, list import, contract pricing and progress."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split('USER=ok(')[0])
import base64, io, zipfile, datetime
request('POST','/api/setup',{'setup_key':'setupkey123','username':'yaghoob','password':'secret123'})
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
sfx=uuid.uuid4().hex[:6].upper()
p=ok(tool('create_project',{'name':'Documents '+sfx}))['project_id']
other=ok(tool('create_project',{'name':'Isolation '+sfx}))['project_id']
ok(tool('update_project',{'project_id':p,'code':'PV'+sfx}))
agent=ok(request('POST','/api/agents',{'name':'doc-model-'+sfx,'kind':'gpt','scopes':['read','write'],'project_ids':[p]},USER))['token']
T=lambda n,**k: ok(tool(n,k))
def fails(status,n,tok=USER,**k):
    r=tool(n,k,tok); assert r[0]==status,(n,k,r)
def write(path,text,pid=p): return T('write_file',project_id=pid,path=path,content=text,message='test')['file_id']

# Internal numbers: one per discipline and type, never reused, checked against the project rules.
n=T('next_document_code',project_id=p,discipline='electrical',type='drawing')['doc_code']
assert n.startswith('PV'+sfx+'-') and n.endswith('-E-DR-001'),n
d1=T('plan_document',project_id=p,doc_code=n,doc_title='Single line diagram',discipline='electrical',category='drawing')['file_id']
n2=T('next_document_code',project_id=p,discipline='electrical',type='drawing')['doc_code']; assert n2.endswith('-002')
d2=T('plan_document',project_id=p,doc_code=n2,doc_title='Void one',discipline='electrical',category='drawing')['file_id']
T('set_file_info',file_id=d2,doc_status='void')
n3=T('next_document_code',project_id=p,discipline='electrical',type='drawing')['doc_code']; assert n3.endswith('-003')
d3=T('plan_document',project_id=p,doc_code=n3,doc_title='Deleted one',discipline='electrical',category='drawing')['file_id']
T('delete_file',file_id=d3)
assert T('next_document_code',project_id=p,discipline='electrical',type='drawing')['doc_code'].endswith('-004')
fails(422,'next_document_code',project_id=p,discipline='electrical')
fails(422,'save_doc_rules',project_id=p,code_pattern='{PRJ}-{DISC}')

# Client numbers: preview, apply, continue the client's own series, skip void documents.
fails(409,'assign_client_document_codes',project_id=p)
fails(422,'save_client_document_numbering',project_id=p,pattern='{PRJ}-{FOO}-{SEQ}')
fails(422,'save_client_document_numbering',project_id=p,pattern='{SEQ}-{SEQ}')
T('save_client_document_numbering',project_id=p,pattern='{PREFIX}/{DISC}/{TYP}/{SEQ}',prefix='cl',digits=4,disciplines={'electrical':'EL'},types={'drawing':'DWG'})
prev=T('assign_client_document_codes',project_id=p)
assert [c['client_doc_code'] for c in prev['codes']]==['CL/EL/DWG/0001'] and not prev['applied'],prev
T('set_file_info',file_id=d2,client_doc_code='CL/EL/DWG/0007')
assert T('assign_client_document_codes',project_id=p,apply=True)['codes'][0]['client_doc_code']=='CL/EL/DWG/0008'
assert T('assign_client_document_codes',project_id=p,apply=True)['codes']==[]

# Contract priced per document; an active contract starts at zero progress.
c=T('save_contract',project_id=p,title='Design '+sfx,kind='design',amount='1000',currency='IRR')['contract']; cid=c['id']; v=c['version']
def pricing(): return T('get_contract_pricing',contract_id=cid)
def change(n,**k):
    global v
    r=T(n,contract_id=cid,base_version=v,**k); v=r['version']; return r
fails(409,'save_contract_pricing',contract_id=cid,base_version=v+5,pricing='unit')
fails(422,'save_contract_pricing',contract_id=cid,base_version=v,steps={'issued':95})
change('save_contract_pricing',pricing='lump',cbs=[{'code':'el','title':'Electrical','pct':70},{'code':'CV','budget':'300'}])
fails(422,'save_contract_items',contract_id=cid,base_version=v,items=[{'title':'x','cbs_code':'NONE'}])
r=change('import_contract_items')
assert r['imported']==2 and {i['file_id'] for i in r['items']}=={d1,d2},r
item={i['file_id']:i['id'] for i in r['items']}
r=change('save_contract_items',delete_ids=[item[d2]],items=[{'id':item[d1],'cbs_code':'EL','weight':1},{'title':'Milestone A','cbs_code':'EL','weight':1},{'title':'Milestone B','cbs_code':'EL','weight':1},{'title':'Civil','cbs_code':'CV','manual_pct':50}])
assert [i['value'] for i in r['items']]==['233','234','233','300'] and r['totals']['value']=='1000' and r['warnings']==[],r
assert r['totals']['earned']=='150'
def state():
    i=next(x for x in pricing()['items'] if x['file_id']==d1); return i['step'],i['pct'],i['earned']
assert state()==(None,0,'0')

# Revision register: issue -> comments -> new revision -> approval -> for construction moves the earned amount.
fails(409,'issue_document_revision',file_id=d1,purpose='for_review',revision='00')
fails(409,'record_document_review',file_id=d1,code='A')
up=T('write_file',project_id=p,path=n+' - SLD Rev00.txt',content='rev 0',message='x'); fid=up.get('merged_into') or up['file_id']
if fid!=d1: T('set_file_info',file_id=fid,doc_code=n); fid=d1 if T('get_mdr',file_id=d1).get('file',{}).get('version_no') else fid
r=pricing(); item1=next(i for i in r['items'] if i['title']=='Single line diagram')
if item1['file_id']!=fid: change('save_contract_items',items=[{'id':item1['id'],'file_id':fid}])
d1=fid
tr=T('create_transmittal',project_id=p,file_ids=[d1],purpose='for_approval',to_party='Client',reply_due='2026-01-01')
reg=T('get_document_revisions',file_id=d1); i0=reg['issues'][0]
assert len(reg['issues'])==1 and i0['transmittal']==tr['number'] and i0['purpose']=='for_approval' and i0['waiting'] and i0['reply_overdue'],reg
assert state()==('issued',40,'93'),state()
assert [x['code'] for x in reg['review_codes']]==['A','B','C','D','I']
fails(403,'record_document_review',agent,file_id=d1,code='A')
fails(422,'record_document_review',file_id=d1,code='Z')
fails(422,'record_document_review',file_id=d1,code='C')
alien=write('a.txt','x',other); fails(422,'record_document_review',file_id=d1,code='A',file_ids=[alien])
sheet=write('comment sheet.txt','1. fix')
reg=T('record_document_review',file_id=d1,code='C',ref='LT-12',note='fix cables',file_ids=[sheet],reviewed_at='2026-01-05')
assert reg['status']=='commented' and reg['issues'][0]['review_ref']=='LT-12' and reg['issues'][0]['review_files']==[sheet] and not reg['issues'][0]['waiting']
assert state()[:2]==('commented',55)
fails(409,'issue_document_revision',file_id=d1,purpose='for_approval')
reg=T('issue_document_revision',file_id=d1,purpose='for_approval',revision='01',change_note='cables corrected')
assert reg['revision']=='01' and reg['status']=='for_review' and [x['revision'] for x in reg['issues']][0]=='01' and len(reg['issues'])==2,reg
assert state()[:2]==('resubmitted',75)
old=reg['issues'][1]['id']
assert T('record_document_review',file_id=d1,issue_id=old,code='D',note='late answer')['status']=='for_review' # an old issue does not move the document
reg=T('record_document_review',file_id=d1,code='B',note='minor')
assert reg['issues'][0]['review_effect']=='approved_with_comments' and state()[:2]==('approved',90)
T('create_transmittal',project_id=p,file_ids=[d1],purpose='for_construction')
assert state()==('final',100,'233') and len(T('get_document_revisions',file_id=d1)['issues'])==3
row=next(x for x in T('get_mdl',project_id=p,compact=False)['documents'] if x['id']==d1)
assert row['last_issue']['purpose']=='for_construction' and row['client_doc_code'],row
T('set_file_info',file_id=d1,doc_status='void'); assert state()==(None,0,'0')
T('set_file_info',file_id=d1,doc_status='issued'); assert state()[1]==100

# List import from a workbook with blank cells, Persian headers, Jalali dates and the client's letters.
def xlsx(rows):
    def cell(ref,x): return '<c r="%s"/>'%ref if x is None else '<c r="%s"><v>%s</v></c>'%(ref,x) if isinstance(x,(int,float)) else '<c r="%s" t="inlineStr"><is><t>%s</t></is></c>'%(ref,x)
    body=''.join('<row r="%d">%s</row>'%(i+1,''.join(cell('ABCDEFGHIJ'[j]+str(i+1),x) for j,x in enumerate(r))) for i,r in enumerate(rows))
    b=io.BytesIO(); z=zipfile.ZipFile(b,'w')
    z.writestr('xl/workbook.xml','<workbook xmlns:r="r"><sheets><sheet name="Cover" sheetId="1" r:id="rId1"/><sheet name="MDR" sheetId="2" r:id="rId2"/></sheets></workbook>')
    z.writestr('xl/_rels/workbook.xml.rels','<Relationships><Relationship Id="rId1" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Target="worksheets/sheet2.xml"/></Relationships>')
    z.writestr('xl/worksheets/sheet1.xml','<worksheet><sheetData><row r="1"><c r="A1"/></row></sheetData></worksheet>')
    z.writestr('xl/worksheets/sheet2.xml','<worksheet><sheetData>'+body+'</sheetData></worksheet>'); z.close(); return base64.b64encode(b.getvalue()).decode()
rows=[['Project list'],['کد مدرک','عنوان مدرک','نوع','دیسیپلین','CBS','تاریخ برنامه','وزن','شماره کارفرما'],
 [n,'Single line diagram (rev)','DWG','EL','EL','1405/10/15',2,None],
 [None,'Earthing layout','نقشه','برق','EL',46400,1,'CL/EL/DWG/0100'],
 [None,'Cable calculation','CA','E','EL','۱۴۰۵/۱۱/۰۱',1]]
lst=T('write_file',project_id=p,path='lists/mdr.xlsx',content_base64=xlsx(rows),message='list')['file_id']
prev=T('import_document_list',project_id=p,file_id=lst,contract_id=cid)
assert prev['source']['sheet']=='MDR' and prev['source']['header_row']==2 and prev['counts']=={'update':1,'new':2,'error':0},prev
assert prev['rows'][1]['doc_code'].endswith('-E-DR-004') and prev['rows'][2]['doc_code'].endswith('-E-CA-001') and prev['rows'][2]['generated_code']
TEHRAN=datetime.timezone(datetime.timedelta(hours=3,minutes=30))
day=lambda ms: datetime.datetime.fromtimestamp(ms/1000,TEHRAN).strftime('%Y-%m-%d')
assert [day(x['planned_at']) for x in prev['rows']]==['2027-01-05','2027-01-13','2027-01-21'],[day(x['planned_at']) for x in prev['rows']]
before=T('get_mdl',project_id=p)['count']
fails(409,'import_document_list',project_id=p,file_id=lst,contract_id=cid,apply=True) # no contract version: nothing is written
assert T('get_mdl',project_id=p)['count']==before
done=T('import_document_list',project_id=p,file_id=lst,contract_id=cid,base_version=v,apply=True); v=done['contract']['version']
assert T('get_mdl',project_id=p)['count']==before+2 and len(pricing()['items'])==6
assert T('find_document',code='CL/EL/DWG/0100',project_id=p)
again=T('import_document_list',project_id=p,rows=[{'title':'Earthing layout','client_doc_code':'cl/el/dwg/0100'}]); assert again['counts']['update']==1,again
bad=T('import_document_list',project_id=p,rows=[{'title':'x','type':'nonsense'},{'title':'ok','type':'drawing','discipline':'civil'}]); assert bad['counts']['error']==1
fails(422,'import_document_list',project_id=p,rows=[{'title':'x','planned_at':'1405/13/01'}],apply=True)

# Unit prices under a ceiling, hourly rates kept as of the day, rounding to whole Rials.
u=T('save_contract',project_id=p,title='Float '+sfx,kind='design',amount='100',currency='IRR')['contract']
r=T('save_contract_pricing',contract_id=u['id'],base_version=u['version'],pricing='float')
r=T('save_contract_items',contract_id=u['id'],base_version=r['version'],items=[{'title':'Sheets','qty':'2.5','unit_rate':'45','manual_pct':'33.33'}])
assert r['items'][0]['value']=='113' and r['items'][0]['earned']=='38' and r['warnings']==['over_ceiling'],r
h=T('save_contract',project_id=p,title='Hours '+sfx,kind='design',currency='USD',sign_at='2026-12-01',start_at='2026-12-01')['contract']
r=T('save_contract_pricing',contract_id=h['id'],base_version=h['version'],pricing='hourly',roles=[{'role':'Engineer','rate':'10.5'}])
r=T('save_contract_items',contract_id=h['id'],base_version=r['version'],items=[{'title':'Study','role':'Engineer','est_hours':10}]); it=r['item_ids'][0]
fails(409,'log_contract_hours',contract_id=h['id'],item_id=it,hours=2)
r=T('transition_contract',contract_id=h['id'],base_version=r['version'],status='active')
fails(422,'log_contract_hours',contract_id=h['id'],item_id=it,hours=0)
fails(422,'log_contract_hours',contract_id=h['id'],item_id=it,hours=1,role='Nobody')
T('log_contract_hours',contract_id=h['id'],item_id=it,hours='2.25')
fails(403,'save_contract_pricing',agent,contract_id=h['id'],base_version=r['contract']['version'],roles=[{'role':'Engineer','rate':'99'}])
r=T('save_contract_pricing',contract_id=h['id'],base_version=r['contract']['version'],roles=[{'role':'Engineer','rate':'20'}])
assert r['totals']['earned']=='23.63' and r['totals']['value']=='200',r['totals'] # 2.25 h at 10.5
fails(409,'save_contract_items',contract_id=h['id'],base_version=r['version'],delete_ids=[it])
log=T('list_contract_hours',contract_id=h['id'])['hours']; T('log_contract_hours',contract_id=h['id'],delete_id=log[0]['id'])
assert T('get_contract_pricing',contract_id=h['id'])['totals']['earned']=='0'

# Another project and another workspace member see nothing.
fails(404,'record_document_review',file_id=str(uuid.uuid4()),code='A')
iso=ok(request('POST','/api/agents',{'name':'iso-'+sfx,'kind':'gpt','scopes':['read','write'],'project_ids':[other]},USER))['token']
for n_,k in [('get_document_revisions',{'file_id':d1}),('get_contract_pricing',{'contract_id':cid}),('import_document_list',{'project_id':p,'rows':[]}),('assign_client_document_codes',{'project_id':p})]:
    assert tool(n_,k,iso)[0] in (403,404),(n_,tool(n_,k,iso))
chk=T('verify_project_files',project_id=p); assert chk['ok']>=3 and chk['problems']==[],chk

# Backup keeps items, register and numbering, attached to the new contract and documents.
archive=ok(request('GET',f'/api/projects/{p}/backup',token=USER,raw=True))
new=ok(upload('/api/backups/restore','documents.zip',archive,USER))['project_id']
copy=next(x for x in T('list_contracts',project_id=new)['contracts'] if x['title']=='Design '+sfx)
r=T('get_contract_pricing',contract_id=copy['id']); assert r['totals']==pricing()['totals'] and r['cbs']==pricing()['cbs'],r['totals']
f2=next(i['file_id'] for i in r['items'] if i['title'].startswith('Single line')); assert f2!=d1
assert [x['review_code'] for x in T('get_document_revisions',file_id=f2)['issues']]==[None,'B','D']
assert T('get_client_document_numbering',project_id=new)['scheme']['prefix']=='CL'
print('PASS v30 documents')
