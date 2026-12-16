'use strict';

const vscode = require('vscode');
const cp = require('child_process');
const fs = require('fs');
const path = require('path');
const {
  LANGUAGES,
  ALL_LANGUAGE_IDS,
  NON_PHP_LANGUAGE_IDS,
  VOID_TAGS,
  JSX_EVENTS,
  SHARED_HOVERS,
  isLynLanguage,
  findProjectRootPath,
  resolveLanguageCli,
  extractSymbolsFallback,
  LspBridge,
} = require('./multilang');

/** @type {vscode.DiagnosticCollection} */
let diagnostics;
/** @type {vscode.OutputChannel} */
let output;
/** @type {Map<string, LspBridge>} */
const lspClients = new Map();
/** @type {Map<string, Set<string>>} lowercase names of functions event handlers call, per document */
const serverFunctionsByDoc = new Map();
const pendingTimers = new Map();

function readLynConfig() {
  const cfg = vscode.workspace.getConfiguration('lyn');
  const out = { phpPath: cfg.get('phpPath', 'php') };
  for (const spec of Object.values(LANGUAGES)) {
    out[`${spec.settingKey}.binPath`] = cfg.get(`${spec.settingKey}.binPath`, '');
  }
  return out;
}

function getWorkspacePaths() {
  return (vscode.workspace.workspaceFolders || []).map((f) => f.uri.fsPath);
}

function resolveMultiCli(langId, docUri) {
  const fsPath = docUri && docUri.scheme === 'file' ? docUri.fsPath : '';
  return resolveLanguageCli(langId, fsPath, getWorkspacePaths(), readLynConfig());
}

function applyLspDiagnostics(params) {
  if (!params || !params.uri) return;
  const uri = vscode.Uri.parse(params.uri);
  const items = (params.diagnostics || []).map((d) => {
    const r = d.range || { start: { line: 0, character: 0 }, end: { line: 0, character: 1 } };
    const range = new vscode.Range(
      new vscode.Position(Math.max(0, r.start.line || 0), Math.max(0, r.start.character || 0)),
      new vscode.Position(Math.max(0, r.end.line || 0), Math.max(0, r.end.character || 1))
    );
    const sev = d.severity === 2
      ? vscode.DiagnosticSeverity.Warning
      : d.severity === 3
        ? vscode.DiagnosticSeverity.Information
        : vscode.DiagnosticSeverity.Error;
    const diag = new vscode.Diagnostic(range, d.message || '', sev);
    diag.source = d.source || 'lyn-lsp';
    if (d.code !== undefined) diag.code = d.code;
    return diag;
  });
  diagnostics.set(uri, items);
}

async function ensureLspClient(langId, docUri) {
  if (!isLynLanguage(langId)) return null;
  const cfg = vscode.workspace.getConfiguration('lyn');
  if (!cfg.get('lsp.enable', true)) return null;
  if (langId === 'lyn' && !cfg.get('php.useLsp', false)) return null;

  const cli = resolveMultiCli(langId, docUri);
  if (!cli) return null;
  const rootDir = cli.cwd || getWorkspacePaths()[0] || process.cwd();
  const key = `${langId}::${rootDir}`;
  let client = lspClients.get(key);
  if (!client) {
    client = new LspBridge(cli, rootDir ? vscode.Uri.file(rootDir).toString() : null, {
      onDiagnostics: applyLspDiagnostics,
      onLog: (msg) => { if (output) output.append(msg); },
    });
    lspClients.set(key, client);
  }
  const ok = await client.start();
  return ok ? client : null;
}

function stopAllLspClients() {
  for (const client of lspClients.values()) {
    client.stop();
  }
  lspClients.clear();
}

function runMultiCli(langId, args, docUri, cwdOverride) {
  return new Promise((resolve) => {
    const cli = resolveMultiCli(langId, docUri);
    if (!cli) {
      resolve({ code: 1, stdout: '', stderr: `Unsupported Lyn language: ${langId}` });
      return;
    }
    const child = cp.spawn(cli.cmd, [...cli.prefixArgs, ...args], { cwd: cwdOverride || cli.cwd });
    let stdout = '';
    let stderr = '';
    child.stdout.on('data', (d) => { stdout += d.toString(); });
    child.stderr.on('data', (d) => { stderr += d.toString(); });
    child.on('error', (err) => resolve({ code: 1, stdout, stderr: `Failed to execute ${cli.cmd}: ${err.message}` }));
    child.on('close', (code) => resolve({ code: code || 0, stdout, stderr }));
  });
}

function handleAutoCloseTag(event) {
  if (!vscode.workspace.getConfiguration('lyn').get('autoCloseTags', true)) return;
  const doc = event.document;
  if (!isLynLanguage(doc.languageId)) return;
  if (event.contentChanges.length !== 1) return;
  const change = event.contentChanges[0];
  if (change.text !== '>') return;

  const editor = vscode.window.activeTextEditor;
  if (!editor || editor.document !== doc) return;

  const pos = change.range.start.translate(0, 1);
  const lineText = doc.lineAt(pos.line).text.slice(0, pos.character);
  if (/\/$|=>$|-$/.test(lineText.slice(0, -1))) return;
  const m = /(?<![a-zA-Z0-9_)\]])<([A-Za-z][A-Za-z0-9_.-]*)(?:\s[^<>]*)?>$/.exec(lineText);
  if (!m) return;
  const tag = m[1];
  if (VOID_TAGS.has(tag.toLowerCase())) return;
  const rest = doc.lineAt(pos.line).text.slice(pos.character);
  if (rest.startsWith(`</${tag}>`)) return;
  editor.insertSnippet(new vscode.SnippetString(`$0</${tag}>`), pos);
}

function mapLspCompletionKind(k) {
  switch (k) {
    case 2: return vscode.CompletionItemKind.Method;
    case 3: return vscode.CompletionItemKind.Function;
    case 5: return vscode.CompletionItemKind.Field;
    case 6: return vscode.CompletionItemKind.Variable;
    case 7: return vscode.CompletionItemKind.Class;
    case 10: return vscode.CompletionItemKind.Property;
    case 14: return vscode.CompletionItemKind.Keyword;
    case 15: return vscode.CompletionItemKind.Snippet;
    default: return vscode.CompletionItemKind.Text;
  }
}

function mapLspSymbolKind(k) {
  switch (k) {
    case 5: return vscode.SymbolKind.Class;
    case 6: return vscode.SymbolKind.Method;
    case 12: return vscode.SymbolKind.Function;
    default: return vscode.SymbolKind.Variable;
  }
}

/**
 * Locates the Lyn framework: a directory containing src/Autoloader.php, either the framework's own
 * checkout or a Composer install (vendor/lyn/lyn) in an app above the document.
 * @param {vscode.Uri | undefined} docUri
 * @returns {string | null}
 */
