# The `lyn` command

Commands take a project (a directory, or a `lyn.json`; the current directory's by default) or a single file.

```bash
# Every problem in every file, with file:line:column; exit code 1 if any.
# --format=github turns them into annotations on the pull request; --format=json for other tools.
./bin/lyn check examples/team-app

# Pages and their URLs, JSON endpoints, components with their props, and every server function with the
# handlers that call it
./bin/lyn list examples/site

# Development server: hot reloading (saved files update open pages, which keep their state), server function
# errors in the browser console, components' code with source maps to the .lyn files (breakpoints, debugger;).
# A project with pages or endpoints is served whole, with public/ for static files; otherwise --root=App is
# rendered at /.
./bin/lyn serve examples/site --port=8080

# New component file in the right folder with the right namespace
./bin/lyn make Cart/LineItem examples/team-app --island

# Production: compile everything and freeze the cache; clear to undo
./bin/lyn cache examples/team-app
./bin/lyn clear examples/team-app

# Show the PHP and JavaScript one file compiles to
./bin/lyn compile examples/app.lyn

# Static build into dist/
./bin/lyn build examples/app.lyn --out=dist --root=App --title="Lyn Showcase"
```

A static build has no PHP behind it, so server function calls in it fail. `build` warns when there are any.
