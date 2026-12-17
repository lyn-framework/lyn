// Minimal CDP driver. Usage: node drive.mjs <test.mjs>
// test.mjs default-exports async ({ newPage, sleep, log }) => result
import { spawn } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const CDP_PORT = 9209;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const profile = mkdtempSync(join(process.env.TMPDIR || tmpdir(), 'chrome-'));
const chrome = spawn('/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', [
  '--headless=new', `--remote-debugging-port=${CDP_PORT}`, `--user-data-dir=${profile}`,
  '--no-first-run', '--no-default-browser-check', '--disable-gpu', 'about:blank',
], { stdio: 'ignore' });

let wsUrl;
for (let i = 0; i < 100; i++) {
  try { wsUrl = (await (await fetch(`http://127.0.0.1:${CDP_PORT}/json/version`)).json()).webSocketDebuggerUrl; break; }
  catch { await sleep(100); }
}
const ws = new WebSocket(wsUrl);
await new Promise((r) => ws.addEventListener('open', r));
let nextId = 1; const pending = new Map(); const listeners = [];
ws.addEventListener('message', (m) => {
  const msg = JSON.parse(m.data);
  if (msg.id && pending.has(msg.id)) { const { res, rej } = pending.get(msg.id); pending.delete(msg.id); msg.error ? rej(new Error(JSON.stringify(msg.error))) : res(msg.result); }
  else for (const l of listeners) l(msg);
});
const send = (method, params = {}, sessionId) => new Promise((res, rej) => {
  const id = nextId++; pending.set(id, { res, rej });
  ws.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
});

async function newPage() {
  const { browserContextId } = await send('Target.createBrowserContext');
  const { targetId } = await send('Target.createTarget', { url: 'about:blank', browserContextId });
  const { sessionId } = await send('Target.attachToTarget', { targetId, flatten: true });
  const console = []; const errors = []; let loaded = 0;
  listeners.push((msg) => {
    if (msg.sessionId !== sessionId) return;
    if (msg.method === 'Runtime.consoleAPICalled') console.push(`${msg.params.type}: ` + msg.params.args.map((a) => a.value ?? a.description ?? '').join(' '));
    if (msg.method === 'Runtime.exceptionThrown') errors.push(msg.params.exceptionDetails.exception?.description || msg.params.exceptionDetails.text);
    if (msg.method === 'Log.entryAdded') console.push(`log.${msg.params.entry.level}: ${msg.params.entry.text} ${msg.params.entry.url || ''}`);
    if (msg.method === 'Page.loadEventFired') loaded++;
  });
  await send('Page.enable', {}, sessionId);
  await send('Runtime.enable', {}, sessionId);
  await send('Log.enable', {}, sessionId);
  const page = {
    console, errors, sessionId, cdp: (m, p) => send(m, p, sessionId),
    async goto(url, wait = 300) {
      const before = loaded;
      await send('Page.navigate', { url }, sessionId);
      for (let i = 0; i < 300 && loaded === before; i++) await sleep(50);
      await sleep(wait);
    },
    async ev(expr) {
      const r = await send('Runtime.evaluate', { expression: `(async () => { ${expr} })()`, awaitPromise: true, returnByValue: true }, sessionId);
      if (r.exceptionDetails) throw new Error('eval: ' + (r.exceptionDetails.exception?.description || r.exceptionDetails.text));
      return r.result.value;
    },
    // helpers available in page
    async click(sel, i = 0) { return this.ev(`const els=document.querySelectorAll(${JSON.stringify(sel)}); if(!els[${i}]) throw new Error('no el ${sel}'); els[${i}].click(); return true;`); },
    async type(sel, text, i = 0) { return this.ev(`const el=document.querySelectorAll(${JSON.stringify(sel)})[${i}]; if(!el) throw new Error('no el'); el.focus(); el.value=${JSON.stringify(text)}; el.dispatchEvent(new Event('input',{bubbles:true})); el.dispatchEvent(new Event('change',{bubbles:true})); return true;`); },
    async text(sel, i = 0) { return this.ev(`const el=document.querySelectorAll(${JSON.stringify(sel)})[${i}]; return el ? el.textContent : null;`); },
    async html(sel = 'body') { return this.ev(`return document.querySelector(${JSON.stringify(sel)}).outerHTML;`); },
  };
  return page;
}

const testFile = resolve(process.argv[2]);
let code = 0;
try {
  const mod = await import(pathToFileURL(testFile).href);
  const out = await mod.default({ newPage, sleep, args: process.argv.slice(3) });
  console.log(typeof out === 'string' ? out : JSON.stringify(out, null, 2));
} catch (e) { console.error('DRIVER ERROR', e); code = 1; }
finally {
  try { ws.close(); } catch {}
  chrome.kill('SIGTERM'); await sleep(300);
  try { rmSync(profile, { recursive: true, force: true }); } catch {}
  process.exit(code);
}
