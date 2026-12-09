"""2.1 group B: localized browser views, parts under their primary, compact/paged MDL, project reorganize (Taft case)."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split("USER=ok(")[0])
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
pid=ok(tool('create_project',{'name':'Taft 2 test '+uuid.uuid4().hex[:6]}))['project_id']
ag=ok(request('POST','/api/agents',{'name':'reorg agent','kind':'claude','scopes':['read','write'],'project_ids':[pid]},USER))['token']

def put(path, data):
    folder, name = path.rsplit('/',1) if '/' in path else ('', path)
    r=ok(upload('/api/files/upload',name,data,USER,{'project_id':pid,'path':path,'place':'as_given'}))
    r['asked']=path
    return r

C='1008-137-22-C-DR-063'; E='1008-137-22-E-CA-006'
b1=put(f'taft2-docs/{C}.B1 - Pole Foundation.pdf', b'%PDF-1.4 B1 first issue')
b1v2=put(f'taft2-docs/{C}.B1 - Pole Foundation.pdf', b'%PDF-1.4 B1 second print')
s1=put(f'taft2-docs/{C}.B1 - Pole Foundation - Sheet 1.dxf', b'0\nSECTION\nB1 sheet 1')
s2=put(f'taft2-docs/{C}.B1 - Pole Foundation - Sheet 2.dxf', b'0\nSECTION\nB1 sheet 2')
r1=put(f'taft2-letters-305-306-311/{C} - Pole Foundation - Rev01.pdf', b'%PDF-1.4 Rev01 issue')
rs=[put(f'taft2-letters-305-306-311/{C} - Pole Foundation - Sheet {i} - Rev01.dxf', f'0\nSECTION\nRev01 sheet {i}'.encode()) for i in (1,2,3)]
ca=put(f'taft2-batch2/{E} - Cable Sizing - Rev00.pdf', b'%PDF-1.4 cable sizing')
cx=put(f'taft2-batch2/{E} - Cable Sizing - Rev00.xlsx', b'PK\x03\x04 cable sizing workbook')
py1=put('taft2-batch2/make_pdf.py', b'print("pdf")')
py2=put('taft2-docs/gen_sheets.py', b'print("sheets")')
logo1=put('taft2-docs/logo.png', b'\x89PNG same logo bytes')
logo2=put('taft2-batch2/logo.png', b'\x89PNG same logo bytes')
letter=put(f'taft2-letters-305-306-311/Letter 305 about {C}.pdf', b'%PDF-1.4 letter 305 text')
ws=put('_workspace/notes.md', b'AI notes')
uncoded=put('taft2-docs/site visit report.pdf', b'%PDF-1.4 site visit')
assert b1v2['file_id']==b1['file_id'] and b1v2.get('version',2)==2, b1v2
as_given=all(x.get('path',x['asked'])==x['asked'] for x in [b1,s1,s2,r1,*rs,ca,cx,py1,py2,logo1,logo2])
two_logos=logo1['file_id']!=logo2['file_id'] and not logo2.get('duplicate_of')

# ---- preview: an agent may plan, nothing changes
before=ok(tool('list_documents',{'project_id':pid,'include_parts':True}))['documents']
pv=ok(tool('reorganize_preview',{'project_id':pid},ag))
after=ok(tool('list_documents',{'project_id':pid,'include_parts':True}))['documents']
assert [(d['id'],d['path']) for d in before]==[(d['id'],d['path']) for d in after], 'preview must not change files'
S=pv['summary']; items=pv['items']
print('preview summary', S)
by=lambda act:[i for i in items if i['action']==act]
assert not [i for i in items if i['file_id'] in (letter['file_id'],ws['file_id'])], 'letter / workspace files are not touched'
if as_given:
    assert {i['file_id'] for i in by('to_workspace')}>={py1['file_id'],py2['file_id']}, by('to_workspace')
    assert all(i['to'].startswith('_workspace/') for i in by('to_workspace'))
    if two_logos:
        d=by('dedupe'); assert len(d)==1 and d[0]['file_id']==logo2['file_id'] and d[0]['target_id']==logo1['file_id'], d
    merges=by('merge_revision')
    pdfm=[m for m in merges if m['file_id']==b1['file_id']]
    assert len(pdfm)==1 and pdfm[0]['target_id']==r1['file_id'] and pdfm[0]['position']=='before', merges
    assert {m['file_id'] for m in merges}=={b1['file_id'],s1['file_id'],s2['file_id']}, merges
    att={i['file_id']:i for i in by('attach_part')}
    assert set(att)=={rs[0]['file_id'],rs[1]['file_id'],rs[2]['file_id'],cx['file_id']}, att
    assert att[rs[2]['file_id']]['part_kind']=='sheet' and att[rs[2]['file_id']]['sheet_no']==3 and att[cx['file_id']]['part_kind']=='native'
    ids={i['file_id']:i for i in by('set_identity')}
    assert ids[r1['file_id']]['set']['doc_code']==C and ids[r1['file_id']]['set']['discipline']=='civil' and ids[r1['file_id']]['set']['revision']=='Rev01', ids
    assert ids[ca['file_id']]['set']['doc_code']==E
    mv={i['file_id']:i for i in by('move')}
    assert mv[r1['file_id']]['to'].startswith('02.Design/عمران/'+C), mv
    assert mv[rs[0]['file_id']]['to'].rsplit('/',1)[0]==mv[r1['file_id']]['to'].rsplit('/',1)[0], 'parts follow their primary'
# paging an existing plan
pg=ok(tool('reorganize_preview',{'project_id':pid,'plan_id':pv['plan_id'],'offset':0},ag)); assert pg['total']==pv['total']

# ---- apply: a person only
st,body,_=tool('reorganize_apply',{'project_id':pid,'plan_id':pv['plan_id']},ag)
assert st==403 and 'needs a person' in json.dumps(body), (st, body)
res=ok(tool('reorganize_apply',{'project_id':pid,'plan_id':pv['plan_id']}))
print('apply', res['applied'], 'applied', res['skipped'], 'skipped', res['skipped_items'][:3])
assert res['applied']>0 and res['skipped']==0, res

# ---- MDL: one row per code, parts and versions
mdl=ok(tool('get_mdl',{'project_id':pid,'compact':False}))
rows=[d for d in mdl['documents'] if d['doc_code']==C]
assert len(rows)==1, [(d['doc_code'],d['path']) for d in mdl['documents']]
doc=rows[0]
assert doc['parts_count']==3 and doc['sheets']==3 and set(doc['formats'])=={'pdf','dxf'}, doc
assert doc['revision']=='Rev01' and doc['version_no']==3 and doc['discipline']=='civil', doc
assert doc['path'].startswith('02.Design/عمران/') and doc['path'].endswith('Rev01.pdf'), doc['path']
assert all(p['path'].startswith(doc['path'].rsplit('/',1)[0]+'/') for p in doc['parts']), doc['parts']
sheet1=[p for p in doc['parts'] if p['sheet_no']==1][0]; assert sheet1['version_no']==2, sheet1   # B1 sheet 1 + Rev01 sheet 1
erow=[d for d in mdl['documents'] if d['doc_code']==E]; assert len(erow)==1 and erow[0]['parts_count']==1 and set(erow[0]['formats'])=={'pdf','xlsx'}
assert not [d for d in mdl['documents'] if d['path'].startswith('_workspace/')]
hist=ok(tool('file_history',{'file_id':doc['id']}))['versions']
assert [v['version'] for v in hist]==[3,2,1], hist
v1=request('GET',f"/api/files/{doc['id']}/download?version=1",token=USER,raw=True)[1]
v3=request('GET',f"/api/files/{doc['id']}/download?version=3",token=USER,raw=True)[1]
assert v1==b'%PDF-1.4 B1 first issue' and v3==b'%PDF-1.4 Rev01 issue', (v1, v3)
mdr=ok(tool('get_mdr',{'file_id':doc['id']}))['events']
assert any(e['event']=='merged' for e in mdr) and [e for e in mdr if e['event']=='version' and e['version_no']==1][0]['revision']=='B1'
# compact (default for AIs) is small; paging works
cm=ok(tool('get_mdl',{'project_id':pid,'limit':1},ag))
assert cm['compact'] and set(cm['documents'][0])=={'id','code','title','discipline','type','revision','status','version','path','parts_count','late'}, cm['documents'][0]
assert cm['has_more'] and cm['next_offset']==1 and cm['count']>=2
assert len(json.dumps(ok(tool('get_mdl',{'project_id':pid},ag))))<len(json.dumps(mdl))
csv=request('GET',f'/api/projects/{pid}/mdl.csv',token=USER,raw=True)[1].decode('utf-8-sig')
assert sum(l.startswith(C) for l in csv.splitlines())==1 and 'Formats' in csv.splitlines()[0], csv
ov=ok(tool('files_overview',{'project_id':pid})); assert ov['parts']>=4, ov
assert sheet1['id'] not in [d['id'] for d in ok(tool('list_documents',{'project_id':pid}))['documents']]

# ---- browser: one language, MDL layout, parts, workspace hidden
ENGLISH={'civil','electrical','drawing','calculation','documents','letters','report','other'}
root=ok(tool('browse_files',{'project_id':pid,'view':'mdl','folder':[]}))
names=[f['name'] for f in root['folders']]
assert 'اسناد' in names and not ENGLISH & set(names), names
assert root['recent'] and len(root['recent'])<=10 and not [r for r in root['recent'] if r['path'].startswith('_workspace/')]
assert set(root['attention'])=={'uncategorized','open_comments','no_discipline','workspace'} and root['attention']['workspace']>=3, root['attention']
docs_level=[f['name'] for f in ok(tool('browse_files',{'project_id':pid,'view':'mdl','folder':['اسناد']}))['folders']]
assert {'عمران','برق','بدون کد مدرک'}<=set(docs_level) and not {'نقشه','گزارش','drawing'} & set(docs_level), docs_level
civ=[f['name'] for f in ok(tool('browse_files',{'project_id':pid,'view':'mdl','folder':['اسناد','عمران']}))['folders']]
assert civ==['نقشه'], civ
leaf=ok(tool('browse_files',{'project_id':pid,'view':'mdl','folder':['اسناد','عمران','نقشه']}))['documents']
assert len(leaf)==1 and len(leaf[0]['parts'])==3 and leaf[0]['sheets']==3 and 'dxf' in leaf[0]['formats'], leaf
unc=ok(tool('browse_files',{'project_id':pid,'view':'mdl','folder':['اسناد','بدون کد مدرک']}))
assert unc['folders'] and not ENGLISH & {f['name'] for f in unc['folders']}, unc['folders']
lt=ok(tool('browse_files',{'project_id':pid,'view':'mdl','folder':['نامه‌ها']}))
assert lt['folders'] and lt['folders'][0]['name'] in ('وارده','صادره','نامشخص'), lt
flat=ok(tool('browse_files',{'project_id':pid,'view':'flat','limit':500}))['documents']
assert not [d for d in flat if d['path'].startswith('_workspace/')] and sheet1['id'] not in [d['id'] for d in flat]
wsv=ok(tool('browse_files',{'project_id':pid,'workspace':True,'view':'flat','limit':500}))['documents']
assert wsv and all(d['path'].startswith('_workspace/') for d in wsv) and ws['file_id'] in [d['id'] for d in wsv]
srch=ok(tool('browse_files',{'project_id':pid,'view':'flat','q':'Sheet 3'}))['documents']
assert [d['id'] for d in srch]==[doc['id']], srch   # a part match finds its document
ok(tool('save_doc_rules',{'project_id':pid,'lang':'en'}))
en=[f['name'] for f in ok(tool('browse_files',{'project_id':pid,'view':'mdl','folder':['Documents']}))['folders']]
assert 'Civil' in en and 'عمران' not in en, en
ok(tool('save_doc_rules',{'project_id':pid,'lang':'fa'}))

# ---- undo of a move (and identity) in a fresh plan
lone=put('misc/1008-137-22-C-DR-070 - Fence.pdf', b'%PDF-1.4 fence')
pv2=ok(tool('reorganize_preview',{'project_id':pid}))
mine=[i for i in pv2['items'] if i['file_id']==lone['file_id']]
assert {i['action'] for i in mine}>={'move','set_identity'}, mine
assert not [i for i in pv2['items'] if i['file_id']==doc['id'] and i['action'] in ('merge_revision','set_identity')], 'applied plan is stable'
ok(tool('reorganize_apply',{'project_id':pid,'plan_id':pv2['plan_id'],'item_ids':[i['id'] for i in mine]}))
moved=ok(tool('get_document',{'file_id':lone['file_id']}))['file']
assert moved['path'].startswith('02.Design/عمران/1008-137-22-C-DR-070') and moved['doc_code']=='1008-137-22-C-DR-070', moved
assert tool('reorganize_undo',{'project_id':pid,'plan_id':pv2['plan_id']},ag)[0]==403
un=ok(tool('reorganize_undo',{'project_id':pid,'plan_id':pv2['plan_id']}))
assert un['undone']==len(mine) and un['not_undone']==0, un
back=ok(tool('get_document',{'file_id':lone['file_id']}))['file']
assert back['path']=='misc/1008-137-22-C-DR-070 - Fence.pdf' and back['doc_code'] is None, back
# stale items are skipped: a file changed after the preview
pv3=ok(tool('reorganize_preview',{'project_id':pid}))
put('misc/1008-137-22-C-DR-070 - Fence.pdf', b'%PDF-1.4 fence v2')
r3=ok(tool('reorganize_apply',{'project_id':pid,'plan_id':pv3['plan_id']}))
assert r3['skipped']>=1 and any('changed' in s['reason'] for s in r3['skipped_items']), r3
# the first plan's merge is reported as not undoable; files are never hard-deleted
u1=ok(tool('reorganize_undo',{'project_id':pid,'plan_id':pv['plan_id']}))
assert any(x['action']=='merge_revision' for x in u1['not_undone_items']), u1
print('V21 REORG OK')
