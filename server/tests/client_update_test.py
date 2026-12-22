# The desktop extension and the local runner update themselves from the server (2.4). An "old" installed copy is the
# server's own file with another version stamped in. Needs node; the runner part needs pwsh (or PWSH=/path).
import io, json, os, re, shutil, subprocess, tempfile, threading, time, urllib.request, zipfile
B = os.environ.get("B", "http://127.0.0.1:8080")
get = lambda p: urllib.request.urlopen(B + p, timeout=60).read()
ver = {f["name"]: f.get("version") for f in json.loads(get("/api/integrations?format=json"))["files"]}
OLD = "0123456789"
home = tempfile.mkdtemp(prefix="tm-cli-")
try:
    # ---- desktop extension
    new = ver["claude-desktop.mcpb"]
    src = get("/api/integrations/claude-desktop.js").decode()
    assert f"const VERSION = '{new}';" in src and "{{TASKMAN" not in src
    ext = os.path.join(home, "index.js")
    open(ext, "w").write(src.replace(new, OLD))
    def run(wait, auto="true"):
        p = subprocess.Popen(["node", ext], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True,
                             env=dict(os.environ, HOME=home, TASKMAN_URL=B, TASKMAN_TOKEN="0" * 64, TASKMAN_AUTO_UPDATE=auto))
        p.stdin.write('{"jsonrpc":"2.0","id":1,"method":"ping"}\n'); p.stdin.flush()
        time.sleep(wait)
        out, err = p.communicate(timeout=20)
        assert '"id":1' in out, (out, err)   # answers (this key is not valid: an error answer)
        return err
    state = lambda: json.load(open([os.path.join(d, "current.json") for d, _, f in os.walk(os.path.join(home, ".taskman")) if "current.json" in f][0]))
    assert f"bridge {OLD} ready" in run(4, "false") and not os.path.exists(os.path.join(home, ".taskman")), "switched off"
    assert f"update {new} stored" in run(6)
    assert state()["version"] == new and state()["bundled"] == OLD
    assert f"bridge {new} ready" in run(1), "the stored copy runs from the next start"
    # a copy that never gets an answer from the server is given up after three starts
    run(1); run(1); assert f"bridge {OLD} ready" in run(1), state()
    # a damaged copy is not run
    st = state(); d = [d for d, _, f in os.walk(os.path.join(home, ".taskman")) if "current.json" in f][0]
    json.dump({**st, "starts": 0}, open(os.path.join(d, "current.json"), "w"))
    open(os.path.join(d, f"bridge-{new}.js"), "a").write("\n//x")
    assert f"bridge {OLD} ready" in run(1)
    print("desktop extension ok")

    # ---- local runner
    pwsh = os.environ.get("PWSH") or shutil.which("pwsh")
    if pwsh:
        rv = ver["local-runner.zip"]
        r = os.path.join(home, "r"); os.mkdir(r)
        zipfile.ZipFile(io.BytesIO(get("/api/integrations/local-runner.zip"))).extractall(r)
        r = os.path.join(r, "taskman-runner"); ps = os.path.join(r, "taskman-runner.ps1")
        code = open(ps, encoding="utf-8").read(); assert f"'{rv}'" in code
        cfg = {"server": B, "token": "0" * 64, "lmstudio_url": "http://127.0.0.1:9/v1", "model": "", "runner": "t", "tools": []}
        def runner(**kw):
            open(ps, "w", encoding="utf-8").write(code.replace(rv, OLD))
            json.dump({**cfg, **kw}, open(os.path.join(r, "config.json"), "w"))
            if os.path.exists(os.path.join(r, "update.check")): os.remove(os.path.join(r, "update.check"))
            subprocess.run([pwsh, "-NoProfile", "-File", ps], check=True, timeout=100, capture_output=True)
            return open(ps, encoding="utf-8").read()
        assert f"'{OLD}'" in runner(auto_update=False), "switched off"
        assert f"'{rv}'" in runner(), open(os.path.join(r, "runner.log")).read()
        assert json.load(open(os.path.join(r, "config.json")))["token"] == "0" * 64, "config.json stays"
        print("local runner ok")
    else:
        print("local runner skipped (no pwsh)")
    print("CLIENT UPDATE OK")
finally:
    shutil.rmtree(home, ignore_errors=True)
