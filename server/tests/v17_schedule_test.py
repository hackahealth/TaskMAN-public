"""1.7 scheduling: Jalali calendar, recurrence, reminders, notices, bot commands and buttons, templates, health, Google Calendar (off).
Run against a server on a fresh database: B=http://127.0.0.1:8092 python3 tests/v17_schedule_test.py
The Bale/Telegram Bot API and Google are replaced by a local stub (settings bale/telegram api_base, gcal api_base)."""
import http.server, json, os, re, subprocess, tempfile, threading, time, urllib.parse
from pathlib import Path
exec(Path(__file__).with_name('collaboration_test.py').read_text().split("USER=ok(")[0])

SERVER = Path(__file__).resolve().parent.parent
request('POST', '/api/setup', {'setup_key': 'setupkey123', 'username': 'yaghoob', 'password': 'secret123'})
USER = ok(request('POST', '/api/login', {'username': 'yaghoob', 'password': 'secret123'}))['token']
OWNER = ok(request('GET', '/api/me', token=USER))['user_id']
DAY = 86400000

def php(code, arg=None):
    """Run PHP with the server's classes loaded (pure functions, and direct DB fixes for the test)."""
    boot = ("<?php spl_autoload_register(function($c){ if (str_starts_with($c,'TaskMan\\\\')) { $f=" + repr(str(SERVER / 'src')) +
            ".'/'.str_replace('\\\\','/',substr($c,8)).'.php'; if (is_file($f)) require $f; } });\nuse TaskMan\\{Jalali, Recurrence, Db, Notify, Auth};\n"
            "$IN = json_decode($argv[1] ?? 'null', true);\n")
    with tempfile.NamedTemporaryFile('w', suffix='.php', delete=False) as f:
        f.write(boot + code)
    try:
        out = subprocess.run(['php', f.name, json.dumps(arg)], capture_output=True, text=True, timeout=60)
    finally:
        os.unlink(f.name)
    assert out.returncode == 0, out.stderr + out.stdout
    return json.loads(out.stdout)

def col(task_id, field):
    return php("$s = Db::pdo()->prepare('SELECT `" + field + "` FROM tasks WHERE id = ?'); $s->execute([$IN]); echo json_encode($s->fetchColumn());", task_id)

# ---------------------------------------------------------------- Jalali
j = php("""echo json_encode([
 'g2j' => array_map(fn($g) => Jalali::fromGregorian(...$g), $IN['g']),
 'j2g' => array_map(fn($x) => Jalali::toGregorian(...$x), $IN['j']),
 'leap' => array_map(fn($y) => Jalali::isLeap($y), [1399, 1402, 1403, 1404, 1407, 1408]),
 'len' => [Jalali::monthLength(1403, 12), Jalali::monthLength(1404, 12), Jalali::monthLength(1404, 6), Jalali::monthLength(1404, 7)],
 'wd' => [Jalali::weekday(new DateTimeImmutable('2026-11-14')), Jalali::weekday(new DateTimeImmutable('2026-11-20'))],
 'fmt' => Jalali::format(Jalali::ms(Jalali::make(1403, 12, 30, 17, 5)), true, null, false),
 'human' => Jalali::human(Jalali::ms(Jalali::make(1405, 8, 24, 10, 0))),
 'add' => Jalali::addMonths(1404, 11, 3)]);""",
    {'g': [[2025, 3, 20], [2025, 3, 21], [2024, 3, 20], [2026, 11, 15], [1979, 2, 11], [2000, 2, 29]],
     'j': [[1403, 12, 30], [1404, 1, 1], [1405, 8, 24], [1357, 11, 22], [1404, 12, 29]]})
assert j['g2j'] == [[1403, 12, 30], [1404, 1, 1], [1403, 1, 1], [1405, 8, 24], [1357, 11, 22], [1378, 12, 10]], j['g2j']
assert j['j2g'] == [[2025, 3, 20], [2025, 3, 21], [2026, 11, 15], [1979, 2, 11], [2026, 3, 20]], j['j2g']
assert j['leap'] == [True, False, True, False, False, True], j['leap']
assert j['len'] == [30, 29, 31, 30] and j['wd'] == [0, 6] and j['add'] == [1405, 2]
assert j['fmt'] == '1403/12/30 17:05' and j['human'] == 'یکشنبه ۲۴ آبان', j

