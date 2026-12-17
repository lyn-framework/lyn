# Changelog

## 0.8.2
- The extension's repository and issue links point to `github.com/lynjsx/lyn-php`.
- The `.vsix` is attached to lyn-php's GitHub releases, so it can be installed without building it.

## 0.8.1
- Added full **Lyn Lua (`.lynl`)** support: Lua+JSX TextMate grammar (`-- @route`, `-- @admin`, `-- @permission`, `-- @param`), Lua comment/bracket configuration, light & dark SVG file icons, snippets (`luacomp`, `luascomp`, `lualive`, `luacall`, `luaroute`, `luaadmin`, `luaperm`), auto-closing JSX tags, and automatic `lynlua lsp` stdio attachment (total **9 languages** supported).

## 0.8.0
- Expanded into a unified **multi-language LynJSx extension** supporting all **8 Lyn languages**: Lyn PHP (`.lyn`), Lyn Go (`.lyng`), Lyn Rails (`.lynr`), Lyn Perl (`.lynp`), Lyn Python (`.lynpy`), Lyn Java (`.lynj`), Lyn C# (`.lyncs`), and Lyn Zig (`.lynz`).
- Added 7 new TextMate grammars (`lyng`, `lynr`, `lynp`, `lynpy`, `lynj`, `lyncs`, `lynz`) and upgraded `lyn` for `#[Admin]`, `#[Permission]`, `isAllowed()`/`is_allowed()`, `permission="..."`, `live()`, `call()`, and `z_index*()`.
- Added built-in zero-dependency **LSP 3.17 stdio client** connecting automatically to each language's CLI (`lyn`, `lynr`, `lynp`, `lynpy`, `lynj`, `lyncs`, `lynz` `lsp`) with workspace/sibling binary auto-detection and per-language `lyn.<lang>.binPath` settings.
- Added 16 light/dark SVG file icons, per-language comment/bracket configs (`c-style` and `hash-comment`), auto-closing JSX tags, multi-language snippets, and `Lyn: Check Project`, `Lyn: List Pages, Endpoints & RPCs`, `Lyn: Open Lyn Studio`, `Lyn: Open Admin Console`, and `Lyn: Restart Language Servers` commands.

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
