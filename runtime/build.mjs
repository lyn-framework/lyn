// Minifies the browser runtime into runtime/dist, which is what pages get. The files in runtime/ are the
// sources: edit those, then run `npm run build` (or `npm run watch`) and commit both.
//
//  - lyn.js, nav.js, hmr.js (served as files) and blocks.js, components.js, context.js, server.js (sent inline): one
//    minified file each.
//  - php.js: each helper and each function minified on its own, into php.json with what each one calls, so
//    a page can still get only the functions it uses (Lyn\Runtime\BrowserFunctions).
//  - manifest.json: a hash of every source, so the tests can tell when dist/ is older than its sources.
//
// `node runtime/build.mjs --plain <dir>` writes the same files into <dir> without minifying them: every piece
// is a verbatim copy of its source, which is what the test coverage report (tests/coverage.php) measures.
import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync, watch, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { minify } from 'terser';

const here = dirname(fileURLToPath(import.meta.url));
const plainAt = process.argv.indexOf('--plain');
const plain = plainAt !== -1;
const dist = plain ? process.argv[plainAt + 1] : join(here, 'dist');
if (plain && !dist) throw new Error('--plain needs a directory');
const FILES = ['lyn', 'nav', 'hmr', 'blocks', 'components', 'context', 'live', 'call', 'server'];
const SERVED = new Set(['lyn', 'nav', 'hmr']);
const OPTIONS = { ecma: 2020, compress: { passes: 2 }, mangle: true, format: { comments: false } };

const banner = (name) => `/*! Lyn runtime${name === 'lyn' ? '' : ': ' + name} | MIT | https://github.com/lyn-framework/lyn (source: runtime/${name}.js) */\n`;

async function min(code, what) {
  if (plain) return code;
  try {
    return (await minify(code, OPTIONS)).code;
  } catch (err) {
    throw new Error(`${what}: ${err.message} (line ${err.line}, col ${err.col})`);
  }
}

/** php.js in pieces, the same way BrowserFunctions read it: helpers, then one entry per function. */
function parsePhp(source) {
  const params = /^\(\((\{[^}]*\})\) => \{$/m.exec(source);
  if (!params) throw new Error('php.js: the factory line is not in the expected shape');
  const helpers = {};
  const functions = {};
  let current = null;
  let kind = null;
  for (const line of source.split(/\r?\n/)) {
    let m;
    if ((m = /^  function ([A-Za-z_]\w*)\(/.exec(line))) {
      [kind, current] = ['helper', m[1]];
      helpers[current] = line;
      continue;
    }
    if (kind === 'helper') {
      helpers[current] += '\n' + line;
      if (line === '  }') [kind, current] = [null, null];
      continue;
    }
    if ((m = /^    ([A-Za-z_]\w*)(?:\(|,$|: )/.exec(line))) {
      [kind, current] = ['function', m[1]];
      functions[current] = line;
      continue;
    }
    if (kind === 'function') {
      if (line === '  };' || line.startsWith('    // ')) {
        [kind, current] = [null, null];
        continue;
      }
      functions[current] += '\n' + line;
    }
  }
  return { params: params[1], helpers, functions };
}

/** What each piece calls: other functions as php.name, helpers by name. */
function needsOf(helpers, functions) {
  const needs = {};
  const all = { ...helpers, ...functions };
  for (const [name, code] of Object.entries(all)) {
    const deps = new Set();
    for (const m of code.matchAll(/\bphp\.([A-Za-z_]\w*)/g)) {
      if (m[1] !== name && m[1] in functions) deps.add(m[1]);
    }
    for (const helper of Object.keys(helpers)) {
      if (helper !== name && new RegExp('(?<![\\w$.])' + helper + '\\b').test(code)) deps.add(helper);
    }
    needs[name] = [...deps];
  }
  return needs;
}

async function buildPhp(source) {
  const { params, helpers, functions } = parsePhp(source);
  const out = { params: params.replace(/\s+/g, ''), helpers: {}, functions: {}, needs: needsOf(helpers, functions) };
  for (const [name, code] of Object.entries(helpers)) {
    out.helpers[name] = (await min(code, 'php.js ' + name)).replace(/;$/, '');
  }
  for (const [name, code] of Object.entries(functions)) {
    if (plain) {
      out.functions[name] = code.replace(/,\s*$/, '');
      continue;
    }
    // A method of the object the factory returns: minified inside one, then taken out of it
    const wrapped = await min('var o = {\n' + code.replace(/,\s*$/, '') + '\n};', 'php.js ' + name);
    const m = /^var o=\{([\s\S]*)\};?$/.exec(wrapped);
    if (!m) throw new Error(`php.js ${name}: unexpected minified shape: ${wrapped.slice(0, 80)}`);
    out.functions[name] = m[1];
  }
  return out;
}

async function build() {
  mkdirSync(dist, { recursive: true });
  const manifest = { sources: {} };
  const report = [];
  for (const name of [...FILES, 'php']) {
    const source = readFileSync(join(here, name + '.js'), 'utf8');
    manifest.sources[name + '.js'] = createHash('sha256').update(source).digest('hex');
    if (name === 'php') {
      writeFileSync(join(dist, 'php.json'), JSON.stringify(await buildPhp(source), null, 1) + '\n');
      continue;
    }
    const code = (SERVED.has(name) ? banner(name) : '') + (plain ? source : (await min(source, name + '.js')) + '\n');
    writeFileSync(join(dist, name + '.js'), code);
    report.push(`${name}.js ${source.length} -> ${code.length} bytes`);
  }
  writeFileSync(join(dist, 'manifest.json'), JSON.stringify(manifest, null, 2) + '\n');
  console.log(report.join('\n') + '\nphp.json written');
}

await build();

if (process.argv.includes('--watch') && !plain) {
  console.log('Watching runtime/*.js');
  let timer = null;
  watch(here, (event, file) => {
    if (!file || !/^(lyn|nav|hmr|blocks|context|server|php)\.js$/.test(file)) return;
    clearTimeout(timer);
    timer = setTimeout(() => build().catch((err) => console.error(err.message)), 50);
  });
}