# ---------------------------------------------------------------- recurrence: next date for every freq and both modes
CASES = [  # rule, previous due, done at, now, expected next (Jalali, Tehran time)
    ({'freq': 'daily'}, '1405/08/20 09:00', '1405/08/20 10:00', '1405/08/20 10:00', '1405/08/21 09:00'),
    ({'freq': 'daily'}, '1405/08/15 09:00', '1405/08/20 10:00', '1405/08/20 10:00', '1405/08/21 09:00'),   # missed slots skipped
    ({'freq': 'daily', 'every': 2}, '1405/08/22 09:00', '1405/08/20 08:00', '1405/08/20 08:00', '1405/08/24 09:00'),  # done early
    ({'freq': 'daily', 'mode': 'completion'}, '1405/08/15 09:00', '1405/08/20 15:00', '1405/08/20 15:00', '1405/08/21 09:00'),
    ({'freq': 'interval', 'every': 3, 'mode': 'completion'}, None, '1405/08/20 15:00', '1405/08/20 15:00', '1405/08/23 09:00'),
    ({'freq': 'interval', 'every': 10}, '1405/08/01 18:30', '1405/08/02 10:00', '1405/08/02 10:00', '1405/08/11 18:30'),
    ({'freq': 'weekly', 'weekdays': [0, 2]}, '1405/08/23 09:00', '1405/08/23 10:00', '1405/08/23 10:00', '1405/08/25 09:00'),  # Sat → Mon
    ({'freq': 'weekly', 'weekdays': [0, 2]}, '1405/08/25 09:00', '1405/08/25 10:00', '1405/08/25 10:00', '1405/08/30 09:00'),  # Mon → Sat
    ({'freq': 'weekly', 'every': 2, 'weekdays': [0]}, '1405/08/23 09:00', '1405/08/23 10:00', '1405/08/23 10:00', '1405/09/07 09:00'),
    ({'freq': 'weekly', 'weekdays': [2], 'mode': 'completion'}, '1405/08/25 09:00', '1405/08/27 12:00', '1405/08/27 12:00', '1405/09/09 09:00'),
    ({'freq': 'monthly', 'month_day': 31}, '1405/06/31 08:00', '1405/06/31 09:00', '1405/06/31 09:00', '1405/07/30 08:00'),  # clamped to 30
    ({'freq': 'monthly', 'month_day': 31}, '1405/07/30 08:00', '1405/07/30 09:00', '1405/07/30 09:00', '1405/08/30 08:00'),
    ({'freq': 'monthly', 'month_day': 30}, '1403/11/30 08:00', '1403/11/30 09:00', '1403/11/30 09:00', '1403/12/30 08:00'),  # Esfand 30 (leap)
    ({'freq': 'monthly', 'month_day': 30}, '1404/11/30 08:00', '1404/11/30 09:00', '1404/11/30 09:00', '1404/12/29 08:00'),  # not leap
    ({'freq': 'monthly', 'month_day': 5, 'every': 3, 'mode': 'completion'}, '1405/08/05 08:00', '1405/08/24 09:00', '1405/08/24 09:00', '1405/11/05 08:00'),
    ({'freq': 'monthly', 'month_day': 1}, '1405/01/01 08:00', '1405/04/10 09:00', '1405/04/10 09:00', '1405/05/01 08:00'),  # late: skips to future
]
UNTIL = ({'freq': 'daily', 'until': '1405/08/21 08:00'}, '1405/08/20 09:00', '1405/08/20 10:00', '1405/08/20 10:00', None)
res = php("""
$p = function ($s) { if ($s === null) return null; [$d, $t] = explode(' ', $s); [$y, $m, $dd] = array_map('intval', explode('/', $d)); [$h, $i] = array_map('intval', explode(':', $t));
  return Jalali::ms(Jalali::make($y, $m, $dd, $h, $i)); };
$out = [];
foreach ($IN as [$rule, $prev, $done, $now]) {
  if (isset($rule['until'])) $rule['until'] = $p($rule['until']);
  $n = Recurrence::next($rule, $p($prev), $p($done), $p($now));
  $out[] = $n === null ? null : Jalali::format($n, true, null, false);
}
echo json_encode($out);""", [list(c[:4]) for c in CASES + [UNTIL]])
for c, got in zip(CASES + [UNTIL], res):
    assert got == c[4], (c, got)
