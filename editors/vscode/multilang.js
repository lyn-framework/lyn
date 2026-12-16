'use strict';

const cp = require('child_process');
const fs = require('fs');
const path = require('path');

const VOID_TAGS = new Set([
  'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
  'link', 'meta', 'param', 'source', 'track', 'wbr',
]);

const JSX_EVENTS = [
  'onClick', 'onInput', 'onChange', 'onSubmit', 'onKeyDown', 'onKeyUp',
  'onFocus', 'onBlur', 'onMount', 'onDragStart', 'onDragOver', 'onDrop',
];

const SHARED_HOVERS = {
  state: 'Declares reactive component state. Renders its initial value during SSR and compiles fine-grained reactive DOM bindings in the browser.',
  context: 'Declares shared page-wide reactive context synchronized across islands on the same page.',
  live: 'Subscribes reactive component state to realtime server updates over `/_lyn/live` (SSE push with poll fallback).',
  call: 'Declares a reactive fetch/upload/RPC wrapper with loading, status, error, manual run trigger, AbortController race protection, and live 0–100% upload progress.',
  navigate: 'Navigates to another page via SPA swap (`X-Lyn-Navigate: 1`) or updates the URL shallowly without refetching HTML.',
  isAllowed: 'Checks a granular RBAC permission key during SSR and in the browser (`isAllowed("key")`).',
  is_allowed: 'Checks a granular RBAC permission key during SSR and in the browser (`is_allowed("key")`).',
  permission: 'Granular RBAC JSX attribute (`<div permission="key">`): hides/gates this element during SSR and browser hydration when the active user lacks the permission.',
};

/**
 * Registry of all 8 Lyn ecosystem languages supported by the unified extension.
 */
