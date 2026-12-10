# Lyn Studio & Dev Error Page

**Lyn Studio** is a zero-dependency developer management UI served at `/_lyn/studio` whenever you run `lyn serve` (or enable `$app->hot()`).

```bash
php bin/lyn serve examples/coop
# App:           http://127.0.0.1:8080
# Lyn Studio UI: http://127.0.0.1:8080/_lyn/studio
```

## Tabs in Lyn Studio

1. **Overview**
   - PHP version, navigation mode, counts of pages, JSON endpoints, server functions, DB tables, and recent errors.
   - Loaded `.env` variables with sensitive keys (`SECRET`, `KEY`, `PASSWORD`, `TOKEN`, `AUTH`, `DSN`) automatically masked.
2. **Routes & RPC Playground**
   - Lists every page, JSON endpoint, and server function with its HTTP method, parameter signature, and `#[Auth]` / `#[RateLimit]` / `#[Middleware]` attributes.
   - Built-in **RPC Playground** to invoke any server function (`POST /_lyn/rpc`) with JSON arguments and inspect status, latency, and response body.
3. **Auth & Middleware**
   - **Account Impersonation**: shows the active user (`SIGNED IN` / `IMPERSONATING` / `GUEST`), lists discoverable accounts (passwords stripped), and switches sessions with one click — or restores your original session with **Stop Impersonating**.
   - **Global HTTP Middleware Stack**: displays middlewares registered via `$app->use(...)` in execution order.
   - **Route & RPC Middleware Matrix**: filterable (`All`, `Protected`, `Public`, `Pages`, `Endpoints`, `RPC`) audit table showing every route's attributes and whether it is protected by `#[Auth]`.
   - **Built-in Middlewares & Guards** reference.
4. **Database & Migrations**
   - Lists all tables, row counts, and columns; click **Browse** on any table to inspect rows.
   - Interactive **SQL Query Runner** (read-only `SELECT`/`PRAGMA`/`EXPLAIN` by default; write queries require explicitly checking *Allow write queries*).
   - Live migration status table with one-click **Run Migrations** and **Rollback Last Batch**.
5. **Profiler & SQL**
   - Live ring-buffer timeline of recent HTTP requests, RPC calls, status codes, durations, executed SQL queries (with timings), and errors across requests.
6. **Diagnostics (`lyn check`)**
   - Runs `$project->check()` on demand and displays every compile, type, or route problem with `file:line:column`.

## Dev Error Page

When an unhandled runtime exception occurs under `$app->hot()`, Lyn renders an interactive dark-mode error page that:
- Maps compiled cache paths back to your original `.lyn` file and line number.
- Highlights the source code snippet around the crash.
- Shows the full stack trace, executed SQL queries, and request headers (with `Cookie`, `Authorization`, and `X-CSRF-Token` redacted).
- Returns structured JSON instead when the client sends `Accept: application/json` or `X-Lyn-Rpc: 1`.

## Security

- **Disabled in production by default**: `/_lyn/studio` returns `404` unless `$app->hot()` or `$app->studio($guard)` is explicitly called.
- **Guarded opt-in**: if you enable Studio in staging, pass an access guard:
  ```php
  $app->studio(guard: fn (Request $req): bool => Auth::can('admin'));
  ```
- **CSRF & cross-site hardening**: all mutating Studio API calls (`migrations/run`, `migrations/rollback`, `db/query`, `profiler/clear`, `impersonation/start`, `impersonation/stop`) require `POST`, the `X-Lyn-Studio: 1` header, and a same-origin `Sec-Fetch-Site`.
