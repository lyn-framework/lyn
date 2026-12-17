# Lyn for VS Code (Multi-Language JSX)

Unified language support for the entire **LynJSx ecosystem** across all **9 languages**:

| Language | Extension | CLI / LSP | Directives / Attributes |
| --- | --- | --- | --- |
| **Lyn PHP** | `.lyn` | `lyn` (`lyn lsp` / `tool.php`) | `#[Route]`, `#[Admin]`, `#[Permission]`, `#[Auth]`, `#[Service]`, `#[RateLimit]` |
| **Lyn Go** | `.lyng` | `lyn lsp` | `//lyn:route`, `//lyn:admin`, `//lyn:permission`, `//lyn:service`, `//lyn:auth` |
| **Lyn Rails** | `.lynr` | `lynr lsp` | `route`, `admin`, `permission`, `auth`, `service`, `rate_limit` |
| **Lyn Perl** | `.lynp` | `lynp lsp` | `route(...)`, `admin(...)`, `permission(...)`, `auth(...)`, `service(...)` |
| **Lyn Python** | `.lynpy` | `lynpy lsp` | `@route`, `@admin`, `@permission`, `@auth`, `@service`, `@rate_limit` |
| **Lyn Java** | `.lynj` | `lynj lsp` | `@Route`, `@Admin`, `@Permission`, `@Auth`, `@Service`, `@RateLimit` |
| **Lyn C#** | `.lyncs` | `lyncs lsp` | `[Route]`, `[Admin]`, `[Permission]`, `[Auth]`, `[Service]`, `[RateLimit]` |
| **Lyn Lua** | `.lynl` | `lynlua lsp` | `-- @route`, `-- @admin`, `-- @permission`, `-- @auth`, `-- @service`, `-- @param` |
| **Lyn Zig** | `.lynz` | `lynz lsp` | `//lyn:route`, `//lyn:admin`, `//lyn:permission`, `//lyn:service`, `//lyn:auth` |

## Features

- **Native Host + JSX Syntax Highlighting** for all 8 languages, including distinct highlighting for capitalized component declarations, `<Component />` tags, reactive primitives (`state`, `context`, `live`, `call`, `isAllowed`/`is_allowed`), directives/attributes, `on*` event attributes, and `permission="..."` RBAC attributes.
- **16 Custom Light/Dark SVG File Icons** (one pair per extension).
- **Zero-Dependency Built-in LSP 3.17 Client** automatically connecting to `lyn lsp`, `lynr lsp`, `lynp lsp`, `lynpy lsp`, `lynj lsp`, `lyncs lsp`, and `lynz lsp` for live unsaved-buffer diagnostics, hover cards, completions, go-to-definition, and document outline symbols.
- **Auto-Closing JSX Tags** across all 8 languages (`lyn.autoCloseTags`).
- **Idiomatic Snippets** for all 8 languages (components, stateful islands, `state`, `context`, `live`, `call`, `route`, `admin`, `permission`, `service`).
- **Multi-Language Commands**:
  - `Lyn: Compile & Preview Host Code + JS`
  - `Lyn: Start Dev Server` (auto-detects active language CLI & `lyn.json`)
  - `Lyn: Check Project` / `Lyn: List Pages, Endpoints & RPCs`
  - `Lyn: Open Lyn Studio (/_lyn/studio)` / `Lyn: Open Admin Console (/_lyn/admin)`
  - `Lyn: Restart Language Servers (LSP)`
  - PHP extras: `Lyn: Debug in Chrome`, `Lyn: Install lyn-hmr`, `Lyn: Show Hot Reloading Status`, Laravel `artisan lyn:serve` integration.

## Installation

Download `lyn-vscode-<version>.vsix` from a [lyn-php release](https://github.com/lynjsx/lyn-php/releases) and install it:

```bash
code --install-extension lyn-vscode-0.8.2.vsix     # VS Code; Cursor: cursor --install-extension ...
```

Or, from a checkout, link the folder into your editor's extensions:

```bash
ln -s /path/to/lyn-php/editors/vscode ~/.vscode/extensions/lyn-vscode
```

Override any CLI binary path in settings (`lyn.go.binPath`, `lyn.rails.binPath`, `lyn.perl.binPath`, `lyn.python.binPath`, `lyn.java.binPath`, `lyn.cs.binPath`, `lyn.zig.binPath`, or `lyn.phpPath`) if it is not in your project directory or on `PATH`.