const LANGUAGES = {
  lyn: {
    id: 'lyn',
    name: 'Lyn PHP',
    ext: '.lyn',
    cliName: 'lyn',
    settingKey: 'php',
    siblingRepo: 'phpeir',
    localBins: [['bin', 'lyn']],
    previewLang: 'php',
    defaultPort: 8080,
    arrowStyle: '(e) => ',
    commentPrefix: '//',
    directives: [
      { label: '#[Route]', insert: "#[Route('/api/${1:items}', method: '${2|GET,POST,PUT,DELETE|}')]", detail: 'Custom page or JSON API route' },
      { label: '#[Admin]', insert: "#[Admin(group: '${1:Dashboard}', type: '${2|table,stats,log,detail,chart,form,action,import,toggle|}', title: '${3:Overview}')]", detail: 'Expose endpoint/RPC in /_lyn/admin' },
      { label: '#[Permission]', insert: "#[Permission('${1:items.manage}', label: '${2:Manage Items}', group: '${3:Items}')]", detail: 'Declare granular RBAC Permission Object' },
      { label: '#[Auth]', insert: "#[Auth(role: '${1:admin}')]", detail: 'Require authenticated user / role' },
      { label: '#[Service]', insert: "#[Service('${1:billing}')]", detail: 'Assign RPC to split microservice' },
      { label: '#[RateLimit]', insert: '#[RateLimit(max: ${1:60}, per: ${2:60})]', detail: 'Rate limit endpoint' },
      { label: '#[Middleware]', insert: "#[Middleware('${1:auth}')]", detail: 'Attach named middleware' },
    ],
  },
  lyng: {
    id: 'lyng',
    name: 'Lyn Go',
    ext: '.lyng',
    cliName: 'lyn',
    settingKey: 'go',
    siblingRepo: 'lyn-go',
    localBins: [['bin', 'lyn']],
    previewLang: 'go',
    defaultPort: 8080,
    arrowStyle: '(e) => ',
    commentPrefix: '//',
    directivePrefix: '//lyn:',
    directives: [
      { label: 'route', insert: 'route ${1|GET,POST,PUT,DELETE|} /api/${2:items}', detail: 'Custom page or JSON API route' },
      { label: 'admin', insert: 'admin group=${1:Dashboard} type=${2|table,stats,log,detail,chart,form,action,import,toggle|} title="${3:Overview}" order=${4:10}', detail: 'Expose endpoint/RPC in /_lyn/admin' },
      { label: 'permission', insert: 'permission ${1:items.manage} label="${2:Manage Items}" group="${3:Items}"', detail: 'Declare granular RBAC Permission Object' },
      { label: 'service', insert: 'service ${1:billing}', detail: 'Assign RPC to split microservice' },
      { label: 'auth', insert: 'auth ${1:admin}', detail: 'Require authentication/role' },
      { label: 'ratelimit', insert: 'ratelimit ${1:60} ${2:60s}', detail: 'Fixed-window rate limit' },
      { label: 'middleware', insert: 'middleware ${1:MiddlewareName}', detail: 'Attach named middleware' },
    ],
    fnRegex: /\bfunc\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(([^)]*)\)/g,
  },
  lynr: {
    id: 'lynr',
    name: 'Lyn Rails',
    ext: '.lynr',
    cliName: 'lynr',
    settingKey: 'rails',
    siblingRepo: 'lyn-rails',
    localBins: [['exe', 'lynr'], ['bin', 'lynr']],
    previewLang: 'ruby',
    defaultPort: 8080,
    arrowStyle: '-> (e) { ',
    commentPrefix: '#',
    directives: [
      { label: 'route', insert: 'route "/api/${1:items}", method: "${2|GET,POST,PUT,DELETE|}"', detail: 'Custom page or JSON API route' },
      { label: 'admin', insert: 'admin group: "${1:Dashboard}", type: Lyn::Admin::${2|TABLE,STATS,LOG,DETAIL,CHART,FORM,ACTION,IMPORT,TOGGLE|}, title: "${3:Overview}", order: ${4:10}', detail: 'Expose endpoint/RPC in /_lyn/admin' },
      { label: 'permission', insert: 'permission "${1:items.manage}", label: "${2:Manage Items}", group: "${3:Items}"', detail: 'Declare granular RBAC Permission Object' },
      { label: 'auth', insert: 'auth role: "${1:admin}"', detail: 'Require authentication/role' },
      { label: 'service', insert: 'service "${1:billing}"', detail: 'Assign RPC to split microservice' },
      { label: 'rate_limit', insert: 'rate_limit max: ${1:60}, per: ${2:60}', detail: 'Rate limit endpoint' },
      { label: 'middleware', insert: 'middleware "${1:auth}"', detail: 'Attach named middleware' },
    ],
    fnRegex: /\bdef\s+([A-Za-z_][A-Za-z0-9_]*[?!]?)(?:\s*\(([^)]*)\))?/g,
  },
  lynp: {
    id: 'lynp',
    name: 'Lyn Perl',
    ext: '.lynp',
    cliName: 'lynp',
    settingKey: 'perl',
    siblingRepo: 'lyn-perl',
    localBins: [['bin', 'lynp']],
    previewLang: 'perl',
    defaultPort: 8080,
    arrowStyle: 'sub ($e) { ',
    commentPrefix: '#',
    directives: [
      { label: 'route', insert: "route('/api/${1:items}', method => '${2|GET,POST,PUT,DELETE|}');", detail: 'Custom page or JSON API route' },
      { label: 'admin', insert: "admin(group => '${1:Dashboard}', type => '${2|table,stats,log,detail,chart,form,action,import,toggle|}', title => '${3:Overview}', order => ${4:10});", detail: 'Expose endpoint/RPC in /_lyn/admin' },
      { label: 'permission', insert: "permission('${1:items.manage}', label => '${2:Manage Items}', category => '${3:Items}');", detail: 'Declare granular RBAC Permission Object' },
      { label: 'auth', insert: "auth(role => '${1:admin}');", detail: 'Require authentication/role' },
      { label: 'service', insert: "service('${1:billing}');", detail: 'Assign RPC to split microservice' },
      { label: 'rate_limit', insert: 'rate_limit(max => ${1:60}, per => ${2:60});', detail: 'Rate limit endpoint' },
    ],
    fnRegex: /\bsub\s+([A-Za-z_][A-Za-z0-9_]*)\s*(?:\(([^)]*)\))?/g,
  },
  lynpy: {
    id: 'lynpy',
    name: 'Lyn Python',
    ext: '.lynpy',
    cliName: 'lynpy',
    settingKey: 'python',
    siblingRepo: 'lyn-python',
    localBins: [['bin', 'lynpy']],
    previewLang: 'python',
    defaultPort: 8080,
    arrowStyle: 'lambda e: ',
    commentPrefix: '#',
    directivePrefix: '@',
    directives: [
      { label: 'route', insert: 'route("/api/${1:items}", method="${2|GET,POST,PUT,DELETE|}")', detail: 'Custom page or JSON API route' },
      { label: 'admin', insert: 'admin(group="${1:Dashboard}", type="${2|table,stats,log,detail,chart,form,action,import,toggle|}", title="${3:Overview}", order=${4:10})', detail: 'Expose endpoint/RPC in /_lyn/admin' },
      { label: 'permission', insert: 'permission("${1:items.manage}", label="${2:Manage Items}", group="${3:Items}")', detail: 'Declare granular RBAC Permission Object' },
      { label: 'auth', insert: 'auth(role="${1:admin}")', detail: 'Require authentication/role' },
      { label: 'service', insert: 'service("${1:billing}")', detail: 'Assign RPC to split microservice' },
      { label: 'rate_limit', insert: 'rate_limit(max=${1:60}, per=${2:60})', detail: 'Rate limit endpoint' },
      { label: 'middleware', insert: 'middleware("${1:auth}")', detail: 'Attach named middleware' },
    ],
    fnRegex: /\b(?:async\s+)?def\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(([^)]*)\)/g,
  },
  lynj: {
    id: 'lynj',
    name: 'Lyn Java',
    ext: '.lynj',
    cliName: 'lynj',
    settingKey: 'java',
    siblingRepo: 'lyn-java',
    localBins: [['bin', 'lynj']],
    previewLang: 'java',
    defaultPort: 8084,
    arrowStyle: '(e) -> ',
    commentPrefix: '//',
    directivePrefix: '@',
    directives: [
      { label: 'Route', insert: 'Route(value = "/api/${1:items}", method = "${2|GET,POST,PUT,DELETE|}")', detail: 'Custom page or JSON API route' },
      { label: 'Admin', insert: 'Admin(group = "${1:Dashboard}", type = "${2|table,stats,log,detail,chart,form,action,import,toggle|}", title = "${3:Overview}", order = ${4:10})', detail: 'Expose endpoint/RPC in /_lyn/admin' },
      { label: 'Permission', insert: 'Permission(value = "${1:items.manage}", label = "${2:Manage Items}", group = "${3:Items}")', detail: 'Declare granular RBAC Permission Object' },
      { label: 'Auth', insert: 'Auth(role = "${1:admin}")', detail: 'Require authentication/role' },
      { label: 'Service', insert: 'Service("${1:billing}")', detail: 'Assign RPC to split microservice' },
      { label: 'RateLimit', insert: 'RateLimit(max = ${1:60}, per = ${2:60})', detail: 'Rate limit endpoint' },
      { label: 'Middleware', insert: 'Middleware("${1:auth}")', detail: 'Attach named middleware' },
    ],
    fnRegex: /\b(?:public|private|protected)\s+(?:static\s+)?(?:[A-Za-z0-9_<>, ?\[\]]+)\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(([^)]*)\)/g,
  },
  lyncs: {
    id: 'lyncs',
    name: 'Lyn C#',
    ext: '.lyncs',
    cliName: 'lyncs',
    settingKey: 'cs',
    siblingRepo: 'lyn-cs',
    localBins: [['bin', 'lyncs']],
    previewLang: 'csharp',
    defaultPort: 8085,
    arrowStyle: 'e => ',
    commentPrefix: '//',
    directivePrefix: '[',
    directives: [
      { label: 'Route', insert: 'Route("/api/${1:items}", Method = "${2|GET,POST,PUT,DELETE|}")]', detail: 'Custom page or JSON API route' },
      { label: 'Admin', insert: 'Admin(Group = "${1:Dashboard}", Type = AdminType.${2|Table,Stats,Log,Detail,Chart,Form,Action,Import,Toggle|}, Title = "${3:Overview}", Order = ${4:10})]', detail: 'Expose endpoint/RPC in /_lyn/admin' },
      { label: 'Permission', insert: 'Permission("${1:items.manage}", Label = "${2:Manage Items}", Group = "${3:Items}")]', detail: 'Declare granular RBAC Permission Object' },
      { label: 'Auth', insert: 'Auth(Role = "${1:admin}")]', detail: 'Require authentication/role' },
      { label: 'Service', insert: 'Service("${1:billing}")]', detail: 'Assign RPC to split microservice' },
      { label: 'RateLimit', insert: 'RateLimit(Max = ${1:60}, Per = ${2:60})]', detail: 'Rate limit endpoint' },
      { label: 'Middleware', insert: 'Middleware("${1:auth}")]', detail: 'Attach named middleware' },
    ],
    fnRegex: /\b(?:public|private|protected|internal)\s+(?:static\s+)?(?:async\s+)?(?:[A-Za-z0-9_<>, ?\[\]]+)\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(([^)]*)\)/g,
  },
  lynl: {
    id: 'lynl',
    name: 'Lyn Lua',
    ext: '.lynl',
    cliName: 'lynlua',
    settingKey: 'lua',
    siblingRepo: 'lyn-lua',
    localBins: [['bin', 'lynlua']],
    previewLang: 'lua',
    defaultPort: 8000,
    arrowStyle: 'function(e) ',
    commentPrefix: '--',
    directivePrefix: '@',
    directives: [
      { label: 'route', insert: "route('${1|GET,POST,PUT,DELETE|}', '/api/${2:items}')", detail: 'Custom page or JSON API route' },
      { label: 'admin', insert: 'admin(group="${1:Dashboard}", type="${2|stats,table,chart,log,detail,form,import,action,custom|}", title="${3:Overview}", order=${4:10})', detail: 'Expose endpoint/RPC in /_lyn/admin' },
      { label: 'permission', insert: "permission('${1:items.manage}', label='${2:Manage Items}', group='${3:Items}')", detail: 'Declare granular RBAC Permission Object' },
      { label: 'auth', insert: "auth('${1:admin}')", detail: 'Require authentication/role' },
      { label: 'service', insert: "service('${1:billing}')", detail: 'Assign RPC to split microservice' },
      { label: 'rate_limit', insert: 'rate_limit(${1:60}, ${2:60})', detail: 'Fixed-window rate limit' },
      { label: 'middleware', insert: "middleware('${1:cors}')", detail: 'Attach named middleware' },
      { label: 'param', insert: 'param ${1:name} ${2:string}', detail: 'Typed parameter annotation' },
    ],
    fnRegex: /\b(?:local\s+)?function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(([^)]*)\)/g,
  },
  lynz: {
    id: 'lynz',
    name: 'Lyn Zig',
    ext: '.lynz',
    cliName: 'lynz',
    settingKey: 'zig',
    siblingRepo: 'lyn-zig',
    localBins: [['bin', 'lynz'], ['zig-out', 'bin', 'lynz']],
    previewLang: 'zig',
    defaultPort: 8080,
    arrowStyle: '(e) => ',
    commentPrefix: '//',
    directivePrefix: '//lyn:',
    directives: [
      { label: 'route', insert: 'route ${1|GET,POST,PUT,DELETE|} /api/${2:items}', detail: 'Custom page or JSON API route' },
      { label: 'admin', insert: 'admin group=${1:Dashboard} type=${2|table,stats,log,detail,chart,form,action,import,toggle|} title="${3:Overview}" order=${4:1}', detail: 'Expose endpoint/RPC in /_lyn/admin' },
      { label: 'permission', insert: 'permission ${1:items.manage} label="${2:Manage Items}" group="${3:Items}"', detail: 'Declare granular RBAC Permission Object' },
      { label: 'service', insert: 'service ${1:analytics}', detail: 'Assign RPC to split microservice' },
      { label: 'auth', insert: 'auth ${1:admin}', detail: 'Require authentication/role' },
      { label: 'ratelimit', insert: 'ratelimit ${1:60} ${2:60s}', detail: 'Fixed-window rate limit' },
      { label: 'middleware', insert: 'middleware ${1:auth}', detail: 'Attach named middleware' },
    ],
    fnRegex: /\b(?:pub\s+)?fn\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(([^)]*)\)/g,
  },
};

