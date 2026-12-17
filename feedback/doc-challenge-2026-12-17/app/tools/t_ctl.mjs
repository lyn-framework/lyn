export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/mirror');
  const R = {};
  for (const [name, s] of [['nul+ctl', 'a\u0000b\u0001c\u001f\u007f'], ['seps', 'x y z'], ['lone-surrogate', 'x\ud800y'], ['emoji-cut-by-substr', '😀'.slice(0, 1) + 'z']]) {
    await p.type('#mirror-in', s); await sleep(100);
    await p.click('#send'); await sleep(500);
    R[name] = await p.text('#srv');
  }
  return R;
};