bad = php("""$o=[]; foreach ($IN as $r) { try { Recurrence::validate($r); $o[] = 'ok'; } catch (TaskMan\\HttpError $e) { $o[] = $e->status ?? 'err'; } } echo json_encode($o);""",
          [{'freq': 'yearly'}, {'freq': 'weekly', 'weekdays': [7]}, {'freq': 'monthly', 'month_day': 32}, {'freq': 'daily', 'every': 0},
           {'freq': 'daily', 'mode': 'x'}, {'freq': 'weekly', 'weekdays': [6, 0, 6]}])
assert bad[:5] == [400] * 5 and bad[5] == 'ok', bad

# ---------------------------------------------------------------- stub for the Bot API and Google
CALLS = []
class Stub(http.server.BaseHTTPRequestHandler):
    def _do(self, method):
        n = int(self.headers.get('Content-Length') or 0); raw = self.rfile.read(n) if n else b''
        try: body = json.loads(raw or b'null')
        except Exception: body = urllib.parse.parse_qs(raw.decode())
        CALLS.append({'method': method, 'path': self.path, 'body': body})
        m = re.search(r'/bot[^/]+/(\w+)$', self.path)
        if m:
            meth = m.group(1)
            res = {'getMe': {'username': 'tmbot'}, 'getWebhookInfo': {'url': '', 'pending_update_count': 0}}.get(meth, {'message_id': len(CALLS)})
            out = {'ok': True, 'result': res}
        elif self.path.endswith('/token'):
            out = {'access_token': 'at-1', 'refresh_token': 'rt-1', 'expires_in': 3600}
        elif '/calendar/v3/' in self.path:
            out = {'id': 'ev-1'}
            if method == 'DELETE':
                self.send_response(204); self.end_headers(); return
        else:
            out = {'ok': False}
        data = json.dumps(out).encode()
        self.send_response(200); self.send_header('Content-Type', 'application/json'); self.send_header('Content-Length', str(len(data)))
        self.end_headers(); self.wfile.write(data)
    def do_POST(self): self._do('POST')
    def do_GET(self): self._do('GET')
    def do_PATCH(self): self._do('PATCH')
    def do_DELETE(self): self._do('DELETE')
    def log_message(self, *a): pass
stub = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Stub); threading.Thread(target=stub.serve_forever, daemon=True).start()
STUB = f'http://127.0.0.1:{stub.server_address[1]}'
def sent(chat=None, since=0, method='sendMessage'):
    return [c for c in CALLS[since:] if c['path'].endswith('/' + method) and (chat is None or str(c['body'].get('chat_id')) == str(chat))]

# ---------------------------------------------------------------- Google Calendar is off: no calls at all
g = ok(request('GET', '/api/integrations/gcal', token=USER))
assert g['workspace']['enabled'] is False and g['me']['connected'] is False and g['workspace']['redirect_uri'].endswith('/api/integrations/gcal/callback')
assert g['workspace']['redirect_uri'].startswith(BASE.scheme + '://' + BASE.netloc)            # built from the request, no fixed domain
ok(request('POST', '/api/integrations/gcal', {'api_base': STUB}, USER))                    # proxy set, but still switched off
assert request('GET', '/api/integrations/gcal/start', token=USER)[0] == 409

# ---------------------------------------------------------------- bots: tokens + stub, link the owner's chats
ok(tool('save_settings', {'telegram': {'token': '111:tg', 'api_base': STUB}, 'bale': {'token': '222:bale', 'api_base': STUB}}))
assert tool('save_settings', {'bale': {'api_base': 'ftp://x'}})[0] == 400
hooks = ok(tool('get_settings'))['bot_webhooks']
HOOK = {p: urllib.parse.urlparse(u).path for p, u in hooks.items()}
upd = [0]
def bot(platform, chat, text=None, callback=None):
    upd[0] += 1
    u = {'update_id': upd[0]}
    if callback:
        u['callback_query'] = {'id': f'cb{upd[0]}', 'from': {'id': chat}, 'message': {'message_id': 1, 'chat': {'id': chat}}, 'data': callback}
    else:
        u['message'] = {'message_id': upd[0], 'chat': {'id': chat, 'type': 'private'}, 'from': {'id': chat}, 'text': text}
    return ok(request('POST', HOOK[platform], u))