const ALL_LANGUAGE_IDS = Object.keys(LANGUAGES);
const NON_PHP_LANGUAGE_IDS = ALL_LANGUAGE_IDS.filter((id) => id !== 'lyn');

function isLynLanguage(langId) {
  return Object.prototype.hasOwnProperty.call(LANGUAGES, langId);
}

/**
 * Finds the nearest directory containing `lyn.json` above `fsPath`.
 */
function findProjectRootPath(fsPath) {
  if (!fsPath) return null;
  let dir = fs.existsSync(fsPath) && fs.statSync(fsPath).isDirectory() ? fsPath : path.dirname(fsPath);
  for (let i = 0; i < 15; i++) {
    if (fs.existsSync(path.join(dir, 'lyn.json'))) return dir;
    const parent = path.dirname(dir);
    if (parent === dir) break;
    dir = parent;
  }
  return null;
}

/**
 * Resolves how to invoke the CLI for a given Lyn language.
 * Returns `{ cmd, prefixArgs, cwd, foundOnDisk }`.
 */
function resolveLanguageCli(langId, docFsPath, workspacePaths = [], config = {}) {
  const spec = LANGUAGES[langId];
  if (!spec) return null;

  const projectRoot = findProjectRootPath(docFsPath)
    || (docFsPath ? path.dirname(docFsPath) : null)
    || workspacePaths[0]
    || process.cwd();

  const customBin = (config[`${spec.settingKey}.binPath`] || '').trim();
  if (customBin) {
    return { cmd: customBin, prefixArgs: [], cwd: projectRoot, foundOnDisk: fs.existsSync(customBin) };
  }

  // Build candidate directories: ancestors of doc, workspace folders, and sibling repo checkouts
  const searchDirs = [];
  const seen = new Set();
  const addDir = (d) => {
    if (!d) return;
    const resolved = path.resolve(d);
    if (!seen.has(resolved)) {
      seen.add(resolved);
      searchDirs.push(resolved);
    }
  };

  if (docFsPath) {
    let dir = fs.existsSync(docFsPath) && fs.statSync(docFsPath).isDirectory() ? docFsPath : path.dirname(docFsPath);
    for (let i = 0; i < 12; i++) {
      addDir(dir);
      addDir(path.join(dir, spec.siblingRepo));
      const parent = path.dirname(dir);
      if (parent === dir) break;
      dir = parent;
    }
  }
  for (const wf of workspacePaths) {
    addDir(wf);
    addDir(path.join(path.dirname(wf), spec.siblingRepo));
  }
  // Sibling checkout next to this extension's own phpeir repo
  const extParent = path.resolve(__dirname, '..', '..', '..');
  addDir(path.join(extParent, spec.siblingRepo));

  const isWin = process.platform === 'win32';
  for (const d of searchDirs) {
    for (const relParts of spec.localBins) {
      const candidate = path.join(d, ...relParts);
      const winCandidate = isWin ? `${candidate}.exe` : candidate;
      if (fs.existsSync(winCandidate) && fs.statSync(winCandidate).isFile()) {
        if (langId === 'lyn') {
          const phpBin = (config.phpPath || 'php').trim() || 'php';
          return { cmd: phpBin, prefixArgs: [winCandidate], cwd: projectRoot, foundOnDisk: true };
        }
        return { cmd: winCandidate, prefixArgs: [], cwd: projectRoot, foundOnDisk: true };
      }
    }
    if (langId === 'lyng' && fs.existsSync(path.join(d, 'cmd', 'lyn', 'main.go'))) {
      return { cmd: 'go', prefixArgs: ['run', path.join(d, 'cmd', 'lyn')], cwd: d, foundOnDisk: true };
    }
  }

  return { cmd: spec.cliName, prefixArgs: [], cwd: projectRoot, foundOnDisk: false };
}

