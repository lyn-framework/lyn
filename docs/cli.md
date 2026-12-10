# The `lyn` command

Commands take a project (a directory, or a `lyn.json`; the current directory's by default) or a single file.

```bash
# Scaffold a Lyn app (presets: default full-stack, --minimal, --api, --saas)
./bin/lyn new my-app
./bin/lyn new my-site --minimal
./bin/lyn new my-api --api
./bin/lyn new my-saas --saas

# Every problem in every file, with file:line:column; exit code 1 if any.
# --format=github turns them into annotations on the pull request; --format=json for other tools.
./bin/lyn check examples/team-app

# Pages and their URLs, JSON endpoints, components with their props, and every server function with the
# handlers that call it
./bin/lyn list examples/site

# Development server: hot reloading (saved files update open pages, which keep their state), Lyn Studio UI
# at /_lyn/studio, dev error page, server function errors in the browser console, and source maps to .lyn files.
# A project with pages or endpoints is served whole, with public/ for static files; otherwise --root=App is
# rendered at /.
./bin/lyn serve examples/site --port=8080

# Database migrations
./bin/lyn migrate
./bin/lyn migrate:status
./bin/lyn migrate:rollback --steps=1

# Generators: component, ORM model (with optional migration), migration
./bin/lyn make Cart/LineItem examples/team-app --island
./bin/lyn make:model Post --migration
./bin/lyn make:migration create_posts_table

# Production: compile everything and freeze the cache; clear to undo
./bin/lyn cache examples/team-app
./bin/lyn clear examples/team-app

# Show the PHP and JavaScript one file compiles to
./bin/lyn compile examples/app.lyn

# Static build into dist/
./bin/lyn build examples/app.lyn --out=dist --root=App --title="Lyn Showcase"
```

A static build has no PHP behind it, so server function calls in it fail. `build` warns when there are any.