def tg(text): return bot('telegram', 555, text)['text']
code = ok(tool('bot_link_code'))['code']
assert 'اتصال برقرار شد' in tg('/start ' + code)
assert '/today' in tg('/help') and '/done' in tg('/help') and '/health' in tg('/help')
code = ok(tool('bot_link_code'))['code']
n0 = len(CALLS); bot('bale', 999, '/start ' + code)
assert 'اتصال برقرار شد' in sent(999, n0)[0]['body']['text']

# a member with a linked Bale chat
pid = ok(tool('create_project', {'name': 'زمان‌بندی ۱.۷', 'code': 'S17'}))['project_id']
SARA = 'sara' + os.urandom(3).hex()
member = ok(tool('save_user', {'username': SARA, 'password': 'sarapass123', 'projects': [{'project_id': pid, 'level': 'editor'}]}))['user_id']
MT = ok(request('POST', '/api/login', {'username': SARA, 'password': 'sarapass123'}))['token']
code = ok(tool('bot_link_code', token=MT))['code']
bot('bale', 777, '/start ' + code)

# ---------------------------------------------------------------- health: shape, admin only
h = ok(request('GET', '/api/health', token=USER))
ids = {c['id'] for c in h['checks']}
assert {'cron', 'bot_bale', 'bot_telegram', 'mail_imap', 'mail_smtp', 'reminders', 'schema', 'php', 'disk', 'errors', 'app', 'gcal'} <= ids, ids
assert all(c['status'] in ('ok', 'warn', 'error') and c['label'] and 'detail' in c and 'at' in c for c in h['checks'])
assert next(c for c in h['checks'] if c['id'] == 'schema')['status'] == 'ok'
assert next(c for c in h['checks'] if c['id'] == 'bot_telegram')['status'] == 'warn'   # stub: no webhook registered
assert set(h['summary']) == {'ok', 'warn', 'error'} and h['status'] in ('ok', 'warn', 'error')
assert request('GET', '/api/health', token=MT)[0] == 403
assert tool('system_health', token=MT)[0] == 403
assert ok(tool('system_health'))['checks']
assert 'سلامت سیستم' in tg('/health')
n0 = len(CALLS); bot('bale', 777, '/health'); assert 'فقط مالک یا مدیر' in sent(777, n0)[0]['body']['text']

# ---------------------------------------------------------------- notification settings
s = ok(request('GET', '/api/settings/notify', token=MT))
assert s['settings']['channels'] == ['bale', 'telegram', 'email', 'app'] and s['effective_remind_default'] == [1440, 60] and s['linked']['bale']
s = ok(request('POST', '/api/settings/notify', {'digest_time': '7:30', 'remind_default': [60, 120]}, MT))
assert s['settings']['digest_time'] == '07:30' and s['effective_remind_default'] == [120, 60]
assert request('POST', '/api/settings/notify', {'digest_time': '25:00'}, MT)[0] == 400
assert request('POST', '/api/settings/notify', {'workspace_remind_default': [30]}, MT)[0] == 403
ok(request('POST', '/api/settings/notify', {'remind_default': None}, MT))

# ---------------------------------------------------------------- recurrence through tasks
now = int(time.time() * 1000)
tid = ok(tool('create_task', {'project_id': pid, 'title': 'گزارش روزانه', 'due_at': now + DAY}))['task_id']
r = ok(request('POST', f'/api/tasks/{tid}/recurrence', {'recurrence': {'freq': 'daily', 'count': 3}}, USER))
assert r['recurrence']['freq'] == 'daily' and r['recurrence']['mode'] == 'calendar' and r['next_due_at'] == now + 2 * DAY, r
assert request('POST', f'/api/tasks/{tid}/recurrence', {'recurrence': {'freq': 'hourly'}}, USER)[0] == 400
php("""Db::pdo()->prepare('UPDATE tasks SET checklist = ?, tags = ?, remind_offsets = ? WHERE id = ?')->execute(
  ['[{"id":"a1","t":"جمع‌آوری","d":true},{"id":"a2","t":"ارسال","d":false}]', 'روزانه,گزارش', '[30]', $IN]); echo 'true';""", tid)
