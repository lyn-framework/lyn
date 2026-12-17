export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/mirror');
  const R = {};
  for (const [name, s] of [['ctl', 'a\u0000b\u0001c\u001f\u007f\u2028\u2029\ud800x'], ['900KB', 'é'.repeat(450000)], ['1MB+', 'x'.repeat(1048577)], ['emoji', '👨‍👩‍👧'.repeat(10)]]) {
    await p.type('#mirror-in', s); await sleep(100);
    const t0 = Date.now(); await p.click('#send');
    for (let i = 0; i < 100; i++) { await sleep(100); const v = await p.text('#srv'); if (v && v !== R._last) break; }
    R[name] = { ms: Date.now() - t0, srv: (await p.text('#srv')).slice(0, 200) }; R._last = await p.text('#srv');
  }
  delete R._last;
  R.console = p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 250));
  return R;
};
