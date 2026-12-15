# Changelog

## 0.6.0
- Added `DocumentSymbolProvider` outline & breadcrumb navigation (`Cmd+Shift+O` / `Ctrl+Shift+O`) for components, server functions, and endpoints.
- Added autocomplete suggestions for `Page::title()`, `Page::meta()`, `Page::path()`, `onMount`, and `call()`.
- Added snippets for `pcall` (reactive `call()`), `pupload` (multipart upload with live `$progress`), `plive`, `ptitle`, `pshallow`, and `pzindex`, and removed legacy `async`/`await` snippets.
- Compatible with the new built-in stdio Language Server (`lyn lsp`) for cross-editor support.

## 0.5.2
- Added highlighting for named local handler functions (`async function name(): void {}`) and bare event handler references (`onClick={increment}`).
- Added `pfhandler` and `pafhandler` snippets for named local handler functions inside components.

## 0.5.1
- Added syntax highlighting for local event handler variables inside components (`$handleClick = () => { ... };`, `async ($e) => ...`, `fn() => ...`, `function () { ... }`).
- Added `phandler` and `pahandler` snippets for local event handlers.

## 0.5.0
- Added full PHP 8 attribute highlighting (`#[Route]`, `#[Auth]`, `#[Middleware]`, `#[RateLimit]`, `#[Service]`) including named parameters.
- Added Heredoc & Nowdoc string highlighting (`<<<'PHP' ... PHP;`, `<<<HTML ... HTML;`).
- Added highlighting for new Lyn helpers (`context`, `validate`, `env`, `config`, `csrf_token`, `csrf_field`, `route`, `url`, `redirect`) and static class calls (`Db::`, `Auth::`, `User::`).
- Added snippets for `pctx`, `proute`, `pauth`, and `pservice`.

## 0.4.0
- Project-wide diagnostics, go to definition, hover, Chrome debugging breakpoints, and pushed HMR support.