CRON = urllib.parse.urlparse(ok(tool('get_settings'))['cron_url'])
def cron(): return ok(request('GET', CRON.path + '?' + CRON.query + '&force=1'))
ok(tool('update_task', {'task_id': tid, 'status': 'done'}))
cron(); cron()                                                                              # listener and/or cron sweep: once
nxt = php("""$s = Db::pdo()->prepare('SELECT * FROM tasks WHERE recur_from_id = ? ORDER BY due_at'); $s->execute([$IN]); echo json_encode($s->fetchAll());""", tid)
assert len(nxt) == 1, nxt
i1 = nxt[0]
assert i1['status'] == 'todo' and int(i1['due_at']) == now + 2 * DAY and i1['project_id'] == pid and i1['kind'] == 'project'
assert json.loads(i1['checklist']) == [{'id': 'a1', 't': 'جمع‌آوری', 'd': False}, {'id': 'a2', 't': 'ارسال', 'd': False}]
assert i1['tags'] == 'روزانه,گزارش' and i1['remind_offsets'] == '[30]' and json.loads(i1['recurrence'])['count'] == 3
ok(tool('update_task', {'task_id': tid, 'status': 'todo'})); ok(tool('update_task', {'task_id': tid, 'status': 'done'})); cron()
assert len(php("""$s = Db::pdo()->prepare('SELECT id FROM tasks WHERE recur_from_id = ?'); $s->execute([$IN]); echo json_encode($s->fetchAll());""", tid)) == 1
ok(tool('update_task', {'task_id': i1['id'], 'status': 'done'})); cron()
ok(tool('update_task', {'task_id': php("""$s = Db::pdo()->prepare('SELECT id FROM tasks WHERE recur_from_id = ? ORDER BY due_at DESC LIMIT 1'); $s->execute([$IN]); echo json_encode($s->fetchColumn());""", tid), 'status': 'done'})); cron()
chain = php("""$s = Db::pdo()->prepare('SELECT id, due_at, status FROM tasks WHERE recur_from_id = ? ORDER BY due_at'); $s->execute([$IN]); echo json_encode($s->fetchAll());""", tid)
assert len(chain) == 2 and all(c['status'] == 'done' for c in chain), chain            # count 3 = original + 2

# ---------------------------------------------------------------- reminders via cron, Bot API stubbed
cron()                                                                                      # clear anything pending
soon = ok(tool('create_task', {'project_id': pid, 'title': 'جلسه با کارفرما', 'due_at': int(time.time() * 1000) + 30 * 60000}))['task_id']
manual = ok(tool('create_task', {'title': 'تماس با بانک', 'due_at': int(time.time() * 1000) + 10 * DAY}))['task_id']
r = ok(request('POST', f'/api/tasks/{manual}/reminders', {'remind_at': int(time.time() * 1000) - 60000}, USER))
assert r['remind_at'] and len(r['fire_times']) == 3
quiet = ok(tool('create_task', {'project_id': pid, 'title': 'کار بسته', 'due_at': int(time.time() * 1000) + 20 * 60000}))['task_id']
ok(tool('update_task', {'task_id': quiet, 'status': 'done'}))
assert next(c for c in ok(request('GET', '/api/health', token=USER))['checks'] if c['id'] == 'reminders')['count'] >= 0
n0 = len(CALLS); out = cron()
assert out['reminders'] >= 2, out
msgs = [c['body'] for c in sent(None, n0)]
rem = [m for m in msgs if 'یادآوری' in m['text']]
assert any('جلسه با کارفرما' in m['text'] and str(m['chat_id']) == '555' for m in rem), rem
assert any('جلسه با کارفرما' in m['text'] and str(m['chat_id']) == '999' for m in rem)      # owner linked on both bots
assert any('تماس با بانک' in m['text'] for m in rem) and not any('کار بسته' in m['text'] for m in rem)
kb = next(m for m in rem if 'جلسه با کارفرما' in m['text'])['reply_markup']['inline_keyboard'][0]
assert [b['text'] for b in kb] == ['انجام شد', 'یک روز بعد', 'باز کن'] and kb[0]['callback_data'] == f'd:{soon}'
assert kb[2]['url'].endswith(f'/app#/task/{soon}')
n0 = len(CALLS); cron(); assert not [m for m in sent(None, n0) if 'یادآوری' in m['body']['text']]   # never twice
up = ok(request('GET', '/api/reminders?days=30', token=USER))['reminders']
assert all(x['fire_at'] > time.time() * 1000 for x in up)

