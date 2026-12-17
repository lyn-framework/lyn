export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/bisect');
  const get = `const o={}; for (const el of document.querySelectorAll('p[id^=d]')) o[el.id]=el.textContent; return o;`;
  const a = await p.ev(get); await p.click('#b'); await sleep(300); const b = await p.ev(get);
  const d = {}; for (const k in a) if (a[k] !== b[k]) d[k] = { ssr: a[k], browser: b[k] };
  return { d, console: p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 300)) };
};