/**
 * Extracts local component and function declarations from source text for fallback outline/completions.
 */
function extractSymbolsFallback(langId, text) {
  const spec = LANGUAGES[langId];
  if (!spec || !spec.fnRegex) return [];
  const re = new RegExp(spec.fnRegex.source, 'g');
  const out = [];
  let m;
  while ((m = re.exec(text)) !== null) {
    const name = m[1];
    const params = (m[2] || '').trim();
    const prefix = text.slice(0, m.index);
    const line = prefix.split('\n').length - 1;
    out.push({
      name,
      params,
      line,
      isComponent: /^[A-Z]/.test(name),
    });
  }
  return out;
}

/**
 * Zero-dependency LSP 3.17 JSON-RPC 2.0 client over stdio.
 * Decoupled from `vscode` via callbacks so it can also be tested directly in Node.js.
 */
class LspBridge {
  constructor(cli, rootUri, callbacks = {}) {
    this.cli = cli;
    this.rootUri = rootUri;
    this.onDiagnostics = callbacks.onDiagnostics || (() => {});
    this.onLog = callbacks.onLog || (() => {});
    this.proc = null;
    this.buf = Buffer.alloc(0);
    this.nextId = 1;
    this.pending = new Map();
    this.ready = null;
    this.failed = false;
    this.openDocs = new Set();
  }