# snooze: one day later (button) and N days by command
before = int(col(soon, 'due_at'))
a = bot('telegram', 555, callback=f's:{soon}')
assert a['method'] == 'answerCallbackQuery' and a['callback_query_id'] and 'جلسه با کارفرما' in a['text']
after = int(col(soon, 'due_at'))
assert after == before + DAY
r = ok(request('POST', f'/api/tasks/{manual}/snooze', {'days': 2}, USER)); assert r['due_at'] and r['due_at'] > now + 11 * DAY

# ---------------------------------------------------------------- bot commands: /today, /overdue, /mine, /done N, /snooze N
tehran_midnight = php("""echo json_encode(Jalali::ms(Jalali::at(Auth::now())->setTime(0,0)->modify('+1 day')));""")
due_today = min(int(time.time() * 1000) + 2 * 3600000, tehran_midnight - 60000)
t1 = ok(tool('create_task', {'project_id': pid, 'title': 'بازدید کارگاه', 'due_at': due_today}))['task_id']
t2 = ok(tool('create_task', {'project_id': pid, 'title': 'ارسال صورت‌وضعیت', 'due_at': int(time.time() * 1000) - 2 * DAY}))['task_id']
today = tg('/today')
assert 'بازدید کارگاه' in today and '۱.' in today and 'ارسال صورت‌وضعیت' not in today, today
over = tg('/overdue')
assert 'ارسال صورت‌وضعیت' in over and 'بازدید کارگاه' not in over, over
mine = tg('/mine')
lines = [l for l in mine.split('\n') if re.match(r'^[۰-۹]+\. ', l)]
n_t1 = next(i + 1 for i, l in enumerate(lines) if 'بازدید کارگاه' in l)
n_t2 = next(i + 1 for i, l in enumerate(lines) if 'ارسال صورت‌وضعیت' in l)
assert 'انجام شد' in tg(f'/done {n_t1}')
assert col(t1, 'status') == 'done'
assert 'ارسال صورت‌وضعیت' in tg(f'/snooze {n_t2} 3')
d2 = int(col(t2, 'due_at'))
assert d2 > time.time() * 1000 + 2 * DAY
assert 'این شماره' in tg('/done 99')
assert 'شمارهٔ کار' in tg('/done')
# the done button
t3 = ok(tool('create_task', {'project_id': pid, 'title': 'امضای قرارداد', 'due_at': due_today}))['task_id']
a = bot('telegram', 555, callback=f'd:{t3}')
assert a['method'] == 'answerCallbackQuery' and 'انجام شد' in a['text']
assert col(t3, 'status') == 'done'
n0 = len(CALLS); bot('bale', 999, callback=f'd:{t3}')
assert 'قبلاً' in sent(None, n0, 'answerCallbackQuery')[0]['body']['text']
n0 = len(CALLS); assert bot('bale', 31337, callback=f'd:{t3}') == {'ok': True}
assert 'وصل نیست' in sent(None, n0, 'answerCallbackQuery')[0]['body']['text']
# the member sees only their own work; plain text is still captured into the inbox
n0 = len(CALLS); bot('bale', 777, '/mine'); assert 'کار بازی ندارید' in sent(777, n0)[0]['body']['text']
n0 = len(CALLS); bot('bale', 999, 'خرید کاغذ A3'); assert 'ثبت شد' in sent(999, n0)[0]['body']['text']

