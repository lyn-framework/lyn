export default async ({ newPage, sleep }) => {
  const p = await newPage();
  const R = {};
  try {
  const loc = () => p.ev('return location.pathname + " | " + document.title + " | " + (document.querySelector("#wiz-progress")?.textContent ?? "-")');
  await p.goto('http://127.0.0.1:9200/wizard/step/3'); R.direct3 = await loc();
  await p.type('#name', 'A'); await p.type('#email', 'not-an-email'); await p.type('#age', '17');
  await p.click('#next1'); await sleep(500); R.invalid = { err: await p.text('#err'), loc: await loc() };
  await p.type('#age', '1e1'); await p.click('#next1'); await sleep(500); R.age1e1 = { err: await p.text('#err') };
  await p.type('#age', 'abc'); await p.click('#next1'); await sleep(300); R.ageAbc = { err: await p.text('#err') };
  await p.type('#name', 'Zoë <script>x</script>'); await p.type('#email', 'zoe@example.com'); await p.type('#age', '42');
  await p.click('#next1'); await sleep(900); R.after1 = await loc();
  await p.type('#csv', 'ABC-001,2,9.99\n"XYZ-002","1","0.1"\nbad,1,1\nABC-003,0,1\nABC-004,2\nABC-005,1,1e3x'); await p.click('#next2'); await sleep(600);
  R.csvErrors = { err: await p.text('#err'), lines: await p.ev('return [...document.querySelectorAll("#lineerr li")].map(l => l.textContent)') };
  await p.type('#csv', 'ABC-001,2,9.99\n"XYZ-002","3","0.1"\nQQQ-123,1,"1,5"'); await p.click('#next2'); await sleep(500);
  R.csvErr2 = { err: await p.text('#err'), lines: await p.ev('return [...document.querySelectorAll("#lineerr li")].map(l => l.textContent)') };
  await p.type('#csv', 'ABC-001,2,9.99\n"XYZ-002","3","0.1"\r\nQQQ-123,1,1e3\n'); await p.click('#next2'); await sleep(900);
  R.after2 = await loc();
  R.review = { who: await p.text('#who'), total: await p.text('#total'), items: await p.ev('return [...document.querySelectorAll("#items tr")].map(r => r.textContent)') };
  await p.click('#confirm'); await sleep(400); R.noAgree = await p.text('#err');
  await p.click('#agree'); await sleep(100); await p.click('#confirm'); await sleep(900);
  R.after3 = await loc(); R.orders = await p.text('#orders');
  // browser back
  await p.ev('history.back(); return 1'); await sleep(900); R.back = await loc();
  await p.goto('http://127.0.0.1:9200/wizard/step/4'); R.reload4 = { loc: await loc(), orders: await p.text('#orders') };
  await p.click('#again'); await sleep(900); R.again = await loc();
  await p.goto('http://127.0.0.1:9200/wizard/step/9'); R.step9 = await p.ev('return document.body.innerText.slice(0,200)');
  await p.goto('http://127.0.0.1:9200/wizard/step/abc'); R.stepAbc = await p.ev('return document.body.innerText.slice(0,200)');
  } catch (e) { R.FAILED = String(e); R.html = await p.ev('return document.body.innerHTML.slice(0, 1500)'); }
  R.errors = p.errors; R.console = p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 300));
  return R;
};
