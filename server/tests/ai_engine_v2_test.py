"""v2 internal API and shared worker queue: real HTTP mock, leases, ACL, metering and transcription.
Runs against the isolated TaskMAN test server; never calls a paid model API.
"""
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split('USER=ok(')[0])
from http.server import ThreadingHTTPServer
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
sfx=uuid.uuid4().hex[:8]
P=ok(tool('create_project',{'name':'AI engine '+sfx}))['project_id']
Q=ok(tool('create_project',{'name':'AI isolation '+sfx}))['project_id']
agent=ok(request('POST','/api/agents',{'name':'AI queue '+sfx,'kind':'local','scopes':['read','write'],'project_ids':[P]},USER))
a=agent['token']
seen=[]
slow_lock=threading.Lock();slow_now=[];slow_peak=[]
class Provider(BaseHTTPRequestHandler):
    def log_message(self,*args): pass
    def do_POST(self):
        raw=self.rfile.read(int(self.headers.get('Content-Length',0)))
        seen.append((self.path,self.headers.get('Authorization'),raw))
        if self.path.endswith('/audio/transcriptions'):
            assert b'file' in raw and b'RIFF' in raw
            body={'text':'متن واقعی پیام صوتی آزمایشی'}
        elif self.path.endswith('/embeddings'):
            body={'data':[{'index':0,'embedding':[0.25,0.5,0.75]}],'usage':{'prompt_tokens':8,'total_tokens':8}}
        else:
            data=json.loads(raw)
            if data['model']=='fail':
                self.send_response(503);self.end_headers();self.wfile.write(b'provider failure with private detail');return
            if data['model']=='slow':
                with slow_lock: slow_now.append(1); slow_peak.append(len(slow_now))
                time.sleep(.6)
                with slow_lock: slow_now.pop()
            content='پاسخ مستند آزمایشی'
            if 'Extract only explicit commitments' in data['messages'][0]['content']:
                content=json.dumps({'items':[{'text':'ارسال گزارش تا موعد توافق‌شده','owed_by':'us','party':None,'due_at':None,'quote':'متعهد به ارسال گزارش هستیم'}]},ensure_ascii=False)
            body={'choices':[{'message':{'content':content}}]}
            if data['model']!='unmetered': body['usage']={'prompt_tokens':12,'completion_tokens':7}
        self.send_response(200);self.send_header('Content-Type','application/json');self.end_headers();self.wfile.write(json.dumps(body).encode())
server=ThreadingHTTPServer(('127.0.0.1',0),Provider)
thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
url=f'http://127.0.0.1:{server.server_port}/v1'
def conn(name='primary',**extra):
    return ok(tool('save_ai_connection',{'name':name+sfx,'base_url':url,'model':'mock','api_key':'test-secret-'+sfx,'allow_private':True,'local':True,'project_ids':[P],'daily_token_limit':100000,**extra}))
def job(**extra):
    return ok(tool('enqueue_ai_job',{'project_id':P,'kind':'custom','prompt':'فقط سند نسخه ۱ را خلاصه کن','idempotency_key':uuid.uuid4().hex,**extra}))['job_id']
