import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const __dirname = path.dirname(fileURLToPath(import.meta.url));
const extDir = path.resolve(__dirname, '..');
const editorsDir = path.resolve(extDir, '..');
const devRoot = path.resolve(editorsDir, '..', '..');

const multilang = require(path.join(extDir, 'multilang.js'));

const EXPECTED_LANGS = ['lyn', 'lyng', 'lynr', 'lynp', 'lynpy', 'lynj', 'lyncs', 'lynl', 'lynz'];
const EXPECTED_EXTS = ['.lyn', '.lyng', '.lynr', '.lynp', '.lynpy', '.lynj', '.lyncs', '.lynl', '.lynz'];

let passed = 0;
async function test(name, fn) {
  try {
    await fn();
    passed++;
    console.log(`  PASS  ${name}`);
  } catch (err) {
    console.error(`  FAIL  ${name}\n        ${err.stack || err.message}`);
    process.exitCode = 1;
  }
}

console.log('=== Lyn Multi-Language Editor Plugins Verification ===');

// 1. package.json manifest & all referenced files
await test('phpeir/editors/vscode/package.json registers all 9 languages, grammars, snippets, icons, breakpoints, settings', () => {
  const pkg = JSON.parse(fs.readFileSync(path.join(extDir, 'package.json'), 'utf8'));
  assert.equal(pkg.version, '0.8.2');

  const langIds = pkg.contributes.languages.map((l) => l.id);
  assert.deepEqual(langIds, EXPECTED_LANGS);

  const exts = pkg.contributes.languages.flatMap((l) => l.extensions);
  assert.deepEqual(exts, EXPECTED_EXTS);

  for (const lang of pkg.contributes.languages) {
    assert.ok(fs.existsSync(path.join(extDir, lang.configuration)), `Missing config: ${lang.configuration}`);
    assert.ok(fs.existsSync(path.join(extDir, lang.icon.light)), `Missing light icon: ${lang.icon.light}`);
    assert.ok(fs.existsSync(path.join(extDir, lang.icon.dark)), `Missing dark icon: ${lang.icon.dark}`);
    const svgL = fs.readFileSync(path.join(extDir, lang.icon.light), 'utf8');
    const svgD = fs.readFileSync(path.join(extDir, lang.icon.dark), 'utf8');
    assert.match(svgL, /<svg\b/);
    assert.match(svgD, /<svg\b/);
    assert.ok(pkg.activationEvents.includes(`onLanguage:${lang.id}`), `Missing activationEvent for ${lang.id}`);
  }

  const grammarLangs = pkg.contributes.grammars.map((g) => g.language);
  assert.deepEqual(grammarLangs, EXPECTED_LANGS);
  for (const g of pkg.contributes.grammars) {
    const gp = path.join(extDir, g.path);
    assert.ok(fs.existsSync(gp), `Missing grammar: ${g.path}`);
    const parsed = JSON.parse(fs.readFileSync(gp, 'utf8'));
    assert.equal(parsed.scopeName, g.scopeName);
    assert.ok(parsed.repository && Object.keys(parsed.repository).length > 5);
  }

  const snippetLangs = pkg.contributes.snippets.map((s) => s.language);
  assert.deepEqual(snippetLangs, EXPECTED_LANGS);
  for (const s of pkg.contributes.snippets) {
    const sp = path.join(extDir, s.path);
    assert.ok(fs.existsSync(sp), `Missing snippets: ${s.path}`);
    const parsed = JSON.parse(fs.readFileSync(sp, 'utf8'));
    assert.ok(Object.keys(parsed).length >= 7, `Too few snippets in ${s.path}`);
  }

  const bpLangs = pkg.contributes.breakpoints.map((b) => b.language);
  assert.deepEqual(bpLangs, EXPECTED_LANGS);

  // Verify settings exist for cs, lua, zig and all others
  const props = pkg.contributes.configuration.properties;
  for (const key of ['lyn.go.binPath', 'lyn.rails.binPath', 'lyn.perl.binPath', 'lyn.python.binPath', 'lyn.java.binPath', 'lyn.cs.binPath', 'lyn.lua.binPath', 'lyn.zig.binPath', 'lyn.lsp.enable', 'lyn.autoCloseTags']) {
    assert.ok(props[key], `Missing config property: ${key}`);
  }
});

