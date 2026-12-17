const snap = `
  const o = {};
  for (const ul of ['str','num','json','arr','depr']) for (const li of document.querySelectorAll('#'+ul+' li')) o[ul+'.'+li.dataset.k] = li.textContent;
  o.csv = document.querySelector('#csv').textContent; o.expr = document.querySelector('#expr').textContent;
  o.md = document.querySelector('#md').innerHTML; o.mdsrc = document.querySelector('#md-src').textContent;
  return o;`;
export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/parity');
  await p.ev(`window.__rpc = 0; const f = window.fetch; window.fetch = (...a) => { window.__rpc++; window.__rpcUrls = (window.__rpcUrls||[]).concat(String(a[0])); return f(...a); }; return 1;`);
  const ssr = await p.ev(snap);
  await p.click('#tick'); await sleep(500);
  const br = await p.ev(snap);
  const rpcAfterTick = await p.ev('return window.__rpc');
  const diffs = {};
  for (const k of Object.keys(ssr)) if (ssr[k] !== br[k]) diffs[k] = { server: ssr[k], browser: br[k] };
  // ask server for the same via RPC
  await p.click('#srv'); await sleep(800);
  const srv = JSON.parse(await p.text('#server'));
  const rpcDiffs = {};
  for (const g of ['str','num','json','arr']) for (const [k, v] of Object.entries(srv[g] || {})) if (br[g+'.'+k] !== v) rpcDiffs[g+'.'+k] = { rpc: v, browser: br[g+'.'+k], ssr: ssr[g+'.'+k] };
  return { count: Object.keys(ssr).length, rpcAfterTick, nDiffs: Object.keys(diffs).length, diffs, rpcDiffs, errors: p.errors, console: p.console };
};
