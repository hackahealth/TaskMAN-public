"""2.1 voice -> task in the bots: with an owner-configured speech-to-text connection a voice note is transcribed at once,
the task gets the transcript (title = first line, <=120 chars), the project comes from #CODE / a code / a project name, the
chat gets a Persian confirmation and usage is metered like AiEngine. Without such a connection (or when it fails) nothing is
sent anywhere and the 2.0 behaviour (Inbox item + AI transcription task) stays.
The Bot API and the OpenAI-compatible provider are one local stub. Run: B=http://127.0.0.1:8080 python3 tests/v21_bot_test.py"""
import http.server, os, re, subprocess, tempfile, threading, urllib.parse
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split('USER=ok(')[0])

SERVER = Path(__file__).resolve().parent.parent
request('POST','/api/setup',{'setup_key':'setupkey123','username':'yaghoob','password':'secret123'})
USER=ok(request('POST','/api/login',{'username':'yaghoob','password':'secret123'}))['token']
OWNER=ok(request('GET','/api/me',token=USER))['user_id']
sfx=uuid.uuid4().hex[:6]

def php(code, arg=None):
    boot = ("<?php chdir(" + repr(str(SERVER)) + "); spl_autoload_register(function($c){ if (str_starts_with($c,'TaskMan\\\\')) { $f=" + repr(str(SERVER / 'src')) +
            ".'/'.str_replace('\\\\','/',substr($c,8)).'.php'; if (is_file($f)) require $f; } });\n"
            "use TaskMan\\{Bot, Db};\n$IN = json_decode($argv[1] ?? 'null', true);\n")
    with tempfile.NamedTemporaryFile('w', suffix='.php', delete=False) as f:
        f.write(boot + code)
    try:
        out = subprocess.run(['php', f.name, json.dumps(arg)], capture_output=True, text=True, timeout=60)
    finally:
        os.unlink(f.name)
    assert out.returncode == 0, out.stderr + out.stdout
    return json.loads(out.stdout)

# ---- pure transcript -> task parsing
projects=[{'id':'p1','name':'نیروگاه تفت ۲','code':'TFT2','client_code':None},
          {'id':'p2','name':'تفت','code':'TF','client_code':'C-77'},
          {'id':'p3','name':'Solar Yazd','code':'SY','client_code':''}]
long='لطفاً '+'گزارش پیشرفت هفتگی کارهای برق و سیویل را آماده کن '*5
v=php("echo json_encode(array_map(fn($t)=>Bot::voiceTask($t,$IN['p']),$IN['t']));",{'p':projects,'t':[
    'برای #TFT2 نقشه‌های تابلو را بازبینی کن.\nخط دوم',   # hashtag, removed from the title
    'جلسه با کارفرمای پروژه sy فردا ساعت ده',              # code as a word (case-insensitive)
    'در نیروگاه تفت 2 کابل‌کشی را بررسی کن',                # longest name wins (digits normalised)
    'یک کار عمومی بدون پروژه',
    long,
    'کد c-77 را پیگیری کن']})
assert v[0]['project_id']=='p1' and v[0]['matched']=='hashtag' and v[0]['title']=='برای نقشه‌های تابلو را بازبینی کن.' and 'خط دوم' in v[0]['description'], v[0]
assert v[1]['project_id']=='p3' and v[1]['matched']=='code', v[1]
assert v[2]['project_id']=='p1' and v[2]['matched']=='name', v[2]
assert v[3]['project_id'] is None and v[3]['title']=='یک کار عمومی بدون پروژه'
assert len(v[4]['title'])<=120 and v[4]['title'].endswith('…') and v[4]['description']==long.strip(), v[4]
assert v[5]['project_id']=='p2'

# ---- stub: Bot API + OpenAI-compatible transcription
STATE={'stt':[], 'transcript':'', 'fail':False}
class Stub(http.server.BaseHTTPRequestHandler):
    def log_message(self,*a): pass
    def reply(self, out, code=200, raw=None):
        data = raw if raw is not None else json.dumps(out).encode()
        self.send_response(code); self.send_header('Content-Type','application/json'); self.send_header('Content-Length',str(len(data))); self.end_headers(); self.wfile.write(data)
    def do_GET(self):
        if '/file/bot' in self.path: return self.reply(None, raw=b'RIFF\x24\x00\x00\x00WAVEfmt fake voice bytes')
        self.reply({'ok':False},404)
    def do_POST(self):
        raw=self.rfile.read(int(self.headers.get('Content-Length') or 0))
        if self.path.endswith('/audio/transcriptions'):
            STATE['stt'].append(raw)
            if STATE['fail']: return self.reply({'error':'down'},503)
            return self.reply({'text':STATE['transcript'],'usage':{'prompt_tokens':40,'completion_tokens':12}})
        m=re.search(r'/bot[^/]+/(\w+)$',self.path)
        if m and m.group(1)=='getFile': return self.reply({'ok':True,'result':{'file_id':'f1','file_path':'voice/file_1.oga'}})
        self.reply({'ok':True,'result':{'message_id':1}})
stub=http.server.ThreadingHTTPServer(('127.0.0.1',0),Stub); threading.Thread(target=stub.serve_forever,daemon=True).start()
STUB=f'http://127.0.0.1:{stub.server_address[1]}'