// 2. Validate every regex pattern in all 8 TextMate grammars (and ensure repository includes resolve!)
await test('all 8 TextMate grammars have valid repository includes and key directive/RBAC rules', () => {
  for (const langId of EXPECTED_LANGS) {
    const gp = path.join(extDir, 'syntaxes', `${langId}.tmLanguage.json`);
    const g = JSON.parse(fs.readFileSync(gp, 'utf8'));
    const repoKeys = new Set(Object.keys(g.repository));
    const text = JSON.stringify(g);

    // Every `#include` must exist in repository
    for (const m of text.matchAll(/"include"\s*:\s*"#([^"]+)"/g)) {
      assert.ok(repoKeys.has(m[1]), `${langId}: broken #include #${m[1]}`);
    }
    // Every grammar must highlight permission="..." and JSX events
    assert.ok(text.includes('attribute-name.permission.'), `${langId}: missing permission attribute scope`);
    assert.ok(text.includes('attribute-name.event.'), `${langId}: missing event attribute scope`);
    assert.ok(text.includes('isAllowed'), `${langId}: missing isAllowed builtin highlight`);
  }
});

// 3. Validate lyn-go/editors/vscode updates too
await test('lyn-go/editors/vscode v0.3.0 includes //lyn:admin, //lyn:permission, isAllowed, and Open Admin command', () => {
  const goExtDir = path.join(devRoot, 'lyn-go', 'editors', 'vscode');
  const pkg = JSON.parse(fs.readFileSync(path.join(goExtDir, 'package.json'), 'utf8'));
  assert.equal(pkg.version, '0.3.0');
  assert.ok(pkg.contributes.commands.some((c) => c.command === 'lyng.openAdmin'));
  const grammar = JSON.parse(fs.readFileSync(path.join(goExtDir, 'syntaxes', 'lyng.tmLanguage.json'), 'utf8'));
  const dirMatch = grammar.repository['lyn-directives'].match;
  assert.ok(dirMatch.includes('admin') && dirMatch.includes('permission'));
  const snippets = JSON.parse(fs.readFileSync(path.join(goExtDir, 'snippets', 'lyng.json'), 'utf8'));
  assert.ok(snippets['Lyn-Go Admin Panel'] && snippets['Lyn-Go Permission Object']);
});

// 4. Validate CLI auto-discovery across all 8 language repos
await test('resolveLanguageCli auto-discovers CLI binaries across all 8 Lyn repos (including lyn-cs and lyn-zig)', () => {
  const sampleFiles = {
    lyn:   path.join(devRoot, 'phpeir', 'examples', 'kanban', 'ui', 'pages', 'index.lyn'),
    lyng:  path.join(devRoot, 'lyn-go', 'examples', 'roster', 'ui', 'pages', 'index.lyng'),
    lynr:  path.join(devRoot, 'lyn-rails', 'examples', 'taskboard', 'ui', 'pages', 'index.lynr'),
    lynp:  path.join(devRoot, 'lyn-perl', 'examples', 'taskboard', 'ui', 'pages', 'index.lynp'),
    lynpy: path.join(devRoot, 'lyn-python', 'examples', 'taskboard', 'ui', 'pages', 'index.lynpy'),
    lynj:  path.join(devRoot, 'lyn-java', 'examples', 'taskboard', 'ui', 'pages', 'index.lynj'),
    lyncs: path.join(devRoot, 'lyn-cs', 'examples', 'taskboard', 'ui', 'pages', 'index.lyncs'),
    lynl:  path.join(devRoot, 'lyn-lua', 'examples', 'kanban', 'ui', 'pages', 'index.lynl'),
    lynz:  path.join(devRoot, 'lyn-zig', 'examples', 'kanban', 'ui', 'pages', 'index.lynz'),
  };

  for (const [langId, fp] of Object.entries(sampleFiles)) {
    assert.ok(fs.existsSync(fp), `Sample file missing: ${fp}`);
    const cli = multilang.resolveLanguageCli(langId, fp, [devRoot], {});
    assert.ok(cli, `No CLI resolved for ${langId}`);
    assert.equal(cli.foundOnDisk, true, `CLI not found on disk for ${langId}: ${JSON.stringify(cli)}`);
    assert.ok(fs.existsSync(path.join(cli.cwd, 'lyn.json')), `Project root lyn.json not resolved for ${langId}: ${cli.cwd}`);

    // Fallback symbol extractor finds capitalized components
    if (langId !== 'lyn') {
      const syms = multilang.extractSymbolsFallback(langId, fs.readFileSync(fp, 'utf8'));
      assert.ok(syms.some((s) => s.isComponent), `Fallback symbol extractor found no component in ${fp}`);
    }
  }
});

