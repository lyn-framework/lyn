export default async ({ newPage, sleep }) => {
  const p = await newPage();
  await p.goto('http://127.0.0.1:9200/keyed');
  const R = {};
  const snap = () => p.ev(`return { keyed: [...document.querySelectorAll('#keyed li')].map(li => li.dataset.id + ':' + li.querySelector('.free').value + '/' + li.querySelector('.bound').value), unkeyed: [...document.querySelectorAll('#unkeyed li')].map(li => li.dataset.id + ':' + li.querySelector('.free').value), focus: (document.activeElement.closest('li')?.dataset.id ?? 'none') + ':' + document.activeElement.className + ':' + document.activeElement.selectionStart }`);
  // type free text in each keyed row's .free input and unkeyed
  await p.ev(`document.querySelectorAll('#keyed .free').forEach((el, i) => el.value = 'typed' + (i+1)); document.querySelectorAll('#unkeyed .free').forEach((el, i) => el.value = 'u' + (i+1)); return 1`);
  for (const [btn, focusSel] of [['#rev', '#keyed li[data-id="3"] .free'], ['#rot', '#keyed li[data-id="4"] .bound'], ['#drop2', '#keyed li[data-id="3"] .free'], ['#ins', '#keyed li[data-id="1"] .bound']]) {
    await p.ev(`const el = document.querySelector('${focusSel}'); el.focus(); el.setSelectionRange(2,2); return 1`);
    await p.click(btn); await sleep(200);
    R[btn] = await snap();
  }
  R.errors = p.errors; R.console = p.console.filter(c => !/EventSource|favicon/.test(c));
  return R;
};
