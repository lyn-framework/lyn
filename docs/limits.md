# Limits

- **State is set at the top of a component** (`$x = state(...)`, not inside `if` or loops) and only changes in
  event handlers.
- **A value computed from state must be one assignment** (`$total = $price * $qty;`) so the browser can recompute
  it. Building it across several statements or inside `if` is a compile error that suggests `?:` or `match`.
- **Markup that re-renders in the browser can't contain components** (for example `<Item />` inside
  `array_map` over state). Use HTML elements there.
- **A handler received as a prop can only be attached to an element** (`onClick={$onClick}`), outside markup
  that re-renders in the browser. The child can't call it from its own handler, though the same element can
  have both (`onChange={$onChange} onClick={() => $on = !$on}`).
- **Lists re-render as a whole**: a list driven by state is rebuilt when it changes, so an `<input>` inside it
  loses focus while typing.
- **Mixed array keys**: a PHP array with string keys followed by integer keys keeps its order in PHP, but in the
  browser integer keys come first (JavaScript objects order them that way). Lists and string-keyed maps behave
  the same in both.
- **State and captured values must be JSON**: scalars and arrays. Objects, closures and `INF` are reported as
  errors when the page renders.
