"""2.1: server-side document identity on upload — versions, parts (native / sheets), PDF promotion, workspace, duplicates, move_file."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split("USER=ok(")[0])
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
pid=ok(tool('create_project',{'name':'v21 identity '+uuid.uuid4().hex[:6],'type':'engineering'}))['project_id']
AG=ok(request('POST','/api/agents',{'name':'v21 identity agent','kind':'claude','scopes':['read','write'],'project_ids':[pid]},USER))['token']

def blob(kind, tag):
    head={'pdf':b'%PDF-1.4\n','dxf':b'0\nSECTION\n2\nENTITIES\n','xlsx':b'PK\x03\x04'}[kind]
    return head+('%s %s'%(tag,uuid.uuid4().hex)).encode()+b'\n'
def up(name, data, folder='', token=None, **fields):
    return upload('/api/files/upload', name, data, token or USER, dict({'project_id':pid,'path':folder}, **fields))
def coded():
    fs=[f for f in ok(tool('list_documents',{'project_id':pid}))['documents'] if f.get('doc_code')]
    return {f['doc_code']:f for f in fs}

C='1008-137-22-C-DR-063'
DOCDIR='02.Design/عمران/'+C+' - Pole Foundation'

# 1. first PDF of a code: primary at the rule folder, code / discipline / revision / category from the name
b1=blob('pdf','B1')
r1=ok(up(C+'.B1 - Pole Foundation.pdf', b1, 'taft2-docs/'))
assert r1['path']==DOCDIR+'/'+C+'.B1 - Pole Foundation.pdf', r1
assert r1['requested_path']=='taft2-docs/'+C+'.B1 - Pole Foundation.pdf' and r1['doc_code']==C and r1['reason'], r1
primary=r1['file_id']
d=ok(tool('get_document',{'file_id':primary}))['file']
assert d['doc_code']==C and d['revision']=='B1' and d['discipline']=='civil' and d['category']=='drawing', d

# 2. Rev01 PDF of the same code uploaded elsewhere: a new version of the same file, revision updated
r2=ok(up(C+' - Pole Foundation - Rev01.pdf', blob('pdf','Rev01'), 'taft2-letters-305-306-311/'))
assert r2['file_id']==primary and r2['version']==2 and r2['merged_into']==primary and r2['path']==r1['path'], r2
assert len(ok(tool('file_history',{'file_id':primary}))['versions'])==2
assert ok(tool('get_document',{'file_id':primary}))['file']['revision']=='Rev01'
assert list(coded())==[C]

# 3. DXF sheets: parts with sheet_no in the document folder, no code of their own, discipline inherited
s1=ok(up(C+'.B1 - Pole Foundation - Sheet 1.dxf', blob('dxf','s1'), 'taft2-docs/'))
s2=ok(up(C+'.B1 - Pole Foundation - Sheet 2.dxf', blob('dxf','s2'), 'taft2-docs/'))
assert s1['part_of']==primary and s1['part_kind']=='sheet' and s1['sheet_no']==1, s1
assert s2['sheet_no']==2 and s2['path'].startswith(DOCDIR+'/'), s2
p=ok(tool('document_parts',{'file_id':s2['file_id']}))
assert p['primary']['id']==primary and p['asked_is_part'] and [x['sheet_no'] for x in p['parts']]==[1,2], p
assert all(x['ext']=='dxf' and x['part_kind']=='sheet' for x in p['parts'])
assert list(coded())==[C]
part=ok(tool('get_document',{'file_id':s2['file_id']}))['file']
assert not part['doc_code'] and part['discipline']=='civil', part

# 4. the same sheet again (Rev01 in another folder) → a version of that part
s2b=ok(up(C+' - Pole Foundation - Sheet 2 - Rev01.dxf', blob('dxf','s2 rev01'), 'taft2-letters-305-306-311/'))
assert s2b['file_id']==s2['file_id'] and s2b['version']==2 and s2b['part_of']==primary, s2b
assert len(ok(tool('document_parts',{'file_id':primary}))['parts'])==2
# read / history / download of a part work unchanged
assert ok(tool('read_file',{'file_id':s2['file_id']}))['version']==2
assert len(ok(tool('file_history',{'file_id':s2['file_id']}))['versions'])==2
st,data,_=request('GET','/api/files/%s/download?version=1'%s2['file_id'],token=USER,raw=True); assert st==200 and b's2 ' in data

# 5. XLSX first, then the PDF: the PDF becomes the primary, the XLSX a native part (code moves in one step)
E='1008-137-22-E-CA-010'
x=ok(up(E+' - Cable sizing.xlsx', blob('xlsx','calc'), 'calc/'))
assert x['doc_code']==E and x['path'].startswith('02.Design/برق/'+E), x
assert ok(tool('get_document',{'file_id':x['file_id']}))['file']['category']=='calculation'
pp=ok(up(E+' - Cable sizing - Rev00.pdf', blob('pdf','calc pdf'), 'out/'))
assert pp['file_id']!=x['file_id'] and pp['doc_code']==E and pp['promoted_over']==x['file_id'], pp
assert coded()[E]['id']==pp['file_id']
p=ok(tool('document_parts',{'file_id':x['file_id']}))
assert p['primary']['id']==pp['file_id'] and p['primary']['revision']=='Rev00' and [(y['id'],y['part_kind']) for y in p['parts']]==[(x['file_id'],'native')], p

# 6. helper files go to the AI workspace (upload and write_file)
h=ok(up('make_dxf.py', b'print("dxf")\n', 'taft2-batch2/'))
assert h['path']=='_workspace/taft2-batch2/make_dxf.py' and h['routed_to']==h['path'] and h['reason'], h
w=ok(tool('write_file',{'project_id':pid,'path':'gen/run.sh','content':'echo hi'},AG))
assert w['path']=='_workspace/gen/run.sh', w

# 7. identical bytes → nothing new
dup=ok(up('copy of drawing.pdf', b1, 'misc/'))
assert dup['unchanged'] and dup['duplicate_of']==primary and dup['file_id']==primary, dup
assert not [f for f in ok(tool('list_files',{'project_id':pid}))['files'] if f['path'].startswith('misc/')]

# 8. move_file moves a primary with its parts; old versions stay readable; collisions refused
mv=ok(tool('move_file',{'file_id':primary,'new_path':'02.Design/عمران/Moved/','note':'test'}))
assert mv['path']=='02.Design/عمران/Moved/'+C+'.B1 - Pole Foundation.pdf' and len(mv['moved'])==3, mv
p=ok(tool('document_parts',{'file_id':primary}))
assert all(y['path'].startswith('02.Design/عمران/Moved/') for y in p['parts']), p
st,data,_=request('GET','/api/files/%s/download?version=1'%primary,token=USER,raw=True); assert st==200 and data==b1
assert tool('move_file',{'file_id':s1['file_id'],'new_path':p['parts'][1]['path'].rsplit('.',1)[0]+'.dxf'})[0]==409
assert tool('move_file',{'file_id':s1['file_id'],'new_path':'x/sheet.pdf'})[0]==422
ev=[e.get('event') for e in ok(tool('get_mdr',{'file_id':primary}))['events']]
assert 'moved' in ev and 'revision' in ev and 'part_added' in ev, ev

# 9. place=as_given: people may keep their own path, an AI may not while paths are enforced
F='1008-137-22-M-DS-004'
assert up(F+' - Pump datasheet.pdf', blob('pdf','ag'), 'agent-folder/', AG, place='as_given')[0]==403
g=ok(up(F+' - Pump datasheet.pdf', blob('pdf','human'), 'my-folder/', place='as_given'))
assert g['path']=='my-folder/'+F+' - Pump datasheet.pdf' and 'reason' not in g, g
ag=ok(up('1008-137-22-M-DS-005 - Valve datasheet.pdf', blob('pdf','agent'), 'agent-folder/', AG))
assert ag['path'].startswith('02.Design/مکانیک/1008-137-22-M-DS-005'), ag

# 10. set_file_info with the code of another document's primary → clear 409
st,body,_=tool('set_file_info',{'file_id':g['file_id'],'doc_code':C})
assert st==409 and 'primary' in str(body) and 'move_file' in str(body), body

# 11. deleting a primary needs with_parts while parts exist
st,body,_=tool('delete_file',{'file_id':primary}); assert st==409 and 'with_parts' in str(body), body
dl=ok(tool('delete_file',{'file_id':primary,'with_parts':True}))
assert sorted(dl['deleted_parts'])==sorted([s1['file_id'],s2['file_id']]), dl
assert C not in coded() and tool('get_document',{'file_id':s1['file_id']})[0]==404

# 12. an upload to an existing path keeps the old behavior (plain new version)
again=ok(up('make_dxf.py', b'print("v2")\n', '_workspace/taft2-batch2/'))
assert again['file_id']==h['file_id'] and again['version']==2 and 'reason' not in again, again

# 13. chunked upload (finish path) of a planned MDL code: the planned row gets version 1 at its rule folder
import secrets
P='1008-137-22-C-CA-020'
plan=ok(tool('plan_document',{'project_id':pid,'doc_code':P,'doc_title':'Pile calc','category':'calculation'}))
def chunked(name, data, **extra):
    uid=secrets.token_hex(16); b='tm-'+uuid.uuid4().hex
    body=(f'--{b}\r\nContent-Disposition: form-data; name="upload_id"\r\n\r\n{uid}\r\n--{b}\r\nContent-Disposition: form-data; name="index"\r\n\r\n0\r\n'
          f'--{b}\r\nContent-Disposition: form-data; name="chunk"; filename="c"\r\nContent-Type: application/octet-stream\r\n\r\n').encode()+data+f'\r\n--{b}--\r\n'.encode()
    ok(request('POST','/api/upload/chunk',body,USER,content_type='multipart/form-data; boundary='+b))
    return request('POST','/api/upload/finish',dict({'upload_id':uid,'total':1,'name':name,'project_id':pid,'path':'tmp-batch/'},**extra),USER)
c=ok(chunked(P+' - Pile calc - Rev00.pdf', blob('pdf','pile')))
assert c['file_id']==plan['file_id'] and c['version']==1 and c['path']=='02.Design/عمران/'+P+' - Pile calc/'+P+' - Pile calc - Rev00.pdf', c
d=ok(tool('get_document',{'file_id':c['file_id']}))['file']
assert d['doc_status']=='draft' and d['revision']=='Rev00', d
# a doc_code given with the upload works like a code in the name; the same code again is a version, not a 409
Q='1008-137-22-C-RP-030'
c1=ok(chunked('soil report.pdf', blob('pdf','soil1'), doc_code=Q, revision='00', doc_title='Soil report'))
c2=ok(chunked('soil report final.pdf', blob('pdf','soil2'), doc_code=Q, revision='01'))
assert c1['path'].startswith('02.Design/عمران/'+Q+' - soil report/'), c1
assert c2['file_id']==c1['file_id'] and c2['version']==2 and coded()[Q]['revision']=='01', (c1, c2)
# an old client uploading to the path it used before (no code in the name) gets a new version of the placed file
c3=ok(chunked('soil report.pdf', blob('pdf','soil3')))
assert c3['file_id']==c1['file_id'] and c3['version']==3, c3
# a code that is not a code by the project rules is not used for placement (stored as given, as before)
n=ok(chunked('notes.pdf', blob('pdf','notes'), doc_code='YZD-EL-CAL-001'))
assert n['path']=='tmp-batch/notes.pdf', n
print('V21 IDENTITY OK')
