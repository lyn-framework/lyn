# Components, state and server functions

## The rules

- **A capitalized function is a component.** `function Counter(...)` returns JSX; `<Counter initial={3} />` renders it.
- **A lowercase function is plain PHP.** `function pluralize(...)` stays a normal function.
- **`state()` makes a value reactive.** `$count = state(0)` renders `0` on the server; event handlers change it in
  the browser and everything that reads it updates.
- **A function an event handler calls runs on the server.** If `onClick` calls `saveNote($text)` and `saveNote`
  is a `.lyn` function (in this file or another file of the project), the browser sends the arguments to PHP
  and waits for the result. There is no attribute or keyword to add.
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
| `$initial` inside a handler | Its server value is sent with the page, because the handler reads it |

Functions used only in server-rendered markup are never sent to the browser and can't be called over HTTP.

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

Markup returned this way re-renders in the browser, so it can't contain components (see [Limits](limits.md)).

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
