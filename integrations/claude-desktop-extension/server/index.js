#!/usr/bin/env node
// TaskMAN bridge for Claude Desktop: MCP over stdio <-> MCP over HTTP (your TaskMAN server),
// plus local file tools so binary/large files go straight from disk to the server (never through the chat).
// No dependencies; Node 18+ (Claude Desktop ships its own Node for extensions).
'use strict';

const fs = require('fs');
const fsp = require('fs/promises');
const path = require('path');
const os = require('os');
const crypto = require('crypto');
const vm = require('vm');

const VERSION = '{{TASKMAN_CLIENT_VERSION}}';

const base = (process.env.TASKMAN_URL || '').trim().replace(/\/+$/, '');
if (!/^https?:\/\//i.test(base)) {
  process.stderr.write('[taskman] set the TaskMAN server address in the extension settings (e.g. https://task.example.com)\n');
}
const token = (process.env.TASKMAN_TOKEN || '').trim();
const endpoint = base + '/mcp';
const CHUNK = 1024 * 1024; // 1 MB: below every host's upload limit

// Folders the local tools may read from / save into (Claude Desktop → extension settings).
const allowed = (process.argv.slice(2).filter(Boolean).length
  ? process.argv.slice(2).filter(Boolean)
  : ['Documents', 'Desktop', 'Downloads'].map((d) => path.join(os.homedir(), d)))
  .map((p) => { try { return fs.realpathSync(p); } catch (_) { return path.resolve(p); } });

const write = (msg) => process.stdout.write(JSON.stringify(msg) + '\n');
const log = (...a) => process.stderr.write('[taskman] ' + a.join(' ') + '\n');
const auth = () => ({ Authorization: 'Bearer ' + token, 'X-TaskMAN-Client': 'claude-desktop.mcpb/{{TASKMAN_CLIENT_VERSION}}' });

function errorFor(msg, text) {
  if (msg && Object.prototype.hasOwnProperty.call(msg, 'id')) {
    write({ jsonrpc: '2.0', id: msg.id, error: { code: -32000, message: text } });
  }
}

// ---------------------------------------------------------------- local tools
const LOCAL_TOOLS = [
  {
    name: 'upload_local_file',
    description: 'Upload a file from this computer into a TaskMAN project (new version if the path exists). Use this for ANY '
      + 'binary or large file (xlsx, docx, pdf, dxf, dwg, images, zip …) instead of write_file: the file goes straight from '
      + 'disk to the server in verified chunks and is never passed through the chat. Ask the user for the file path if needed.',
    inputSchema: {
      type: 'object',
      properties: {
        local_path: { type: 'string', description: 'Full path of the file on this computer, e.g. C:\\Users\\me\\Documents\\plan.dxf' },
        project_id: { type: 'string', description: 'Project id (UUID).' },
        path: { type: 'string', description: 'Destination path in the project (folder ending with / or full path). Default: file name.' },
        message: { type: 'string', description: 'What changed.' },
      },
      required: ['local_path', 'project_id'],
      additionalProperties: false,
    },
  },
  {
    name: 'attach_local_file',
    description: 'Attach a file from this computer to a task (contracts, drawings, photos, recordings …). Large files are fine.',
    inputSchema: {
      type: 'object',
      properties: {
        local_path: { type: 'string', description: 'Full path of the file on this computer.' },
        task_id: { type: 'string', description: 'Task id (UUID).' },
      },
      required: ['local_path', 'task_id'],
      additionalProperties: false,
    },
  },
  {
    name: 'save_file_to_disk',
    description: 'Download a TaskMAN project file (any size/type, optionally an older version) to this computer, so the user '
      + 'or other programs can open it. Give file_id, or project_id + path.',
    inputSchema: {
      type: 'object',
      properties: {
        file_id: { type: 'string' },
        project_id: { type: 'string' },
        path: { type: 'string', description: 'File path inside the project.' },
        version: { type: 'integer' },
        folder: { type: 'string', description: 'Destination folder on this computer (default: Downloads).' },
      },
      additionalProperties: false,
    },
  },
  {
    name: 'list_local_folder',
    description: 'List files in a folder on this computer (only folders allowed in the TaskMAN extension settings). '
      + 'Use it to find the exact path of a file the user mentions.',
    inputSchema: {
      type: 'object',
      properties: { folder: { type: 'string', description: 'Folder path (default: the allowed folders).' } },
      additionalProperties: false,
    },
  },
];
const LOCAL = new Set(LOCAL_TOOLS.map((t) => t.name));

