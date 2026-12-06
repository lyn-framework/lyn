# Limits

- **State is set at the top of a component** (`$x = state(...)`, not inside `if` or loops) and only changes in
  event handlers.
- **A value computed from state is assigned with `=`**, in one statement (`$total = $price * $qty;`) or in the
  branches of an `if`/`else` (see [Conditions](components.md#conditions-if)), so the browser can recompute it.
  Building it in a loop or with `.=` is a compile error.
- **A component inside markup that re-renders in the browser is rendered by the browser** (for example
  `<Item />` inside `array_map` over state), so its body can only use what the browser can compute: a value
  that needs the server (`$_SESSION`, a class) is read by the component that owns the list and passed as a
  prop. See [Components in markup the browser re-renders](components.md#components-in-markup-the-browser-re-renders).
- **A handler received as a prop can only be attached to an element** (`onClick={$onClick}`). The child can't
  call it from its own handler, though the same element can have both
  (`onChange={$onChange} onClick={() => $on = !$on}`). A component the server renders attaches it outside its
  own markup that re-renders in the browser; one the browser renders attaches it anywhere.
- **A function a handler calls runs on the server, and the handler waits for it**, but not inside a function
  given to a PHP function (`array_map(fn($t) => nextOwner($t), $tasks)`): `array_map()`, `usort()` and the like
  call it at once. Call the server function first and use its result. Callbacks given to `setTimeout()` or
  `setInterval()` can call them.
- **List rows without a `key` are matched by position**: markup the browser re-renders is patched in place, so
  an `<input>` keeps its focus and caret while you type, in a list or a `?:`. When a row is added or removed in
  the middle of a list without `key={...}`, the rows after it are updated rather than moved, so text typed into
  an input that isn't bound to state stays at its position, not with its row. Give rows a `key` (see
  [Lists](components.md#lists-key)) or bind inputs in lists to state.
- **Mixed array keys**: a PHP array with string keys followed by integer keys keeps its order in PHP, but in the
  browser integer keys come first (JavaScript objects order them that way). Lists and string-keyed maps behave
  the same in both.
- **Byte counts in the browser**: `strlen` counts UTF-8 bytes on both sides, but in the browser `substr`,
  `strpos` and `stripos` count UTF-16 units (the units of `selectionStart` and other DOM offsets), not bytes.
  For ASCII text they agree. With accents or emoji, code that runs on both sides should use `mb_strlen`,
  `mb_substr` and `mb_strpos`, which count characters everywhere.
- **State and captured values must be JSON**: scalars and arrays. Objects, closures and `INF` are reported as
  errors when the page renders.
