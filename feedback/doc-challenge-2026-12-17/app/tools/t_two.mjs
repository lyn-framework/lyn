export default async ({ newPage, sleep }) => {
  const a = await newPage(), b = await newPage();
  await Promise.all([a.goto('http://127.0.0.1:9200/wizard/step/1'), b.goto('http://127.0.0.1:9200/wizard/step/1')]);
  await a.type('#name', 'Alice'); await a.type('#email', 'a@example.com'); await a.type('#age', '30');
  await b.type('#name', 'Bob'); await b.type('#email', 'b@example.com'); await b.type('#age', '40');
  await Promise.all([a.click('#next1'), b.click('#next1')]); await sleep(1200);
  const R = { a: await a.ev('return location.pathname + " " + document.querySelector("h2").textContent'), b: await b.ev('return location.pathname + " " + document.querySelector("h2").textContent') };
  await Promise.all([a.goto('http://127.0.0.1:9200/chain'), b.goto('http://127.0.0.1:9200/chain')]);
  await Promise.all([a.ev(`for (let i=0;i<10;i++) document.querySelector('#inc').click(); return 1`), b.ev(`for (let i=0;i<10;i++) document.querySelector('#inc').click(); return 1`)]);
  await sleep(3000);
  R.incA = await a.text('#inc-out'); R.incB = await b.text('#inc-out');
  R.console = [...a.console, ...b.console].filter(c => !/EventSource|favicon/.test(c));
  return R;
};