function checkAllowed(p) {
  let real;
  try { real = fs.realpathSync(p); } catch (_) { real = path.resolve(p); }
  const ok = allowed.some((a) => real === a || real.startsWith(a + path.sep));
  if (!ok) {
    throw new Error('این مسیر در پوشه‌های مجاز افزونه نیست: ' + p + '\nپوشه‌های مجاز: ' + allowed.join(' | ')
      + '\n(Claude Desktop ← Settings ← Extensions ← TaskMAN ← پوشه‌های مجاز)');
  }
  return real;
}

async function api(method, p, body, extraHeaders) {
  const res = await fetch(base + p, {
    method,
    headers: { ...auth(), ...(body && !(body instanceof FormData) ? { 'Content-Type': 'application/json' } : {}), ...extraHeaders },
    body: body instanceof FormData ? body : body ? JSON.stringify(body) : undefined,
    signal: AbortSignal.timeout(300000),
  });
  if (!res.ok) {
    let m = 'HTTP ' + res.status;
    try { m = (await res.json()).error || m; } catch (_) { /* ignore */ }
    throw new Error(m);
  }
  return res;
}

async function chunkedUpload(localPath, finishBody) {
  const real = checkAllowed(localPath);
  const st = await fsp.stat(real);
  if (!st.isFile()) throw new Error('فایل نیست: ' + localPath);
  const uploadId = crypto.randomBytes(16).toString('hex');
  const hash = crypto.createHash('sha256');
  const fh = await fsp.open(real, 'r');
  let index = 0;
  try {
    for (let pos = 0; pos < st.size || index === 0; pos += CHUNK) {
      const len = Math.min(CHUNK, st.size - pos);
      const buf = Buffer.alloc(len);
      if (len > 0) await fh.read(buf, 0, len, pos);
      hash.update(buf);
      for (let attempt = 1; ; attempt++) {
        try {
          const form = new FormData();
          form.append('upload_id', uploadId);
          form.append('index', String(index));
          form.append('chunk', new Blob([buf]), 'chunk');
          await api('POST', '/api/upload/chunk', form);
          break;
        } catch (e) {
          if (attempt >= 4) throw new Error('آپلود قطعهٔ ' + index + ' ناموفق بود: ' + e.message);
          await new Promise((r) => setTimeout(r, 1000 * attempt));
        }
      }
      index++;
      if (len === 0) break;
    }
  } finally {
    await fh.close();
  }
  const res = await api('POST', '/api/upload/finish', {
    upload_id: uploadId, total: index, name: path.basename(real), size: st.size, sha256: hash.digest('hex'), ...finishBody,
  });
  return { ...(await res.json()), local_path: real, chunks: index };
}

