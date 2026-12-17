export default async ({ newPage, sleep, args }) => {
  const out = {};
  for (const u of args) {
    const p = await newPage();
    await p.cdp('Page.addScriptToEvaluateOnNewDocument', { source: `window.__lt = 0; new PerformanceObserver(l => { for (const e of l.getEntries()) window.__lt += e.duration; }).observe({ type: 'longtask', buffered: true });` });
    await p.goto(u, 1500);
    out[u] = await p.ev(`const n = performance.getEntriesByType('navigation')[0]; return { responseEnd: Math.round(n.responseEnd), domInteractive: Math.round(n.domInteractive), dcl: Math.round(n.domContentLoadedEventEnd - n.domContentLoadedEventStart), loadEnd: Math.round(n.loadEventEnd), longTasksMs: Math.round(window.__lt) }`);
  }
  return out;
};
