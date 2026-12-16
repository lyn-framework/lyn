// Turns what coverage-hook.js recorded into lines of runtime/*.js: node coverage-report.js <recorded> <plain build>
// Prints JSON: { "runtime/blocks.js": { "lines": <code lines>, "missed": [line, ...] }, ... }
//
// A test script holds runtime code as verbatim copies of its sources (the plain build: whole files, the modules
// put in front of components, each PHP function on its own), so each copy is found in the script by its text
// and the script's coverage carried back to the source. A character counts as run if any copy of it ran in any
// process. A line is missed when something on it never ran, closing brackets and punctuation aside: V8 counts
// the end of a block after a return as a block of its own, which never runs.
'use strict';
const fs = require('fs');
const path = require('path');

const [recorded, plain] = process.argv.slice(2);
const root = path.resolve(__dirname, '../..');
const FILES = ['lyn', 'nav', 'hmr', 'blocks', 'components', 'context', 'live', 'call', 'server', 'php'];

const sources = {};
const hit = {};
for (const name of FILES) {
  sources[name] = fs.readFileSync(path.join(root, 'runtime', name + '.js'), 'utf8');
  hit[name] = new Uint8Array(sources[name].length); // 0: never seen in a script, 1: seen, never ran, 2: ran
}

// The pieces to look for: [file, offset in it, text]
const pieces = [];
for (const name of FILES) {
  if (name !== 'php') pieces.push([name, 0, sources[name].trimEnd()]);
}
const php = JSON.parse(fs.readFileSync(path.join(plain, 'php.json'), 'utf8'));
// php.js is only ever sent in pieces: the lines around them (the factory, its object) are not code a page runs
const inPhpPiece = new Uint8Array(sources.php.length);
for (const code of [...Object.values(php.helpers), ...Object.values(php.functions)]) {
  const at = sources.php.indexOf(code);
  if (at < 0) throw new Error('php.js piece not found in the source: ' + code.slice(0, 60));
  pieces.push(['php', at, code]);
  inPhpPiece.fill(1, at, at + code.length);
}

function counts(source, functions) {
  const ranges = [];
  for (const fn of functions) for (const r of fn.ranges) ranges.push(r);
  ranges.sort((a, b) => a.startOffset - b.startOffset || b.endOffset - a.endOffset);
  const c = new Int32Array(source.length).fill(-1);
  for (const r of ranges) c.fill(r.count, r.startOffset, Math.min(r.endOffset, source.length));
  return c;
}

const cache = new Map();
for (const file of fs.readdirSync(recorded)) {
  if (!file.startsWith('cov-')) continue;
  for (const script of JSON.parse(fs.readFileSync(path.join(recorded, file), 'utf8'))) {
    let source = cache.get(script.source);
    if (source === undefined) {
      source = fs.readFileSync(path.join(recorded, 'src-' + script.source + '.js'), 'utf8');
      cache.set(script.source, source);
    }
    const c = counts(source, script.functions);
    for (const [name, offset, text] of pieces) {
      const h = hit[name];
      for (let at = source.indexOf(text); at !== -1; at = source.indexOf(text, at + text.length)) {
        for (let i = 0; i < text.length; i++) {
          const ran = c[at + i] > 0 ? 2 : 1;
          if (ran > h[offset + i]) h[offset + i] = ran;
        }
      }
    }
  }
}

const report = {};
for (const name of FILES) {
  const src = sources[name];
  const h = hit[name];
  const lines = src.split('\n');
  let pos = 0;
  let code = 0;
  const missed = [];
  let inComment = false;
  lines.forEach((line, i) => {
    const start = pos;
    pos += line.length + 1;
    const t = line.trim();
    if (inComment) {
      if (t.includes('*/')) inComment = false;
      return;
    }
    if (t.startsWith('/*')) {
      if (!t.includes('*/')) inComment = true;
      return;
    }
    if (t === '' || t.startsWith('//')) return;
    if (name === 'php' && !inPhpPiece.subarray(start, pos).some((x) => x)) return;
    code++;
    for (let j = 0; j < line.length; j++) {
      if (h[start + j] === 2) continue;
      if (/[\s)\]};,]/.test(line[j])) continue;
      if (line.slice(j).startsWith('//')) break;
      missed.push(i + 1);
      return;
    }
  });
  report['runtime/' + name + '.js'] = { lines: code, missed };
}
process.stdout.write(JSON.stringify(report));