def getjob(jid,tok=USER): return next(j for j in ok(tool('list_ai_jobs',{'project_id':P,'limit':100},tok))['jobs'] if j['id']==jid)
try:
    assert tool('save_ai_connection',{'name':'no','base_url':url,'model':'mock'})[0]==422
    assert tool('save_ai_connection',{'name':'no','base_url':'http://169.254.169.254','model':'mock','allow_private':True})[0]==422
    assert tool('save_ai_connection',{'name':'no','base_url':url+'?key=x','model':'mock','allow_private':True})[0]==422
    c=conn(); cid=c['id']; assert c['has_key'] and 'api_key' not in json.dumps(c)
    assert tool('list_ai_connections',{},a)[0]==403
    assert tool('save_ai_connection',{'connection_id':cid,'base_version':0,'name':'stale'})[0]==409
    listed=ok(tool('list_ai_connections'))['connections'];assert not any('test-secret' in json.dumps(x) for x in listed)
    payload={'project_id':P,'kind':'custom','prompt':'source v1','idempotency_key':'stable-'+sfx,'connection_id':cid}
    first=ok(tool('enqueue_ai_job',payload));again=ok(tool('enqueue_ai_job',payload));assert first['job_id']==again['job_id'] and not again['created']
    assert tool('enqueue_ai_job',{**payload,'prompt':'changed'})[0]==409
    assert tool('enqueue_ai_job',{**payload,'project_id':Q})[0]==403
    assert tool('enqueue_ai_job',{**payload,'project_id':Q},a)[0]==403
    jid=first['job_id']; result=ok(tool('dispatch_ai_job',{'job_id':jid}));assert result['status']=='review',result
    assert seen[-1][0]=='/v1/chat/completions' and seen[-1][1]=='Bearer test-secret-'+sfx
    assert ok(tool('dispatch_ai_job',{'job_id':jid}))['job'] is None
    assert getjob(jid)['attempts']==1
    measured=ok(tool('list_ai_job_attempts',{'job_id':jid}))['attempts'][0];assert measured['model']=='mock' and int(measured['input_tokens'])==12 and int(measured['output_tokens'])==7
    assert tool('save_ai_connection',{'name':'badipv6','base_url':'http://[fe90::1]','model':'mock','allow_private':True})[0]==422
    assert tool('save_ai_connection',{'name':'badmapped','base_url':'https://[::ffff:127.0.0.1]','model':'mock'})[0]==422
    assert tool('dispatch_ai_job',{'job_id':jid},a)[0]==403
    assert not ok(tool('configure_ai_engine'))['enabled']
    assert ok(tool('configure_ai_engine',{'enabled':True}))['enabled']
    ok(tool('configure_ai_engine',{'enabled':False}))
    # External and internal workers compete for one durable job, late/forged completions fail.
    ext=job();claimed=ok(tool('claim_ai_job',{'job_id':ext},a))['job'];assert claimed['id']==ext and claimed['lease_token']
    assert ok(tool('dispatch_ai_job',{'job_id':ext}))['job'] is None
    assert tool('finish_ai_job',{'job_id':ext,'lease_token':'fake','status':'ok','result':'forged'},a)[0]==409
    assert tool('finish_ai_job',{'job_id':ext,'lease_token':claimed['lease_token'],'status':'ok','result':'wrong actor'})[0]==409
    assert ok(tool('finish_ai_job',{'job_id':ext,'lease_token':claimed['lease_token'],'status':'ok','result':'actual external report'},a))['status']=='review'
    assert 'lease_token' not in getjob(ext)
    # local_only does not trust a runner merely asserting local=true.
    local=job(local_only=True,connection_id=cid)
    assert ok(tool('claim_ai_job',{'job_id':local,'local':True},a))['job'] is None
    c=ok(tool('save_ai_connection',{'connection_id':cid,'base_version':c['version'],'runner_agent_ids':[agent['agent_id']]}))
    held=ok(tool('claim_ai_job',{'job_id':local,'local':True},a))['job'];assert held
    ok(tool('cancel_ai_job',{'job_id':local}))
    assert tool('finish_ai_job',{'job_id':local,'lease_token':held['lease_token'],'status':'ok','result':'late'},a)[0]==409
    # Provider errors are sanitized; bounded retry never claims before backoff.
    bad=conn('bad',model='fail');badjob=job(connection_id=bad['id'])
    failure=ok(tool('dispatch_ai_job',{'job_id':badjob}));assert failure['status']=='retry'
    assert 'private detail' not in json.dumps(getjob(badjob))
    assert ok(tool('dispatch_ai_job',{'job_id':badjob}))['job'] is None
    # Embedding capability routing and structured results.
    emb=conn('embedding',capabilities=['embedding'])
    eid=job(connection_id=emb['id'],kind='embedding')
    er=ok(tool('dispatch_ai_job',{'job_id':eid}));assert json.loads(er['result'])['embedding']==[.25,.5,.75]
    # Concurrency is reserved while provider request runs.
    slow=conn('slow',model='slow',max_concurrency=1)
    # A worker of PHP's test server may take both connections and answer them one after the other; then both rightly run.
    # The rule is that the provider never sees two at once; repeat until the two requests really overlapped.
    for attempt in range(8):
        j1=job(connection_id=slow['id']);j2=job(connection_id=slow['id'])
        with futures.ThreadPoolExecutor(2) as pool:
            outcomes=list(pool.map(lambda j:ok(tool('dispatch_ai_job',{'job_id':j})),[j1,j2]))
        assert max(slow_peak)==1,'provider concurrency exceeded'
        if sum(x['job'] is not None for x in outcomes)==1: break
    else: raise AssertionError(outcomes)
    # Missing usage stays conservatively reserved and can exhaust the configured budget.
    tight=conn('tight',model='unmetered',daily_token_limit=2200)
    tj1=job(connection_id=tight['id'],prompt='short',max_output_tokens=32)
    assert ok(tool('dispatch_ai_job',{'job_id':tj1}))['status']=='review'
    tj2=job(connection_id=tight['id'],prompt='short',max_output_tokens=32)
    assert ok(tool('dispatch_ai_job',{'job_id':tj2}))['job'] is None
    # Voice sends original authorized bytes; review applies searchable text once, no invented action/task.
    task=ok(tool('create_task',{'project_id':P,'title':'voice '+sfx}))['task_id']
    audio=ok(upload('/api/attachments','voice.wav',b'RIFF'+b'\0'*20,USER,{'task_id':task,'kind':'voice'}))['attachment_id']
    voiceconn=conn('voice',capabilities=['transcription'])
    vj=ok(tool('enqueue_ai_job',{'project_id':P,'kind':'voice','attachment_id':audio,'connection_id':voiceconn['id'],'idempotency_key':'voice-'+sfx}))['job_id']
    vr=ok(tool('dispatch_ai_job',{'job_id':vj}));assert vr['status']=='review' and 'پیام صوتی' in vr['result']
    assert tool('apply_ai_transcript',{'job_id':vj},a)[0]==403
    assert ok(tool('apply_ai_transcript',{'job_id':vj}))['status']=='applied'
    assert tool('apply_ai_transcript',{'job_id':vj})[0]==409
    comments=ok(tool('list_task_comments',{'task_id':task}))['comments'];assert any('پیام صوتی' in x['body'] for x in comments)
    # Standard jobs carry real bounded source text and apply with immutable source guards.
    f=ok(tool('write_file',{'project_id':P,'path':'engine-source-'+sfx+'.md','content':'نسخه نخست: متعهد به ارسال گزارش هستیم'}))['file_id']
    ok(tool('write_file',{'project_id':P,'path':'engine-source-'+sfx+'.md','content':'نسخه دوم: متعهد به ارسال گزارش هستیم. کابل جدید افزوده شد.'}))
    rev=job(kind='revision_summary',source_file_id=f,source_version=2,connection_id=cid,prompt='')
    rr=ok(tool('dispatch_ai_job',{'job_id':rev}));assert rr['status']=='review'
    supplied=json.loads(seen[-1][2])['messages'][0]['content'];assert 'نسخه نخست' in supplied and 'کابل جدید' in supplied
    assert ok(tool('apply_ai_job',{'job_id':rev}))['status']=='applied'
    assert tool('apply_ai_job',{'job_id':rev})[0]==409
    stale=job(kind='revision_summary',source_file_id=f,source_version=2,connection_id=cid,prompt='')
    ok(tool('dispatch_ai_job',{'job_id':stale}))
    ok(tool('write_file',{'project_id':P,'path':'engine-source-'+sfx+'.md','content':'نسخه سوم: متعهد به ارسال گزارش هستیم.'}))
    assert tool('apply_ai_job',{'job_id':stale})[0]==409
    commitments=job(kind='commitments',source_file_id=f,source_version=3,connection_id=cid,prompt='')
    ok(tool('dispatch_ai_job',{'job_id':commitments}))
    applied=ok(tool('apply_ai_job',{'job_id':commitments}));assert len(applied['applied']['commitment_ids'])==1
    assert tool('apply_ai_job',{'job_id':commitments},a)[0]==403
    brief=ok(tool('queue_ai_project_brief',{'project_id':P,'connection_id':cid}))['job_id']
    ok(tool('dispatch_ai_job',{'job_id':brief}))
    assert 'AI engine' in json.loads(seen[-1][2])['messages'][0]['content']
    assert ok(tool('apply_ai_job',{'job_id':brief}))['status']=='applied'
    stale_brief=ok(tool('queue_ai_project_brief',{'project_id':P,'connection_id':cid}))['job_id']
    ok(tool('dispatch_ai_job',{'job_id':stale_brief}))
    ok(tool('create_task',{'project_id':P,'title':'source changes after brief generation'}))
    assert tool('apply_ai_job',{'job_id':stale_brief})[0]==409
    # Revoking the originating connector stops deferred owner-side dispatch.
    origin=ok(request('POST','/api/agents',{'name':'revoked queue '+sfx,'kind':'local','scopes':['read','write'],'project_ids':[P]},USER))
    revoked=ok(tool('enqueue_ai_job',{'project_id':P,'kind':'custom','prompt':'deferred','idempotency_key':'revoked-'+sfx,'connection_id':cid},origin['token']))['job_id']
    tokens=ok(request('GET','/api/agents',token=USER))
    # Remove this connection's write access (all existing credentials immediately lose it).
    ok(request('POST','/api/agents/'+str(origin['agent_id'])+'/access',{'scopes':['read'],'project_ids':[P]},USER))
    assert ok(tool('dispatch_ai_job',{'job_id':revoked}))['job'] is None
    # A transcription-only test is explicit rather than silently selecting the wrong capability.
    assert tool('test_ai_connection',{'connection_id':voiceconn['id'],'project_id':P})[0]==422
    print('AI ENGINE V2 OK')
finally:
    server.shutdown()