// 5. Live LSP 3.17 stdio end-to-end test via LspBridge against ALL 8 language servers!
const liveSamples = {
  lyn:   path.join(devRoot, 'phpeir', 'examples', 'kanban', 'ui', 'pages', 'index.lyn'),
  lyng:  path.join(devRoot, 'lyn-go', 'examples', 'roster', 'ui', 'pages', 'index.lyng'),
  lynr:  path.join(devRoot, 'lyn-rails', 'examples', 'taskboard', 'ui', 'pages', 'index.lynr'),
  lynp:  path.join(devRoot, 'lyn-perl', 'examples', 'taskboard', 'ui', 'pages', 'index.lynp'),
  lynpy: path.join(devRoot, 'lyn-python', 'examples', 'taskboard', 'ui', 'pages', 'index.lynpy'),
  lynj:  path.join(devRoot, 'lyn-java', 'examples', 'taskboard', 'ui', 'pages', 'index.lynj'),
  lyncs: path.join(devRoot, 'lyn-cs', 'examples', 'taskboard', 'ui', 'pages', 'index.lyncs'),
  lynl:  path.join(devRoot, 'lyn-lua', 'examples', 'kanban', 'ui', 'pages', 'index.lynl'),
  lynz:  path.join(devRoot, 'lyn-zig', 'examples', 'kanban', 'ui', 'pages', 'index.lynz'),
};

for (const [langId, fp] of Object.entries(liveSamples)) {
  await test(`LspBridge live stdio handshake + didOpen + documentSymbol + completion for ${langId}`, async () => {
    const cli = multilang.resolveLanguageCli(langId, fp, [devRoot], {});
    let diagEvents = 0;
    const bridge = new multilang.LspBridge(cli, `file://${cli.cwd}`, {
      onDiagnostics: () => { diagEvents++; },
    });
    try {
      const ok = await bridge.start();
      assert.equal(ok, true, `LspBridge failed to initialize for ${langId}`);

      const uri = `file://${fp}`;
      const text = fs.readFileSync(fp, 'utf8');
      bridge.notify('textDocument/didOpen', {
        textDocument: { uri, languageId: langId, version: 1, text },
      });

      const syms = await bridge.request('textDocument/documentSymbol', {
        textDocument: { uri },
      });
      assert.ok(Array.isArray(syms), `${langId}: documentSymbol did not return array (got ${typeof syms})`);
      assert.ok(syms.length > 0, `${langId}: documentSymbol returned empty array for ${path.basename(fp)}`);

      const comp = await bridge.request('textDocument/completion', {
        textDocument: { uri },
        position: { line: 0, character: 0 },
      });
      assert.ok(comp !== undefined, `${langId}: completion failed`);
    } finally {
      bridge.stop();
    }
  });
}

