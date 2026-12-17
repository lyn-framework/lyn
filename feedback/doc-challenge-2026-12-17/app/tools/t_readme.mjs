export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/readme');
  await p.ev(`window.__log=[]; const f=window.fetch; window.fetch=async(u,o)=>{const r=await f(u,o); if(String(u).includes('rpc')){ window.__log.push(o.body + ' -> ' + r.status + ' ' + (await r.clone().text()).slice(0,400)); } return r;}; return 1`);
  const btns = 'article button';
  await p.click(btns, 1); await sleep(100);  // qty 2
  await p.click(btns, 2); await sleep(600);
  const a = await p.ev('return document.querySelector("article").innerText');
  await p.click(btns, 2); await sleep(600);
  const b = await p.ev('return document.querySelector("article").innerText');
  return { a, b, log: await p.ev('return window.__log'), console: p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0,300)) };
};
