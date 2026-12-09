"""v2: logical file identity, presentation, immutable standards and exact-version quality gate."""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split("USER=ok(")[0])
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
pid=ok(tool('create_project',{'name':'v2 documents '+uuid.uuid4().hex[:6]}))['project_id']
other=ok(tool('create_project',{'name':'v2 other'}))['project_id']
ag=ok(request('POST','/api/agents',{'name':'v2 doc writer','kind':'gpt','scopes':['read','write'],'project_ids':[pid]},USER))['token']
f=ok(tool('write_file',{'project_id':pid,'path':'spec.md','content':'same bytes'}))
g=ok(tool('write_file',{'project_id':pid,'path':'contract.md','content':'same bytes'}))
assert f['file_id']!=g['file_id'] and g['duplicate_content'][0]['id']==f['file_id']
assert len(ok(tool('find_duplicate_files',{'project_id':pid}))['groups'])==1
assert tool('find_duplicate_files',{'project_id':other},ag)[0]==403
ok(tool('set_file_presentation',{'file_id':f['file_id'],'pinned':True,'workspace_role':'working_draft'}))
b=ok(tool('browse_files',{'project_id':pid,'view':'flat','pinned':True,'workspace_role':'working_draft','sort':'recent'}))
assert b['total_files']==1 and b['documents'][0]['id']==f['file_id']
assert tool('set_file_presentation',{'file_id':f['file_id'],'workspace_role':'random'})[0] in (400,422)
std={'language':'fa','font':{'fa':'Vazirmatn','en':'Arial','formula':'Cambria Math','size':11,'heading_size':14},
     'qa':{'required':True},'applicable_codes':[{'code':'IEC 62548','edition':'2016'}],
     'issue_stages':[{'id':'review','codes':{'contractor':'IFR','consultant':'IFR','client':'IFR'}}]}
ok(tool('save_project_standards',{'project_id':pid,'base_version':0,'data':std}))
assert tool('save_project_standards',{'project_id':pid,'base_version':1,'data':dict(std,font={'size':0})})[0] in (400,422)
qa=ok(tool('get_document_qa',{'file_id':f['file_id']})); assert qa['required'] and not qa['passed']
issue=ok(tool('request_issue',{'file_id':f['file_id'],'stage_id':'review'}))
assert tool('decide_issue',{'issue_id':issue['issue_id'],'decision':'approved'})[0]==409
assert tool('set_file_info',{'file_id':f['file_id'],'doc_status':'issued'})[0]==409
assert tool('create_transmittal',{'project_id':pid,'file_ids':[f['file_id']],'purpose':'for_review'})[0]==409
assert tool('portal_publish',{'project_id':pid,'file_ids':[f['file_id']],'notify':False})[0]==409
render=ok(tool('write_file',{'project_id':pid,'path':'review-render.svg','content':'<svg xmlns="http://www.w3.org/2000/svg"/>'}))
checks={k:{'status':'pass','evidence':'Reviewed exact version by named checker'} for k in ['sources','identity','fonts','bidi','layout','visual']}
args={'file_id':f['file_id'],'version':1,'sha256':qa['sha256'],'standard_version':1,'checks':checks,'render_file_id':render['file_id']}
assert not ok(tool('record_document_qa',args,ag))['passed']
assert not ok(tool('get_document_qa',{'file_id':f['file_id']}))['passed']
assert tool('record_document_qa',dict(args,sha256='0'*64))[0]==409
assert tool('record_document_qa',dict(args,render_file_id=g['file_id'],standard_version=0))[0]==409
assert tool('record_document_qa',dict(args,render_file_id=g['file_id']))[0]==422
assert tool('record_document_qa',dict(args,render_file_id=f['file_id']))[0]==422
ok(tool('record_document_qa',args))
assert ok(tool('get_document_qa',{'file_id':f['file_id']}))['passed']
ok(tool('decide_issue',{'issue_id':issue['issue_id'],'decision':'approved'}))
ok(tool('write_file',{'project_id':pid,'path':'spec.md','content':'new version'}))
assert not ok(tool('get_document_qa',{'file_id':f['file_id']}))['passed']
assert ok(tool('get_document_qa',{'file_id':f['file_id'],'version':1}))['passed']
ok(tool('save_project_standards',{'project_id':pid,'base_version':1,'data':dict(std,font={'fa':'Vazirmatn','en':'Arial','size':12})}))
assert not ok(tool('get_document_qa',{'file_id':f['file_id'],'version':1}))['passed']
# Generated manifest snapshots historical template/version, fonts, source hash, and hash of output.
tpl=ok(tool('generate_document',{'project_id':pid,'kind':'document','fields':{'doc_code':'D-1','title':'Title','sections':[{'heading':'H','body':'B'}]}}))
manifest=ok(tool('generation_manifest',{'file_id':tpl['file_id']}))['generations'][0]
assert manifest['standard_version']==2 and manifest['standard']['font']['size']==12 and manifest['sha256']==tpl['sha256']
# DOCX table headers repeat and rows are not split across pages.
import urllib.request,zipfile,io
binary=request('GET','/api/files/'+tpl['file_id']+'/download',token=USER,raw=True)[1]
xml=zipfile.ZipFile(io.BytesIO(binary)).read('word/document.xml').decode()
assert '<w:cantSplit/>' in xml and '<w:keepNext/>' in xml
# Unified normalized metadata/content search: metadata outranks a more recent body-only hit.
meta=ok(tool('write_file',{'project_id':pid,'path':'کیفیت ۱۲.md','content':'metadata-only document'}))
body=ok(tool('write_file',{'project_id':pid,'path':'body-search.md','content':'موضوع كيفيت ١٢ در متن است'}))
hidden=ok(tool('write_file',{'project_id':other,'path':'body-search.md','content':'کیفیت 12 private'}))
sr=ok(tool('browse_files',{'project_id':pid,'view':'flat','q':'كيفيت ۱۲','sort':'recent'}))
assert [x['id'] for x in sr['documents']]==[meta['file_id'],body['file_id']],sr
assert sr['documents'][0]['search_match']=='metadata' and sr['documents'][1]['search_match']=='content'
assert sr['documents'][1]['search_source']['version']==1 and 'کیفیت' in sr['documents'][1]['search_source']['snippet']
assert not sr['search_has_more'] and sr['search_limit']==500
assert hidden['file_id'] not in [x['id'] for x in sr['documents']]
assert ok(tool('browse_files',{'project_id':pid,'view':'flat','q':'a b c d e f g'}))['query_truncated']
print('DOCUMENTS V2 OK')
