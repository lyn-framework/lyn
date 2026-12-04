// Loaded into every Node process the tests start when tests/coverage.php runs them (NODE_OPTIONS=--require):
// records V8 block coverage and, as the process exits, writes it with the source of each script that runs
// Lyn's runtime into LYN_JS_COVERAGE. Scripts given to eval() have no file, so the source comes from the
// debugger, not the disk.
'use strict';
const inspector = require('inspector');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const out = process.env.LYN_JS_COVERAGE;
if (out) {
  const session = new inspector.Session();
  session.connect();
  const scripts = new Map();
  session.on('Debugger.scriptParsed', ({ params }) => scripts.set(params.scriptId, params.url));
  session.post('Debugger.enable');
  session.post('Profiler.enable');
  session.post('Profiler.startPreciseCoverage', { callCount: true, detailed: true });

  process.on('exit', () => {
    let result = null;
    session.post('Profiler.takePreciseCoverage', (err, res) => { if (!err) result = res.result; });
    if (!result) return;
    const kept = [];
    for (const script of result) {
      if (script.url.startsWith('node:') || script.url.includes('/node_modules/')) continue;
      if (script.url.endsWith('coverage-hook.js') || script.url.endsWith('/fake-dom.js') || script.url.endsWith('/fake-browser.js')) continue;
      let source = null;
      session.post('Debugger.getScriptSource', { scriptId: script.scriptId }, (err, res) => { if (!err) source = res.scriptSource; });
      if (source === null || !/__lyn|__pe|\bphp\b/.test(source)) continue;
      const hash = crypto.createHash('sha1').update(source).digest('hex');
      const file = path.join(out, 'src-' + hash + '.js');
      if (!fs.existsSync(file)) fs.writeFileSync(file, source);
      kept.push({ source: hash, functions: script.functions });
    }
    if (kept.length) {
      fs.writeFileSync(path.join(out, 'cov-' + process.pid + '-' + Date.now() + '.json'), JSON.stringify(kept));
    }
  });
}
