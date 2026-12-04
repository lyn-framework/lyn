# Agora: a forum in Lyn

A full discussion forum built with Lyn. It stores everything in SQLite, with FTS5 for search. It has voting,
reactions, polls, accepted answers, mentions, notifications, private messages, trust levels, badges and a
moderation queue. It is the largest Lyn example, and it is meant to show where Lyn works well and where it
gets in the way (see [feedback/feedback1.md](../../feedback/feedback1.md)).

## Run it

PHP 8.2+ with `pdo_sqlite` (FTS5 is built into the SQLite PHP ships with). From the repository root:

```sh
./bin/lyn serve examples/forum
```

The first request creates `examples/forum/data/forum.sqlite` and seeds it with members, categories, threads,
votes, a poll, flags and two conversations. To start over, delete `examples/forum/data/`.
`FORUM_DATA_DIR` moves the database somewhere else.

`public/index.php` is the production entry point, for PHP-FPM or `php -S localhost:8000 -t public`.

## Demo accounts

Every seeded account's password is `agora-demo`. The sign-in page has one-click buttons for the first five.

| User | Role | Good for |
|---|---|---|
| `ada` | Admin | Member admin, roles, suspensions, everything moderators can do |
| `mira` | Moderator | Flag queue, hiding posts, pinning, locking, moving threads, audit log |
| `tomas` | Member | The most reputation, accepted answers and badges |
| `sam` | Member | Opened the solved SQLite thread; has messages waiting |
| `felix` | Member | An ordinary member with a short history |

`priya`, `kenji`, `noor`, `zoe` and `dealsdaily` (a spammer with flagged posts) exist too.

## What it does

- **Threads and posts:** Markdown with code fences, tables, task lists, spoilers, emoji and nested quotes
  (`[quote=user#post]`). Edits keep a revision history with a word-level diff. Edits in the first five
  minutes don't count as a revision.
- **Feeds:** Hot (vote and age ranking), Active, New and Top, filtered by Unanswered, Unsolved and Solved.
  Also by category and by tag.
- **Reading:** a thread opens at your first unread post. Views are counted once per person. Related threads
  and participants are shown beside the posts. The Live toggle polls for new replies.
- **Interaction:** optimistic up/down votes that roll back if the server refuses, reactions, bookmarks,
  quoting into the composer, @mention autocomplete, polls, and accepted solutions.
- **Search:** FTS5 with stemming and bm25 ranking, highlighted snippets, a typeahead in the header, and
  filters: `author:tomas`, `tag:sqlite`, `in:databases`, `is:solved`, `after:2026-01-01`, `"phrases"`,
  `-exclude` and `prefix*`.
- **Notifications:** for replies, mentions, quotes, reactions (aggregated), solutions and badges. A post
  produces one notification per person, picked by priority. Per-thread watching, tracking and muting.
- **Reputation and trust:** reputation from votes and solutions, capped at 200 a day. Trust levels 0–4
  unlock down-votes, links, flags with more weight and private messages. Also badges, a leaderboard, and a
  profile with a reputation chart and a posting heatmap.
- **Private messages:** conversations of up to 9 people, with unread counts and live new messages.
- **Moderation:** flags with weights that hide a post automatically past a threshold. Also rate limits, a
  daily thread limit for new members, duplicate and spam checks, and watched words. Moderators get a flag
  queue, suspensions, roles and an audit log.
- **API:** `/api/v1/threads`, `/api/v1/threads/{id}`, `/api/v1/search?q=`, `/api/v1/users/{username}`,
  `/api/v1/categories`, `/api/v1/leaderboard`. There is also an RSS feed at `/feed.xml`.

## How it is laid out

```
ui/
  Data/        Plain PHP: schema and queries (db, forum, users, notify, search, messages, moderation, seed)
  Lib/         Plain PHP: sessions and sign-in, Markdown, formatting helpers the browser can run too
  Actions/     Every function the browser may call. Each one starts with requireUser() and checks
               permissions before calling into Data/.
  Components/  The UI: posts, composer, thread tools, header, inbox, moderation panels
  Pages/       One file per page, routed by file name or #[Route]
  Api/         JSON endpoints and the RSS feed
public/        index.php, style.css, favicon
```

In Lyn, any function a handler calls becomes a public server function. So components call only functions
in `ui/Actions`, never `ui/Data` directly, and checking who can do what means reading one folder.
