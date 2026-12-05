# Editor support

`editors/vscode` has syntax highlighting, snippets, live diagnostics on unsaved text that underline the exact
spot of a compile error, go to definition for components and functions across files, and hovers with
signatures and where things are declared. Files in a project (a `lyn.json` above them, or a Laravel app's
`resources/lyn`) are checked against the whole project.

Breakpoints can be set in `.lyn` files: `Lyn: Debug in Chrome` starts the dev server and opens the page in a
browser VS Code debugs, and they stop in event handlers and in markup that updates in the browser (see
[debugging in the browser](php-in-the-browser.md#debugging-in-the-browser)).