async function runLocal(name, args) {
  switch (name) {
    case 'upload_local_file':
      return chunkedUpload(args.local_path, { target: 'file', project_id: args.project_id, path: args.path || '', message: args.message });
    case 'attach_local_file':
      return chunkedUpload(args.local_path, { target: 'attachment', task_id: args.task_id });
    case 'save_file_to_disk': {
      let fileId = args.file_id;
      let fileName = args.path ? path.basename(args.path) : null;
      if (!fileId) {
        const r = await (await api('POST', '/api/tools/file_history', { project_id: args.project_id, path: args.path })).json();
        fileId = r.file_id;
        fileName = path.basename(r.path);
      }
      const q = args.version ? '?version=' + Number(args.version) : '';
      const res = await api('GET', '/api/files/' + encodeURIComponent(fileId) + '/download' + q);
      const cd = res.headers.get('content-disposition') || '';
      const m = cd.match(/filename\*=UTF-8''([^;]+)/i);
      fileName = fileName || (m ? decodeURIComponent(m[1]) : fileId);
      const folder = checkAllowed(args.folder || allowed.find((a) => /downloads$/i.test(a)) || allowed[0]);
      let dest = path.join(folder, fileName);
      for (let i = 1; fs.existsSync(dest); i++) {
        const ext = path.extname(fileName);
        dest = path.join(folder, path.basename(fileName, ext) + ' (' + i + ')' + ext);
      }
      const buf = Buffer.from(await res.arrayBuffer());
      await fsp.writeFile(dest, buf);
      return { saved_to: dest, size: buf.length, sha256: crypto.createHash('sha256').update(buf).digest('hex') };
    }
    case 'list_local_folder': {
      const folders = args.folder ? [checkAllowed(args.folder)] : allowed;
      const out = {};
      for (const f of folders) {
        try {
          const items = await fsp.readdir(f, { withFileTypes: true });
          out[f] = await Promise.all(items.slice(0, 300).map(async (d) => {
            const full = path.join(f, d.name);
            if (d.isDirectory()) return { name: d.name + path.sep, type: 'folder' };
            const s = await fsp.stat(full).catch(() => null);
            return { name: d.name, type: 'file', size: s ? s.size : null, modified: s ? s.mtime.toISOString().slice(0, 16) : null };
          }));
        } catch (e) {
          out[f] = 'error: ' + e.message;
        }
      }
      return { folders: out };
    }
  }
  throw new Error('unknown local tool ' + name);
}

// ---------------------------------------------------------------- MCP forwarding
async function forward(msg) {
  if (!token) return errorFor(msg, 'کلید TaskMAN تنظیم نشده است (Settings → Extensions → TaskMAN).');

  if (msg.method === 'tools/call' && msg.params && LOCAL.has(msg.params.name)) {
    try {
      const data = await runLocal(msg.params.name, msg.params.arguments || {});
      write({ jsonrpc: '2.0', id: msg.id, result: {
        content: [{ type: 'text', text: JSON.stringify(data, null, 2) }], structuredContent: data, isError: false } });
    } catch (e) {
      write({ jsonrpc: '2.0', id: msg.id, result: { content: [{ type: 'text', text: 'Error: ' + e.message }], isError: true } });
    }
    return;
  }

  let res;
  try {
    res = await fetch(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', ...auth() },
      body: JSON.stringify(msg),
      signal: AbortSignal.timeout(120000),
    });
  } catch (e) {
    log('network error:', e && e.message);
    return errorFor(msg, 'اتصال به سرور TaskMAN ممکن نشد (' + base + '): ' + (e && e.message));
  }
  if (res.ok) works();
  if (res.status === 202 || res.status === 204) return;
  const text = await res.text();
  if (res.status === 401) return errorFor(msg, 'کلید TaskMAN نامعتبر یا باطل شده است.');
  const type = res.headers.get('content-type') || '';
  let bodies = [];
  if (type.includes('text/event-stream')) {
    for (const line of text.split('\n')) {
      if (line.startsWith('data:')) { try { bodies.push(JSON.parse(line.slice(5).trim())); } catch (_) { /* ignore */ } }
    }
  } else {
    try { const b = JSON.parse(text); bodies = Array.isArray(b) ? b : [b]; } catch (_) {
      return errorFor(msg, 'پاسخ نامعتبر از سرور (' + res.status + ')');
    }
  }
  for (const b of bodies) {
    if (msg.method === 'tools/list' && b.result && Array.isArray(b.result.tools)) {
      b.result.tools.push(...LOCAL_TOOLS);
    }
    write(b);
  }
}

// ---------------------------------------------------------------- self-update
// The TaskMAN server carries the newest code of this extension. A newer one is stored in ~/.taskman/extension and used
// from the next start of Claude Desktop. Only from the configured server and only over https; off with the
// extension's «به‌روزرسانی خودکار» switch. Installing another .mcpb always wins over the stored copy.
const loaded = global.__taskmanUpdated || null; // set when this file is itself a stored copy
const bundled = loaded ? loaded.bundled : VERSION;
const updateDir = path.join(os.homedir(), '.taskman', 'extension', crypto.createHash('sha256').update(base).digest('hex').slice(0, 12));
const stateFile = path.join(updateDir, 'current.json');
const autoUpdate = process.env.TASKMAN_AUTO_UPDATE !== 'false' && /^[0-9a-f]{10}$/.test(VERSION)
  && (/^https:/i.test(base) || /^http:\/\/(127\.0\.0\.1|localhost)(:|$)/i.test(base));