ok(tool('save_settings',{'telegram':{'token':'111:tg','api_base':STUB}}))
HOOK=urllib.parse.urlparse(ok(tool('get_settings'))['bot_webhooks']['telegram']).path
upd=[1000]
def tg(text=None, voice=False, caption=None):
    upd[0]+=1
    m={'message_id':upd[0],'chat':{'id':4242,'type':'private'},'from':{'id':4242}}
    if voice: m['voice']={'file_id':'f1','file_size':40,'mime_type':'audio/ogg','duration':3}
    if text is not None: m['text']=text
    if caption is not None: m['caption']=caption
    return ok(request('POST',HOOK,{'update_id':upd[0],'message':m}))['text']
code=ok(tool('bot_link_code'))['code']
assert 'اتصال برقرار شد' in tg('/start '+code)

pid=ok(tool('create_project',{'name':'پست برق '+sfx,'code':'V21B'+sfx[:3].upper()}))['project_id']
PCODE='V21B'+sfx[:3].upper()
named=ok(tool('create_project',{'name':'ایستگاه آزمایشی '+sfx}))['project_id']
def tasks_with(text, q=None):
    """Full rows of tasks whose title or description contains text (found through query_tasks, read with get_task)."""
    hits=ok(tool('query_tasks',{'q':q or text,'limit':100}))['tasks']
    rows=[ok(tool('get_task',{'task_id':h['id']})) for h in hits]
    return {t['id']:t for t in rows if text in (t.get('title') or '') or text in (t.get('description') or '')}

# switch off any other transcription connection of this workspace (earlier suites) so routing is deterministic
for c in ok(tool('list_ai_connections'))['connections']:
    if 'transcription' in c['capabilities'] and c['enabled']:
        ok(tool('save_ai_connection',{'connection_id':c['id'],'base_version':c['version'],'enabled':False}))

# 1) no speech-to-text connection: 2.0 behaviour, nothing is sent to any provider
r=tg(voice=True)
assert 'به هوش مصنوعی سپرده شد' in r and 'ویس متنی شد و' not in r, r
assert STATE['stt']==[]

# 2) owner-configured connection: transcribed at once, project from #CODE in the transcript
conn=ok(tool('save_ai_connection',{'name':'stt '+sfx,'base_url':STUB+'/v1','model':'whisper-mock','allow_private':True,
    'capabilities':['transcription'],'priority':0,'daily_token_limit':100000}))
STATE['transcript']=f'#{PCODE} گزارش آزمون رله‌ها را تا شنبه {sfx} بفرست'
r=tg(voice=True)
assert len(STATE['stt'])==1 and b'RIFF' in STATE['stt'][0]
assert 'ویس متنی شد' in r and 'پست برق '+sfx in r and f'گزارش آزمون رله‌ها را تا شنبه {sfx} بفرست' in r, r
t=list(tasks_with(f'تا شنبه {sfx}', 'گزارش آزمون').values())
assert len(t)==1 and t[0]['project_id']==pid and t[0]['title']==f'گزارش آزمون رله‌ها را تا شنبه {sfx} بفرست', t
assert 'متن ویس' in t[0]['description'] and sfx in t[0]['description']
att=ok(tool('get_task',{'task_id':t[0]['id']}))
assert any(a.get('kind')=='voice' for a in att.get('attachments',[])), att.get('attachments')
assert not tasks_with(f'متنی کردن ویس: گزارش آزمون رله‌ها را تا شنبه {sfx}', 'متنی کردن ویس'), 'no AI transcription task for an already transcribed voice'
use=php("$q=Db::pdo()->prepare(\"SELECT status,input_tokens,output_tokens,actual_usage FROM ai_engine_attempts WHERE connection_id=? ORDER BY started_at\"); $q->execute([$IN]); echo json_encode($q->fetchAll(PDO::FETCH_ASSOC));", conn['id'])
assert len(use)==1 and use[0]['status']=='ok' and int(use[0]['input_tokens'])==40 and int(use[0]['output_tokens'])==12 and int(use[0]['actual_usage'])==1, use

# 3) project by its name in the transcript; caption kept in the description
STATE['transcript']=f'در ایستگاه آزمایشی {sfx} ترانس را بازدید کن'
r=tg(voice=True, caption='یادداشت میدانی')
assert 'ایستگاه آزمایشی '+sfx in r, r
t=list(tasks_with(f'ایستگاه آزمایشی {sfx} ترانس', 'ترانس').values())
assert len(t)==1 and t[0]['project_id']==named and t[0]['description'].startswith('یادداشت میدانی'), t

# 4) #CODE in the caption wins; transcript without a project
STATE['transcript']=f'خرید فیوز یدکی {sfx}'
r=tg(voice=True, caption='#'+PCODE)
t=list(tasks_with(f'خرید فیوز یدکی {sfx}', 'فیوز').values())
assert len(t)==1 and t[0]['project_id']==pid, (r,t)

# 5) provider failure: falls back to the 2.0 path, the attempt is recorded as an error
STATE['fail']=True
r=tg(voice=True)
assert 'به هوش مصنوعی سپرده شد' in r, r
use=php("$q=Db::pdo()->prepare(\"SELECT status FROM ai_engine_attempts WHERE connection_id=? ORDER BY started_at\"); $q->execute([$IN]); echo json_encode($q->fetchAll(PDO::FETCH_COLUMN));", conn['id'])
assert use[-1]=='error', use
STATE['fail']=False

# 6) a disabled connection is never used
c=ok(tool('list_ai_connections'))['connections']; c=next(x for x in c if x['id']==conn['id'])
ok(tool('save_ai_connection',{'connection_id':c['id'],'base_version':c['version'],'enabled':False}))
n=len(STATE['stt']); r=tg(voice=True)
assert len(STATE['stt'])==n and 'به هوش مصنوعی سپرده شد' in r
print('V21 BOT VOICE OK')
