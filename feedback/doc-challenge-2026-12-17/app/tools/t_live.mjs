export default async ({ newPage, sleep }) => {
  const a = await newPage(), b = await newPage();
  await a.goto('http://127.0.0.1:9200/live-notes'); await b.goto('http://127.0.0.1:9200/live-notes');
  const R = { a0: await a.text('#count'), b0: await b.text('#count'), t0: await b.text('#ticker') };
  await a.type('#draft', 'hello <img src=x onerror=window.__pwn=1> 👋'); await a.click('#add');
  const t = Date.now(); let seen = null;
  for (let i = 0; i < 60; i++) { await sleep(250); const c = await b.ev('return document.querySelector("#notes li")?.textContent ?? ""'); if (c.includes('hello')) { seen = Date.now() - t; break; } }
  R.bSawNoteMs = seen; R.b1 = await b.text('#count'); R.bFirst = await b.ev('return document.querySelector("#notes li")?.innerHTML');
  await a.click('#tick'); const t2 = Date.now(); let seen2 = null;
  for (let i = 0; i < 60; i++) { await sleep(250); const c = await b.text('#ticker'); if (!c.startsWith('0')) { seen2 = Date.now() - t2; break; } }
  R.bSawTickMs = seen2; R.bTicker = await b.text('#ticker'); R.aTicker = await a.text('#ticker');
  await a.type('#draft', ''); await a.click('#add'); await sleep(400); R.emptyErr = await a.text('#err');
  await a.type('#draft', 'x'.repeat(201)); await a.click('#add'); await sleep(400); R.longErr = await a.text('#err');
  R.pwn = await b.ev('return window.__pwn ?? null');
  R.console = [...a.console, ...b.console].filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 250));
  return R;
};
