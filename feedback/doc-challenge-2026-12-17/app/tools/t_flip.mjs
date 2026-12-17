export default async ({ newPage, sleep, args }) => {
  const p = await newPage();
  await p.cdp('Page.addScriptToEvaluateOnNewDocument', { source: `window.__muts = []; document.addEventListener('DOMContentLoaded', () => { new MutationObserver((ms) => { for (const m of ms) { const li = (m.target.nodeType === 3 ? m.target.parentElement : m.target).closest('li[data-k]'); window.__muts.push(li ? li.parentElement.id + '.' + li.dataset.k : (m.target.id || m.target.nodeName)); } }).observe(document.body, { subtree: true, childList: true, characterData: true }); }, { capture: true });` });
  await p.goto(args[0], 800);
  const m = await p.ev('return window.__muts');
  return { total: m.length, unique: [...new Set(m)].length, sample: [...new Set(m)].slice(0, 40) };
};
