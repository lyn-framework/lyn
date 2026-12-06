# Components, state and server functions

## The rules

- **A capitalized function is a component.** `function Counter(...)` returns JSX; `<Counter initial={3} />` renders it.
- **A lowercase function is plain PHP.** `function pluralize(...)` stays a normal function.
- **`state()` makes a value reactive.** `$count = state(0)` renders `0` on the server; event handlers change it in
  the browser and everything that reads it updates.
- **A function an event handler calls runs on the server.** If `onClick` calls `saveNote($text)` and `saveNote`
  is a `.lyn` function (in this file or another file of the project), the browser sends the arguments to PHP
  and waits for the result. There is no attribute or keyword to add.
- **A function markup calls runs in the browser when it can, on the server when it can't.** `{pluralize($n,
  'item')}` is compiled to JavaScript; `{priceOf($qty)}`, which reads the database, runs on the server, and the
  browser asks for its value when `$qty` changes.
- **Components with no state and no event handlers ship no JavaScript.**
- **`context()` is state every island shares.** `$cart = context('cart', [])` in two components gives both the
  same value: when one changes it, the other updates. See [Context](context.md).
- **A component in the `Pages` folder is a page.** `Pages/Blog/Post.lyn` with `Post(string $slug)` answers
  `/blog/post/{slug}`. The server renders the first visit; after that, links swap pages in place. See
  [Pages and navigation](pages.md).

## Example

```php
<?php

function saveNote(string $text): string
{
    file_put_contents(__DIR__ . '/note.txt', $text);
    return 'Saved at ' . date('H:i:s');
}

function pluralize(int $n, string $word): string
{
    return $n === 1 ? "1 {$word}" : "{$n} {$word}s";
}

function Notes(int $initial = 0): mixed
{
    $count = state($initial);
    $text = state('');
    $status = state('');

    return (
        <div class="notes">
            <p>{pluralize($count, 'click')}</p>
            <button onClick={() => $count++}>+</button>
            <button onClick={() => $count = $initial}>Reset</button>

            <input value={$text} onInput={(e) => $text = e.target.value} />
            <button onClick={() => $status = saveNote($text)} disabled={trim($text) === ''}>Save</button>
            <p>{$status}</p>
        </div>
    );
}
```

What happens to each piece:

| Code | Where it runs |
| --- | --- |
| The body of `Notes` | Once, on the server, to produce the HTML |
| `{pluralize($count, 'click')}` | On the server for the first render, then compiled to JavaScript and re-run in the browser when `$count` changes |
| `onClick={() => $count++}` | In the browser |
| `saveNote($text)` inside a handler | On the server; the handler waits for the result |
| A function markup calls that uses the database, files or `date()` | On the server, for the first render and each time its arguments change |
| `$initial` inside a handler | Its server value is sent with the page, because the handler reads it |

Functions used only in server-rendered markup are never sent to the browser and can't be called over HTTP.

## Functions the browser can't run

Markup that updates in the browser can call any function of your `.lyn` files. One whose body only uses the
[PHP Lyn supports in the browser](php-in-the-browser.md) is compiled to JavaScript and updates at once. Any other
(it reads the database or files, calls `date()`, uses a class, or calls such a function) runs on the server:

```php
function stockOf(int $productId): int
{
    return DB::table('stock')->where('product_id', $productId)->value('quantity');
}

function Product(array $product): mixed
{
    $qty = state(1);
    return <div>
        <input type="number" value={$qty} onInput={(e) => $qty = (int) e.target.value} />
        <p>{stockOf($product['id']) >= $qty ? 'In stock' : 'Only ' . stockOf($product['id']) . ' left'}</p>
    </div>;
}
```

- The page carries the values the first render used, so loading it asks for nothing.
- When the arguments change, the browser asks the server for the new value, and the markup updates when it
  arrives. Until then, a call shows its last value (in a list row, nothing). The calls of one update go out in
  one request.
- A value is asked for once per arguments: `stockOf(7)` isn't asked for again while the page is open, even if
  the stock changes. To refresh it, keep it in state and set it from a handler.
- A call that fails shows nothing and reports the error like a handler's (the `lyn:error` event).
- Like the functions handlers call, these can be called over HTTP by anyone who can load the page, with any
  arguments: check permissions in them (see [Standalone](standalone.md) or [Laravel](laravel.md#server-functions)).

A mistake in the function (an undefined variable or function) is still a compile error. A function given by name
as a callback (`array_map('stockOf', $ids)`) has to run in the browser; write `fn($id) => stockOf($id)` to call
it on the server.

## Conditions: `if`

An `if` that reads state works the way it reads. Values assigned in its branches update in the browser, and so
does the markup the component returns from them:

```php
function Inbox(string $user): mixed
{
    $messages = state(loadMessages($user));
    $open = state(null);

    $label = 'No messages';
    if (count($messages) > 9) {
        $label = 'Lots of messages';
    } elseif ($messages !== []) {
        $label = count($messages) . ' messages';
    }

    if ($open !== null) {
        return <article><button onClick={() => $open = null}>Back</button><p>{$messages[$open]['body']}</p></article>;
    }
    return <section>
        <h2>{$label}</h2>
        <ul>{array_map(fn($i, $m) => <li key={$m['id']} onClick={() => $open = $i}>{$m['subject']}</li>, array_keys($messages), $messages)}</ul>
    </section>;
}
```

The browser turns the branches into `?:`: `$label` is recomputed from them, and when `$open` changes, it renders
the markup of the return that now applies. Markup assigned in a branch (`$panel = <div>...</div>;`) works too.

A few things keep a value from being recomputed. The compiler reports each of them:

- Changing it in a loop, or with `.=` or `++`, instead of assigning it with `=`.
- Reading it between two of its assignments.
- A local computed after a return that depends on state, when a later return reads it. The browser has no value
  for it when it switches to that markup, so compute it before the first `if`.
- A `return` inside a loop, a `switch` or a `try`, when the returned markup depends on state. Use if/else, `?:`
  or `match` to choose what to return.

Markup returned this way re-renders in the browser, and it can contain components (see
[Components in markup the browser re-renders](#components-in-markup-the-browser-re-renders)).

## Lists: `key={...}`

A list the browser re-renders (`array_map` or `foreach` over state) is patched in place: rows are matched by
position. Give each row a `key` that identifies it, and rows are matched by key instead: when rows are added,
removed or reordered, each keeps its elements (and their focus, caret and anything typed into them) and only
the rows out of place are moved.

```php
<ul>{array_map(fn($todo) => <li key={$todo['id']}>{$todo['title']}</li>, $todos)}</ul>
```

Keys must be unique in the list; if two rows share one, the list falls back to matching by position.

Rows whose markup has a fixed shape (plain elements with `{...}` values) are built once as a template and
cloned, and a re-render compares only their values. A keyed row whose item holds what it held keeps its nodes
without being compared, unless it reads other values that changed (`$selected` in
`class={$row['id'] === $selected ? 'on' : ''}`): changing, removing or adding one row of a long list touches
only that row, also when the handler assigns the list anew (`$rows = array_filter(...)`) or the rows come
back from the server. Rows
that call functions from your `.lyn` files, `rand()` or `time()`, or hold markup, are compared every time.
Rows with form fields (`<input>`, `<select>`, `<textarea>`) are built element by element, so the first
re-render keeps what was typed into the page the server sent.

## Components in markup the browser re-renders

Rows of a list over state, and markup a `?:` or an `if` chooses, can use components like any other markup.
The browser renders them, with their bodies compiled to JavaScript:

```php
use Lyn\Runtime\Handler;

