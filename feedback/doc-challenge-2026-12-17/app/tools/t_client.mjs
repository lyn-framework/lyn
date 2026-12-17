export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/client');
  await p.ev(`window.__rpc=[]; const f=window.fetch; window.fetch=(u,o)=>{ if(String(u).includes('rpc')) window.__rpc.push(o&&o.body); return f(u,o); }; return 1;`);
  const st = () => p.ev(`return {stats: document.querySelector('#stats').textContent, projects: [...document.querySelectorAll('#projects > li')].map(li => li.querySelector('.pn').value + ':' + [...li.querySelectorAll('.task')].map(t => (t.classList.contains('done')?'[x]':'[ ]') + t.querySelector('.tt').textContent + '{' + t.querySelector('.tags').textContent + '}').join(',')), perr: document.querySelector('#perr')?.textContent ?? null, padDisabled: document.querySelector('#padd').disabled, q: document.querySelector('#qpreview').textContent, log: [...document.querySelectorAll('#log li')].map(l=>l.textContent)}`);
  const R = {};
  R.initial = await st();
  // validation
  await p.type('#pname', '  alpha '); await sleep(100); R.dup = await st();
  await p.type('#pname', 'x'.repeat(31)); await sleep(100); R.long = await st();
  await p.type('#pname', 'Gamma <img src=x onerror=window.__pwn=1>'); await sleep(100); R.longer = await st();
  await p.type('#pname', 'Gamma'); await sleep(100);
  await p.ev(`document.querySelector('#padd').click(); return 1`); await sleep(200); R.added = await st();
  // quick add parsing
  for (const q of ['Beta / Fix bug #UI #ui #Backend !9 @2026-12-31', '/ nothing', 'Delta / new project task #x', '#only #tags', 'é😀 / ünïcode 👨‍👩‍👧 title #ÉTÉ', 'Alpha / ' + 'y'.repeat(61)]) {
    await p.type('#quick', q); await sleep(80);
    const prev = await p.text('#qpreview');
    await p.ev(`document.querySelector('#qadd').click(); return 1`); await sleep(150);
    R['quick:' + q.slice(0, 30)] = prev;
  }
  R.afterQuick = await st();
  // toggle a task, delete one, reorder
  await p.click('#projects > li:nth-child(1) .tg', 1); await sleep(150);
  R.toggled = await st();
  // focus retention: type in project name input of 2nd project, then reorder
  await p.ev(`const i = document.querySelectorAll('.pn')[1]; i.focus(); i.value = 'Beta-edited'; i.dispatchEvent(new Event('input', {bubbles:true})); return 1`); await sleep(100);
  R.focusBefore = await p.ev(`return document.activeElement.className + '=' + document.activeElement.value`);
  await p.click('#projects > li:nth-child(2) .up'); await sleep(600);
  R.afterUp = await st();
  R.focusAfter = await p.ev(`return document.activeElement.className + '=' + document.activeElement.value`);
  R.rpcCalls = await p.ev('return window.__rpc');
  // delete a task without array_values (tasks list becomes non-list), then quick-add into same project
  await p.click('#projects > li:nth-child(2) .tdel', 0); await sleep(200);
  R.afterTaskDel = await st();
  await p.type('#quick', 'Alpha / after delete'); await sleep(80); await p.ev(`document.querySelector('#qadd').click(); return 1`); await sleep(300);
  R.afterAddToFiltered = await st();
  // search filter
  await p.type('#search', 'ÜNÏ'); await sleep(150); R.search = await st();
  await p.type('#search', ''); await sleep(150);
  R.pwn = await p.ev('return window.__pwn ?? null');
  R.errors = p.errors; R.console = p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 400));
  return R;
};
