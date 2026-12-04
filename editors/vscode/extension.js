'use strict';

const vscode = require('vscode');
const cp = require('child_process');
const fs = require('fs');
const path = require('path');

/** @type {vscode.DiagnosticCollection} */
let diagnostics;
/** @type {Map<string, Set<string>>} lowercase names of functions event handlers call, per document */
const serverFunctionsByDoc = new Map();
const pendingTimers = new Map();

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

  if (res.ok) {
    diagnostics.set(doc.uri, []);
    return;
  }

  const items = [];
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
 * @param {vscode.ExtensionContext} context
 */
function activate(context) {
  diagnostics = vscode.languages.createDiagnosticCollection('lyn');
  context.subscriptions.push(diagnostics);

  // Validate open & changed .lyn documents
  for (const doc of vscode.workspace.textDocuments) {
    validateDocument(doc);
  }
  context.subscriptions.push(
    vscode.workspace.onDidOpenTextDocument(validateDocument),
    // Saving one file of a project can fix or break the others that use it.
    vscode.workspace.onDidSaveTextDocument((saved) => {
      for (const doc of vscode.workspace.textDocuments) {
        if (doc.languageId === 'lyn') validateDocument(doc);
      }
    }),
    vscode.workspace.onDidChangeTextDocument((e) => scheduleValidation(e.document)),
    vscode.workspace.onDidCloseTextDocument((doc) => diagnostics.delete(doc.uri))
  );

  // Command: Compile & Preview PHP + JS
  context.subscriptions.push(
    vscode.commands.registerCommand('lyn.compilePreview', async () => {
      const editor = vscode.window.activeTextEditor;
      if (!editor || editor.document.languageId !== 'lyn') {
        vscode.window.showInformationMessage('Open a .lyn file to compile and preview.');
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

  // Command: Build Static HTML + JS
  context.subscriptions.push(
    vscode.commands.registerCommand('lyn.build', async () => {
      const editor = vscode.window.activeTextEditor;
      if (!editor || editor.document.languageId !== 'lyn') {
        vscode.window.showInformationMessage('Open a .lyn file to build.');
        return;
      }
      if (editor.document.isDirty) {
        await editor.document.save();
      }
      const root = findLynRoot(editor.document.uri);
      if (!root) {
        vscode.window.showErrorMessage('Could not find Lyn CLI (bin/lyn).');
        return;
      }

      const cli = path.join(root, 'bin', 'lyn');
      const file = editor.document.uri.fsPath;
      const outDir = path.join(root, 'dist');
      const phpBin = getPhpBin();

      cp.execFile(phpBin, [cli, 'build', file, `--out=${outDir}`], { cwd: root }, (err, stdout, stderr) => {
        if (err) {
          vscode.window.showErrorMessage(`Lyn build failed: ${stderr || err.message}`);
          return;
        }
        vscode.window.showInformationMessage(`Lyn built HTML + JS into ${outDir}`);
      });
    })
  );

  // Command: Start Dev Server
  context.subscriptions.push(
    vscode.commands.registerCommand('lyn.serve', async () => {
      const editor = vscode.window.activeTextEditor;
      const root = findLynRoot(editor?.document?.uri);
      if (!root) {
        vscode.window.showErrorMessage('Could not find Lyn CLI (bin/lyn).');
        return;
      }

      const port = vscode.workspace.getConfiguration('lyn').get('serve.port', 8080);
      const entry = editor && editor.document.languageId === 'lyn'
        ? editor.document.uri.fsPath
        : path.join(root, 'examples', 'app.lyn');

      const existing = vscode.window.terminals.find((t) => t.name === 'Lyn Server');
      if (existing) {
        existing.dispose();
      }
      const term = vscode.window.createTerminal({ name: 'Lyn Server', cwd: root });
      term.show(true);
      term.sendText(`${getPhpBin()} bin/lyn serve "${entry}" --port=${port}`);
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

  // Completion provider for JSX components & event handlers
  context.subscriptions.push(
    vscode.languages.registerCompletionItemProvider(
      'lyn',
      {
        provideCompletionItems(doc, position) {
          const linePrefix = doc.lineAt(position).text.slice(0, position.character);
          const items = [];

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

          // Suggest reactive event props inside tags
          if (/\s+on[A-Za-z]*$/.test(linePrefix)) {
            for (const ev of ['onClick', 'onInput', 'onChange', 'onSubmit', 'onKeyDown', 'onFocus', 'onBlur']) {
              const item = new vscode.CompletionItem(ev, vscode.CompletionItemKind.Event);
              item.insertText = new vscode.SnippetString(`${ev}={(e) => $0}`);
              items.push(item);
            }
          }

          return items;
        }
      },
      '<',
      'o'
    )
  );
}

function deactivate() {
  for (const timer of pendingTimers.values()) {
    clearTimeout(timer);
  }
  pendingTimers.clear();
}

module.exports = {
  activate,
  deactivate
};
