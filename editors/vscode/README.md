# Lyn for VS Code

Language support for `.lyn` files (PHP + JSX components where capitalized functions compile to SSR HTML + reactive JavaScript).

## Features

- **Syntax Highlighting** for PHP + JSX, with distinct highlighting for capitalized component functions (`function Counter`), component tags (`<Counter />`), `state()` hooks, and `on*` event attributes.
- **Live Diagnostics** as you type, on unsaved text: compile errors (unknown component, unknown or missing prop, a function the browser can't run, ...) underlined where they are, plus the compiled PHP's syntax (`php -l`). Variables a function reads but never sets (`{$replsy}` for `$reply`) are warned about, with a quick fix to the similar name (`lyn.diagnostics.undefinedVariables` turns it off).
- **Projects**: a file inside a project (a `lyn.json` above it, or a Laravel app with `resources/lyn`) is checked against the whole project, so components and functions from other files, `namespace` and `use function` resolve the way the compiler resolves them. Saving a file re-checks the other open files. The editor keeps its own cache in the system temp directory and never touches the project's.
- **Go to Definition** (F12 / Cmd+click) on `<Component>` tags and function calls, across files.
- **Commands** (via Command Palette or Editor Title Bar):
  - `Lyn: Compile & Preview PHP + JS`
  - `Lyn: Build Static HTML + JS (dist/)`: into `dist/` in the app's folder (the `lyn.json` or Laravel app).
  - `Lyn: Start Dev Server`: `lyn serve` on the open file or project, or `php artisan lyn:serve` in a Laravel
    app, in a `Lyn Server` terminal, with a button to open the page.
  - `Lyn: Debug in Chrome`: starts the dev server if it isn't running, then opens the page in a Chrome (or
    Edge, `lyn.debug.browser`) that VS Code debugs.
  - `Lyn: Install lyn-hmr (Pushed Hot Reloading)`: `lyn hmr install`, this machine's build of the binary.
  - `Lyn: Show Hot Reloading Status`: the `lyn-hmr` binary in use and its version, or that pages poll.
- **Hot reloading**: with the `lyn-hmr` binary installed, the dev server pushes each saved change to open
  pages; without it pages poll, and starting the server offers to install it. Settings:
  - `lyn.hmr.mode`: `push` (default), `poll` or `off`.
  - `lyn.hmr.binary`: a `lyn-hmr` to use (passed as `LYN_HMR_BIN`).
  - `lyn.laravel.upstream`: put `lyn:serve` in front of Herd, Valet, nginx or Sail instead of starting
    `php artisan serve`.
  - `lyn.serve.host` / `lyn.serve.port`: where the browser connects (default `127.0.0.1:8080`).
- **Breakpoints** in `.lyn` files, in event handlers and in markup that updates in the browser: the dev server
  sends each component's code with a source map to its file, and `Lyn: Debug in Chrome` (or a `launch.json` of
  type `chrome` with the page's `url`) stops on them. `debugger;` in a handler stops there too.
- **Hover** on `state()`, components and functions (signature, namespace, the file they're declared in), and a note on functions that run on the server because an event handler calls them.
- **Autocomplete** for components declared in the open file and `onClick` / `onInput` / `onSubmit` event handlers.
- **Snippets**: `pcomp`, `pscomp`, `pstate`, `pmap`.

## Local Installation (Symlink)

```bash
ln -s /path/to/lyn/editors/vscode ~/.vscode/extensions/lyn-vscode
```

The extension finds the framework in the workspace (a checkout of Lyn, or `vendor/lyn/lyn` in an app that installed it with Composer) and runs it with `lyn.phpPath` (default `php`).

Then reload VS Code (`Cmd+Shift+P` -> `Developer: Reload Window`) and open `examples/app.lyn`.
