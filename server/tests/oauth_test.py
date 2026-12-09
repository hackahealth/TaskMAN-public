import json, base64, hashlib, secrets, re, os, urllib.request, urllib.parse, http.client
B = os.environ.get("B", "http://127.0.0.1:8080")
_u = urllib.parse.urlparse(B)
def req(method, path, body=None, headers=None, form=False):
    h = dict(headers or {})
    data = None
    if body is not None:
        if form:
            data = urllib.parse.urlencode(body).encode(); h["Content-Type"] = "application/x-www-form-urlencoded"
        else:
            data = json.dumps(body).encode(); h["Content-Type"] = "application/json"
    c = http.client.HTTPConnection(_u.hostname, _u.port)
    c.request(method, path, body=data, headers=h)
    r = c.getresponse(); txt = r.read().decode()
    return r.status, dict(r.getheaders()), txt
# user
print(req("POST", "/api/setup", {"setup_key": "setupkey123", "username": "yaghoob", "password": "secret123"})[0])
# 1. unauthenticated MCP -> 401 with resource_metadata
s, h, _ = req("POST", "/mcp", {"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {}})
print("mcp 401:", s, h.get("WWW-Authenticate"))
# 2. discovery
print("prm:", json.loads(req("GET", "/.well-known/oauth-protected-resource/mcp")[2]))
md = json.loads(req("GET", "/.well-known/oauth-authorization-server")[2]); print("as:", md["authorization_endpoint"], md["code_challenge_methods_supported"])
# 3. DCR
s, _, t = req("POST", "/oauth/register", {"client_name": "Gemini", "redirect_uris": ["https://gemini.google.com/callback"], "token_endpoint_auth_method": "none"})
cl = json.loads(t); print("register:", s, cl["client_id"][:10])
bad = req("POST", "/oauth/register", {"client_name": "x", "redirect_uris": ["http://evil.com/cb"]}); print("bad redirect:", bad[0], bad[2])
# 4. authorize page
ver = secrets.token_urlsafe(48); ch = base64.urlsafe_b64encode(hashlib.sha256(ver.encode()).digest()).rstrip(b"=").decode()
q = {"response_type": "code", "client_id": cl["client_id"], "redirect_uri": "https://gemini.google.com/callback", "code_challenge": ch, "code_challenge_method": "S256", "state": "xyz", "scope": "taskman"}
s, h, page = req("GET", "/oauth/authorize?" + urllib.parse.urlencode(q))
print("authorize page:", s, "Gemini" in page, "form" in page)
csrf = re.search(r'name="csrf" value="([^"]+)"', page).group(1)
form = {k: v for k, v in q.items() if k in ("client_id", "redirect_uri", "state", "code_challenge", "response_type")}
form.update({"csrf": csrf, "username": "yaghoob", "password": "wrong", "decision": "allow", "write": "1"})
s, h, page = req("POST", "/oauth/authorize", form, form=True); print("wrong pw:", s, "اشتباه" in page)
form["password"] = "secret123"
s, h, _ = req("POST", "/oauth/authorize", form, form=True); loc = h.get("Location"); print("redirect:", s, loc[:60])
code = urllib.parse.parse_qs(urllib.parse.urlparse(loc).query)["code"][0]
tamper = dict(form); tamper["redirect_uri"] = "https://evil.com/cb"
print("tampered csrf:", req("POST", "/oauth/authorize", tamper, form=True)[0])
# 5. token: wrong verifier, then right
print("bad pkce:", req("POST", "/oauth/token", {"grant_type": "authorization_code", "code": code, "client_id": cl["client_id"], "code_verifier": "nope", "redirect_uri": q["redirect_uri"]}, form=True)[2])
s, _, _ = req("GET", "/oauth/authorize?" + urllib.parse.urlencode(q))
# (code consumed by failed attempt) -> get a new code
s, h, page = req("GET", "/oauth/authorize?" + urllib.parse.urlencode(q)); csrf = re.search(r'name="csrf" value="([^"]+)"', page).group(1); form["csrf"] = csrf
loc = req("POST", "/oauth/authorize", form, form=True)[1]["Location"]; code = urllib.parse.parse_qs(urllib.parse.urlparse(loc).query)["code"][0]
s, _, t = req("POST", "/oauth/token", {"grant_type": "authorization_code", "code": code, "client_id": cl["client_id"], "code_verifier": ver, "redirect_uri": q["redirect_uri"]}, form=True)
tok = json.loads(t); print("token:", s, tok["token_type"], tok["expires_in"], "refresh" if tok.get("refresh_token") else "")
print("code reuse:", req("POST", "/oauth/token", {"grant_type": "authorization_code", "code": code, "client_id": cl["client_id"], "code_verifier": ver}, form=True)[2])
# 6. use with MCP
s, _, t = req("POST", "/mcp", {"jsonrpc": "2.0", "id": 2, "method": "tools/call", "params": {"name": "create_project", "arguments": {"name": "از جمنای"}}}, {"Authorization": "Bearer " + tok["access_token"]})
print("mcp call:", s, json.loads(t)["result"]["isError"])
# 7. refresh
s, _, t = req("POST", "/oauth/token", {"grant_type": "refresh_token", "refresh_token": tok["refresh_token"], "client_id": cl["client_id"]}, form=True)
tok2 = json.loads(t); print("refresh:", s, "new access" if tok2["access_token"] != tok["access_token"] else "same")
print("old access after refresh:", req("POST", "/mcp", {"jsonrpc": "2.0", "id": 3, "method": "ping"}, {"Authorization": "Bearer " + tok["access_token"]})[0])
print("new access:", req("POST", "/mcp", {"jsonrpc": "2.0", "id": 3, "method": "ping"}, {"Authorization": "Bearer " + tok2["access_token"]})[0])
# 8. user sees agent + history attribution; revoke
U = json.loads(req("POST", "/api/login", {"username": "yaghoob", "password": "secret123"})[2])["token"]
ag = json.loads(req("GET", "/api/agents", headers={"Authorization": "Bearer " + U})[2])["agents"]
print("agents:", [(a["name"], a["kind"], len(a["tokens"])) for a in ag])
hist = json.loads(req("POST", "/api/tools/get_history", {}, {"Authorization": "Bearer " + U})[2])["history"]
print("history actor:", hist[0]["actor_name"], hist[0]["action"])
oa = [a for a in ag if any(t["label"] == "OAuth" and t["revoked"] == 0 for t in a["tokens"])][-1]
assert len([t for t in oa["tokens"] if t["label"] == "OAuth"]) == 1, oa["tokens"]  # old hourly tokens are not listed
UH = {"Authorization": "Bearer " + U}
def mcp(tokn, name, args):
    r = json.loads(req("POST", "/mcp", {"jsonrpc": "2.0", "id": 9, "method": "tools/call", "params": {"name": name, "arguments": args}},
                       {"Authorization": "Bearer " + tokn})[2])
    return r["result"]
# the OAuth AI gets a permanent token for its sandbox
sb = json.loads(mcp(tok2["access_token"], "get_api_token", {})["content"][0]["text"])
assert sb["permanent"] and sb["base_url"], sb
s, _, t = req("POST", "/api/tools/list_projects", {}, {"Authorization": "Bearer " + sb["token"]}); assert s == 200, (s, t)
# the user edits what an OAuth connection may do; it holds for its hourly tokens and its sandbox token
s, _, t = req("POST", f"/api/agents/{oa['id']}/access", {"scopes": ["read"], "project_ids": None}, UH); assert s == 200, (s, t)
assert mcp(tok2["access_token"], "create_project", {"name": "نباید"}).get("isError"), "read-only not applied"
s, _, t = req("POST", "/api/tools/create_project", {"name": "نباید"}, {"Authorization": "Bearer " + sb["token"]}); assert s == 403, (s, t)
ag = json.loads(req("GET", "/api/agents", headers=UH)[2])["agents"]
row = [a for a in ag if a["id"] == oa["id"]][0]; assert row["scopes"] == ["read"] and row["access_set"], row
s, _, t = req("POST", f"/api/agents/{oa['id']}/access", {"scopes": ["read", "write"], "project_ids": None}, UH); assert s == 200
assert not mcp(tok2["access_token"], "create_project", {"name": "بعد از ویرایش دسترسی"}).get("isError")
s, _, t = req("POST", f"/api/agents/{oa['id']}/access", {"scopes": ["read"]}, {"Authorization": "Bearer " + sb["token"]}); assert s == 403
print("ACCESS EDIT OK")
live = [t for t in oa["tokens"] if t["revoked"] == 0 and t["label"] == "OAuth"][0]
req("POST", f"/api/tokens/{live['id']}/revoke", {}, {"Authorization": "Bearer " + U})
print("after revoke access:", req("POST", "/mcp", {"jsonrpc": "2.0", "id": 4, "method": "ping"}, {"Authorization": "Bearer " + tok2["access_token"]})[0])
print("after revoke refresh:", req("POST", "/oauth/token", {"grant_type": "refresh_token", "refresh_token": tok2["refresh_token"], "client_id": cl["client_id"]}, form=True)[2])
# 9. manual client (client id + secret)
mc = json.loads(req("POST", "/api/oauth-clients", {"name": "Gemini"}, {"Authorization": "Bearer " + U})[2]); print("manual client:", mc["client_id"][:6], len(mc["client_secret"]))
# 10. relay base
rs = json.loads(req("GET", "/api/relay", headers={"Authorization": "Bearer " + U})[2])["relay_secret"]
print("relay metadata:", json.loads(req("GET", "/.well-known/oauth-authorization-server", headers={"X-TaskMAN-Public-Base": "https://taskman.example.workers.dev", "X-TaskMAN-Relay-Secret": rs})[2])["issuer"])
print("relay spoof:", json.loads(req("GET", "/.well-known/oauth-authorization-server", headers={"X-TaskMAN-Public-Base": "https://evil.com", "X-TaskMAN-Relay-Secret": "x"})[2])["issuer"])

assert "invalid_grant" in req("POST", "/oauth/token", {"grant_type": "refresh_token", "refresh_token": tok2["refresh_token"], "client_id": cl["client_id"]}, form=True)[2]
print("OAUTH OK")
