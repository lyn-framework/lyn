// Benchmarks the 100,000-row virtual list (Virtual.lyn) in headless Chrome and checks it for memory leaks.
//
//   node bench/virtual/run.mjs [--quick] [--cycles 8] [--json results.json]
//
// It builds the page with build.php, serves it with `php -S`, and drives Chrome over the DevTools protocol (no
// dependencies). After every operation it checks every row in the page against what the row should show.
// Timings: from the event (a scroll, a click) to the patched DOM, which is Lyn's own work, and to the end of the
// frame that shows it. Memory: cycles of jumps, updates, scroll steps and picks, each ending in the same state;
// after a garbage collection the JS heap, DOM nodes and event listeners should stay level from cycle to cycle.
// CHROME=/path/to/chrome sets the browser.

import { spawn, execFileSync } from 'node:child_process';
import { mkdtempSync, writeFileSync, existsSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const args = process.argv.slice(2);
const flag = (name) => args.includes('--' + name);
const option = (name, fallback) => {
  const i = args.indexOf('--' + name);
  return i >= 0 && args[i + 1] !== undefined ? args[i + 1] : fallback;
};
const quick = flag('quick');
const cycles = Number(option('cycles', quick ? 4 : 8));
const jsonOut = option('json', null);
const counts = quick ? { scroll: 60, jump: 30, update: 12, pick: 20 } : { scroll: 300, jump: 150, update: 60, pick: 80 };

const chrome = process.env.CHROME || [
  '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
  '/usr/bin/google-chrome',
  '/usr/bin/chromium',
].find((p) => existsSync(p));
if (!chrome) throw new Error('Chrome not found: set CHROME=/path/to/chrome');

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const freePort = () => new Promise((resolve) => {
  const s = createServer();
  s.listen(0, '127.0.0.1', () => {
    const { port } = s.address();
    s.close(() => resolve(port));
  });
});

// Build and serve
const dist = mkdtempSync(join(tmpdir(), 'lyn-virtual-'));
execFileSync('php', [join(here, 'build.php'), dist], { stdio: 'ignore' });
const httpPort = await freePort();
const server = spawn('php', ['-S', `127.0.0.1:${httpPort}`, '-t', dist], { stdio: 'ignore' });
const url = `http://127.0.0.1:${httpPort}/index.html`;
for (let i = 0; i < 50; i++) {
  try {
    if ((await fetch(url)).ok) break;
  } catch {
    await sleep(100);
  }
}

// Chrome
const cdpPort = await freePort();
const profile = mkdtempSync(join(tmpdir(), 'lyn-virtual-chrome-'));
const browser = spawn(chrome, [
  '--headless=new', `--remote-debugging-port=${cdpPort}`, `--user-data-dir=${profile}`, '--no-first-run',
  '--window-size=1200,800', 'about:blank',
], { stdio: 'ignore' });
const stop = () => {
  browser.kill();
  server.kill();
};
process.on('exit', stop);

let target;
for (let i = 0; i < 100 && !target; i++) {
  try {
    target = (await (await fetch(`http://127.0.0.1:${cdpPort}/json/list`)).json()).find((t) => t.type === 'page');
  } catch {
    await sleep(100);
  }
}
const ws = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((r) => ws.addEventListener('open', r));
let nextId = 0;
const pending = new Map();
const pageErrors = [];
ws.addEventListener('message', (m) => {
  const msg = JSON.parse(m.data);
  if (msg.id && pending.has(msg.id)) {
    pending.get(msg.id)(msg);
    pending.delete(msg.id);
  }
  if (msg.method === 'Runtime.exceptionThrown') pageErrors.push(msg.params.exceptionDetails.exception?.description || msg.params.exceptionDetails.text);
  if (msg.method === 'Runtime.consoleAPICalled' && msg.params.type === 'error') pageErrors.push(msg.params.args.map((a) => a.value ?? a.description).join(' '));
});
const send = (method, params = {}) => new Promise((resolve) => {
  const id = ++nextId;
  pending.set(id, resolve);
  ws.send(JSON.stringify({ id, method, params }));
});
const js = async (expression) => {
  const res = await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
  if (res.result.exceptionDetails) throw new Error(res.result.exceptionDetails.exception?.description || res.result.exceptionDetails.text);
  return res.result.result.value;
};

// What runs in the page: the operations, timed, and a check of every row against row() in Virtual.lyn
const helpers = `window.__bench = (() => {
  const WORDS = ['alpha', 'bravo', 'charlie', 'delta', 'echo', 'foxtrot', 'golf', 'hotel'];
  const ROW = 36, VISIBLE = 17, OVERSCAN = 5, TOTAL = 100000;
  const viewport = () => document.getElementById('viewport');
  function expected(i, v) {
    const h = (i * 7919 + v * 104729) % 100003;
    const tags = [];
    for (let t = 0; t < h % 5; t++) tags.push(WORDS[(h + t * 3) % 8]);
    return { title: 'Row ' + i.toLocaleString('en-US') + ' ' + WORDS[h % 8], badge: h % 3 === 0 ? (h % 2 === 0 ? 'new' : 'hot') : null, tags, level: h % 101 };
  }
  // A scroll: from the scroll event's dispatch (a capturing listener on window runs first) to the patched DOM (Lyn's
  // listener and update run before this one's), and to the end of the frame that shows it
  function scrollTo(px) {
    return new Promise((resolve) => {
      const el = viewport();
      if (Math.round(el.scrollTop) === px) return resolve(null);
      const timer = setTimeout(() => resolve(null), 1000);
      let t0 = 0;
      window.addEventListener('scroll', () => { t0 = performance.now(); }, { capture: true, once: true });
      el.addEventListener('scroll', () => {
        clearTimeout(timer);
        const patch = performance.now() - t0;
        requestAnimationFrame(() => setTimeout(() => resolve({ patch, frame: performance.now() - t0 }), 0));
      }, { once: true });
      el.scrollTop = px;
    });
  }
  async function click(el) {
    const t0 = performance.now();
    el.click();
    await Promise.resolve(); // after the update the handler scheduled
    const patch = performance.now() - t0;
    await new Promise((r) => requestAnimationFrame(() => setTimeout(r, 0)));
    return { patch, frame: performance.now() - t0 };
  }
  function check() {
    const m = /version (\\d+), picked (-?\\d+)/.exec(document.getElementById('status').textContent);
    if (!m) return ['status text: ' + document.getElementById('status').textContent];
    const v = Number(m[1]), picked = Number(m[2]);
    const top = Math.floor(viewport().scrollTop / ROW);
    const first = Math.max(0, top - OVERSCAN), last = Math.min(TOTAL - 1, top + VISIBLE + OVERSCAN);
    const rows = document.querySelectorAll('.rows > .row');
    const errors = [];
    if (rows.length !== last - first + 1) errors.push('rows ' + rows.length + ', expected ' + (last - first + 1));
    // Where the first row is laid out, from the top of the list (computed styles round large lengths to 6 digits)
    const shift = rows.length ? rows[0].getBoundingClientRect().top - document.querySelector('.spacer').getBoundingClientRect().top : NaN;
    if (Math.abs(shift - first * ROW) > 0.5) errors.push('first row at ' + shift + 'px, expected ' + first * ROW + 'px (row ' + first + ')');
    for (let j = 0; j < rows.length && errors.length < 5; j++) {
      const i = first + j, e = expected(i, v), el = rows[j];
      const at = 'row ' + i + ': ';
      const cls = i === picked ? 'row picked' : (e.level > 90 ? 'row high' : 'row');
      if (el.className !== cls) errors.push(at + 'class ' + el.className + ', expected ' + cls);
      const kids = el.children;
      if (kids[0].textContent !== '#' + i) errors.push(at + 'id ' + kids[0].textContent);
      if (kids[1].textContent !== e.title) errors.push(at + 'title ' + kids[1].textContent + ', expected ' + e.title);
      const badge = el.querySelector('.badge');
      if (e.badge ? !badge || badge.textContent !== e.badge || badge.className !== 'badge ' + e.badge || kids[2] !== badge : badge) errors.push(at + 'badge ' + (badge ? badge.outerHTML : 'none') + ', expected ' + e.badge);
      const tags = Array.from(el.querySelectorAll('.tag'), (t) => t.textContent).join(',');
      if (tags !== e.tags.join(',')) errors.push(at + 'tags ' + tags + ', expected ' + e.tags.join(','));
      if (el.querySelector('.fill').style.width !== e.level + '%') errors.push(at + 'level ' + el.querySelector('.fill').style.width);
      if (kids.length !== (e.badge ? 6 : 5)) errors.push(at + kids.length + ' children');
    }
    return errors;
  }
  return {
    check,
    jump: (row) => scrollTo(row * ROW),
    step: (rows) => scrollTo(Math.min((TOTAL - VISIBLE) * ROW, Math.round(viewport().scrollTop) + rows * ROW)),
    update: () => click(document.getElementById('update')),
    pick: (j) => {
      const rows = document.querySelectorAll('.rows > .row');
      if (!rows[j]) throw new Error('no row ' + j + ' to pick: ' + rows.length + ' rows; ' + JSON.stringify(check()));
      return click(rows[j].querySelector('.pick'));
    },
    version: () => Number(/version (\\d+)/.exec(document.getElementById('status').textContent)[1]),
  };
})()`;

await send('Runtime.enable');
await send('Page.enable');
await send('Performance.enable', { timeDomain: 'threadTicks' });
await send('Page.navigate', { url });
for (let i = 0; i < 100; i++) {
  if (await js(`!!(window.__lyn && document.querySelector('.rows > .row'))`).catch(() => false)) break;
  await sleep(50);
}
await sleep(300);
await js(helpers);

// A seeded random, so every run makes the same moves
let seed = 12345;
const random = () => {
  seed = (seed + 0x6d2b79f5) | 0;
  let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
  t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
  return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
};
const randomRow = () => Math.floor(random() * (100000 - 17));

let checked = 0;
const failures = [];
const check = async (what) => {
  const errors = await js('__bench.check()');
  checked++;
  if (errors.length && failures.length < 10) failures.push(what + ': ' + errors.join('; '));
};

const timings = { scroll: [], jump: [], update: [], pick: [] };
// Chrome's own count of main-thread time: all tasks, and script alone
const metrics = async () => {
  const m = Object.fromEntries((await send('Performance.getMetrics')).result.metrics.map((x) => [x.name, x.value]));
  return { task: m.TaskDuration * 1000, script: m.ScriptDuration * 1000 };
};
const run = async (kind, expr, record) => {
  const m0 = record ? await metrics() : null;
  const t = await js(expr);
  if (t && record) {
    const m1 = await metrics();
    timings[kind].push({ ...t, task: m1.task - m0.task, script: m1.script - m0.script });
  }
  await check(kind);
};
const ops = {
  scroll: (record) => run('scroll', `__bench.step(3)`, record),
  jump: (record) => run('jump', `__bench.jump(${randomRow()})`, record),
  update: (record) => run('update', `__bench.update()`, record),
  pick: (record) => run('pick', `__bench.pick(${Math.floor(random() * 20)})`, record),
};

// Warm up, then time each kind of operation
for (const kind of Object.keys(ops)) for (let i = 0; i < 5; i++) await ops[kind](false);
for (let i = 0; i < counts.jump; i++) await ops.jump(true);
await ops.jump(false);
for (let i = 0; i < counts.scroll; i++) {
  if (i % 50 === 0) await ops.jump(false);
  await ops.scroll(true);
}
for (let i = 0; i < counts.update; i++) await ops.update(true);
for (let i = 0; i < counts.pick; i++) await ops.pick(true);

// Memory: each cycle ends at the top of the list, at version 0, with row 3 picked
const counters = async () => {
  await send('HeapProfiler.collectGarbage');
  await sleep(50);
  await send('HeapProfiler.collectGarbage');
  const heap = await send('Runtime.getHeapUsage');
  const dom = await send('Memory.getDOMCounters');
  return { heap: heap.result.usedSize, nodes: dom.result.nodes, listeners: dom.result.jsEventListeners, documents: dom.result.documents };
};
const settle = async () => {
  while ((await js('__bench.version()')) !== 0) await ops.update(false);
  await js('__bench.jump(0)');
  await js(`__bench.pick(3)`);
  await check('end of cycle');
};
await settle();
const memory = [await counters()];
for (let c = 0; c < cycles; c++) {
  for (let i = 0; i < 20; i++) await ops.jump(false);
  for (let i = 0; i < 12; i++) await ops.update(false);
  await ops.jump(false);
  for (let i = 0; i < 30; i++) await ops.scroll(false);
  for (let i = 0; i < 10; i++) await ops.pick(false);
  await settle();
  memory.push(await counters());
}

stop();

// Report
const stats = (list, key) => {
  const v = list.map((t) => t[key]).sort((a, b) => a - b);
  if (!v.length) return '-';
  const at = (q) => v[Math.min(v.length - 1, Math.floor(q * v.length))];
  return `${at(0.5).toFixed(2)} ms (p95 ${at(0.95).toFixed(2)})`;
};
console.log(`Lyn virtual list: 100,000 rows, ${checked} checks of every row in view${quick ? ' (quick)' : ''}\n`);
console.log('Median (p95) per operation. Lyn: from the event to the patched DOM. Main thread and script: CPU time');
console.log('Chrome spent on the page for the operation, through the frame that shows it (style, layout, paint).\n');
console.log('Operation'.padEnd(27) + 'Lyn'.padEnd(26) + 'Main thread'.padEnd(26) + 'Script');
const names = { scroll: 'Scroll by 3 rows', jump: 'Jump to a random row', update: 'Update every row', pick: 'Pick a row' };
for (const kind of Object.keys(names)) {
  console.log(`${names[kind]} (${timings[kind].length})`.padEnd(27) + stats(timings[kind], 'patch').padEnd(26) + stats(timings[kind], 'task').padEnd(26) + stats(timings[kind], 'script'));
}
console.log('\nMemory after garbage collection (cycle 0 is before the cycles):');
console.log('Cycle'.padEnd(8) + 'JS heap'.padEnd(14) + 'DOM nodes'.padEnd(12) + 'Listeners');
memory.forEach((m, i) => console.log(String(i).padEnd(8) + ((m.heap / 1024).toFixed(1) + ' KB').padEnd(14) + String(m.nodes).padEnd(12) + m.listeners));

// A leak grows every cycle: compare the second half of the cycles with the first, past cycle 1 (caches fill once)
const later = memory.slice(1);
const half = Math.floor(later.length / 2);
const avg = (xs) => xs.reduce((a, m) => a + m.heap, 0) / xs.length;
const growth = later.length >= 4 ? (avg(later.slice(half)) - avg(later.slice(0, half))) / half : 0;
const nodesLevel = later.every((m) => m.nodes === later[0].nodes);
const listenersLevel = later.every((m) => m.listeners === later[0].listeners);
const leak = growth > 20 * 1024 || !nodesLevel || !listenersLevel;
console.log(`\nJS heap change per cycle: ${(growth / 1024).toFixed(1)} KB; DOM nodes ${nodesLevel ? 'level' : 'changing'}; listeners ${listenersLevel ? 'level' : 'changing'}`);
console.log(leak ? 'LEAK: memory grows from cycle to cycle' : 'No leak: memory stays level from cycle to cycle');
if (failures.length) console.log('\nROWS WRONG:\n  ' + failures.join('\n  '));
if (pageErrors.length) console.log('\nPAGE ERRORS:\n  ' + pageErrors.slice(0, 5).join('\n  '));

if (jsonOut) writeFileSync(jsonOut, JSON.stringify({ timings, memory, growth, nodesLevel, listenersLevel, failures, pageErrors }, null, 2));
process.exitCode = leak || failures.length || pageErrors.length ? 1 : 0;
