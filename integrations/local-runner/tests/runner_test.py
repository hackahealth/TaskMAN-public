"""Exercise the real PowerShell runner against a fake TaskMAN and OpenAI-compatible model.
Run with: python3 integrations/local-runner/tests/runner_test.py
Requires Docker, or PWSH=/path/to/pwsh. No production connection is used.
"""
import json, os, pathlib, subprocess, tempfile, threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

ROOT = pathlib.Path(__file__).resolve().parents[3]
BIG = json.dumps({'history': 'مرحبا دنیا ' * 1800, 'next_offset': 123}, ensure_ascii=False)
state = {'claim': 0, 'model': 0, 'history': 0, 'finish': [], 'seen': '', 'paged': False}

class Server(BaseHTTPRequestHandler):
    def log_message(self, *args): pass
    def answer(self, obj, code=200):
        raw=json.dumps(obj, ensure_ascii=False).encode()
        self.send_response(code); self.send_header('Content-Type','application/json'); self.end_headers(); self.wfile.write(raw)
    def do_GET(self):
        if self.path=='/v1/models': self.answer({'data':[{'id':'test-model'}]})
        elif self.path=='/api/tools': self.answer({'tools':[{'name':'get_history','description':'history','input_schema':{'type':'object','properties':{}}}]})
        else: self.answer({},404)
    def do_POST(self):
        body=json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        name=self.path.rsplit('/',1)[-1]
        if name=='claim_due_job':
            state['claim']+=1
            assert body['model']=='test-model'
            self.answer({'job':{'id':'job1','name':'test','project_id':'p1','kind':'custom','instructions':'Read history completely and report.'}})
        elif name=='list_work_runs': self.answer({'runs':[{'id':'run1','job_id':'job1','status':'running'}]})
        elif name=='get_history':
            state['history']+=1
            assert body['work_run_id']=='run1'
            self.answer(json.loads(BIG))
        elif name=='checkpoint_work_run': self.answer({'ok':True})
        elif name=='finish_agent_job':
            state['finish'].append(body); self.answer({'ok':True})
        elif name=='completions':
            state['model']+=1
            if state['model']==1: self.answer({'error':'temporary'},503);return
            last=body['messages'][-1]
            if last['role']=='user': tool,args='get_history',{}
            elif last['name']=='get_history':
                meta=json.loads(last['content']); assert meta['paged_result']; state['paged']=True
                tool,args='runner_read_result',{'result_id':meta['result_id'],'offset':0}
            else:
                chunk=json.loads(last['content']);state['seen']+=chunk['text']
                if chunk['next_offset'] is None:
                    assert json.loads(state['seen'])==json.loads(BIG)
                    self.answer({'choices':[{'message':{'role':'assistant','content':'تمام صفحات تاریخچه با موفقیت بررسی شد.'}}]});return
                tool,args='runner_read_result',{'result_id':chunk['result_id'],'offset':chunk['next_offset']}
            self.answer({'choices':[{'message':{'role':'assistant','content':None,'tool_calls':[{'id':f'call{state["model"]}','type':'function','function':{'name':tool,'arguments':json.dumps(args)}}]}}]})
        else: self.answer({},404)

server=ThreadingHTTPServer(('127.0.0.1',0),Server)
threading.Thread(target=server.serve_forever,daemon=True).start()
url=f'http://127.0.0.1:{server.server_port}'
cfg=json.loads((ROOT/'integrations/local-runner/config.example.json').read_text())
cfg.update(server=url,lmstudio_url=url+'/v1',token='test-token',model='test-model',max_steps=30,tool_chunk_chars=1000)
with tempfile.TemporaryDirectory() as tmp:
    file=pathlib.Path(tmp)/'config.json';file.write_text(json.dumps(cfg))
    ps=os.environ.get('PWSH')
    if ps: cmd=[ps,'-NoProfile','-File',str(ROOT/'integrations/local-runner/taskman-runner.ps1'),'-Config',str(file),'-Once']
    else: cmd=['docker','run','--rm','--network','host','-v',f'{ROOT}:/src','-v',f'{tmp}:/test','mcr.microsoft.com/powershell:7.4-ubuntu-22.04','pwsh','-NoProfile','-File','/src/integrations/local-runner/taskman-runner.ps1','-Config','/test/config.json','-Once']
    environment=os.environ.copy()
    if ps: environment['TASKMAN_RUNNER_LOG']=str(pathlib.Path(tmp)/'runner.log')
    else: cmd[3:3]=['-e','TASKMAN_RUNNER_LOG=/test/runner.log']
    result=subprocess.run(cmd,text=True,capture_output=True,timeout=90,env=environment)
    assert result.returncode==0,(result.stdout,result.stderr)
server.shutdown()
assert state['claim']==1 and state['history']==1,state
assert state['paged'] and len(state['finish'])==1 and state['finish'][0]['status']=='ok',state
assert state['model']>3,state
print('RUNNER INTEGRATION OK (UTF-8, lossless paging, model retry, exactly-once tool execution, final report)')
