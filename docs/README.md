# Lyn documentation

Live site & interactive demos: [lynphp.com](https://lynphp.com/docs).

## Start here

- [Getting started](getting-started.md): try the examples, then build a first page.
- [Common Snippets & Cookbook](snippets.md): copy-paste recipes for forms, auth, transactions, ORM, `live()`, queues, `--split`, context, z-index, and JSON APIs.
- [Components, state and server functions](components.md): the rules, local handlers, and what runs where.
- [PHP in the browser](php-in-the-browser.md): which PHP runs in the browser, and how it keeps PHP's behaviour.

## Building apps

- [Pages and navigation](pages.md): file-based URLs, `#[Route]`, nested layouts, SSR then SPA.
- [JSON endpoints](endpoints.md): `#[Route]` on a function, for mobile apps, partners and scripts.
- [Database, Migrations & ORM](database.md): lazy `Db::register()`, hardened `Query` builder, `BEGIN IMMEDIATE`, `Schema`, `Migrator`, and `Model` ORM with N+1-free eager loading.
- [Durable Job Queue & Progress](queue.md): `dispatch()`, `Queue`, `$job->progress()`, `job_progress()`, CLI workers, and Studio Queue Monitor.
- [Realtime `live()` Subscriptions](live.md): 1-arg `live(list_orders())`, row-scoped channels, APCu fast path, ETag `304`, `BroadcastChannel`, and SSE Push Hub.
- [Microservices & `--split` Mode](microservices.md): `#[Service]`, `lyn serve --split --replicas 2`, `lyn split:plan`, round-robin failover, and isolated workers.
- [Config, Validation, Auth & Middleware](auth-and-middleware.md): `.env`, `validate()`, `Session`, `#[Auth]`, `#[RateLimit]`, `#[Middleware]`, `SecurityHeaders`, `Cors`.
- [Lyn Studio & Dev Error Page](studio.md): `/_lyn/studio` management UI (RPC playground, Account Impersonation, Queue Monitor, Online Component Explorer, Middleware matrix, DB/Migrations, SQL profiler, Diagnostics).
- [Context](context.md): server-side values with access policies, and `context()` reactive state shared across islands.
- [Projects: many files, many people](projects.md): `lyn.json`, namespaces, cross-file checks.
- [Lyn for large teams](teams.md): folder ownership, reviewing server functions, CI.
- [Hot reloading](hot-reloading.md): updates that keep state, the `lyn-hmr` binary, and how fast it is.

## Running it

- [Lyn in Laravel](laravel.md): Blade, pages as routes, middleware, validation, configuration.
- [Running Lyn without a framework](standalone.md): your own `index.php`, and keeping server functions safe.
- [The `lyn` command](cli.md): `new`, `check`, `list`, `serve`, `migrate`, `make`, `make:model`, `make:migration`, `build`, `cache`, `compile`, `hmr`.

## Reference

- [Limits](limits.md): what Lyn doesn't do yet.
- [Editor support](editors.md): the VS Code extension.
- [DevTools extension](../devtools/README.md): a Lyn panel in the browser's DevTools, with a page's components, their state, server calls and errors.
- [Benchmarks](../bench/README.md): the same page in Lyn, Blade and Livewire.
- [Contributing](contributing.md): running the tests.
- [Contributing to Lyn Components](contributing-components.md): packaging, documenting, and publishing UI components to `lyn-framework/components`.
