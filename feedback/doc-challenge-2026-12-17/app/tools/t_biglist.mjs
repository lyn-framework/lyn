export default async ({ newPage, sleep }) => {
  const p = await newPage();
  const t0 = Date.now();
  await p.goto('http://127.0.0.1:9200/big-list', 0);
  const loadMs = Date.now() - t0;
  const wait = async (expr, want) => p.ev(`const t0 = performance.now(); ${expr}; while (document.querySelector('#n').textContent !== ${JSON.stringify(want)}) { await new Promise(r => setTimeout(r, 2)); if (performance.now() - t0 > 60000) return -1; } return Math.round(performance.now() - t0);`);
  const R = { loadMs, rowsInDom: await p.ev('return document.querySelectorAll("#tb tr").length') };
  R.filterTokyo = await wait(`const el=document.querySelector('#q'); el.value='東京'; el.dispatchEvent(new Event('input',{bubbles:true}))`, '1250 rows');
  R.clearFilter = await wait(`const el=document.querySelector('#q'); el.value=''; el.dispatchEvent(new Event('input',{bubbles:true}))`, '10000 rows');
  R.sortMs = await p.ev(`const first = document.querySelector('#tb tr td').textContent; const t0 = performance.now(); document.querySelector('#sort').click(); while (document.querySelector('#tb tr td').textContent === first) { await new Promise(r => setTimeout(r, 2)); if (performance.now() - t0 > 60000) return -1; } return Math.round(performance.now() - t0);`);
  R.selectMs = await p.ev(`const tr = document.querySelectorAll('#tb tr')[5000]; const t0 = performance.now(); tr.click(); while (!tr.classList.contains('sel')) { await new Promise(r => setTimeout(r, 2)); if (performance.now() - t0 > 60000) return -1; } return Math.round(performance.now() - t0);`);
  R.firstRow = await p.ev('return document.querySelector("#tb tr").textContent');
  R.console = p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 250));
  return R;
};
