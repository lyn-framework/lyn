# Lyn for VS Code

Language support for `.lyn` files (PHP + JSX components where capitalized functions compile to SSR HTML + reactive JavaScript).

## Features

- **Syntax Highlighting** for PHP + JSX, with distinct highlighting for capitalized component functions (`function Counter`), component tags (`<Counter />`), `state()` hooks, and `on*` event attributes.
- **Live Diagnostics** as you type, on unsaved text: compile errors (unknown component, unknown or missing prop, a function the browser can't run, ...) underlined where they are, plus the compiled PHP's syntax (`php -l`).
- **Projects**: a file inside a project (a `lyn.json` above it, or a Laravel app with `resources/lyn`) is checked against the whole project, so components and functions from other files, `namespace` and `use function` resolve the way the compiler resolves them. Saving a file re-checks the other open files. The editor keeps its own cache in the system temp directory and never touches the project's.
- **Go to Definition** (F12 / Cmd+click) on `<Component>` tags and function calls, across files.
- **Commands** (via Command Palette or Editor Title Bar):
  - `Lyn: Compile & Preview PHP + JS`
  - `Lyn: Build Static HTML + JS (dist/)`
  - `Lyn: Start Dev Server`
- **Hover** on `state()`, components and functions (signature, namespace, the file they're declared in), and a note on functions that run on the server because an event handler calls them.
- **Autocomplete** for components declared in the open file and `onClick` / `onInput` / `onSubmit` event handlers.
- **Snippets**: `pcomp`, `pscomp`, `pstate`, `pmap`.

## Local Installation (Symlink)

```bash
ln -s /path/to/lyn/editors/vscode ~/.vscode/extensions/lyn-vscode
```

The extension finds the framework in the workspace (a checkout of Lyn, or `vendor/lyn/lyn` in an app that installed it with Composer) and runs it with `lyn.phpPath` (default `php`).

Then reload VS Code (`Cmd+Shift+P` -> `Developer: Reload Window`) and open `examples/app.lyn`.
