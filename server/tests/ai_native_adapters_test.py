"""Native Claude/Gemini contracts over real mock HTTP; no paid provider credentials.
The shared engine suite covers queue races/budgets; this checks native wire formats, parsing,
usage normalization, bounded-output failures and cross-adapter fallback through the same queue.
"""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split('USER=ok(')[0])
from http.server import ThreadingHTTPServer
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
sfx=uuid.uuid4().hex[:8]
P=ok(tool('create_project',{'name':'Native adapters '+sfx}))['project_id']
seen=[]
class Provider(BaseHTTPRequestHandler):
    def log_message(self,*args): pass
    def do_POST(self):
        raw=self.rfile.read(int(self.headers.get('Content-Length',0)));body=json.loads(raw)
        seen.append({'path':self.path,'headers':dict(self.headers),'body':body})
        if self.path.endswith('/messages'):
            if body['model']=='claude-http-error':
                self.send_response(429);self.end_headers();self.wfile.write(b'private provider detail SECRET');return
            if body['model']=='claude-invalid': response={'content':[{'type':'tool_use','id':'tool','name':'delete_all'}],'stop_reason':'tool_use'}
            else:
                response={'content':[{'type':'text','text':'بخش اول'},{'type':'text','text':'بخش دوم'}],
                          'stop_reason':'max_tokens' if body['model']=='claude-incomplete' else 'end_turn',
                          'usage':{'input_tokens':11,'cache_creation_input_tokens':3,'cache_read_input_tokens':5,'output_tokens':7}}
        elif ':generateContent' in self.path:
            response={'candidates':[{'finishReason':'SAFETY' if 'blocked' in self.path else 'STOP',
                                     'content':{'role':'model','parts':[{'thought':True,'text':'hidden thoughts'}, {'text':'پاسخ Gemini'}, {'text':'ادامه'}]}}],
                      'usageMetadata':{'promptTokenCount':12,'candidatesTokenCount':8,'thoughtsTokenCount':11,'totalTokenCount':31}}
        else:
            response={'choices':[{'finish_reason':'stop','message':{'content':'fallback from native'}}],
                      'usage':{'prompt_tokens':4,'completion_tokens':3}}
        self.send_response(200);self.send_header('Content-Type','application/json');self.end_headers();self.wfile.write(json.dumps(response).encode())
server=ThreadingHTTPServer(('127.0.0.1',0),Provider)
threading.Thread(target=server.serve_forever,daemon=True).start()
url=f'http://127.0.0.1:{server.server_port}/v1'
def conn(adapter,model,**extra):
    return ok(tool('save_ai_connection',{'name':adapter+sfx+uuid.uuid4().hex[:4],'base_url':url,'model':model,'adapter':adapter,
             'api_key':'native-key-'+sfx,'allow_private':True,'project_ids':[P],'capabilities':['text'],**extra}))
def job(cid=None,**extra):
    payload={'project_id':P,'kind':'custom','prompt':'متن منبع آزمایشی','max_output_tokens':123,'idempotency_key':uuid.uuid4().hex,**extra}
    if cid: payload['connection_id']=cid
    return ok(tool('enqueue_ai_job',payload))['job_id']
def dispatch(j): return ok(tool('dispatch_ai_job',{'job_id':j}))
def measured(j): return ok(tool('list_ai_job_attempts',{'job_id':j}))['attempts'][0]
try:
    assert set(ok(tool('list_ai_connections'))['adapters'])=={'openai_compatible','anthropic_messages','gemini_generate_content'}
    base={'name':'invalid'+sfx,'base_url':url,'model':'test','allow_private':True,'adapter':'anthropic_messages','capabilities':['embedding']}
    assert tool('save_ai_connection',base)[0]==422
    assert tool('save_ai_connection',{**base,'adapter':'gemini_generate_content','capabilities':['transcription']})[0]==422
    for model in ['../other','gemini?key=leak','gemini:generateContent','models/../evil','gemini%2fother','gemini/other']:
        assert tool('save_ai_connection',{**base,'adapter':'gemini_generate_content','model':model,'capabilities':['text']})[0]==422,model
    assert tool('save_ai_connection',{**base,'adapter':'unknown','capabilities':['text']})[0]==422
    claude=conn('anthropic_messages','claude-test')
    cj=job(claude['id']);cr=dispatch(cj);assert cr['status']=='review' and cr['result']=='بخش اول\nبخش دوم',cr
    req=seen[-1];headers={k.lower():v for k,v in req['headers'].items()}
    assert req['path']=='/v1/messages' and headers['x-api-key']=='native-key-'+sfx and headers['anthropic-version']=='2023-06-01'
    assert 'authorization' not in headers and '?' not in req['path']
    assert req['body']['model']=='claude-test' and req['body']['max_tokens']==123
    assert req['body']['messages']==[{'role':'user','content':'متن منبع آزمایشی'}]
    cm=measured(cj);assert int(cm['input_tokens'])==19 and int(cm['output_tokens'])==7 and cm['adapter']=='anthropic_messages'
    gemini=conn('gemini_generate_content','models/gemini-test');assert gemini['model']=='gemini-test'
    gj=job(gemini['id']);gr=dispatch(gj);assert gr['status']=='review' and gr['result']=='پاسخ Gemini\nادامه' and 'hidden thoughts' not in gr['result'],gr
    req=seen[-1];headers={k.lower():v for k,v in req['headers'].items()}
    assert req['path']=='/v1/models/gemini-test:generateContent' and headers['x-goog-api-key']=='native-key-'+sfx
    assert 'authorization' not in headers and 'x-api-key' not in headers and '?' not in req['path']
    assert req['body']['contents']==[{'role':'user','parts':[{'text':'متن منبع آزمایشی'}]}]
    assert req['body']['generationConfig']['maxOutputTokens']==123
    gm=measured(gj);assert int(gm['input_tokens'])==12 and int(gm['output_tokens'])==19 and gm['adapter']=='gemini_generate_content'
    for adapter,model in [('anthropic_messages','claude-invalid'),('anthropic_messages','claude-incomplete'),('anthropic_messages','claude-http-error'),('gemini_generate_content','gemini-blocked')]:
        c=conn(adapter,model);j=job(c['id']);r=dispatch(j);assert r['status']=='retry' and 'result' not in r,r
        assert 'private provider detail' not in json.dumps(ok(tool('list_ai_jobs',{'project_id':P,'limit':100})))
    # Capacity/budget routing fallback is shared across adapters and never bypasses quota.
    F=ok(tool('create_project',{'name':'Native fallback '+sfx}))['project_id']
    native=conn('anthropic_messages','claude-test',project_ids=[F],daily_token_limit=100,priority=0)
    compat=conn('openai_compatible','mock',project_ids=[F],priority=100)
    fallback=job(project_id=F);fr=dispatch(fallback);assert fr['result']=='fallback from native',fr
    fm=measured(fallback);assert fm['connection_id']==compat['id'] and fm['adapter']=='openai_compatible'
    assert all('native-key' not in json.dumps(x) for x in ok(tool('list_ai_connections'))['connections'])
    print('AI NATIVE ADAPTERS OK')
finally:
    server.shutdown()
