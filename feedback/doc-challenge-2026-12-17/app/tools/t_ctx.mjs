export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/shop/a');
  const R = {};
  await p.click('#add'); await p.click('#add'); await sleep(100);
  await p.type('#sku', '10'); await p.click('#add'); await sleep(100);
  await p.type('#sku', '<b>x</b>'); await p.click('#add'); await sleep(100);
  R.onA = { badge: await p.text('#badge'), mine: await p.text('#mine') };
  await p.click('#lb'); await sleep(800);
  R.onB = { url: await p.ev('return location.pathname + " " + document.title'), badge: await p.text('#badge'), mine: await p.text('#mine') };
  await p.click('#add'); await sleep(100);
  R.onB2 = { badge: await p.text('#badge'), mine: await p.text('#mine') };
  await p.ev('history.back(); return 1'); await sleep(800);
  R.back = { url: await p.ev('return location.pathname + " " + document.title'), badge: await p.text('#badge'), mine: await p.text('#mine') };
  R.console = p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 250));
  return R;
};
