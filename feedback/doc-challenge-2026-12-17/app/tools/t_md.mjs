export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/parity');
  const R = {};
  const cases = ['# <img src=x onerror=window.__pwn=1>', '- **<svg onload=window.__pwn=2>** `</code><script>window.__pwn=3</script>`', '## `a` **b** ``c`` ***d***', '#nospace\n###### six\n####### seven', "x\r\n- a\r\n- b\r\ny"];
  for (const c of cases) {
    await p.type('#md-in', c); await sleep(150);
    R[c.slice(0, 40)] = await p.ev(`return document.querySelector('#md').innerHTML`);
  }
  R.pwn = await p.ev('return window.__pwn ?? null');
  // server comparison via API
  for (const c of cases) {
    const srv = await p.ev(`return fetch('/api/md', {method:'POST', headers:{'Content-Type':'application/json'}, body: JSON.stringify({src: ${JSON.stringify(c)}})}).then(r => r.text())`);
    await p.type('#md-in', c); await sleep(150);
    const br = await p.ev(`return document.querySelector('#md-src').textContent`);
    if (srv !== br) R['MISMATCH ' + c.slice(0, 30)] = { srv, br };
  }
  R.console = p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 250));
  return R;
};
