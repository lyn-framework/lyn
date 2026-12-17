export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/docs/examples');
  await p.type('#taskboard input:not([type])', 'Third'); await p.ev(`document.querySelector('#taskboard form button').click(); return 1`); await sleep(150);
  await p.click('#taskboard ul button', 0); await sleep(150);
  await p.type('#taskboard input:not([type])', 'Fourth'); await p.ev(`document.querySelector('#taskboard form button').click(); return 1`); await sleep(150);
  const before = await p.ev(`return [...document.querySelectorAll('#taskboard li')].map(l => l.querySelector('span').textContent + ':' + l.querySelector('input').checked)`);
  await p.ev(`[...document.querySelectorAll('#taskboard li')].find(l => l.textContent.includes('Fourth')).querySelector('input').click(); return 1`); await sleep(150);
  const after = await p.ev(`return [...document.querySelectorAll('#taskboard li')].map(l => l.querySelector('span').textContent + ':' + l.querySelector('input').checked)`);
  await p.ev(`[...document.querySelectorAll('#taskboard li')].find(l => l.textContent.includes('Fourth')).querySelector('button').click(); return 1`); await sleep(150);
  const afterDel = await p.ev(`return [...document.querySelectorAll('#taskboard li')].map(l => l.querySelector('span').textContent)`);
  return { before, afterToggleFourth: after, afterDeleteFourth: afterDel };
};