function TodoItem(array $todo, ?Handler $onRemove = null): mixed
{
    $done = state(false);
    return <li class={$done ? 'done' : ''}>
        <input type="checkbox" checked={$done} onChange={() => $done = !$done} />
        {$todo['title']}
        <button onClick={$onRemove}>Remove</button>
    </li>;
}

function Todos(): mixed
{
    $todos = state([['id' => 1, 'title' => 'Milk'], ['id' => 2, 'title' => 'Bread']]);
    return <ul>{array_map(fn($t) => <TodoItem key={$t['id']} todo={$t}
        onRemove={() => $todos = array_values(array_filter($todos, fn($x) => $x['id'] !== $t['id']))} />, $todos)}</ul>;
}
```

- **Each one keeps its own state.** Give the component a `key`, as you would a row: when rows are removed or
  reordered, each `TodoItem` keeps its `$done` and its elements. Without a key they are matched by position.
- **New props re-render it**, with its state kept. A component with no state is rendered as part of the markup
  around it. So is a component tag anywhere in an island's markup whose props read state
  (`<Pill text={"{$left} open"} />`): it re-renders when they change.
- **A handler given as a prop runs where it was written.** `onRemove` above changes `Todos`' state, and the child
  attaches it to any of its elements.
- **The server sends plain HTML** for the first render, with each component's state, and the browser takes it
  over without rendering it again.
- **Its body has to be computable in the browser.** Each value it assigns at the top is recomputed from its props
  and state, like a [value computed from state](#conditions-if). A function it calls that the browser can't run
  runs on the server, as in [Functions the browser can't run](#functions-the-browser-cant-run). Anything else
  (`$_SESSION`, a class, a value built in a loop) is a compile error at the tag:

  ```
  ui/Rows.lyn:4:32: <Row> is inside markup that re-renders in the browser, so the browser renders it, but:
  $_SESSION is not available in the browser; read it on the server and pass the value down
  ```

  Read such values in the component that owns the list, and pass them as props.

## Trusted HTML: `html={...}`

`{$text}` is always escaped. To show HTML you made or cleaned on the server (rendered Markdown, a sanitized
rich-text field), give it to an element's `html` attribute:

```php
<article class="post" html={renderMarkdown($post['body'])}></article>
```

The string becomes the element's content as it is, so it must never contain unchecked user input. The element
can't also have children. `html=` works in markup the browser re-renders too: a live preview from state, or a
list of messages each with its own HTML:

```php
$preview = state('');
<textarea onInput={(e) => $preview = previewMarkdown(e.target.value)}></textarea>
<div class="preview" html={$preview}></div>

<ul>{array_map(fn($m) => <li html={$m['html']} />, $messages)}</ul>
```

It replaces the element's content only when the string changes. `grep 'html={'` finds every place a page
outputs raw HTML.

## When an element appears: `onMount`

`onMount` runs in the browser once, when its element appears: after the page loads, or when markup the browser
re-renders adds it. It receives the element. Use it to focus a field, restore a draft or start polling:

```php
<input onMount={(el) => el.focus()} />

<textarea onMount={(el) => { el.value = localStorage.getItem('draft') ?? ''; }}></textarea>
```

A function it returns runs when the element goes away: removed by a re-render, or replaced when the next page
is swapped in (`"navigation": "spa"`). Return one to stop what you started, so intervals and listeners don't
outlive the page:

```php
$replies = state([]);
<section onMount={() => {
    $timer = setInterval(fn() => $replies = newReplies($threadId), 5000);
    return fn() => clearInterval($timer);
}}>...</section>
```

Like other handlers it can change state and call server functions. Attributes it sets on its element are kept when
the markup around it re-renders.
