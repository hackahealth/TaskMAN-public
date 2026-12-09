# Versions of TaskMAN's connectors / extensions / skills / relay: old ones keep working but every answer warns.
import json, os, io, re, zipfile, http.client, urllib.parse
B = os.environ.get("B", "http://127.0.0.1:8080"); u = urllib.parse.urlparse(B)
def req(method, path, body=None, tok=None, headers=None, raw=False):
    c = http.client.HTTPConnection(u.hostname, u.port, timeout=60)
    h = {"Content-Type": "application/json", **({"Authorization": "Bearer " + tok} if tok else {}), **(headers or {})}
    c.request(method, path, json.dumps(body) if body is not None else None, h)
    r = c.getresponse(); d = r.read(); hd = dict(r.getheaders())
    if raw: return r.status, d, hd
    try: d = json.loads(d)
    except Exception: pass
    return r.status, d, hd
def ok(s, d, *_): assert s == 200, (s, d); return d
U = ok(*req("POST", "/api/login", {"username": "yaghoob", "password": "secret123"}))["token"]
A = ok(*req("POST", "/api/agents", {"name": "VerBot", "kind": "claude", "scopes": ["read", "write"]}, U))["token"]

lst = ok(*req("GET", "/api/integrations?format=json"))
ver = {f["name"]: f.get("version") for f in lst["files"]}
assert all(re.fullmatch(r"[0-9a-f]{10}", ver[n]) for n in ["claude-skill.zip", "claude-desktop.mcpb", "relay-worker.js",
                                                            "gemini-cli-extension.zip", "local-runner.zip", "gemini-gem.md"]), ver
# downloaded files carry their version
s, z, _ = req("GET", "/api/integrations/claude-skill.zip", raw=True); assert s == 200
skill = zipfile.ZipFile(io.BytesIO(z)).read("taskman/SKILL.md").decode()
assert f"claude-skill.zip/{ver['claude-skill.zip']}" in skill and "get_api_token" in skill, skill[:400]
s, js, _ = req("GET", "/api/integrations/relay-worker.js", raw=True)
assert f"relay-worker.js/{ver['relay-worker.js']}".encode() in js
s, z, _ = req("GET", "/api/integrations/claude-desktop.mcpb", raw=True)
assert f"claude-desktop.mcpb/{ver['claude-desktop.mcpb']}".encode() in zipfile.ZipFile(io.BytesIO(z)).read("server/index.js")
gem = zipfile.ZipFile(io.BytesIO(req("GET", "/api/integrations/gemini-cli-extension.zip", raw=True)[1])).read("taskman/gemini-extension.json")
assert f"gemini-cli-extension.zip/{ver['gemini-cli-extension.zip']}" in json.loads(gem)["mcpServers"]["taskman"]["headers"]["X-TaskMAN-Client"]

# latest: no warning; old: works and warns (skill through the model's _client argument)
d = ok(*req("POST", "/api/tools/get_pending_work", {"_client": f"claude-skill.zip/{ver['claude-skill.zip']}"}, A)); assert "_warning" not in d
s, d, h = req("POST", "/api/tools/get_pending_work", {"_client": "claude-skill.zip/0000000000"}, A)
assert s == 200 and "OUTDATED" in d["_warning"] and "claude-skill.zip" in d["_warning"] and h.get("X-TaskMAN-Warning"), (s, d, h)
# extensions / runner through the header, also over MCP
d = ok(*req("POST", "/api/tools/list_projects", {}, A, {"X-TaskMAN-Client": "local-runner.zip/0000000000"})); assert "_warning" in d
d = ok(*req("POST", "/api/tools/list_projects", {}, A, {"X-TaskMAN-Client": f"local-runner.zip/{ver['local-runner.zip']}"})); assert "_warning" not in d
m = ok(*req("POST", "/mcp", {"jsonrpc": "2.0", "id": 1, "method": "tools/call", "params": {"name": "list_projects", "arguments": {}}},
            A, {"X-TaskMAN-Client": "gemini-cli-extension.zip/0000000000", "Accept": "application/json, text/event-stream"}))
assert not m["result"]["isError"] and "OUTDATED" in m["result"]["content"][-1]["text"], m
m = ok(*req("POST", "/mcp", {"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {"protocolVersion": "2025-06-18", "clientInfo": {"name": "x"}}},
            A, {"X-TaskMAN-Client": "claude-desktop.mcpb/0000000000"}))
assert m["result"]["instructions"].startswith("⚠ OUTDATED"), m["result"]["instructions"][:80]
# clients from before versions: desktop extension (node, no header), relay without its version header
d = ok(*req("POST", "/api/tools/list_projects", {}, A, {"User-Agent": "node"})); assert "claude-desktop.mcpb" in d.get("_warning", ""), d
rs = ok(*req("GET", "/api/relay", None, U))["relay_secret"]
d = ok(*req("POST", "/api/tools/list_projects", {}, A, {"X-TaskMAN-Relay-Secret": rs})); assert "relay-worker.js" in d.get("_warning", ""), d
d = ok(*req("POST", "/api/tools/list_projects", {}, A, {"X-TaskMAN-Relay-Secret": rs, "X-TaskMAN-Relay": f"relay-worker.js/{ver['relay-worker.js']}"}))
assert "_warning" not in d
# an unknown or unversioned client gets no warning (OAuth connectors are always current: their tools live on the server)
d = ok(*req("POST", "/api/tools/list_projects", {}, A)); assert "_warning" not in d
print("CLIENT VERSIONS OK")