  start() {
    if (this.ready) return this.ready;
    if (this.failed) return Promise.resolve(false);

    this.ready = new Promise((resolve) => {
      try {
        this.proc = cp.spawn(this.cli.cmd, [...this.cli.prefixArgs, 'lsp'], {
          cwd: this.cli.cwd,
          stdio: ['pipe', 'pipe', 'pipe'],
        });
      } catch (err) {
        this.failed = true;
        this.onLog(`[LSP] Failed to spawn ${this.cli.cmd} lsp: ${err.message}\n`);
        resolve(false);
        return;
      }

      let settled = false;
      const finish = (ok) => {
        if (!settled) {
          settled = true;
          resolve(ok);
        }
      };

      this.proc.on('error', (err) => {
        this.failed = true;
        this.onLog(`[LSP] Spawn error for ${this.cli.cmd}: ${err.message}\n`);
        this._rejectAll();
        this.proc = null;
        this.ready = null;
        finish(false);
      });

      this.proc.stdout.on('data', (chunk) => this._onData(chunk));
      this.proc.stderr.on('data', (chunk) => this.onLog(chunk.toString()));
      this.proc.on('exit', () => {
        this._rejectAll();
        this.proc = null;
        this.ready = null;
        this.openDocs.clear();
        finish(false);
      });

      const initTimeout = setTimeout(() => {
        this.onLog(`[LSP] Timeout initializing ${this.cli.cmd} lsp\n`);
        finish(false);
      }, 10000);

      this.request('initialize', {
        processId: process.pid,
        rootUri: this.rootUri || null,
        capabilities: {
          textDocument: {
            hover: { contentFormat: ['markdown', 'plaintext'] },
            completion: { completionItem: { snippetSupport: true } },
            documentSymbol: { hierarchicalDocumentSymbolSupport: true },
          },
        },
      }).then((res) => {
        clearTimeout(initTimeout);
        if (res) {
          this.notify('initialized', {});
          finish(true);
        } else {
          finish(false);
        }
      }).catch(() => {
        clearTimeout(initTimeout);
        finish(false);
      });
    });

    return this.ready;
  }

