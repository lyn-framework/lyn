export default async ({ newPage, sleep }) => {
  const p = await newPage();
  const R = {};
  for (const to of ['javascript:window.__pwn=1', ' JavaScript:window.__pwn=2', 'data:text/html,<script>alert(1)</script>', '//evil.test/x', '/\\evil.test', 'vbscript:x', '/table?page=2']) {
    await p.goto('http://127.0.0.1:9200/go?next=');
    await p.type('#to', to); await p.click('#nav'); await sleep(700);
    R[to] = await p.ev(`return { url: location.href, err: document.querySelector('#err')?.textContent ?? null, pwn: window.__pwn ?? null }`);
  }
  R.console = p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 200));
  return R;
};