# ---------------------------------------------------------------- templates: save, list, apply (assignees get a notice)
body = {'title': 'تحویل نقشه', 'priority': 2, 'tags': ['نقشه', 'تحویل'], 'checklist': [{'t': 'کنترل مهر'}, 'امضا'],
        'subtasks': [{'title': 'آماده‌سازی', 'offset_days': -2}, {'title': 'ارسال', 'offset_days': 0, 'assignee_ids': [member]}],
        'remind_offsets': [120], 'assignee_ids': [member], 'recurrence': {'freq': 'weekly', 'weekdays': [0]}}
tp = ok(request('POST', '/api/templates', {'name': 'تحویل هفتگی', 'project_id': pid, 'body': body}, USER))
tpl = tp['template_id']
assert tp['template']['body']['checklist'] == [{'t': 'کنترل مهر'}, {'t': 'امضا'}] and tp['template']['body']['tags'] == 'نقشه,تحویل'
assert any(t['id'] == tpl for t in ok(request('GET', '/api/templates?project_id=' + pid, token=USER))['templates'])
assert any(t['id'] == tpl for t in ok(tool('list_templates', {}, MT))['templates'])
assert request('POST', '/api/templates', {'name': 'x', 'body': {'recurrence': {'freq': 'nope'}}}, USER)[0] == 400
due = int(time.time() * 1000) + 7 * DAY
n0 = len(CALLS)
ap = ok(request('POST', f'/api/templates/{tpl}/apply', {'due_at': due}, USER))
assert len(ap['task_ids']) == 3 and ap['task_ids'][0] == ap['task_id']
rows = php("""$s = Db::pdo()->prepare('SELECT * FROM tasks WHERE id = ? OR parent_id = ? ORDER BY parent_id IS NOT NULL, sort_order'); $s->execute([$IN, $IN]); echo json_encode($s->fetchAll());""", ap['task_id'])
main, s1, s2 = rows
assert main['title'] == 'تحویل نقشه' and int(main['due_at']) == due and main['template_id'] == tpl and main['kind'] == 'project'
assert [c['t'] for c in json.loads(main['checklist'])] == ['کنترل مهر', 'امضا'] and not any(c['d'] for c in json.loads(main['checklist']))
assert json.loads(main['assignee_ids']) == [member] and json.loads(main['recurrence'])['weekdays'] == [0] and main['remind_offsets'] == '[120]'
assert int(s1['due_at']) == due - 2 * DAY and int(s2['due_at']) == due and s1['parent_id'] == main['id']
assert any('کار جدید' in m['body']['text'] and 'تحویل نقشه' in m['body']['text'] for m in sent(777, n0)), sent(777, n0)
assert request('POST', f'/api/templates/{tpl}/apply', {'assignee_ids': [424242]}, USER)[0] == 400
assert tool('apply_template', {'template_id': tpl, 'project_id': ok(tool('create_project', {'name': 'دیگر'}))['project_id']}, MT)[0] in (403, 404)
# recurring checklist: finishing an instance brings the checklist back unchecked
php("""Db::pdo()->prepare('UPDATE tasks SET checklist = REPLACE(checklist, \\'"d":false\\', \\'"d":true\\') WHERE id = ?')->execute([$IN]); echo 'true';""", main['id'])
ok(tool('update_task', {'task_id': main['id'], 'status': 'done'})); cron()
nx = php("""$s = Db::pdo()->prepare('SELECT * FROM tasks WHERE recur_from_id = ?'); $s->execute([$IN]); echo json_encode($s->fetchAll());""", main['id'])
assert len(nx) == 1 and not any(c['d'] for c in json.loads(nx[0]['checklist'])) and nx[0]['template_id'] == tpl
assert php("""echo json_encode(TaskMan\\Jalali::weekday(TaskMan\\Jalali::at((int)$IN)));""", nx[0]['due_at']) == 0      # Saturday
ok(request('DELETE', f'/api/templates/{tpl}', token=USER))
assert not any(t['id'] == tpl for t in ok(tool('list_templates'))['templates'])