function findLynRoot(docUri) {
  const candidates = [];
  if (docUri && docUri.scheme === 'file') {
    let dir = path.dirname(docUri.fsPath);
    for (let i = 0; i < 12; i++) {
      candidates.push(dir, path.join(dir, 'vendor', 'lyn', 'lyn'));
      const parent = path.dirname(dir);
      if (parent === dir) break;
      dir = parent;
    }
  }
  for (const folder of vscode.workspace.workspaceFolders || []) {
    candidates.push(folder.uri.fsPath, path.join(folder.uri.fsPath, 'vendor', 'lyn', 'lyn'));
  }
  // Fallback: two levels above editors/vscode
  candidates.push(path.resolve(__dirname, '..', '..'));

  for (const dir of candidates) {
    if (fs.existsSync(path.join(dir, 'src', 'Autoloader.php'))) {
      return dir;
    }
  }
  return null;
}

function getPhpBin() {
  return vscode.workspace.getConfiguration('lyn').get('phpPath', 'php') || 'php';
}

/**
 * Runs tool.php on a document's current text (which may be unsaved). Files inside a Lyn project
 * (lyn.json, or a Laravel app with resources/lyn) are compiled against the whole project.
 * @param {'check' | 'lookup'} mode
 * @param {vscode.TextDocument} doc
 * @param {string} lynRoot
 * @param {string} [name] for lookup: the name as written in the document
 * @returns {Promise<any>}
 */
function runTool(mode, doc, lynRoot, name) {
  return new Promise((resolve) => {
    const phpBin = getPhpBin();
    const args = [
      path.join(__dirname, 'tool.php'),
      path.join(lynRoot, 'src', 'Autoloader.php'),
      mode,
      doc.uri.scheme === 'file' ? doc.uri.fsPath : '',
    ];
    if (name !== undefined) args.push(name);
    if (mode === 'check' && !vscode.workspace.getConfiguration('lyn').get('diagnostics.undefinedVariables', true)) {
      args.push('no-undefined');
    }

    const child = cp.spawn(phpBin, args, { cwd: lynRoot });
    let stdout = '';
    let stderr = '';
    child.stdout.on('data', (d) => { stdout += d.toString(); });
    child.stderr.on('data', (d) => { stderr += d.toString(); });
    child.on('error', (err) => {
      resolve({ ok: false, error: `Failed to execute PHP (${phpBin}): ${err.message}` });
    });
    child.on('close', () => {
      try {
        resolve(JSON.parse(stdout.trim() || '{}'));
      } catch {
        resolve({ ok: false, error: stderr.trim() || stdout.trim() || 'Unknown Lyn compiler error' });
      }
    });
    child.stdin.on('error', () => {});
    child.stdin.write(doc.getText());
    child.stdin.end();
  });
}

/**
 * The compiler reports byte offsets; VS Code positions count UTF-16 code units.
 * @param {string} text
 * @param {number} byteOffset
 */
function charOffset(text, byteOffset) {
  return Buffer.from(text, 'utf8').subarray(0, byteOffset).toString('utf8').length;
}

/** @param {string} name a name as the compiler gives it, maybe namespaced */
function shortName(name) {
  return String(name).slice(String(name).lastIndexOf('\\') + 1);
}

/**
 * The component tag or function call name under the cursor, as written (namespaces included).
 * @param {vscode.TextDocument} doc
 * @param {vscode.Position} position
 * @returns {{name: string, range: vscode.Range, tag: boolean} | null}
 */
function nameAt(doc, position) {
  const range = doc.getWordRangeAtPosition(position, /\\?[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)*/);
  if (!range) return null;
  const name = doc.getText(range);
  const line = doc.lineAt(range.start.line).text;
  const before = line.slice(0, range.start.character);
  const after = line.slice(range.end.character);
  if (/<\/?$/.test(before) && /^[A-Z]/.test(shortName(name))) {
    return { name, range, tag: true };
  }
  if (/^\s*\(/.test(after) && !/(?:\$|->|::|\bfunction\s+|\bnew\s+)$/.test(before)) {
    return { name, range, tag: false };
  }
  return null;
}

/** @param {any[]} params */
function signature(fqn, kind, params) {
  const list = (params || []).map((p) => {
    let s = '';
    if (p.type) s += p.type + ' ';
    if (p.byRef) s += '&';
    if (p.variadic) s += '...';
    s += '$' + p.name;
    if (p.optional && !p.variadic) s += ' = …';
    return s;
  }).join(', ');
  return `function ${shortName(fqn)}(${list})`;
}

/**
 * @param {vscode.TextDocument} doc
 */
async function validateDocument(doc) {
  if (doc.languageId !== 'lyn') return;
  const enabled = vscode.workspace.getConfiguration('lyn').get('diagnostics.enable', true);
  if (!enabled) {
    diagnostics.delete(doc.uri);
    return;
  }

  const root = findLynRoot(doc.uri);
  if (!root) return;

  const text = doc.getText();
  const version = doc.version;
  const res = await runTool('check', doc, root);
  if (doc.version !== version) return; // edited meanwhile; a newer check is scheduled
  if (Array.isArray(res.serverFunctions)) {
    serverFunctionsByDoc.set(doc.uri.toString(), new Set(res.serverFunctions.map((n) => shortName(n).toLowerCase())));
  }

  const items = [];
  for (const w of res.warnings || []) {
    const start = doc.positionAt(charOffset(text, w.offset));
    const end = doc.positionAt(charOffset(text, w.offset + w.length));
    const d = new vscode.Diagnostic(new vscode.Range(start, end), w.message, vscode.DiagnosticSeverity.Warning);
    d.source = 'lyn';
    d.code = 'undefined-variable';
    if (w.suggestion) d.lynSuggestion = w.suggestion;
    items.push(d);
  }

  if (res.ok) {
    diagnostics.set(doc.uri, items);
    return;
  }

  if (res.error) {
    let range = new vscode.Range(0, 0, 0, 1);
    if (typeof res.offset === 'number') {
      const pos = doc.positionAt(Math.min(charOffset(text, res.offset), text.length));
      range = doc.getWordRangeAtPosition(pos, /\$?[A-Za-z_][A-Za-z0-9_]*|<\/?[A-Za-z][\w.-]*/)
        || new vscode.Range(pos, pos.translate(0, 1));
    }
    items.push(new vscode.Diagnostic(range, res.error, vscode.DiagnosticSeverity.Error));
  } else if (res.lintError) {
    const lineIdx = typeof res.lintLine === 'number'
      ? Math.max(0, Math.min(doc.lineCount - 1, res.lintLine - 1))
      : 0;
    const lineText = doc.lineAt(lineIdx).text;
    const range = new vscode.Range(lineIdx, 0, lineIdx, Math.max(1, lineText.length));
    items.push(new vscode.Diagnostic(range, `PHP syntax: ${res.lintError}`, vscode.DiagnosticSeverity.Error));
  }

  diagnostics.set(doc.uri, items);
}

/**
 * @param {vscode.TextDocument} doc
 */
function scheduleValidation(doc) {
  if (doc.languageId !== 'lyn') return;
  const key = doc.uri.toString();
  if (pendingTimers.has(key)) {
    clearTimeout(pendingTimers.get(key));
  }
  pendingTimers.set(key, setTimeout(() => {
    pendingTimers.delete(key);
    validateDocument(doc);
  }, 350));
}

/**
 * Parses component signatures in the document for hover & completions.
 * @param {string} text
 */
function parseComponentsInText(text, allFunctions = false) {
  const map = new Map();
  const fnRegex = allFunctions
    ? /\bfunction\s+([A-Za-z_][a-zA-Z0-9_]*)\s*\(([^)]*)\)/g
    : /\bfunction\s+([A-Z][a-zA-Z0-9_]*)\s*\(([^)]*)\)/g;
  let m;
  while ((m = fnRegex.exec(text)) !== null) {
    const line = text.slice(0, m.index).split('\n').length;
    map.set(allFunctions ? m[1].toLowerCase() : m[1], { name: m[1], params: m[2].trim(), line });
  }
  return map;
}

