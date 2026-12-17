export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/chain');
  await p.ev(`window.__rpc=[]; const f=window.fetch; window.fetch=async(u,o)=>{const t=performance.now(); const r=await f(u,o); if(String(u).includes('rpc')) window.__rpc.push({body:(o.body||'').slice(0,160), ms: Math.round(performance.now()-t), status:r.status}); return r;}; return 1`);
  const R = {};
  // watch status transitions
  await p.ev(`window.__st=[]; new MutationObserver(()=>window.__st.push(document.querySelector('#status').textContent)).observe(document.querySelector('#status'),{subtree:true,characterData:true,childList:true}); return 1`);
  await p.type('#n', '21'); await p.click('#run'); await sleep(800);
  R.chain = { status: await p.text('#status'), result: await p.text('#result'), transitions: await p.ev('return window.__st'), prices: await p.ev('return [...document.querySelectorAll("#prices li")].map(l=>l.textContent)') };
  R.chainRpc = await p.ev('return window.__rpc.splice(0)');
  // 200 rows with markup server function
  let t0 = Date.now(); await p.click('#many');
  for (let i = 0; i < 200; i++) { await sleep(100); const done = await p.ev('return [...document.querySelectorAll("#prices li")].filter(l => l.textContent.includes("@")).length'); if (done >= 200) break; }
  R.rows200 = { ms: Date.now() - t0, filled: await p.ev('return [...document.querySelectorAll("#prices li")].filter(l => l.textContent.includes("@")).length'), sample: await p.ev('return [...document.querySelectorAll("#prices li")].slice(198).map(l=>l.textContent)'), rpc: (await p.ev('return window.__rpc.splice(0)')).map(r => ({ms: r.ms, body: r.body.slice(0, 100)})) };
  // burst of 200 sequential server calls in one handler
  t0 = Date.now(); await p.click('#burst');
  for (let i = 0; i < 600; i++) { await sleep(50); if ((await p.text('#burst-out')).includes('done')) break; }
  const rr = await p.ev('return window.__rpc.splice(0)');
  R.burst = { ms: Date.now() - t0, out: await p.text('#burst-out'), calls: rr.length, avgMs: Math.round(rr.reduce((a, r) => a + r.ms, 0) / Math.max(1, rr.length)), maxMs: Math.max(...rr.map(r=>r.ms)) };
  // rapid repeated clicks
  await p.ev(`for (let i=0;i<20;i++) document.querySelector('#inc').click(); return 1`);
  await sleep(3000);
  R.rapid = await p.text('#inc-out');
  // race: out-of-order responses
  await p.ev(`for (let i=0;i<4;i++) document.querySelector('#race').click(); return 1`);
  await sleep(2500);
  R.race = await p.text('#race-out');
  R.console = p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 300));
  return R;
};
