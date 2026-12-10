# Lyn documentation

They are also a site, at [lyn-framework.github.io/lyn](https://lyn-framework.github.io/lyn/), published from `main` by `.github/workflows/docs.yml`.
To read it locally, run `php bin/lyn serve docs/site` and open http://127.0.0.1:8080.

## Start here

- [Getting started](getting-started.md): try the examples, then build a first page.
- [Components, state and server functions](components.md): the rules, and what runs where.
- [PHP in the browser](php-in-the-browser.md): which PHP runs in the browser, and how it keeps PHP's behaviour.

## Building apps

- [Pages and navigation](pages.md): file-based URLs, `#[Route]`, layouts, SSR then SPA.
- [JSON endpoints](endpoints.md): `#[Route]` on a function, for mobile apps, partners and scripts.
- [Database, Migrations & ORM](database.md): `Db`, hardened `Query` builder, `Schema`, `Migrator`, and `Model` ORM with N+1-free eager loading.
- [Config, Validation, Auth & Middleware](auth-and-middleware.md): `.env`, `validate()`, `Session`, `#[Auth]`, `#[RateLimit]`, `#[Middleware]`, `SecurityHeaders`, `Cors`.
- [Lyn Studio & Dev Error Page](studio.md): `/_lyn/studio` management UI (RPC playground, Account Impersonation, Middleware matrix, DB/Migrations, SQL profiler, Diagnostics).
- [Context](context.md): values every component can reach, and state every island shares.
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