/**
 * The app a file belongs to, found the way the compiler finds projects: a lyn.json above it, or else a
 * Laravel app (an `artisan` file above it, with resources/lyn).
 * @param {string} start a file or directory
 * @returns {{kind: 'config' | 'laravel', base: string} | null}
 */
function findAppFrom(start) {
  let dir = fs.existsSync(start) && fs.statSync(start).isDirectory() ? start : path.dirname(start);
  for (let d = dir; ; d = path.dirname(d)) {
    if (fs.existsSync(path.join(d, 'lyn.json'))) return { kind: 'config', base: d };
    if (path.dirname(d) === d) break;
  }
  for (let d = dir; ; d = path.dirname(d)) {
    if (fs.existsSync(path.join(d, 'artisan')) && fs.existsSync(path.join(d, 'resources', 'lyn'))) {
      return { kind: 'laravel', base: d };
    }
    if (path.dirname(d) === d) break;
  }
  return null;
}

/**
 * The app of the given document, or of the first workspace folder that holds one.
 * @param {vscode.Uri | undefined} docUri
 */
function findApp(docUri) {
  if (docUri && docUri.scheme === 'file') {
    const app = findAppFrom(docUri.fsPath);
    if (app) return app;
  }
  for (const folder of vscode.workspace.workspaceFolders || []) {
    const app = findAppFrom(folder.uri.fsPath);
    if (app) return app;
  }
  return null;
}

/** Environment for Lyn processes: lyn.hmr.binary becomes LYN_HMR_BIN, which Lyn looks at first. */
function lynEnv(extra = {}) {
  const env = { ...process.env, ...extra };
  const binary = (vscode.workspace.getConfiguration('lyn').get('hmr.binary', '') || '').trim();
  if (binary !== '') env.LYN_HMR_BIN = binary;
  return env;
}

/**
 * Runs the Lyn CLI (bin/lyn in the framework) and collects its output.
 * @param {string} lynRoot
 * @param {string[]} args
 * @param {{cwd?: string, timeout?: number}} [opts]
 * @returns {Promise<{code: number, stdout: string, stderr: string, error?: Error}>}
 */
function runLyn(lynRoot, args, opts = {}) {
  return new Promise((resolve) => {
    cp.execFile(getPhpBin(), [path.join(lynRoot, 'bin', 'lyn'), ...args], {
      cwd: opts.cwd || lynRoot,
      env: lynEnv(),
      timeout: opts.timeout || 30000,
      maxBuffer: 4 * 1024 * 1024,
    }, (err, stdout, stderr) => {
      const code = err ? (typeof err.code === 'number' ? err.code : 1) : 0;
      resolve({ code, stdout: String(stdout), stderr: String(stderr), error: err && typeof err.code !== 'number' ? err : undefined });
    });
  });
}

/** The CLI's message, without its "[lyn] Error:" prefix. */
function cliMessage(res) {
  if (res.error) return `Failed to execute PHP (${getPhpBin()}): ${res.error.message}`;
  const text = (res.stderr.trim() || res.stdout.trim() || `exited with code ${res.code}`);
  return text.replace(/^\[lyn\]\s*(?:Error:\s*)?/m, '');
}

/**
 * Whether pages will get changes pushed: `lyn hmr` finds a lyn-hmr binary that runs on this machine.
 * @param {string} lynRoot
 * @returns {Promise<{ok: boolean, path?: string, version?: string, message: string}>}
 */
async function hmrStatus(lynRoot) {
  const res = await runLyn(lynRoot, ['hmr']);
  const lines = res.stdout.trim().split(/\r?\n/).filter(Boolean);
  if (res.code === 0 && lines.length >= 2) {
    return { ok: true, path: lines[0], version: lines[1], message: `${lines[1]} (${lines[0]})` };
  }
  return { ok: false, message: res.code === 0 ? cliMessage(res) : (lines[0] || cliMessage(res)) };
}

/** The address to open for a server listening on host. */
function browseUrl(host, port) {
  const h = host === '0.0.0.0' || host === '::' || host === '' ? 'localhost' : host;
  return `http://${h.includes(':') ? `[${h}]` : h}:${port}`;
}

/** @type {{cwd: string, args: string[], env: Record<string, string>, url: string, mode: string, push: boolean} | null} */
let lastServe = null;

const SERVER_TERMINAL = 'Lyn Server';

/** Starts (or restarts) the dev server in its own terminal, running PHP directly so paths need no quoting. */
function startServer(launch) {
  const existing = vscode.window.terminals.find((t) => t.name === SERVER_TERMINAL);
  if (existing) existing.dispose();
  const term = vscode.window.createTerminal({
    name: SERVER_TERMINAL,
    cwd: launch.cwd,
    shellPath: getPhpBin(),
    shellArgs: launch.args,
    env: launch.env,
    iconPath: new vscode.ThemeIcon('play'),
  });
  term.show(true);
  lastServe = launch;
}

/**
 * How to run the dev server for the active document: a Laravel app runs `artisan lyn:serve` (or `artisan serve`),
 * anything else `lyn serve`. Null, with a message shown, when there is nothing to serve.
 * @returns {{root: string, launch: {cwd: string, args: string[], env: Record<string, string>, url: string, mode: string}, label: string} | null}
 */
function prepareServe() {
  const editor = vscode.window.activeTextEditor;
  const doc = editor?.document;
  const lynDoc = doc && doc.languageId === 'lyn' && doc.uri.scheme === 'file' ? doc : undefined;
  const root = findLynRoot(doc?.uri);
  if (!root) {
    vscode.window.showErrorMessage('Could not find Lyn CLI (bin/lyn).');
    return null;
  }

  const cfg = vscode.workspace.getConfiguration('lyn');
  const host = String(cfg.get('serve.host', '127.0.0.1') || '127.0.0.1');
  const port = Number(cfg.get('serve.port', 8080)) || 8080;
  const mode = cfg.get('hmr.mode', 'push');
  const upstream = String(cfg.get('laravel.upstream', '') || '').trim();
  const app = findApp(lynDoc?.uri || doc?.uri);

  /** @type {string[]} */
  let args;
  let cwd;
  const env = {};
  const binary = String(cfg.get('hmr.binary', '') || '').trim();
  if (binary !== '') env.LYN_HMR_BIN = binary;

  if (app && app.kind === 'laravel') {
    cwd = app.base;
    if (mode === 'push') {
      args = ['artisan', 'lyn:serve', `--host=${host}`, `--port=${port}`];
      if (upstream !== '') args.push(`--upstream=${upstream}`);
    } else {
      args = ['artisan', 'serve', `--host=${host}`, `--port=${port}`];
      if (mode === 'off') env.LYN_HMR = 'false';
    }
  } else {
    let target = lynDoc ? lynDoc.uri.fsPath : app ? app.base : path.join(root, 'examples', 'app.lyn');
    if (!fs.existsSync(target)) {
      vscode.window.showInformationMessage('Open a .lyn file, or a folder with a lyn.json, to start the dev server.');
      return null;
    }
    cwd = app ? app.base : lynDoc ? path.dirname(target) : root;
    args = [path.join(root, 'bin', 'lyn'), 'serve', target, `--host=${host}`, `--port=${port}`];
    if (mode === 'poll') args.push('--poll');
    if (mode === 'off') args.push('--no-hot');
  }

  const label = app && app.kind === 'laravel' && upstream !== '' && mode === 'push' ? ` in front of ${upstream}` : '';
  return { root, launch: { cwd, args, env, url: browseUrl(host, port), mode }, label };
}

