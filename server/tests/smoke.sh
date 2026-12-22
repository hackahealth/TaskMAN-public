B=${B:-http://127.0.0.1:8080}
j(){ python3 -c "import json,sys;d=json.load(sys.stdin);print($1)"; }
curl -s -XPOST $B/api/setup -d '{"setup_key":"setupkey123","username":"yaghoob","password":"secret123"}' >/dev/null
U=$(curl -s -XPOST $B/api/login -d '{"username":"yaghoob","password":"secret123"}' | j "d['token']")
H="Authorization: Bearer $U"
T(){ curl -s -XPOST $B/api/tools/$1 -H "$H" -d "$2"; }
P=$(T create_project '{"name":"ویلا لواسان","description":"طراحی و نظارت ویلا","type":"engineering"}' | j "d['project_id']"); echo P=$P
P2=$(T create_project '{"name":"اپ فروشگاه","type":"software"}' | j "d['project_id']")
T add_contact "{\"project_id\":\"$P\",\"phone\":\"0912 123 4567\",\"name\":\"آقای رضایی\",\"role\":\"کارفرما\"}"; echo
# simulate app pushing an inbox call task with notes
TID=33333333-3333-4333-8333-333333333333
curl -s -XPOST $B/api/sync -H "$H" -d "{\"tasks\":[{\"id\":\"$TID\",\"title\":\"تماس با 09350000000\",\"description\":\"درباره نقشه طبقه دوم ویلا گفت. باید تا شنبه نقشه را بفرستم و با پیمانکار هماهنگ کنم.\",\"source\":\"call\",\"source_ref\":\"09350000000\",\"updated_at\":1000,\"created_at\":1000}]}"; echo
echo "--- agent token"
AG=$(curl -s -XPOST $B/api/agents -H "$H" -d '{"name":"Claude","kind":"claude","scopes":["read","write"]}'); echo $AG | head -c 200; echo
A=$(echo $AG | j "d['token']")
RO=$(curl -s -XPOST $B/api/agents -H "$H" -d '{"name":"ChatGPT-browse","kind":"gpt","scopes":["read"]}' | j "d['token']")
M(){ curl -s -XPOST $B/mcp -H "Authorization: Bearer $A" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' -d "$1"; }
echo "--- mcp"
M '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"t","version":"1"}}}' | j "d['result']['protocolVersion'], d['result']['serverInfo']"
M '{"jsonrpc":"2.0","method":"notifications/initialized"}' -o /dev/null -w "%{http_code}\n"; echo
M '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' | j "len(d['result']['tools'])"
M '{"jsonrpc":"2.0","id":3,"method":"prompts/list"}' | j "[p['name'] for p in d['result']['prompts']]"
M '{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"get_pending_work","arguments":{}}}' | j "d['result']['structuredContent']['counts']"
M "{\"jsonrpc\":\"2.0\",\"id\":5,\"method\":\"tools/call\",\"params\":{\"name\":\"assign_project\",\"arguments\":{\"task_id\":\"$TID\",\"project_id\":\"$P\",\"add_contact\":{\"name\":\"پیمانکار\"}}}}" | j "d['result']['structuredContent']"
M "{\"jsonrpc\":\"2.0\",\"id\":6,\"method\":\"tools/call\",\"params\":{\"name\":\"create_subtasks\",\"arguments\":{\"parent_id\":\"$TID\",\"subtasks\":[{\"title\":\"ارسال نقشه طبقه دوم\",\"due_at\":\"2026-11-07\"},{\"title\":\"هماهنگی با پیمانکار\"}],\"mark_parent_processed\":true}}}" | j "d['result']['structuredContent']"
M "{\"jsonrpc\":\"2.0\",\"id\":7,\"method\":\"tools/call\",\"params\":{\"name\":\"update_project_brief\",\"arguments\":{\"project_id\":\"$P\",\"brief\":\"## ویلا لواسان\\nنقشه طبقه دوم در حال ارسال.\"}}}" | j "d['result']['isError']"
M '{"jsonrpc":"2.0","id":8,"method":"tools/call","params":{"name":"get_pending_work","arguments":{}}}' | j "d['result']['structuredContent']['counts']"
M "{\"jsonrpc\":\"2.0\",\"id\":9,\"method\":\"tools/call\",\"params\":{\"name\":\"write_file\",\"arguments\":{\"project_id\":\"$P\",\"path\":\"docs/spec.md\",\"content\":\"v1 متن\",\"message\":\"first\"}}}" | j "d['result']['structuredContent']"
M "{\"jsonrpc\":\"2.0\",\"id\":10,\"method\":\"tools/call\",\"params\":{\"name\":\"lock_file\",\"arguments\":{\"project_id\":\"$P\",\"path\":\"docs/spec.md\"}}}" | j "d['result']['isError']"
echo "--- user writes locked file via REST (expect 423):"; T write_file "{\"project_id\":\"$P\",\"path\":\"docs/spec.md\",\"content\":\"user edit\"}"; echo
M "{\"jsonrpc\":\"2.0\",\"id\":11,\"method\":\"tools/call\",\"params\":{\"name\":\"write_file\",\"arguments\":{\"project_id\":\"$P\",\"path\":\"/docs/./spec.md\",\"content\":\"v2\"}}}" | j "d['result']['structuredContent']"
M "{\"jsonrpc\":\"2.0\",\"id\":12,\"method\":\"tools/call\",\"params\":{\"name\":\"restore_file\",\"arguments\":{\"project_id\":\"$P\",\"path\":\"docs/spec.md\",\"version\":1}}}" | j "d['result']['structuredContent']"
M "{\"jsonrpc\":\"2.0\",\"id\":13,\"method\":\"tools/call\",\"params\":{\"name\":\"read_file\",\"arguments\":{\"project_id\":\"$P\",\"path\":\"docs/spec.md\"}}}" | j "d['result']['structuredContent']['content'], d['result']['structuredContent']['version']"
M "{\"jsonrpc\":\"2.0\",\"id\":14,\"method\":\"tools/call\",\"params\":{\"name\":\"write_file\",\"arguments\":{\"project_id\":\"$P\",\"path\":\"x.php\",\"content\":\"<?php\"}}}" | j "d['result']['content'][0]['text']"
M "{\"jsonrpc\":\"2.0\",\"id\":15,\"method\":\"tools/call\",\"params\":{\"name\":\"remember\",\"arguments\":{\"project_id\":\"$P\",\"content\":\"کارفرما نمای سنگی می‌خواهد\",\"kind\":\"decision\",\"pinned\":true}}}" | j "d['result']['isError']"
M "{\"jsonrpc\":\"2.0\",\"id\":16,\"method\":\"tools/call\",\"params\":{\"name\":\"claim_task\",\"arguments\":{\"task_id\":\"$TID\"}}}" | j "d['result']['structuredContent']"
echo "--- user claims (expect 409):"; T claim_task "{\"task_id\":\"$TID\"}"; echo
M '{"jsonrpc":"2.0","id":17,"method":"tools/call","params":{"name":"search","arguments":{"query":"نقشه"}}}' | j "{k:len(v) for k,v in d['result']['structuredContent'].items()}"
M "{\"jsonrpc\":\"2.0\",\"id\":18,\"method\":\"tools/call\",\"params\":{\"name\":\"get_project_context\",\"arguments\":{\"project_id\":\"$P\"}}}" | j "d['result']['structuredContent']['brief_is_stale'], [ (t['title'], len(t.get('subtasks',[]))) for t in d['result']['structuredContent']['open_tasks']], [c['name'] for c in d['result']['structuredContent']['contacts']], [(h.get('by') or h.get('actor_name') or '')+':'+h['action'] for h in d['result']['structuredContent']['recent_activity']][:6]"
M '{"jsonrpc":"2.0","id":19,"method":"prompts/get","params":{"name":"process_all"}}' | j "d['result']['messages'][0]['content']['text'][:60]"
M '{"jsonrpc":"2.0","id":20,"method":"nope"}' | j "d['error']"
echo "--- bad token:"; curl -s -XPOST $B/mcp -H "Authorization: Bearer $(printf 'a%.0s' {1..64})" -d '{"jsonrpc":"2.0","id":1,"method":"ping"}' -w " %{http_code}\n"
echo "--- read-only agent write (expect isError):"; curl -s -XPOST $B/mcp -H "Authorization: Bearer $RO" -d '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"remember","arguments":{"content":"x"}}}' | j "d['result']"
curl -s -XPOST $B/mcp -H "Authorization: Bearer $RO" -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' | j "len(d['result']['tools'])"
echo "--- context.md via URL (read-only):"; curl -s "$B/api/context.md?token=$RO&project_id=$P" | sed -n '1,3p;/## Project/,/### Memories/p' | head -20
echo "--- context.md with write token in URL (expect 403):"; curl -s "$B/api/context.md?token=$A" -w " %{http_code}\n"
echo "--- batch (paste output):"; curl -s -XPOST $B/api/batch -H "$H" -d "{\"model\":\"Gemini\",\"report\":\"تسک پرداخت و اطلاعات درگاه ثبت شد.\",\"operations\":[{\"tool\":\"create_task\",\"args\":{\"project_id\":\"$P2\",\"title\":\"صفحه پرداخت\"}},{\"tool\":\"remember\",\"args\":{\"project_id\":\"$P2\",\"content\":\"درگاه زرین‌پال\"}},{\"tool\":\"nope\",\"args\":{}}]}" | j "d['completed'], [r['ok'] for r in d['results']], d['results'][-1].get('error')"
T get_history "{\"project_id\":\"$P2\"}" | j "[h['actor_name'] for h in d['history']]"
echo "--- openapi:"; curl -s "$B/api/openapi.json?profile=gpt" -H "$H" | j "len(d['paths']), d['servers']"
echo "--- sync pull:"; curl -s "$B/api/sync?since=0" -H "$H" | j "{k:len(v) for k,v in d['changes'].items()}, d['cursor']"