# ---------------------------------------------------------------- @mentions, status notices
n0 = len(CALLS)
assert php("""echo json_encode(Notify::mentions((int)$IN[0], $IN[1], 'لطفاً @' . $IN[2] . ' این را ببین؛ @nobody'));""", [OWNER, main['id'], SARA]) == [member]
priv = ok(tool('create_task', {'title': 'یادداشت خصوصی'}))['task_id']
assert php("""echo json_encode(Notify::mentions((int)$IN[0], $IN[1], '@' . $IN[2]));""", [OWNER, priv, SARA]) == []   # cannot see it
assert any('از شما نام برد' in m['body']['text'] for m in sent(777, n0))

# ---------------------------------------------------------------- personal morning digest (time already passed today)
ok(request('POST', '/api/settings/notify', {'digest_time': '00:00'}, USER))
php("""Db::pdo()->prepare("DELETE FROM settings WHERE k LIKE 'digest_personal.%'")->execute(); echo 'true';""")
t4 = ok(tool('create_task', {'project_id': pid, 'title': 'کار عقب‌مانده برای گزارش', 'due_at': int(time.time() * 1000) - DAY}))['task_id']
n0 = len(CALLS); out = cron()
assert out['personal_digests'] >= 1, out
dg = [m['body']['text'] for m in sent(555, n0) if 'صبح بخیر' in m['body']['text']]
assert dg and 'کار عقب‌مانده برای گزارش' in dg[0]
n0 = len(CALLS); cron(); assert not [m for m in sent(555, n0) if 'صبح بخیر' in m['body']['text']]   # once a day
assert ok(tool('get_daily_digest'))['me']['overdue']

# ---------------------------------------------------------------- Google Calendar on: OAuth through the stub, events follow the task
assert not [c for c in CALLS if '/calendar/v3/' in c['path'] or c['path'].endswith('/token')]   # nothing while off
ok(request('POST', '/api/integrations/gcal', {'workspace_enabled': True, 'client_id': 'cid.apps', 'client_secret': 'sec'}, USER))
assert request('POST', '/api/integrations/gcal', {'workspace_enabled': False}, MT)[0] == 403
st = ok(request('GET', '/api/integrations/gcal/start', token=USER))
q = urllib.parse.parse_qs(urllib.parse.urlparse(st['url']).query)
assert q['redirect_uri'][0] == g['workspace']['redirect_uri'] and q['access_type'][0] == 'offline'
assert request('GET', '/api/integrations/gcal/callback?code=x&state=forged.sig', raw=True)[0] == 400
cb = request('GET', '/api/integrations/gcal/callback?code=abc&state=' + urllib.parse.quote(q['state'][0]), raw=True)
assert cb[0] == 200 and 'متصل شد' in cb[1].decode()
assert ok(request('GET', '/api/integrations/gcal', token=USER))['me']['connected']
n0 = len(CALLS)
ap = ok(tool('apply_template', {'template_id': ok(tool('save_template', {'name': 'جلسه', 'body': {'title': 'جلسهٔ هماهنگی'}}))['template_id'],
                                'due_at': int(time.time() * 1000) + 3 * DAY}))
time.sleep(0.3)
ev = [c for c in CALLS[n0:] if '/calendar/v3/calendars/primary/events' in c['path']]
assert ev and ev[0]['method'] == 'POST' and ev[0]['body']['summary'] == 'جلسهٔ هماهنگی', CALLS[n0:]
gid = php("""$s = Db::pdo()->prepare('SELECT gcal_event_id FROM tasks WHERE id = ?'); $s->execute([$IN]); echo json_encode($s->fetchColumn());""", ap['task_id'])
assert gid == f'{OWNER}:ev-1'
n0 = len(CALLS); ok(tool('snooze_task', {'task_id': ap['task_id'], 'days': 1})); time.sleep(0.3)
assert [c for c in CALLS[n0:] if c['method'] == 'PATCH' and c['path'].endswith('/events/ev-1')]
ok(request('POST', '/api/integrations/gcal', {'disconnect': True}, USER))
ok(request('POST', '/api/integrations/gcal', {'workspace_enabled': False}, USER))
print('v17 schedule: OK')
