# Editor support

`editors/vscode` has syntax highlighting, snippets, live diagnostics on unsaved text that underline the exact
spot of a compile error, go to definition for components and functions across files, and hovers with
signatures and where things are declared. Files in a project (a `lyn.json` above them, or a Laravel app's
`resources/lyn`) are checked against the whole project.

Breakpoints can be set in `.lyn` files: `Lyn: Debug in Chrome` starts the dev server and opens the page in a
browser VS Code debugs, and they stop in event handlers and in markup that updates in the browser (see
[debugging in the browser](php-in-the-browser.md#debugging-in-the-browser)).

## Language Server (`lyn lsp`)

Lyn ships a standard **LSP 3.17** Language Server over JSON-RPC 2.0 stdio so **Neovim, Zed, Helix, Cursor, Emacs, and VS Code** get full `.lyn` IDE intelligence without Node.js:

```bash
php vendor/bin/lyn lsp
```

Capabilities provided:
- **Live diagnostics**: compiler errors, JSX errors, and PHP syntax checks on unsaved buffers
- **Context-aware completions**: `<Component />` tags, component prop names, JSX events (`onClick`, `onMount`, ...), `Page::*` reactive methods, Lyn builtins (`state`, `context`, `live`, `call`, `navigate`, `z_index`, `dispatch`, `job_progress`), project server functions, local variables, and ~80 browser-compiled PHP functions
- **Rich Markdown hover cards**: typed signatures and file locations across the project
- **Cross-file go-to-definition**: jump directly from `<Badge />` or `save_shift()` to its declaration in another `.lyn` file
- **Document outline (`documentSymbol`)**: components, server functions, and `#[Route]` endpoints

Example Neovim (`nvim-lspconfig` / `vim.lsp.config`) setup:

```lua
vim.lsp.config('lyn', {
  cmd = { 'php', 'vendor/bin/lyn', 'lsp' },
  filetypes = { 'lyn' },
  root_markers = { 'lyn.json', 'composer.json' },
})
vim.lsp.enable('lyn')
```