/**
 * Waits for a server to answer at url (the dev server starting): true when it does, false after timeoutMs.
 * @param {string} url
 * @param {number} timeoutMs
 * @returns {Promise<boolean>}
 */
function waitForServer(url, timeoutMs) {
  const http = require('http');
  const deadline = Date.now() + timeoutMs;
  return new Promise((resolve) => {
    const attempt = () => {
      const req = http.get(url, (res) => {
        res.resume();
        resolve(true);
      });
      req.setTimeout(5000, () => req.destroy());
      req.on('error', () => (Date.now() > deadline ? resolve(false) : setTimeout(attempt, 250)));
    };
    attempt();
  });
}

/** Whether the Lyn Server terminal is still running this launch. */
function serving(launch) {
  const term = vscode.window.terminals.find((t) => t.name === SERVER_TERMINAL);
  return !!(term && term.exitStatus === undefined && lastServe && lastServe.cwd === launch.cwd
    && JSON.stringify(lastServe.args) === JSON.stringify(launch.args));
}

/**
 * @param {vscode.ExtensionContext} context
 */
function activate(context) {
  diagnostics = vscode.languages.createDiagnosticCollection('lyn');
  output = vscode.window.createOutputChannel('Lyn');
  context.subscriptions.push(diagnostics, output);

  async function syncMultiLangDoc(doc, kind) {
    if (!NON_PHP_LANGUAGE_IDS.includes(doc.languageId)) return;
    if (!vscode.workspace.getConfiguration('lyn').get('diagnostics.enable', true)) {
      diagnostics.delete(doc.uri);
      return;
    }
    const client = await ensureLspClient(doc.languageId, doc.uri);
    if (!client) return;
    const uriStr = doc.uri.toString();
    if (kind === 'open' || !client.openDocs.has(uriStr)) {
      client.openDocs.add(uriStr);
      client.notify('textDocument/didOpen', {
        textDocument: { uri: uriStr, languageId: doc.languageId, version: doc.version, text: doc.getText() },
      });
    } else if (kind === 'save') {
      client.notify('textDocument/didSave', {
        textDocument: { uri: uriStr },
        text: doc.getText(),
      });
    } else if (kind === 'change') {
      client.notify('textDocument/didChange', {
        textDocument: { uri: uriStr, version: doc.version },
        contentChanges: [{ text: doc.getText() }],
      });
    }
  }

  // Validate open & changed .lyn* documents (all 8 languages)
  for (const doc of vscode.workspace.textDocuments) {
    if (doc.languageId === 'lyn') validateDocument(doc);
    else if (NON_PHP_LANGUAGE_IDS.includes(doc.languageId)) syncMultiLangDoc(doc, 'open');
  }
  context.subscriptions.push(
    vscode.workspace.onDidOpenTextDocument((doc) => {
      if (doc.languageId === 'lyn') validateDocument(doc);
      else if (NON_PHP_LANGUAGE_IDS.includes(doc.languageId)) syncMultiLangDoc(doc, 'open');
    }),
    // Saving one file of a project can fix or break the others that use it.
    vscode.workspace.onDidSaveTextDocument((saved) => {
      if (saved.languageId === 'lyn') {
        for (const doc of vscode.workspace.textDocuments) {
          if (doc.languageId === 'lyn') validateDocument(doc);
        }
      } else if (NON_PHP_LANGUAGE_IDS.includes(saved.languageId)) {
        syncMultiLangDoc(saved, 'save');
      }
    }),
    vscode.workspace.onDidChangeTextDocument((e) => {
      handleAutoCloseTag(e);
      if (e.document.languageId === 'lyn') {
        scheduleValidation(e.document);
      } else if (NON_PHP_LANGUAGE_IDS.includes(e.document.languageId)) {
        const key = e.document.uri.toString();
        if (pendingTimers.has(key)) clearTimeout(pendingTimers.get(key));
        pendingTimers.set(key, setTimeout(() => {
          pendingTimers.delete(key);
          syncMultiLangDoc(e.document, 'change');
        }, 250));
      }
    }),
    vscode.workspace.onDidCloseTextDocument((doc) => {
      diagnostics.delete(doc.uri);
      if (NON_PHP_LANGUAGE_IDS.includes(doc.languageId)) {
        const cli = resolveMultiCli(doc.languageId, doc.uri);
        const key = cli ? `${doc.languageId}::${cli.cwd}` : '';
        const client = lspClients.get(key);
        if (client) {
          client.openDocs.delete(doc.uri.toString());
          client.notify('textDocument/didClose', { textDocument: { uri: doc.uri.toString() } });
        }
      }
    })
  );

  // Command: Compile & Preview Host Code + JS (supports all 8 Lyn languages)
  context.subscriptions.push(
    vscode.commands.registerCommand('lyn.compilePreview', async () => {
      const editor = vscode.window.activeTextEditor;
      if (!editor || !isLynLanguage(editor.document.languageId)) {
        vscode.window.showInformationMessage('Open a Lyn (.lyn, .lyng, .lynr, .lynp, .lynpy, .lynj, .lyncs, .lynz) file to compile and preview.');
        return;
      }
      const langId = editor.document.languageId;
      if (langId !== 'lyn') {
        if (editor.document.isDirty) await editor.document.save();
        const spec = LANGUAGES[langId];
        const res = await runMultiCli(langId, ['compile', editor.document.uri.fsPath], editor.document.uri);
        const content = res.code === 0
          ? (res.stdout || '// (compiled with no output)')
          : `// ${spec.name} compile failed:\n${res.stderr || res.stdout}`;
        const previewDoc = await vscode.workspace.openTextDocument({ content, language: spec.previewLang });
        await vscode.window.showTextDocument(previewDoc, vscode.ViewColumn.Beside, true);
        return;
      }

      const root = findLynRoot(editor.document.uri);
      if (!root) {
        vscode.window.showErrorMessage('Could not find Lyn framework (src/Autoloader.php).');
        return;
      }

      const res = await runTool('check', editor.document, root);
      if (res.error) {
        vscode.window.showErrorMessage(`Lyn compile failed: ${res.error}`);
        return;
      }

      const content = [
        `// Lyn Compiled Output — Components: ${(res.components || []).join(', ') || '(none)'}`,
        '',
        '// ==================== COMPILED JAVASCRIPT ====================',
        res.jsCode && res.jsCode.trim() !== '' ? res.jsCode : '// (static components — zero JS emitted)',
        '',
        '// ==================== COMPILED PHP (SSR) ====================',
        res.phpCode || ''
      ].join('\n');

      const previewDoc = await vscode.workspace.openTextDocument({
        content,
        language: 'php'
      });
      await vscode.window.showTextDocument(previewDoc, vscode.ViewColumn.Beside, true);
    })
  );

  // Command: Build (all Lyn languages that support build)
  context.subscriptions.push(
    vscode.commands.registerCommand('lyn.build', async () => {
      const editor = vscode.window.activeTextEditor;
      if (!editor || !isLynLanguage(editor.document.languageId)) {
        vscode.window.showInformationMessage('Open a Lyn file to build.');
        return;
      }
      if (editor.document.isDirty) {
        await editor.document.save();
      }
      const langId = editor.document.languageId;
      if (langId !== 'lyn') {
        const spec = LANGUAGES[langId];
        const projRoot = findProjectRootPath(editor.document.uri.fsPath) || path.dirname(editor.document.uri.fsPath);
        const cli = resolveMultiCli(langId, editor.document.uri);
        const term = vscode.window.createTerminal({ name: `${spec.name} Build`, cwd: projRoot });
        term.show(true);
        const subcmd = (langId === 'lyng' || langId === 'lynz') ? ['build', '.'] : ['cache', '.'];
        const cmdStr = [cli.cmd, ...cli.prefixArgs, ...subcmd].map((s) => (/\s/.test(s) ? `"${s}"` : s)).join(' ');
        term.sendText(cmdStr);
        return;
      }
      const root = findLynRoot(editor.document.uri);
      if (!root) {
        vscode.window.showErrorMessage('Could not find Lyn CLI (bin/lyn).');
        return;
      }

      // Into the app's own folder (the lyn.json or Laravel app), never into the framework's (vendor/lyn/lyn).
      const file = editor.document.uri.fsPath;
      const app = findApp(editor.document.uri);
      const folder = vscode.workspace.getWorkspaceFolder(editor.document.uri);
      const base = app ? app.base : folder ? folder.uri.fsPath : path.dirname(file);
      const outDir = path.join(base, 'dist');

      const res = await vscode.window.withProgress(
        { location: vscode.ProgressLocation.Window, title: 'Lyn: building' },
        () => runLyn(root, ['build', file, `--out=${outDir}`], { cwd: base, timeout: 120000 })
      );
      if (res.code !== 0) {
        vscode.window.showErrorMessage(`Lyn build failed: ${cliMessage(res)}`);
        return;
      }
      const choice = await vscode.window.showInformationMessage(`Lyn built HTML + JS into ${vscode.workspace.asRelativePath(outDir)}`, 'Reveal');
      if (choice === 'Reveal') {
        vscode.commands.executeCommand('revealFileInOS', vscode.Uri.file(path.join(outDir, 'index.html')));
      }
    })
  );

  // Command: Start Dev Server (supports all 8 Lyn languages)
  context.subscriptions.push(
    vscode.commands.registerCommand('lyn.serve', async () => {
      const editor = vscode.window.activeTextEditor;
      const langId = editor?.document?.languageId;
      if (langId && NON_PHP_LANGUAGE_IDS.includes(langId)) {
        const spec = LANGUAGES[langId];
        const cfg = vscode.workspace.getConfiguration('lyn');
        const host = String(cfg.get('serve.host', '127.0.0.1') || '127.0.0.1');
        const port = Number(cfg.get('serve.port', spec.defaultPort)) || spec.defaultPort;
        const projRoot = findProjectRootPath(editor.document.uri.fsPath)
          || path.dirname(editor.document.uri.fsPath);
        const cli = resolveMultiCli(langId, editor.document.uri);
        const existing = vscode.window.terminals.find((t) => t.name === SERVER_TERMINAL);
        if (existing) existing.dispose();
        const term = vscode.window.createTerminal({ name: SERVER_TERMINAL, cwd: projRoot });
        term.show(true);
        const cmdStr = [cli.cmd, ...cli.prefixArgs, 'serve', '.', `--host=${host}`, `--port=${port}`]
          .map((s) => (/\s/.test(s) ? `"${s}"` : s))
          .join(' ');
        term.sendText(cmdStr);
        const url = browseUrl(host, port);
        const choice = await vscode.window.showInformationMessage(`${spec.name} dev server starting on ${url}.`, 'Open in Browser', 'Open Studio', 'Open Admin');
        if (choice === 'Open in Browser') vscode.env.openExternal(vscode.Uri.parse(url));
        if (choice === 'Open Studio') vscode.env.openExternal(vscode.Uri.parse(`${url}/_lyn/studio`));
        if (choice === 'Open Admin') vscode.env.openExternal(vscode.Uri.parse(`${url}/_lyn/admin`));
        return;
      }
      const prepared = prepareServe();
      if (!prepared) return;
      const { root, launch, label } = prepared;
      const { url, mode } = launch;
      const status = mode === 'push' ? await hmrStatus(root) : null;
      startServer({ ...launch, push: !!(status && status.ok) });

      if (status && !status.ok) {
        const choice = await vscode.window.showWarningMessage(
          `Lyn dev server on ${url}${label}. Pages poll for changes: install lyn-hmr to push them the moment you save.`,
          'Open in Browser', 'Install lyn-hmr'
        );
        if (choice === 'Open in Browser') vscode.env.openExternal(vscode.Uri.parse(url));
        if (choice === 'Install lyn-hmr') vscode.commands.executeCommand('lyn.hmrInstall');
        return;
      }
      const reload = mode === 'push' ? 'changes pushed' : mode === 'poll' ? 'pages poll for changes' : 'hot reloading off';
      const choice = await vscode.window.showInformationMessage(`Lyn dev server on ${url}${label} (${reload}).`, 'Open in Browser');
      if (choice === 'Open in Browser') vscode.env.openExternal(vscode.Uri.parse(url));
    })
  );

  // Multi-language utility commands: Check, List, Open Studio, Open Admin, Restart LSP
  async function runCheckOrList(subcmd) {
    const editor = vscode.window.activeTextEditor;
    const doc = editor?.document;
    const langId = doc && isLynLanguage(doc.languageId) ? doc.languageId : 'lyn';
    const spec = LANGUAGES[langId];
    const projRoot = (doc && doc.uri.scheme === 'file' && findProjectRootPath(doc.uri.fsPath))
      || (vscode.workspace.workspaceFolders?.[0]?.uri.fsPath)
      || (doc && doc.uri.scheme === 'file' ? path.dirname(doc.uri.fsPath) : process.cwd());
    output.clear();
    output.show(true);
    output.appendLine(`$ ${spec.cliName} ${subcmd} ${projRoot}\n`);
    const res = await runMultiCli(langId, [subcmd, projRoot], doc?.uri, projRoot);
    if (res.stdout) output.appendLine(res.stdout);
    if (res.stderr) output.appendLine(res.stderr);
  }

  context.subscriptions.push(
    vscode.commands.registerCommand('lyn.check', () => runCheckOrList('check')),
    vscode.commands.registerCommand('lyn.list', () => runCheckOrList('list')),
    vscode.commands.registerCommand('lyn.openStudio', () => {
      const cfg = vscode.workspace.getConfiguration('lyn');
      const url = browseUrl(String(cfg.get('serve.host', '127.0.0.1') || '127.0.0.1'), Number(cfg.get('serve.port', 8080)) || 8080);
      vscode.env.openExternal(vscode.Uri.parse(`${url}/_lyn/studio`));
    }),
    vscode.commands.registerCommand('lyn.openAdmin', () => {
      const cfg = vscode.workspace.getConfiguration('lyn');
      const url = browseUrl(String(cfg.get('serve.host', '127.0.0.1') || '127.0.0.1'), Number(cfg.get('serve.port', 8080)) || 8080);
      vscode.env.openExternal(vscode.Uri.parse(`${url}/_lyn/admin`));
    }),
    vscode.commands.registerCommand('lyn.restartLsp', async () => {
      stopAllLspClients();
      for (const doc of vscode.workspace.textDocuments) {
        if (NON_PHP_LANGUAGE_IDS.includes(doc.languageId)) {
          await syncMultiLangDoc(doc, 'open');
        }
      }
      vscode.window.showInformationMessage('Lyn LSP language servers restarted.');
    })
  );

  // Command: Debug in Chrome. Starts the dev server (unless it is already running), then opens the page in a
  // browser VS Code debugs: breakpoints in .lyn files stop in handlers and in markup that updates in the
  // browser, since the dev server sends source maps pointing at the files on disk.
  context.subscriptions.push(
    vscode.commands.registerCommand('lyn.debug', async () => {
      const prepared = prepareServe();
      if (!prepared) return;
      const { root, launch } = prepared;
      if (!serving(launch)) {
        const status = launch.mode === 'push' ? await hmrStatus(root) : null;
        startServer({ ...launch, push: !!(status && status.ok) });
      }
      if (!(await waitForServer(launch.url, 20000))) {
        vscode.window.showErrorMessage(`The dev server didn't answer on ${launch.url}: see the ${SERVER_TERMINAL} terminal.`);
        return;
      }
      const browser = vscode.workspace.getConfiguration('lyn').get('debug.browser', 'chrome') === 'msedge' ? 'msedge' : 'chrome';
      const folder = vscode.workspace.getWorkspaceFolder(vscode.Uri.file(launch.cwd)) || (vscode.workspace.workspaceFolders || [])[0];
      const started = await vscode.debug.startDebugging(folder, {
        type: browser,
        request: 'launch',
        name: `Lyn: ${launch.url}`,
        url: launch.url,
        webRoot: launch.cwd,
      });
      if (!started) {
        vscode.window.showErrorMessage(`Could not start debugging ${launch.url} in ${browser === 'msedge' ? 'Edge' : 'Chrome'}.`);
      }
    })
  );

  // Command: Install the lyn-hmr binary (this machine's build, from the GitHub release, checked against its SHA-256)
  context.subscriptions.push(
    vscode.commands.registerCommand('lyn.hmrInstall', async () => {
      const root = findLynRoot(vscode.window.activeTextEditor?.document?.uri);
      if (!root) {
        vscode.window.showErrorMessage('Could not find Lyn CLI (bin/lyn).');
        return;
      }
      const res = await vscode.window.withProgress(
        { location: vscode.ProgressLocation.Notification, title: 'Lyn: downloading lyn-hmr…' },
        () => runLyn(root, ['hmr', 'install'], { timeout: 300000 })
      );
      if (res.code !== 0) {
        vscode.window.showErrorMessage(`Installing lyn-hmr failed: ${cliMessage(res)}`);
        return;
      }
      const installed = res.stdout.split(/\r?\n/).find((l) => l.startsWith('Installed ')) || 'Installed lyn-hmr.';
      const status = await hmrStatus(root);
      const note = status.ok ? '' : ` It isn't the one Lyn uses, though: ${status.message}`;
      const running = lastServe && lastServe.mode === 'push' && !lastServe.push && vscode.window.terminals.some((t) => t.name === SERVER_TERMINAL);
      const choice = await vscode.window.showInformationMessage(
        `${installed}${note}`,
        ...(running && status.ok ? ['Restart Server'] : [])
      );
      if (choice === 'Restart Server' && lastServe) {
        startServer({ ...lastServe, push: true });
      }
    })
  );

  // Command: Which hot reloading open pages get
  context.subscriptions.push(
    vscode.commands.registerCommand('lyn.hmrStatus', async () => {
      const root = findLynRoot(vscode.window.activeTextEditor?.document?.uri);
      if (!root) {
        vscode.window.showErrorMessage('Could not find Lyn CLI (bin/lyn).');
        return;
      }
      const status = await hmrStatus(root);
      if (status.ok) {
        vscode.window.showInformationMessage(`Hot reloading: push. ${status.message}`);
        return;
      }
      const choice = await vscode.window.showWarningMessage(`Hot reloading: polling. ${status.message}`, 'Install lyn-hmr');
      if (choice === 'Install lyn-hmr') vscode.commands.executeCommand('lyn.hmrInstall');
    })
  );

  /**
   * Resolves the component or function under the cursor the way the compiler does: this file's
   * namespace and `use function` imports, then the rest of the project.
   * @returns {Promise<{found: any, at: {name: string, range: vscode.Range, tag: boolean}} | null>}
   */
  async function lookupAt(doc, position) {
    const at = nameAt(doc, position);
    if (!at) return null;
    const root = findLynRoot(doc.uri);
    if (!root) return null;
    const res = await runTool('lookup', doc, root, at.name);
    if (res && res.symbol) return { found: res.symbol, at };
    // Not in a project: declarations in this file only.
    const local = parseComponentsInText(doc.getText(), true).get(shortName(at.name).toLowerCase());
    if (!local) return null;
    return {
      found: { fqn: local.name, kind: /^[A-Z]/.test(local.name) ? 'component' : 'function', path: doc.uri.fsPath, line: local.line, rawParams: local.params },
      at,
    };
  }

  // Go to definition: <Component> tags and function calls, across the project's files.
  context.subscriptions.push(
    vscode.languages.registerDefinitionProvider('lyn', {
      async provideDefinition(doc, position) {
        const hit = await lookupAt(doc, position);
        if (!hit) return null;
        const { found } = hit;
        const uri = found.path === doc.uri.fsPath ? doc.uri : vscode.Uri.file(found.path);
        return new vscode.Location(uri, new vscode.Position(Math.max(0, found.line - 1), 0));
      }
    })
  );

  // Hover: state(), components and functions (with the file they come from), server functions.
  context.subscriptions.push(
    vscode.languages.registerHoverProvider('lyn', {
      async provideHover(doc, position) {
        const range = doc.getWordRangeAtPosition(position, /[A-Za-z_][A-Za-z0-9_]*/);
        if (!range) return null;
        const word = doc.getText(range);

        if (word === 'state' || word === 'useState') {
          const md = new vscode.MarkdownString();
          md.appendCodeblock('state(mixed $initial = null): mixed', 'php');
          md.appendMarkdown('\nDeclares reactive component state in **Lyn**. Renders its initial value during PHP SSR and compiles reactive DOM bindings + JS Proxy updates in the browser.');
          return new vscode.Hover(md, range);
        }

        const md = new vscode.MarkdownString();
        const hit = await lookupAt(doc, position);
        if (hit) {
          const { found } = hit;
          md.appendMarkdown(found.kind === 'component' ? '**Lyn component**' : '**Function**');
          if (found.fqn.includes('\\')) md.appendMarkdown(' `' + found.fqn + '`');
          md.appendCodeblock(found.rawParams !== undefined
            ? `function ${shortName(found.fqn)}(${found.rawParams})`
            : signature(found.fqn, found.kind, found.params), 'php');
          if (found.path !== doc.uri.fsPath) {
            const rel = vscode.workspace.asRelativePath(found.path);
            md.appendMarkdown(`\nDeclared in \`${rel}:${found.line}\``);
          }
        }

        const serverFns = serverFunctionsByDoc.get(doc.uri.toString());
        if (serverFns && serverFns.has(word.toLowerCase()) && (!hit || hit.found.kind === 'function')) {
          md.appendMarkdown('\n\n**Runs on the server.** An event handler here calls `' + word + '()`, so the browser sends the arguments to '
            + '`POST /_lyn/rpc` and the handler awaits the result.\n\n'
            + 'Anyone can call it with any arguments. Check who is asking (authorization, validation) '
            + 'before reading or changing private data.');
        }
        return md.value === '' ? null : new vscode.Hover(md, hit ? hit.at.range : range);
      }
    })
  );

  // Quick fix: an undefined variable that looks like a typo of one the function sets
  context.subscriptions.push(
    vscode.languages.registerCodeActionsProvider('lyn', {
      provideCodeActions(doc, range, ctx) {
        const actions = [];
        for (const d of ctx.diagnostics) {
          if (d.code !== 'undefined-variable' || !d.lynSuggestion) continue;
          const action = new vscode.CodeAction(`Change to ${d.lynSuggestion}`, vscode.CodeActionKind.QuickFix);
          action.edit = new vscode.WorkspaceEdit();
          action.edit.replace(doc.uri, d.range, d.lynSuggestion);
          action.diagnostics = [d];
          action.isPreferred = true;
          actions.push(action);
        }
        return actions;
      }
    }, { providedCodeActionKinds: [vscode.CodeActionKind.QuickFix] })
  );

  // Document outline symbols (components, server functions, #[Route] endpoints)
  context.subscriptions.push(
    vscode.languages.registerDocumentSymbolProvider('lyn', {
      provideDocumentSymbols(doc) {
        const text = doc.getText();
        const symbols = [];
        const re = /(?:#\[Route\(([^)]+)\)\]\s*)?\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(([^)]*)\)/g;
        let m;
        while ((m = re.exec(text)) !== null) {
          const name = m[2];
          const isComp = /^[A-Z]/.test(name);
          const start = doc.positionAt(m.index);
          const nameStart = doc.positionAt(m.index + m[0].indexOf(name));
          const nameEnd = nameStart.translate(0, name.length);
          const detail = m[1] ? `Route(${m[1].trim()})` : `(${m[3].trim()})`;
          symbols.push(new vscode.DocumentSymbol(
            name,
            detail,
            isComp ? vscode.SymbolKind.Class : vscode.SymbolKind.Function,
            new vscode.Range(start, nameEnd),
            new vscode.Range(nameStart, nameEnd),
          ));
        }
        return symbols;
      }
    })
  );

  // Completion provider for JSX components, Page::*, Lyn reactive helpers, & event handlers
  context.subscriptions.push(
    vscode.languages.registerCompletionItemProvider(
      'lyn',
      {
        provideCompletionItems(doc, position) {
          const linePrefix = doc.lineAt(position).text.slice(0, position.character);
          const items = [];

          // Suggest Page:: static reactive methods
          if (/\bPage::[A-Za-z_]*$/.test(linePrefix)) {
            for (const [name, snip, detail] of [
              ['title', "title('${1:Title}')", 'Set SSR + reactive browser document.title'],
              ['head', "head('<meta name=\"${1:description}\" content=\"${2}\">')", 'Set SSR + reactive <head> tags'],
              ['path', 'path()', 'Reactive current URL pathname'],
              ['redirect', "redirect('${1:/login}')", 'SSR or reactive browser redirect'],
            ]) {
              const item = new vscode.CompletionItem(name, vscode.CompletionItemKind.Method);
              item.detail = detail;
              item.insertText = new vscode.SnippetString(snip);
              items.push(item);
            }
            return items;
          }

          // Suggest capitalized components after '<'
          if (/<[A-Za-z0-9_]*$/.test(linePrefix)) {
            const comps = parseComponentsInText(doc.getText());
            for (const comp of comps.values()) {
              const item = new vscode.CompletionItem(comp.name, vscode.CompletionItemKind.Class);
              item.detail = `Lyn Component (${comp.params})`;
              item.insertText = new vscode.SnippetString(`${comp.name}$0 />`);
              items.push(item);
            }
          }

          // Suggest reactive event props & RBAC permission attribute inside tags
          if (/\s+on[A-Za-z]*$/.test(linePrefix)) {
            for (const ev of JSX_EVENTS) {
              const item = new vscode.CompletionItem(ev, vscode.CompletionItemKind.Event);
              item.insertText = new vscode.SnippetString(`${ev}={(e) => $0}`);
              items.push(item);
            }
          }
          if (/\s+perm[A-Za-z]*$/.test(linePrefix)) {
            const item = new vscode.CompletionItem('permission', vscode.CompletionItemKind.Property);
            item.detail = 'Granular RBAC permission key';
            item.insertText = new vscode.SnippetString('permission="${1:resource.action}"');
            items.push(item);
          }

          return items;
        }
      },
      '<',
      'o',
      'p',
      ':'
    )
  );

  // ---------------------------------------------------------------------------
  // Multi-Language Providers (Go, Rails, Perl, Python, Java, C#, Zig) via LSP 3.17 + fallbacks

  const multiSelector = NON_PHP_LANGUAGE_IDS.map((language) => ({ language }));

  context.subscriptions.push(
    vscode.languages.registerDefinitionProvider(multiSelector, {
      async provideDefinition(doc, pos) {
        const client = await ensureLspClient(doc.languageId, doc.uri);
        if (!client) return null;
        const res = await client.request('textDocument/definition', {
          textDocument: { uri: doc.uri.toString() },
          position: { line: pos.line, character: pos.character },
        });
        const locs = Array.isArray(res) ? res : (res ? [res] : []);
        if (locs.length > 0 && locs[0].uri) {
          const r = locs[0].range || { start: { line: 0, character: 0 } };
          return new vscode.Location(
            vscode.Uri.parse(locs[0].uri),
            new vscode.Position(Math.max(0, r.start.line || 0), Math.max(0, r.start.character || 0))
          );
        }
        return null;
      },
    })
  );

  context.subscriptions.push(
    vscode.languages.registerHoverProvider(multiSelector, {
      async provideHover(doc, pos) {
        const client = await ensureLspClient(doc.languageId, doc.uri);
        if (client) {
          const res = await client.request('textDocument/hover', {
            textDocument: { uri: doc.uri.toString() },
            position: { line: pos.line, character: pos.character },
          });
          if (res && res.contents) {
            const val = typeof res.contents === 'string'
              ? res.contents
              : Array.isArray(res.contents)
                ? res.contents.map((c) => (typeof c === 'string' ? c : c.value || '')).join('\n\n')
                : (res.contents.value || '');
            if (val.trim()) return new vscode.Hover(new vscode.MarkdownString(val));
          }
        }
        const range = doc.getWordRangeAtPosition(pos, /[A-Za-z_][A-Za-z0-9_]*/);
        if (!range) return null;
        const word = doc.getText(range);
        if (SHARED_HOVERS[word]) {
          const spec = LANGUAGES[doc.languageId];
          const md = new vscode.MarkdownString();
          md.appendMarkdown(`**${spec.name}** — \`${word}\`\n\n${SHARED_HOVERS[word]}`);
          return new vscode.Hover(md, range);
        }
        return null;
      },
    })
  );

  context.subscriptions.push(
    vscode.languages.registerDocumentSymbolProvider(multiSelector, {
      async provideDocumentSymbols(doc) {
        const client = await ensureLspClient(doc.languageId, doc.uri);
        if (client) {
          const res = await client.request('textDocument/documentSymbol', {
            textDocument: { uri: doc.uri.toString() },
          });
          if (Array.isArray(res) && res.length > 0) {
            return res.map((s) => {
              const r = s.range || s.location?.range || { start: { line: 0, character: 0 }, end: { line: 0, character: 1 } };
              const sr = s.selectionRange || r;
              const range = new vscode.Range(
                new vscode.Position(Math.max(0, r.start.line || 0), Math.max(0, r.start.character || 0)),
                new vscode.Position(Math.max(0, r.end.line || 0), Math.max(0, r.end.character || 0))
              );
              const selRange = new vscode.Range(
                new vscode.Position(Math.max(0, sr.start.line || 0), Math.max(0, sr.start.character || 0)),
                new vscode.Position(Math.max(0, sr.end.line || 0), Math.max(0, sr.end.character || 0))
              );
              return new vscode.DocumentSymbol(s.name || '', s.detail || '', mapLspSymbolKind(s.kind), range, selRange);
            });
          }
        }
        return extractSymbolsFallback(doc.languageId, doc.getText()).map((sym) => {
          const line = Math.max(0, Math.min(doc.lineCount - 1, sym.line));
          const range = new vscode.Range(line, 0, line, Math.max(1, doc.lineAt(line).text.length));
          return new vscode.DocumentSymbol(
            sym.name,
            sym.params ? `(${sym.params})` : '',
            sym.isComponent ? vscode.SymbolKind.Class : vscode.SymbolKind.Function,
            range,
            range
          );
        });
      },
    })
  );

  context.subscriptions.push(
    vscode.languages.registerCompletionItemProvider(
      multiSelector,
      {
        async provideCompletionItems(doc, pos) {
          const items = [];
          const seen = new Set();
          const pushUnique = (item) => {
            const key = `${item.label}:${item.kind}`;
            if (!seen.has(key)) {
              seen.add(key);
              items.push(item);
            }
          };

          const client = await ensureLspClient(doc.languageId, doc.uri);
          if (client) {
            const res = await client.request('textDocument/completion', {
              textDocument: { uri: doc.uri.toString() },
              position: { line: pos.line, character: pos.character },
            });
            const list = Array.isArray(res) ? res : (res && Array.isArray(res.items) ? res.items : []);
            for (const c of list) {
              const ci = new vscode.CompletionItem(c.label || '', mapLspCompletionKind(c.kind));
              if (c.detail) ci.detail = c.detail;
              if (c.documentation) {
                ci.documentation = typeof c.documentation === 'string'
                  ? c.documentation
                  : new vscode.MarkdownString(c.documentation.value || '');
              }
              if (c.insertText) {
                ci.insertText = c.insertTextFormat === 2
                  ? new vscode.SnippetString(c.insertText)
                  : c.insertText;
              }
              pushUnique(ci);
            }
          }

          const spec = LANGUAGES[doc.languageId];
          const linePrefix = doc.lineAt(pos.line).text.slice(0, pos.character);

          // Language directives (//lyn:, @, [)
          if (spec.directivePrefix === '//lyn:' && /\/\/lyn:[a-z]*$/.test(linePrefix)) {
            for (const d of spec.directives) {
              const ci = new vscode.CompletionItem(d.label, vscode.CompletionItemKind.Keyword);
              ci.detail = d.detail;
              ci.insertText = new vscode.SnippetString(d.insert);
              pushUnique(ci);
            }
          } else if (spec.directivePrefix === '@' && /@[A-Za-z_]*$/.test(linePrefix)) {
            for (const d of spec.directives) {
              const ci = new vscode.CompletionItem(d.label, vscode.CompletionItemKind.Keyword);
              ci.detail = d.detail;
              ci.insertText = new vscode.SnippetString(d.insert);
              pushUnique(ci);
            }
          } else if (spec.directivePrefix === '[' && /^\s*\[[A-Za-z_]*$/.test(linePrefix)) {
            for (const d of spec.directives) {
              const ci = new vscode.CompletionItem(d.label, vscode.CompletionItemKind.Keyword);
              ci.detail = d.detail;
              ci.insertText = new vscode.SnippetString(d.insert);
              pushUnique(ci);
            }
          }

          // Local capitalized <Component /> completions
          if (/<[A-Za-z0-9_]*$/.test(linePrefix)) {
            for (const sym of extractSymbolsFallback(doc.languageId, doc.getText())) {
              if (!sym.isComponent) continue;
              const ci = new vscode.CompletionItem(sym.name, vscode.CompletionItemKind.Class);
              ci.detail = `${spec.name} Component (${sym.params})`;
              ci.insertText = new vscode.SnippetString(`${sym.name}$0 />`);
              pushUnique(ci);
            }
          }

          // JSX event attributes & RBAC permission attribute
          if (/\s+on[A-Za-z]*$/.test(linePrefix)) {
            for (const ev of JSX_EVENTS) {
              const ci = new vscode.CompletionItem(ev, vscode.CompletionItemKind.Event);
              const closeSuffix = spec.arrowStyle.includes('{')
                ? ' }'
                : (spec.arrowStyle.startsWith('function(') ? ' end' : '');
              ci.insertText = new vscode.SnippetString(`${ev}={${spec.arrowStyle}$0${closeSuffix}}`);
              pushUnique(ci);
            }
          }
          if (/\s+perm[A-Za-z]*$/.test(linePrefix)) {
            const ci = new vscode.CompletionItem('permission', vscode.CompletionItemKind.Property);
            ci.detail = 'Granular RBAC permission key';
            ci.insertText = new vscode.SnippetString('permission="${1:resource.action}"');
            pushUnique(ci);
          }

          return items;
        },
      },
      '.', ':', '<', '@', '[', 'o', 'p'
    )
  );
}

function deactivate() {
  for (const timer of pendingTimers.values()) {
    clearTimeout(timer);
  }
  pendingTimers.clear();
  stopAllLspClients();
}

module.exports = {
  activate,
  deactivate
};
