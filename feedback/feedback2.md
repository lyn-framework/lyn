# Feedback #2: debugging Lyn components in the browser

Found after finishing the Agora forum ([`examples/forum`](../examples/forum)), when looking at how a
component's browser code would be debugged. Earlier challenges from building the forum are in
[feedback1.md](feedback1.md).

Severity: **High** means I had to bend the app's design around it; **Medium** means a workaround with a cost;
**Low** means friction or a doc gap.

| # | Challenge | Severity | Kind |
|---|---|---|---|
| 1 | Components can't be stepped through in browser DevTools | Medium | Dev tooling |

---

## 1. Components can't be stepped through in browser DevTools (Medium)

**Tried:** look for a way to pause in a component's handler in Chrome DevTools, the way one would debug
the composer's mention autocomplete. I read what the forum's pages send, and compiled a probe component
with `debugger;` in a handler.
**Happened:**
- There are no source maps or `//# sourceURL=` comments, so a breakpoint can't be set on a `.lyn` line.
- Compiled component code is minified even under `lyn serve` (`FileCompiler::compileComponent`,
  `JsMinifier::minify`). All of a page's components arrive as one line in one inline
  `<script data-lyn-components>`, which is hard to read and to pause in.
- `debugger;` in a handler is a compile error: "Unknown name 'debugger' (did you mean $debugger?)".

**Workaround:** `console.log(...)` in handlers, which compiles because `console` is an allowed global. The
`[Lyn] <Component> … failed:` console errors and the `lyn:error` event name the component, and server calls
show up as readable JSON in the Network tab (`/_lyn/rpc`). Enough for small problems, but slow for bugs in
handlers that change several pieces of state.
**Suggestion,** in order of effort:
1. Don't minify component code under `lyn serve`, or add a `"minify": false` setting.
2. Allow `debugger;` in handlers, compiled as-is.
3. Serve each component with `//# sourceURL=lyn://ui/Components/Composer.lyn` (or as its own dev-only
   script), so DevTools lists it as a file.
4. Generate source maps from the compiled JS back to `.lyn` lines.

A small panel for looking at islands' current state would also help (`window.__lyn` holds the registry
already).
