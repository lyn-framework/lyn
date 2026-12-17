export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/cut');
  await p.click('#inc'); await sleep(150);
  const R = { browserCut: await p.ev('return [...document.querySelector("#cut").textContent].map(c => c.codePointAt(0).toString(16)).join(" ")') };
  await p.click('#save'); await sleep(500);
  R.out = await p.text('#out');
  return R;
};
