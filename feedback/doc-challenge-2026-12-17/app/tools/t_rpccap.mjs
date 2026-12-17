export default async ({ newPage, sleep, args }) => {
  const p = await newPage();
  await p.goto(args[0]);
  await p.ev(`window.__log = []; const f = window.fetch; window.fetch = async (u, o) => { const r = await f(u, o); const c = r.clone(); let t = ''; try { t = await c.text(); } catch {} window.__log.push({u: String(u), method: o?.method, headers: o?.headers, body: typeof o?.body === 'string' ? o.body.slice(0, 600) : String(o?.body), status: r.status, resp: t.slice(0, 1500)}); return r; }; return 1;`);
  for (const sel of args.slice(1)) { await p.click(sel); await sleep(800); }
  return { log: await p.ev('return window.__log'), console: p.console.filter(c => !c.includes('EventSource') && !c.includes('favicon')) };
};