  _rejectAll() {
    for (const { resolve } of this.pending.values()) resolve(null);
    this.pending.clear();
  }

  _send(payload) {
    if (!this.proc || !this.proc.stdin || !this.proc.stdin.writable) return;
    const body = Buffer.from(JSON.stringify(payload), 'utf8');
    const header = Buffer.from(`Content-Length: ${body.length}\r\n\r\n`, 'utf8');
    try {
      this.proc.stdin.write(Buffer.concat([header, body]));
    } catch (_) {
      // Ignore broken pipe during shutdown
    }
  }

  request(method, params, timeoutMs = 8000) {
    return new Promise((resolve) => {
      if (!this.proc) {
        resolve(null);
        return;
      }
      const id = this.nextId++;
      const timer = setTimeout(() => {
        if (this.pending.has(id)) {
          this.pending.delete(id);
          resolve(null);
        }
      }, timeoutMs);
      this.pending.set(id, {
        resolve: (val) => {
          clearTimeout(timer);
          resolve(val);
        },
      });
      this._send({ jsonrpc: '2.0', id, method, params });
    });
  }

  notify(method, params) {
    this._send({ jsonrpc: '2.0', method, params });
  }

  _onData(chunk) {
    this.buf = Buffer.concat([this.buf, chunk]);
    while (true) {
      const idx = this.buf.indexOf('\r\n\r\n');
      if (idx < 0) return;
      const hdr = this.buf.subarray(0, idx).toString('utf8');
      const m = /Content-Length:\s*(\d+)/i.exec(hdr);
      if (!m) {
        this.buf = this.buf.subarray(idx + 4);
        continue;
      }
      const len = parseInt(m[1], 10);
      const total = idx + 4 + len;
      if (this.buf.length < total) return;
      const raw = this.buf.subarray(idx + 4, total).toString('utf8');
      this.buf = this.buf.subarray(total);
      let msg;
      try {
        msg = JSON.parse(raw);
      } catch {
        continue;
      }
      if (msg.id !== undefined && this.pending.has(msg.id)) {
        const { resolve } = this.pending.get(msg.id);
        this.pending.delete(msg.id);
        resolve(msg.error ? null : msg.result);
      } else if (msg.method === 'textDocument/publishDiagnostics' && msg.params) {
        this.onDiagnostics(msg.params);
      }
    }
  }

  stop() {
    if (!this.proc) return;
    try {
      this.notify('shutdown', null);
      this.notify('exit', null);
      this.proc.kill();
    } catch (_) {
      // ignore
    }
    this._rejectAll();
    this.proc = null;
    this.ready = null;
    this.openDocs.clear();
  }
}

module.exports = {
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
};
