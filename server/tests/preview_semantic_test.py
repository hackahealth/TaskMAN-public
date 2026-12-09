import hashlib, http.client, io, json, threading, urllib.parse, uuid, zipfile
from http.server import BaseHTTPRequestHandler, HTTPServer

def req(method,path,body=None,token=None,raw=False,ctype=None):
    c=http.client.HTTPConnection('127.0.0.1',8080,timeout=120);h={}
    if token:h['Authorization']='Bearer '+token
    if body is not None and not isinstance(body,bytes):body=json.dumps(body).encode();h['Content-Type']='application/json'
    if ctype:h['Content-Type']=ctype
    c.request(method,path,body,h);r=c.getresponse();d=r.read();headers=dict(r.getheaders());status=r.status;c.close()
    if not raw:
        try:d=json.loads(d)
        except:pass
    assert status in [200,206],(status,d)
    return d,headers
U=req('POST','/api/login',{'username':'yaghoob','password':'secret123'})[0]['token']
def tool(name,args=None):return req('POST','/api/tools/'+name,args or {},U)[0]
def upload(name,data,pid):
    sep=uuid.uuid4().hex
    body=(f'--{sep}\r\nContent-Disposition: form-data; name="project_id"\r\n\r\n{pid}\r\n--{sep}\r\nContent-Disposition: form-data; name="file"; filename="{name}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode()+data+f'\r\n--{sep}--\r\n'.encode())
    return req('POST','/api/files/upload',body,U,ctype='multipart/form-data; boundary='+sep)[0]
pid=tool('create_project',{'name':'Preview and semantic acceptance'})['project_id']
doc=io.BytesIO()
with zipfile.ZipFile(doc,'w') as z:
    z.writestr('[Content_Types].xml','<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>')
    z.writestr('_rels/.rels','<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>')
    z.writestr('word/document.xml','<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Shared team memory acceptance document.</w:t></w:r></w:p></w:body></w:document>')
f=upload('test.docx',doc.getvalue(),pid)
url=tool('create_preview',{'file_id':f['file_id']})['preview_url'];path=urllib.parse.urlsplit(url).path
assert b'Shared team memory' in req('GET',path,raw=True)[0]
pdf,h=req('GET',path+'?format=pdf',raw=True);assert pdf.startswith(b'%PDF') and 'inline' in h['Content-Disposition'] and h['X-Frame-Options']=='SAMEORIGIN'
pf=upload('source.pdf',pdf,pid);purl=tool('create_preview',{'file_id':pf['file_id']})['preview_url']
assert req('GET',urllib.parse.urlsplit(purl).path,raw=True)[0].startswith(b'%PDF')
# Local OCR records version and page provenance; no external service is called.
ocr=tool('ocr_document',{'file_id':pf['file_id'],'language':'eng','first_page':1,'last_page':1});assert ocr['characters']>10
assert 'Shared team memory' in tool('read_file',{'file_id':pf['file_id']})['text']
# Deterministic local embeddings test exercises actual indexing and version-bound retrieval.
class Embeddings(BaseHTTPRequestHandler):
    def do_POST(self):
        data=json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        answer={'data':[{'index':i,'embedding':[1.0,0.1,0.2]} for i,_ in enumerate(data['input'])]}
        out=json.dumps(answer).encode();self.send_response(200);self.send_header('Content-Type','application/json');self.send_header('Content-Length',str(len(out)));self.end_headers();self.wfile.write(out)
    def log_message(self,*args):pass
server=HTTPServer(('127.0.0.1',18082),Embeddings);threading.Thread(target=server.serve_forever,daemon=True).start()
try:
    tool('semantic_settings',{'url':'http://127.0.0.1:18082/v1','model':'acceptance-embedding'})
    assert tool('reindex_knowledge',{'project_id':pid})['chunks']>0
    hits=tool('ask_project',{'project_id':pid,'question':'collaborative knowledge handover'})
    assert any(s.get('retrieval')=='semantic' and s['source']['version']==1 for s in hits['sources'])
finally:
    tool('semantic_settings',{'url':'','model':''});server.shutdown()
print('PREVIEW+SEMANTIC OK')
