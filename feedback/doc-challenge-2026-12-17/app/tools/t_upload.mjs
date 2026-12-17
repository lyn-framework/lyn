export default async ({ newPage, sleep }) => {
  const p = await newPage();
  const R = {};
  await p.cdp('DOM.enable');
  for (const f of ['/tmp/up_ok.png', '/tmp/up_big.png', '/tmp/up_evil.png', '/tmp/up_svg.png']) {
    await p.goto('http://127.0.0.1:9200/upload');
    await p.ev(`window.__prog=[]; new MutationObserver(()=>window.__prog.push(document.querySelector('#status').textContent)).observe(document.querySelector('#status'),{subtree:true,characterData:true,childList:true}); return 1`);
    const { root } = await p.cdp('DOM.getDocument');
    const { nodeId } = await p.cdp('DOM.querySelector', { nodeId: root.nodeId, selector: '#file' });
    await p.cdp('DOM.setFileInputFiles', { nodeId, files: [f] });
    await p.ev(`document.querySelector('#file').dispatchEvent(new Event('change', {bubbles:true})); return 1`);
    for (let i = 0; i < 40; i++) { await sleep(150); const s = await p.text('#status'); if (s.startsWith('success') || s.startsWith('error')) break; }
    R[f] = { status: await p.text('#status'), err: await p.text('#err'), res: await p.text('#res'), progress: [...new Set(await p.ev('return window.__prog'))].slice(0, 12) };
  }
  R.console = p.console.filter(c => !/EventSource|favicon/.test(c)).map(c => c.slice(0, 250));
  return R;
};
