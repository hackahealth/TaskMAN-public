"""Readable text only (no raw PDF bytes, no CAD data), "other" chosen on purpose vs uncategorized, planned MDL rows apart."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split("USER=ok(")[0])
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
pid=ok(tool('create_project',{'name':'Data quality acceptance','type':'engineering'}))['project_id']

def pdf(content: bytes) -> bytes:
    objs=[b'<< /Type /Catalog /Pages 2 0 R >>', b'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
          b'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
          b'<< /Length %d >>\nstream\n' % len(content) + content + b'\nendstream',
          b'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>']
    out=b'%PDF-1.4\n'; offs=[]
    for i,o in enumerate(objs):
        offs.append(len(out)); out+=b'%d 0 obj\n' % (i+1) + o + b'\nendobj\n'
    x=len(out); out+=b'xref\n0 %d\n0000000000 65535 f \n' % (len(objs)+1)
    for o in offs: out+=b'%010d 00000 n \n' % o
    return out+b'trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n' % (len(objs)+1, x)

# 1. a text PDF is searchable; a PDF of glyph codes is not indexed as text and says OCR is needed
good=ok(upload('/api/files/upload','geo/report.pdf',pdf(b'BT /F1 12 Tf 72 720 Td (Geotechnical report bearing capacity of the substation foundation) Tj ET'),USER,{'project_id':pid,'path':'geo/report.pdf'}))
junk=b'BT /F1 12 Tf 72 720 Td (' + bytes(range(1,8))*4 + b'\\377\\376\\375\\374\\373\\372\\371\\370\\367\\366\\365\\364' * 6 + b') Tj ET'
bad=ok(upload('/api/files/upload','geo/scan.pdf',pdf(junk),USER,{'project_id':pid,'path':'geo/scan.pdf'}))
hits=ok(tool('search',{'query':'bearing','project_id':pid,'types':['contents']}))['contents']
assert [h['path'] for h in hits]==['geo/report.pdf'], hits
r=ok(tool('read_file',{'file_id':bad['file_id']}))
assert 'text' not in r and r.get('text_status')=='no_readable_text', r
r=ok(tool('read_file',{'file_id':good['file_id']}))
assert 'bearing capacity' in r['text'], r
# 2. DXF: drawing labels are text, coordinates and CAD codes are not
dxf=('0\nSECTION\n2\nENTITIES\n0\nLINE\n8\n0\n10\n12.5\n20\n@33\n0\nTEXT\n8\nA\n1\nTRANSFORMER 2500kVA\n'
     '0\nMTEXT\n8\nA\n3\n{\\fArial|b0;\\U+067E\\U+0633\\U+062A}\\Pcompact \n1\nsubstation\n0\nENDSEC\n0\nEOF\n').encode()
ok(upload('/api/files/upload','cad/plan.dxf',dxf,USER,{'project_id':pid,'path':'cad/plan.dxf'}))
assert not ok(tool('search',{'query':'@33','project_id':pid,'types':['contents']}))['contents']
assert [h['path'] for h in ok(tool('search',{'query':'TRANSFORMER','project_id':pid,'types':['contents']}))['contents']]==['cad/plan.dxf']
assert ok(tool('search',{'query':'پست','project_id':pid,'types':['contents']}))['contents']
r=ok(tool('reindex_file_text',{'project_id':pid,'recheck':['pdf','dxf']}))
assert r['checked']==3 and r['indexed']==3 and not r['more'], r
assert ok(tool('reindex_file_text',{'project_id':pid,'recheck':['pdf','dxf'],'checked_before':r['checked_before']}))['checked']==0

# 3. "other" chosen on purpose is not uncategorized
a=ok(tool('write_file',{'project_id':pid,'path':'tools/script.py','content':'print(1)'}))['file_id']
b=ok(tool('write_file',{'project_id':pid,'path':'misc/notes.md','content':'notes'}))['file_id']
before=ok(tool('files_overview',{'project_id':pid}))
ok(tool('set_file_info',{'file_id':a,'category':'other'}))
o=ok(tool('files_overview',{'project_id':pid}))
assert o['uncategorized']==before['uncategorized']-1, (before, o)
assert o['categories']['other']['count']==before['categories']['other']['count']
ids=[d['id'] for d in ok(tool('list_documents',{'project_id':pid,'category':'uncategorized'}))['documents']]
assert b in ids and a not in ids
assert a in [d['id'] for d in ok(tool('list_documents',{'project_id':pid,'category':'other'}))['documents']]
br=ok(tool('browse_files',{'project_id':pid,'view':'category','category':'uncategorized','folder':['نیازمند دسته‌بندی','نامشخص']}))
assert b in [d['id'] for d in br['documents']] and a not in [d['id'] for d in br['documents']], br
ok(tool('auto_categorize_files',{'project_id':pid}))
assert ok(tool('list_documents',{'project_id':pid,'category':'other'}))['documents'][0]['category']=='other'

# 4. a planned MDL row is not a file
ok(tool('plan_document',{'project_id':pid,'doc_code':'DQ-EL-001','doc_title':'Single line diagram'}))
ctx=ok(tool('get_project_context',{'project_id':pid}))
assert all(not f['planned_only'] and f['version_no']>0 for f in ctx['files'])
assert [p['doc_code'] for p in ctx['planned_documents']]==['DQ-EL-001'] and ctx['planned_documents'][0]['planned_only']
assert ctx['file_counts']=={'files':len(ctx['files']),'planned_without_file':1}, ctx['file_counts']
assert ctx['context_manifest']['totals']['files']==len(ctx['files']) and ctx['context_manifest']['totals']['planned_documents']==1
o=ok(tool('files_overview',{'project_id':pid}))
assert o['files']==len(ctx['files']) and o['planned']==1 and o['total']==o['files']
br=ok(tool('browse_files',{'project_id':pid,'view':'path'}))
assert br['planned_rows']==1 and br['real_files']==len(ctx['files'])
print('DATA QUALITY OK')
