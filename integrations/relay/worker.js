// TaskMAN relay — Cloudflare Worker (free plan is enough).
// Lets web AIs (Gemini, claude.ai, ChatGPT) that cannot reach a server hosted in Iran use TaskMAN
// through a workers.dev address. Only the MCP / API / OAuth paths are forwarded; the web app is not.
//
// Settings (Worker → Settings → Variables and Secrets):
//   ORIGIN        = {{TASKMAN_URL}}            (your TaskMAN server)
//   RELAY_SECRET  = (TaskMAN app → هوش مصنوعی → «رله» ← کلید رله)   — add it as a *Secret*

const FORWARD = /^\/(mcp$|api\/|oauth\/|\.well-known\/)/;

export default {
  async fetch(request, env) {
    const url = new URL(request.url);
    const origin = String(env.ORIGIN || '').replace(/\/+$/, '');

    if (url.pathname === '/' || url.pathname === '/relay-check') {
      let status = 'unreachable';
      try {
        const r = await fetch(origin + '/api/ping', { headers: { 'X-TaskMAN-Relay-Secret': env.RELAY_SECRET || '' } });
        status = r.ok ? 'ok' : 'HTTP ' + r.status;
      } catch (e) {
        status = 'error: ' + e.message;
      }
      return Response.json({ relay: 'TaskMAN', origin, origin_status: status, mcp_url: url.origin + '/mcp' });
    }
    // Telegram Bot API for the TaskMAN server (Telegram is blocked from Iran): /tg/bot<TOKEN>/<method>.
    // Only the TaskMAN server may use it: it sends the relay secret.
    if (url.pathname.startsWith('/tg/')) {
      if (!env.RELAY_SECRET || request.headers.get('X-TaskMAN-Relay-Secret') !== env.RELAY_SECRET) {
        return new Response('Forbidden', { status: 403 });
      }
      const tgPath = url.pathname.slice(3);
      if (!/^\/(file\/)?bot[0-9]+:[A-Za-z0-9_-]+\/[A-Za-z0-9_./-]+$/.test(tgPath)) {
        return new Response('Not found', { status: 404 });
      }
      const tgInit = { method: request.method, headers: { 'Content-Type': request.headers.get('Content-Type') || 'application/json' } };
      if (!['GET', 'HEAD'].includes(request.method)) tgInit.body = await request.arrayBuffer();
      try {
        const r = await fetch('https://api.telegram.org' + tgPath + url.search, tgInit);
        return new Response(r.body, { status: r.status, headers: { 'Content-Type': r.headers.get('Content-Type') || 'application/json' } });
      } catch (e) {
        return Response.json({ ok: false, description: 'relay could not reach Telegram: ' + e.message }, { status: 502 });
      }
    }
    if (!FORWARD.test(url.pathname)) {
      return new Response('Not found', { status: 404 });
    }

    const headers = new Headers(request.headers);
    headers.delete('host');
    headers.set('X-TaskMAN-Public-Base', url.origin);
    headers.set('X-TaskMAN-Relay-Secret', env.RELAY_SECRET || '');
    headers.set('X-TaskMAN-Client-IP', request.headers.get('CF-Connecting-IP') || '');
    headers.set('X-TaskMAN-Relay', 'relay-worker.js/{{TASKMAN_CLIENT_VERSION}}'); // the server warns when this relay is old

    const init = { method: request.method, headers, redirect: 'manual' };
    if (!['GET', 'HEAD'].includes(request.method)) init.body = await request.arrayBuffer();

    let res;
    try {
      res = await fetch(origin + url.pathname + url.search, init);
    } catch (e) {
      return Response.json({ error: 'relay could not reach the TaskMAN server', detail: e.message }, { status: 502 });
    }
    const out = new Headers(res.headers);
    // Redirects to the origin itself are rewritten to the relay address.
    const loc = out.get('Location');
    if (loc && loc.startsWith(origin)) out.set('Location', url.origin + loc.slice(origin.length));
    return new Response(res.body, { status: res.status, headers: out });
  },
};
