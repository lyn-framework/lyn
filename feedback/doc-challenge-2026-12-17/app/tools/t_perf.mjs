export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/perf');
  const R = [];
  for (const kind of ['mb', 'ascii']) {
    await p.click(kind === 'mb' ? '#kmb' : '#kas'); await sleep(100);
    for (const n of [2500, 5000, 10000, 20000]) {
      const str = (kind === 'mb' ? 'aé' : 'ab').repeat(n / 2);
      const ms = await p.ev(`const el = document.querySelector('#s'); el.value = ${JSON.stringify(str)}; const before = document.querySelector('#r').textContent; const t0 = performance.now(); el.dispatchEvent(new Event('input', {bubbles:true})); const want = String(${n / 2}); while (document.querySelector('#r').textContent !== want) { await new Promise(r => setTimeout(r, 1)); if (performance.now() - t0 > 120000) return -1; } return Math.round(performance.now() - t0);`);
      const r = await p.text('#r');
      await p.click('#srv'); await sleep(Math.max(300, n / 5));
      R.push({ kind, chars: n, browserMs: ms, browserResult: r, server: await p.text('#srvout') });
    }
  }
  return R;
};
