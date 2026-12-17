import { readFileSync } from 'node:fs';
export default async ({ newPage, sleep, args }) => {
  const ssr = JSON.parse(readFileSync(args[0], 'utf8'));
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/parity');
  const snap = `const o = {}; for (const ul of ['str','num','json','arr','depr']) for (const li of document.querySelectorAll('#'+ul+' li')) o[ul+'.'+li.dataset.k] = li.textContent; o.csv = document.querySelector('#csv').textContent; o.expr = document.querySelector('#expr').textContent; o['md-src'] = document.querySelector('#md-src').textContent; return o;`;
  const onload = await p.ev(snap);
  await p.click('#tick'); await sleep(400);
  const after = await p.ev(snap);
  const changedOnLoad = Object.keys(ssr).filter(k => ssr[k] !== onload[k]);
  const diffs = {};
  for (const k of Object.keys(ssr)) if (k.split('.')[1] !== 'tick' && k !== 'str.interp' && ssr[k] !== after[k]) diffs[k] = { php: ssr[k], browser: after[k] };
  return { n: Object.keys(ssr).length, changedOnLoad, diffs };
};