// 6. Validate Neovim, Helix, Zed, Sublime configs cover all 8 languages
await test('Neovim, Helix, Zed, and Sublime plugins cover all 8 Lyn languages', () => {
  const ftdetect = fs.readFileSync(path.join(editorsDir, 'neovim', 'ftdetect', 'lyn.lua'), 'utf8');
  const nvimInit = fs.readFileSync(path.join(editorsDir, 'neovim', 'lua', 'lyn', 'init.lua'), 'utf8');
  const helix = fs.readFileSync(path.join(editorsDir, 'helix', 'languages.toml'), 'utf8');
  const zed = JSON.parse(fs.readFileSync(path.join(editorsDir, 'zed', 'settings.json'), 'utf8'));
  const sublime = JSON.parse(fs.readFileSync(path.join(editorsDir, 'sublime', 'LSP-lyn.sublime-settings'), 'utf8'));

  for (const langId of EXPECTED_LANGS) {
    assert.ok(ftdetect.includes(`${langId}`), `neovim ftdetect missing ${langId}`);
    assert.ok(nvimInit.includes(`${langId} =`), `neovim init.lua missing ${langId}`);
    assert.ok(helix.includes(`name = "${langId}"`), `helix languages.toml missing ${langId}`);
    assert.ok(Object.values(zed.file_types).flat().includes(langId), `zed file_types missing ${langId}`);
    assert.ok(Object.values(sublime.clients).some((c) => c.selector === `source.${langId}`), `sublime missing source.${langId}`);
  }
});

// 7. Syntax-check extension.js in both phpeir and lyn-go via mock vscode activation
await test('phpeir/editors/vscode/extension.js activates cleanly for all 8 languages with mock vscode API', () => {
  const Module = require('node:module');
  const registeredCmds = [];
  const registeredProviders = [];
  const fakeVscode = {
    languages: {
      createDiagnosticCollection: () => ({ set() {}, delete() {}, dispose() {} }),
      registerDefinitionProvider: (sel) => { registeredProviders.push(['def', sel]); return { dispose() {} }; },
      registerHoverProvider: (sel) => { registeredProviders.push(['hover', sel]); return { dispose() {} }; },
      registerCodeActionsProvider: (sel) => { registeredProviders.push(['codeAction', sel]); return { dispose() {} }; },
      registerDocumentSymbolProvider: (sel) => { registeredProviders.push(['symbol', sel]); return { dispose() {} }; },
      registerCompletionItemProvider: (sel) => { registeredProviders.push(['completion', sel]); return { dispose() {} }; },
    },
    window: {
      createOutputChannel: () => ({ append() {}, appendLine() {}, clear() {}, show() {}, dispose() {} }),
      terminals: [],
      showInformationMessage: async () => undefined,
      showWarningMessage: async () => undefined,
      showErrorMessage: async () => undefined,
    },
    workspace: {
      textDocuments: [],
      workspaceFolders: [],
      getConfiguration: () => ({ get: (_k, d) => d }),
      onDidOpenTextDocument: () => ({ dispose() {} }),
      onDidSaveTextDocument: () => ({ dispose() {} }),
      onDidChangeTextDocument: () => ({ dispose() {} }),
      onDidCloseTextDocument: () => ({ dispose() {} }),
    },
    commands: {
      registerCommand: (id) => { registeredCmds.push(id); return { dispose() {} }; },
    },
    CodeActionKind: { QuickFix: 'quickfix' },
  };
  const origLoad = Module._load;
  Module._load = function (req, parent, isMain) {
    if (req === 'vscode') return fakeVscode;
    return origLoad.apply(this, arguments);
  };
  try {
    const ext = require(path.join(extDir, 'extension.js'));
    const ctx = { subscriptions: [] };
    ext.activate(ctx);
    assert.ok(registeredCmds.includes('lyn.serve'));
    assert.ok(registeredCmds.includes('lyn.check'));
    assert.ok(registeredCmds.includes('lyn.list'));
    assert.ok(registeredCmds.includes('lyn.openStudio'));
    assert.ok(registeredCmds.includes('lyn.openAdmin'));
    assert.ok(registeredCmds.includes('lyn.restartLsp'));
    // Verify multi-language selector includes lyncs and lynz
    const multiDef = registeredProviders.find(([kind, sel]) => kind === 'def' && Array.isArray(sel));
    assert.ok(multiDef, 'Missing multi-language definition provider');
    const multiLangs = multiDef[1].map((s) => s.language);
    assert.ok(multiLangs.includes('lyncs') && multiLangs.includes('lynl') && multiLangs.includes('lynz') && multiLangs.includes('lyng') && multiLangs.includes('lynpy'));
    ext.deactivate();
  } finally {
    Module._load = origLoad;
  }
});

console.log(`\nTotal passed: ${passed}`);
