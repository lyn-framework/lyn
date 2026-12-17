export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/docs/examples');
  const R = {};
  const t = (s) => p.ev(`return document.querySelector(${JSON.stringify(s)}).innerText.replace(/\\s+/g,' ').trim()`);
  // Todos: check first, remove second
  await p.click('#todos input[type=checkbox]', 0); await sleep(100);
  R.todoChecked = await p.ev(`return document.querySelector('#todos li').className`);
  await p.click('#todos button', 1); await sleep(150);
  R.todos = await t('#todos'); R.todoFirstClassAfterRemove = await p.ev(`return document.querySelector('#todos li').className`);
  await p.click('#todos button', 0); await sleep(150); R.todosEmpty = await t('#todos');
  R.cart = await t('#cart');
  // TaskBoard: add, filter, toggle, remove
  await p.type('#taskboard input:not([type])', 'New <task>'); await p.ev(`document.querySelector('#taskboard form button').click(); return 1`); await sleep(150);
  R.taskAdd = await t('#taskboard ul');
  await p.click('#taskboard ul button', 0); await sleep(150); // remove first (id 1)
  await p.type('#taskboard input:not([type])', 'Another'); await p.ev(`document.querySelector('#taskboard form button').click(); return 1`); await sleep(150);
  R.taskIdsAfterRemoveAdd = await p.ev(`return [...document.querySelectorAll('#taskboard li')].map(l => l.innerText.replace(/\\s+/g,' '))`);
  await p.ev(`[...document.querySelectorAll('#taskboard div button')].find(b => b.textContent==='Done').click(); return 1`); await sleep(150);
  R.taskDone = await t('#taskboard ul');
  // Tabs & modal
  await p.ev(`[...document.querySelectorAll('#tabs button')].find(b => b.textContent.includes('Confirm')).click(); return 1`); await sleep(150);
  R.modal = await p.ev(`const d = document.querySelector('#tabs div[style*=fixed]'); return d ? d.getAttribute('style') : null`);
  await p.ev(`[...document.querySelectorAll('#tabs button')].find(b => b.textContent==='Close').click(); return 1`); await sleep(100);
  await p.ev(`[...document.querySelectorAll('#tabs button')].find(b => b.textContent.includes('Confirm')).click(); return 1`); await sleep(150);
  R.modal2 = await p.ev(`const d = document.querySelector('#tabs div[style*=fixed]'); return d ? d.getAttribute('style') : null`);
  // Counters
  const cbtn = await p.ev(`return [...document.querySelectorAll('#counters button')].map(b => b.textContent)`);
  await p.click('#counters button', 0); await p.click('#counters button', 0); await p.click('#counters button', 2); await sleep(150);
  R.counters = { buttons: cbtn, text: await t('#counters') };
  // MiniBoard DnD via synthetic events
  await p.ev(`const art = document.querySelector('#board article'); const dt = new DataTransfer(); art.dispatchEvent(new DragEvent('dragstart', {bubbles:true, dataTransfer: dt})); const cols = document.querySelectorAll('#board section'); cols[1].dispatchEvent(new DragEvent('dragover', {bubbles:true, cancelable:true, dataTransfer: dt})); cols[1].dispatchEvent(new DragEvent('drop', {bubbles:true, cancelable:true, dataTransfer: dt})); return 1`); await sleep(200);
  R.board = await p.ev(`return [...document.querySelectorAll('#board section')].map(s => s.innerText.replace(/\\s+/g,' '))`);
  R.console = p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 300));
  return R;
};
