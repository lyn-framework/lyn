export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/chain');
  await p.ev(`window.__b=[]; const f=window.fetch; window.fetch=(u,o)=>{ if(String(u).includes('rpc')) { const j = JSON.parse(o.body); window.__b.push(j.batch ? j.batch.length : 'single'); } return f(u,o); }; return 1`);
  await p.click('#many');
  for (let i = 0; i < 100; i++) { await sleep(200); const d = await p.ev('return [...document.querySelectorAll("#prices li")].filter(l => l.textContent.includes("@")).length'); if (d >= 200) break; }
  return { batches: await p.ev('return window.__b') };
};
