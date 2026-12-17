import { readFileSync } from 'node:fs';
export default async ({ newPage, sleep }) => {
  const text = JSON.parse(readFileSync('/tmp/csv_big.json', 'utf8')).text;
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/parity');
  const t = await p.ev(`const el = document.querySelector('#csv-in'); el.value = ${JSON.stringify(text)}; const t0 = performance.now(); el.dispatchEvent(new Event('input', {bubbles:true})); await new Promise(r => setTimeout(r, 0)); return Math.round(performance.now() - t0);`);
  const out = await p.ev(`return document.querySelector('#csv').textContent.length`);
  const head = await p.ev(`return document.querySelector('#csv').textContent.slice(0, 150)`);
  return { inputMs: t, outLen: out, head, console: p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 250)) };
};
