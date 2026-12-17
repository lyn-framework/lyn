export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/mirror');
  const out = {};
  const payloads = ['"><img src=x onerror=window.__pwn=1>', 'javascript:window.__pwn=2', ' JaVa\tScript:window.__pwn=3', 'red;background:url(javascript:x)', 'data:text/html,<b>x</b>', 'data:image/png;base64,AAAA', '\u0000nul\u0001ctl', 'x'.repeat(1024*1024)];
  for (const s of payloads) {
    await p.type('#mirror-in', s);
    await sleep(100);
    out[s.slice(0, 40)] = await p.ev(`return {text: document.querySelector('#mirror').textContent.length > 100 ? document.querySelector('#mirror').textContent.length : document.querySelector('#mirror').textContent, href: document.querySelector('#mirror-link').getAttribute('href').slice(0,60), style: document.querySelector('#mirror-attr').getAttribute('style')?.slice(0,80), title: (document.querySelector('#mirror-attr').getAttribute('title')||'').slice(0,40), pwn: window.__pwn ?? null, imgs: document.querySelectorAll('main img').length}`);
  }
  // click the link after javascript: payload
  await p.type('#mirror-in', 'javascript:window.__pwn=9');
  await sleep(50);
  await p.click('#mirror-link');
  await sleep(200);
  out.afterClick = await p.ev(`return {pwn: window.__pwn ?? null, url: location.href}`);
  out.errors = p.errors; out.console = p.console.slice(0, 10);
  return out;
};