const sha256 = (s) => crypto.createHash('sha256').update(s).digest('hex');
const readState = () => { try { return JSON.parse(fs.readFileSync(stateFile, 'utf8')); } catch (_) { return null; } };
const saveState = (s) => {
  fs.writeFileSync(stateFile + '.tmp', JSON.stringify(s), { mode: 0o600 });
  fs.renameSync(stateFile + '.tmp', stateFile);
};

/** Runs the stored newer copy instead of this file. False: there is none, or it does not work. */
function startStored() {
  if (loaded || !autoUpdate) return false;
  const s = readState();
  if (!s || s.bundled !== VERSION || s.version === VERSION || (s.starts || 0) >= 3) return false;
  const file = path.join(updateDir, 'bridge-' + s.version + '.js');
  try {
    if (sha256(fs.readFileSync(file)) !== s.sha256) return false;
    saveState({ ...s, starts: (s.starts || 0) + 1 }); // back to 0 with the first answer from the server
    global.__taskmanUpdated = { bundled: VERSION };
    require(file);
    return true;
  } catch (e) {
    log('stored update does not start, using the installed version:', e && e.message);
    global.__taskmanUpdated = undefined;
    return false;
  }
}

let confirmed = false;
function works() {
  if (confirmed || !loaded) return;
  confirmed = true;
  const s = readState();
  if (s && s.starts) { try { saveState({ ...s, starts: 0 }); } catch (_) { /* ignore */ } }
}

async function selfUpdate() {
  if (!autoUpdate) return;
  try {
    const get = async (p) => {
      const r = await fetch(base + p, { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(60000) });
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r;
    };
    const list = await (await get('/api/integrations?format=json')).json();
    const latest = ((list.files || []).find((f) => f.name === 'claude-desktop.mcpb') || {}).version;
    if (!/^[0-9a-f]{10}$/.test(latest || '') || latest === VERSION) return;
    const s = readState();
    if (s && s.bundled === bundled && s.version === latest) return; // stored already (or it failed to start)
    const code = await (await get('/api/integrations/claude-desktop.js')).text();
    if (!code.includes("const VERSION = '" + latest + "';")) throw new Error('unexpected file');
    new vm.Script(code.replace(/^#!.*/, '')); // complete and parses
    fs.mkdirSync(updateDir, { recursive: true, mode: 0o700 });
    fs.writeFileSync(path.join(updateDir, 'bridge-' + latest + '.js'), code, { mode: 0o600 });
    saveState({ bundled, version: latest, sha256: sha256(code), starts: 0 });
    for (const f of fs.readdirSync(updateDir)) {
      if (/^bridge-[0-9a-f]{10}\.js$/.test(f) && f !== 'bridge-' + latest + '.js' && f !== 'bridge-' + VERSION + '.js') {
        fs.unlinkSync(path.join(updateDir, f));
      }
    }
    log('update ' + latest + ' stored; used from the next start');
  } catch (e) {
    log('update check failed:', e && e.message);
  }
}

function main() {
  let buf = '';
  process.stdin.setEncoding('utf8');
  process.stdin.on('data', (chunk) => {
    buf += chunk;
    let i;
    while ((i = buf.indexOf('\n')) >= 0) {
      const line = buf.slice(0, i).trim();
      buf = buf.slice(i + 1);
      if (!line) continue;
      let msg;
      try { msg = JSON.parse(line); } catch (_) { log('bad json from client'); continue; }
      forward(msg).catch((e) => errorFor(msg, String(e && e.message)));
    }
  });
  process.stdin.on('end', () => setTimeout(() => process.exit(0), 500));
  log('bridge ' + VERSION + ' ready →', endpoint, '| local folders:', allowed.join(', '));
  setTimeout(selfUpdate, 3000).unref();
  setInterval(selfUpdate, 12 * 3600000).unref();
}

if (!startStored()) main();
