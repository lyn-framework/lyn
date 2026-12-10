<?php

declare(strict_types=1);

namespace Lyn\Dev;

use Closure;
use Lyn\Auth;
use Lyn\Cli\UiScaffold;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Db\Migrator;
use Lyn\Db\Schema;
use Lyn\Http\Attributes;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Project;
use Lyn\Ui\RemoteRegistry;
use Lyn\Ui\UiKit;
use Throwable;

/**
 * Lyn Studio: built-in, zero-dependency UI management dashboard served at `/_lyn/studio` in dev mode.
 *
 * Provides:
 *  - Overview & masked `.env` inspector
 *  - Routes, JSON Endpoints & Server Functions explorer + live interactive API/RPC Playground
 *  - Database table browser, SQL query runner, and one-click Migration runner/rollback
 *  - Live Request & SQL Query Profiler
 *  - On-demand `lyn check` Diagnostics panel
 *
 * Security: disabled in production by default; mutating Studio API calls require POST + X-Lyn-Studio: 1
 * + same-origin verification.
 */
final class Studio
{
    public const PREFIX = '/_lyn/studio';
    public const HEADER = 'X-Lyn-Studio';

    /**
     * @param (Closure(): list<string>)|null $globalMiddlewares
     */
    public function __construct(
        private readonly Project $project,
        private readonly Profiler $profiler,
        private readonly ?string $migrationsDir = null,
        private readonly ?Closure $guard = null,
        private readonly ?Closure $globalMiddlewares = null,
    ) {
    }

    public function handles(string $path): bool
    {
        return $path === self::PREFIX || str_starts_with($path, self::PREFIX . '/');
    }

    public function handle(Request $request): Response
    {
        if ($this->guard !== null) {
            if (($this->guard)($request) === false) {
                return Response::json(['error' => 'Forbidden'], 403);
            }
        } elseif (!self::isLoopbackIp($request->ip)) {
            return Response::json(['error' => 'Lyn Studio is restricted to localhost unless an explicit guard is configured'], 403);
        }

        $sub = substr($request->path, strlen(self::PREFIX));
        if ($sub === '' || $sub === '/') {
            return new Response(200, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
                'X-Frame-Options' => 'DENY',
                'Referrer-Policy' => 'no-referrer',
            ], self::renderHtml());
        }

        if (str_starts_with($sub, '/api/')) {
            return $this->handleApi(substr($sub, 5), $request);
        }

        return Response::text('Not Found', 404);
    }

    private function handleApi(string $action, Request $request): Response
    {
        try {
            return match ($action) {
                'overview' => $this->apiOverview(),
                'routes' => $this->apiRoutes(),
                'services' => Response::json([
                    'self' => \Lyn\Service\Mesh::selfName(),
                    'services' => \Lyn\Service\Mesh::services(),
                ]),
                'middlewares' => $this->apiMiddlewares(),
                'impersonation' => $this->apiImpersonation(),
                'impersonation/start' => $this->requireMutation($request, fn (): Response => $this->apiImpersonateStart($request)),
                'impersonation/stop' => $this->requireMutation($request, fn (): Response => $this->apiImpersonateStop()),
                'db/tables' => $this->apiDbTables(),
                'db/rows' => $this->apiDbRows($request),
                'db/query' => $this->requireMutation($request, fn (): Response => $this->apiDbQuery($request)),
                'migrations' => $this->apiMigrations(),
                'migrations/run' => $this->requireMutation($request, fn (): Response => $this->apiMigrationsRun()),
                'migrations/rollback' => $this->requireMutation($request, fn (): Response => $this->apiMigrationsRollback()),
                'profiler' => Response::json(['entries' => $this->profiler->entries()]),
                'profiler/clear' => $this->requireMutation($request, function (): Response {
                    $this->profiler->clear();
                    return Response::json(['ok' => true]);
                }),
                'ui/catalog' => $this->apiUiCatalog(),
                'ui/remote' => $this->apiUiRemote($request),
                'ui/remote/preview' => $this->apiUiRemotePreview($request),
                'ui/remote/install' => $this->requireMutation($request, fn (): Response => $this->apiUiRemoteInstall($request)),
                'ui/add' => $this->requireMutation($request, fn (): Response => $this->apiUiAdd($request)),
                'ui/crud' => $this->requireMutation($request, fn (): Response => $this->apiUiCrud($request)),
                'ui/export' => $this->requireMutation($request, fn (): Response => $this->apiUiExport($request)),
                'ui/install' => $this->requireMutation($request, fn (): Response => $this->apiUiInstall($request)),
                'diagnostics' => $this->apiDiagnostics(),
                default => Response::json(['error' => 'Unknown studio endpoint'], 404),
            };
        } catch (Throwable $e) {
            return Response::json(['error' => $e->getMessage()], 500);
        }
    }

    private function requireMutation(Request $request, Closure $fn): Response
    {
        if ($request->method !== 'POST') {
            return Response::json(['error' => 'Method Not Allowed'], 405, ['Allow' => 'POST']);
        }
        if ($request->header(self::HEADER) !== '1') {
            return Response::json(['error' => 'Missing ' . self::HEADER . ' header'], 403);
        }
        $site = $request->header('sec-fetch-site');
        if ($site !== null && !in_array(strtolower($site), ['same-origin', 'none'], true)) {
            return Response::json(['error' => 'Cross-site requests to Lyn Studio are not allowed'], 403);
        }
        $origin = $request->header('origin');
        if ($origin !== null && $origin !== 'null') {
            $originHost = self::hostOf($origin);
            $host = strtolower((string) $request->header('host'));
            if ($originHost === null || $host === '' || $originHost !== self::normalizeHost($host, $origin)) {
                return Response::json(['error' => 'Cross-origin requests to Lyn Studio are not allowed'], 403);
            }
        }
        return $fn();
    }

    private static function isLoopbackIp(string $ip): bool
    {
        return in_array(strtolower(trim($ip)), ['127.0.0.1', '::1', 'localhost'], true);
    }

    private static function hostOf(string $origin): ?string
    {
        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        $scheme = strtolower($parts['scheme'] ?? 'http');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        return "{$host}:{$port}";
    }

    private static function normalizeHost(string $host, string $origin): string
    {
        if (preg_match('/:\d+$/', $host) && !str_starts_with($host, '[')) {
            return $host;
        }
        if (str_starts_with($host, '[') && preg_match('/\]:\d+$/', $host)) {
            return $host;
        }
        $scheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
        return $host . ':' . ($scheme === 'https' ? 443 : 80);
    }

    private function apiOverview(): Response
    {
        $t0 = hrtime(true);
        $this->project->refresh();
        $refreshMs = round((hrtime(true) - $t0) / 1e6, 2);
        $recompiled = count($this->project->recompiled());
        $totalFiles = count($this->project->files());
        if ($recompiled > 0 || $this->profiler->lastCompile() === null) {
            $this->profiler->recordCompile($refreshMs, $recompiled, $totalFiles);
        }

        $routes = $this->project->routes();
        $serverFns = $this->project->serverFunctions();
        $components = $this->project->components();
        $interactiveCount = count(array_filter($components, static fn (array $c): bool => !empty($c['interactive'])));
        $entries = $this->profiler->entries();
        $errorCount = count(array_filter($entries, static fn (array $e): bool => ($e['status'] ?? 200) >= 500 || !empty($e['error'])));

        $tables = [];
        $dbConnected = Db::hasConnection();
        if ($dbConnected) {
            $tables = Schema::tables();
        }

        return Response::json([
            'phpVersion' => PHP_VERSION,
            'root' => $this->project->basePath(),
            'navigation' => $this->project->navigation(),
            'filesCount' => $totalFiles,
            'componentsCount' => count($components),
            'interactiveComponentsCount' => $interactiveCount,
            'staticComponentsCount' => count($components) - $interactiveCount,
            'pagesCount' => count($routes->all()),
            'endpointsCount' => count($routes->endpoints()),
            'serverFunctionsCount' => count($serverFns),
            'dbConnected' => $dbConnected,
            'dbDriver' => $dbConnected ? Db::driver() : null,
            'tablesCount' => count($tables),
            'recentRequests' => count($entries),
            'recentErrors' => $errorCount,
            'lastCompile' => $this->profiler->lastCompile(),
            'refreshMs' => $refreshMs,
            'env' => Env::masked(),
        ]);
    }

    private function apiRoutes(): Response
    {
        $this->project->refresh();
        $this->project->boot();
        $routes = $this->project->routes();

        $pages = [];
        foreach ($routes->all() as $page) {
            $this->project->requireSymbol($page->component);
            $pages[] = [
                'method' => 'GET',
                'path' => $page->path,
                'component' => $page->component,
                'layouts' => $page->layouts,
                'attributes' => Attributes::describe($page->component),
            ];
        }

        $endpoints = [];
        foreach ($routes->endpoints() as $ep) {
            $this->project->requireSymbol($ep->function);
            $endpoints[] = [
                'method' => $ep->method,
                'path' => $ep->path,
                'function' => $ep->function,
                'params' => $ep->params,
                'attributes' => Attributes::describe($ep->function),
            ];
        }

        $serverFunctions = [];
        foreach ($this->project->serverFunctions() as $fn => $meta) {
            $this->project->requireSymbol($fn);
            $params = [];
            if (function_exists($fn)) {
                $ref = new \ReflectionFunction($fn);
                foreach ($ref->getParameters() as $p) {
                    $params[] = [
                        'name' => $p->getName(),
                        'type' => $p->getType() ? (string) $p->getType() : 'mixed',
                        'optional' => $p->isOptional(),
                    ];
                }
            }
            $serverFunctions[] = [
                'function' => $fn,
                'path' => $meta['path'] ?? '',
                'line' => $meta['line'] ?? 0,
                'callers' => $meta['callers'] ?? [],
                'params' => $params,
                'attributes' => Attributes::describe($fn),
            ];
        }

        return Response::json([
            'pages' => $pages,
            'endpoints' => $endpoints,
            'serverFunctions' => $serverFunctions,
        ]);
    }

    private function apiMiddlewares(): Response
    {
        $this->project->refresh();
        $this->project->boot();
        $routes = $this->project->routes();

        $matrix = [];
        foreach ($routes->all() as $page) {
            if (!function_exists($page->component)) {
                $this->project->requireSymbol($page->component);
            }
            $attrs = Attributes::describe($page->component);
            $matrix[] = [
                'kind' => 'page',
                'method' => 'GET',
                'target' => $page->path,
                'symbol' => $page->component,
                'middlewares' => $attrs,
                'protected' => $this->hasAuthAttribute($attrs),
            ];
        }
        foreach ($routes->endpoints() as $ep) {
            if (!function_exists($ep->function)) {
                $this->project->requireSymbol($ep->function);
            }
            $attrs = Attributes::describe($ep->function);
            $matrix[] = [
                'kind' => 'endpoint',
                'method' => $ep->method,
                'target' => $ep->path,
                'symbol' => $ep->function,
                'middlewares' => $attrs,
                'protected' => $this->hasAuthAttribute($attrs),
            ];
        }
        foreach ($this->project->serverFunctions() as $fn => $_meta) {
            if (!function_exists($fn)) {
                $this->project->requireSymbol($fn);
            }
            $attrs = Attributes::describe($fn);
            $matrix[] = [
                'kind' => 'rpc',
                'method' => 'RPC',
                'target' => $fn . '()',
                'symbol' => $fn,
                'middlewares' => $attrs,
                'protected' => $this->hasAuthAttribute($attrs),
            ];
        }

        return Response::json([
            'global' => $this->globalMiddlewares !== null ? ($this->globalMiddlewares)() : [],
            'builtin' => [
                ['name' => 'Lyn\\Http\\SecurityHeaders', 'usage' => '$app->use(new SecurityHeaders())', 'description' => 'Adds X-Content-Type-Options, X-Frame-Options, Referrer-Policy, Permissions-Policy'],
                ['name' => 'Lyn\\Http\\Cors', 'usage' => '$app->use(new Cors(allowedOrigins: [\'*\']))', 'description' => 'Configurable CORS headers & OPTIONS preflight'],
                ['name' => '#[Auth]', 'usage' => '#[Auth] or #[Auth(\'admin\')]', 'description' => 'Requires signed-in user & optional authorization gate (302 on pages, 401/403 on API/RPC)'],
                ['name' => '#[RateLimit]', 'usage' => '#[RateLimit(max: 60, decaySeconds: 60)]', 'description' => 'Per-IP rate limiter with HTTP 429 & Retry-After'],
                ['name' => '#[Middleware]', 'usage' => '#[Middleware(MyMiddleware::class)]', 'description' => 'Attaches custom invokable middleware(s) to any page, endpoint, or server function'],
            ],
            'routes' => $matrix,
        ]);
    }

    /** @param list<string> $attrs */
    private function hasAuthAttribute(array $attrs): bool
    {
        foreach ($attrs as $a) {
            if (str_starts_with($a, '#[Auth')) {
                return true;
            }
        }
        return false;
    }

    private function apiImpersonation(): Response
    {
        $this->project->boot();
        Auth::clearCache();
        $user = Auth::user();
        return Response::json([
            'currentUser' => $user,
            'isImpersonating' => Auth::isImpersonating(),
            'impersonatorId' => Auth::impersonatorId(),
            'accounts' => Auth::impersonatableAccounts(50),
        ]);
    }

    private function apiImpersonateStart(Request $request): Response
    {
        $this->project->boot();
        $payload = $request->json() ?? [];
        $id = $payload['id'] ?? null;
        $email = $payload['email'] ?? null;

        $accounts = Auth::impersonatableAccounts(100);
        $target = null;

        foreach ($accounts as $acc) {
            if ($id !== null && isset($acc['id']) && (string) $acc['id'] === (string) $id) {
                $target = $acc;
                break;
            }
            if ($email !== null && isset($acc['email']) && strcasecmp((string) $acc['email'], (string) $email) === 0) {
                $target = $acc;
                break;
            }
        }

        if ($target === null) {
            if ($id !== null && $id !== '') {
                $target = is_numeric($id) ? (int) $id : (string) $id;
            } else {
                return Response::json(['error' => 'Specify an account id or email to impersonate'], 400);
            }
        }

        Auth::impersonate($target);
        Auth::clearCache();

        return Response::json([
            'ok' => true,
            'currentUser' => Auth::user(),
            'isImpersonating' => Auth::isImpersonating(),
            'impersonatorId' => Auth::impersonatorId(),
        ]);
    }

    private function apiImpersonateStop(): Response
    {
        $this->project->boot();
        Auth::stopImpersonating();
        Auth::clearCache();
        return Response::json([
            'ok' => true,
            'currentUser' => Auth::user(),
            'isImpersonating' => Auth::isImpersonating(),
            'impersonatorId' => Auth::impersonatorId(),
        ]);
    }

    private function apiDbTables(): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['connected' => false, 'tables' => []]);
        }
        $out = [];
        foreach (Schema::tables() as $table) {
            $out[] = [
                'name' => $table,
                'rows' => Db::table($table)->count(),
                'columns' => Schema::columns($table),
            ];
        }
        return Response::json(['connected' => true, 'driver' => Db::driver(), 'tables' => $out]);
    }

    private function apiDbRows(Request $request): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $table = (string) ($request->query['table'] ?? '');
        if ($table === '' || !Schema::hasTable($table)) {
            return Response::json(['error' => 'Unknown table'], 404);
        }
        $page = max(1, (int) ($request->query['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($request->query['perPage'] ?? 25)));
        $data = Db::table($table)->paginate($perPage, $page);
        $data['columns'] = Schema::columns($table);
        return Response::json($data);
    }

    private function apiDbQuery(Request $request): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $payload = $request->json() ?? [];
        $sql = trim((string) ($payload['sql'] ?? ''));
        $allowWrite = (bool) ($payload['allowWrite'] ?? false);
        if ($sql === '') {
            return Response::json(['error' => 'SQL query is required'], 400);
        }

        $trimmed = rtrim($sql, " \t\n\r;");
        $hasMultipleStatements = self::hasUnquotedSemicolon($trimmed);
        $isMutatingPragma = (bool) preg_match('/^\s*PRAGMA\b.*=/is', $trimmed);
        $isReadOnly = !$hasMultipleStatements
            && !$isMutatingPragma
            && (bool) preg_match('/^\s*(SELECT|PRAGMA|EXPLAIN|SHOW|DESCRIBE)\b/i', $trimmed);
        if (!$isReadOnly && !$allowWrite) {
            return Response::json(['error' => 'Write or multi-statement queries require enabling "Allow write queries"'], 403);
        }

        $start = hrtime(true);
        if ($isReadOnly) {
            $rows = Db::select($sql);
            $ms = round((hrtime(true) - $start) / 1e6, 2);
            return Response::json(['type' => 'select', 'rows' => array_slice($rows, 0, 200), 'count' => count($rows), 'durationMs' => $ms]);
        }

        $affected = Db::statement($sql);
        $ms = round((hrtime(true) - $start) / 1e6, 2);
        return Response::json(['type' => 'statement', 'affected' => $affected, 'durationMs' => $ms]);
    }

    private function apiMigrations(): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['connected' => false, 'migrations' => []]);
        }
        $dir = $this->resolveMigrationsDir();
        $migrator = new Migrator($dir);
        return Response::json([
            'connected' => true,
            'directory' => $dir,
            'migrations' => $migrator->status(),
        ]);
    }

    private function apiMigrationsRun(): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $migrator = new Migrator($this->resolveMigrationsDir());
        $applied = $migrator->migrate();
        return Response::json(['ok' => true, 'applied' => $applied, 'migrations' => $migrator->status()]);
    }

    private function apiMigrationsRollback(): Response
    {
        if (!Db::hasConnection()) {
            return Response::json(['error' => 'Database is not connected'], 400);
        }
        $migrator = new Migrator($this->resolveMigrationsDir());
        $rolledBack = $migrator->rollback(1);
        return Response::json(['ok' => true, 'rolledBack' => $rolledBack, 'migrations' => $migrator->status()]);
    }

    private function apiDiagnostics(): Response
    {
        $problems = $this->project->check();
        $items = [];
        foreach ($problems as $p) {
            $items[] = [
                'message' => $p->getMessage(),
                'file' => $p->sourcePath ?? '',
                'line' => $p->sourceLine ?? 0,
                'column' => $p->sourceColumn ?? 0,
            ];
        }
        return Response::json([
            'files' => count($this->project->files()),
            'problems' => $items,
        ]);
    }

    private function apiUiCatalog(): Response
    {
        [$compDir, $compNs] = $this->componentsTarget();
        $catalog = [];
        foreach (UiKit::catalog() as $item) {
            $installed = is_file($compDir . DIRECTORY_SEPARATOR . $item['name'] . '.lyn');
            $catalog[] = [
                'name' => $item['name'],
                'version' => $item['version'],
                'category' => $item['category'],
                'description' => $item['description'],
                'tags' => $item['tags'],
                'installed' => $installed,
            ];
        }

        $tables = Db::hasConnection()
            ? array_values(array_filter(Schema::tables(), static fn (string $t): bool => !str_starts_with($t, '_lyn_')))
            : [];

        $projectFiles = [];
        foreach ($this->project->files() as $abs) {
            $rel = ltrim(str_replace($this->project->basePath(), '', $abs), '/\\');
            $projectFiles[] = $rel;
        }
        sort($projectFiles);

        return Response::json([
            'catalog' => $catalog,
            'componentsDir' => ltrim(str_replace($this->project->basePath(), '', $compDir), '/\\'),
            'componentsNamespace' => $compNs,
            'tables' => $tables,
            'files' => $projectFiles,
        ]);
    }

    private function apiUiRemote(Request $request): Response
    {
        $repo = trim((string) ($request->query['repo'] ?? RemoteRegistry::DEFAULT_REPO)) ?: RemoteRegistry::DEFAULT_REPO;
        $branch = trim((string) ($request->query['branch'] ?? RemoteRegistry::DEFAULT_BRANCH)) ?: RemoteRegistry::DEFAULT_BRANCH;
        $refresh = ($request->query['refresh'] ?? '0') === '1';

        $data = RemoteRegistry::list($repo, $branch, $this->project->cacheDir(), $refresh);
        [$compDir, $compNs] = $this->componentsTarget();
        foreach ($data['items'] as &$item) {
            $item['installed'] = is_file($compDir . DIRECTORY_SEPARATOR . $item['name'] . '.lyn');
        }
        unset($item);
        $data['componentsDir'] = ltrim(str_replace($this->project->basePath(), '', $compDir), '/\\');
        $data['componentsNamespace'] = $compNs;
        return Response::json($data);
    }

    private function apiUiRemotePreview(Request $request): Response
    {
        $file = trim((string) ($request->query['file'] ?? ''));
        $repo = trim((string) ($request->query['repo'] ?? RemoteRegistry::DEFAULT_REPO)) ?: RemoteRegistry::DEFAULT_REPO;
        $branch = trim((string) ($request->query['branch'] ?? RemoteRegistry::DEFAULT_BRANCH)) ?: RemoteRegistry::DEFAULT_BRANCH;
        if ($file === '') {
            return Response::json(['error' => 'File parameter is required'], 400);
        }
        return Response::json(RemoteRegistry::preview($file, $repo, $branch));
    }

    private function apiUiRemoteInstall(Request $request): Response
    {
        $payload = $request->json() ?? [];
        $file = trim((string) ($payload['file'] ?? ''));
        $repo = trim((string) ($payload['repo'] ?? RemoteRegistry::DEFAULT_REPO)) ?: RemoteRegistry::DEFAULT_REPO;
        $branch = trim((string) ($payload['branch'] ?? RemoteRegistry::DEFAULT_BRANCH)) ?: RemoteRegistry::DEFAULT_BRANCH;
        $force = (bool) ($payload['force'] ?? false);
        if ($file === '') {
            return Response::json(['error' => 'Component file is required'], 400);
        }
        [$compDir, $compNs] = $this->componentsTarget();
        $path = RemoteRegistry::install($file, $compDir, $compNs, $repo, $branch, overwrite: $force);
        $this->project->refresh();
        return Response::json([
            'ok' => true,
            'path' => ltrim(str_replace($this->project->basePath(), '', $path), '/\\'),
            'namespace' => $compNs,
        ]);
    }

    private function apiUiAdd(Request $request): Response
    {
        $payload = $request->json() ?? [];
        $name = trim((string) ($payload['name'] ?? ''));
        $force = (bool) ($payload['force'] ?? false);
        if ($name === '') {
            return Response::json(['error' => 'Component name is required'], 400);
        }
        [$compDir, $compNs] = $this->componentsTarget();
        $path = UiKit::add($name, $compDir, $compNs, overwrite: $force);
        $this->project->refresh();
        return Response::json([
            'ok' => true,
            'path' => ltrim(str_replace($this->project->basePath(), '', $path), '/\\'),
            'namespace' => $compNs,
        ]);
    }

    private function apiUiCrud(Request $request): Response
    {
        $payload = $request->json() ?? [];
        $model = trim((string) ($payload['model'] ?? ''));
        $fieldsSpec = trim((string) ($payload['fields'] ?? ''));
        $virtual = (bool) ($payload['virtual'] ?? false);
        $auth = (bool) ($payload['auth'] ?? false);
        $force = (bool) ($payload['force'] ?? false);

        if ($model === '') {
            return Response::json(['error' => 'Model or table name is required'], 400);
        }

        $sources = $this->project->sources();
        $firstDir = array_key_first($sources);
        $baseNs = $firstDir !== null ? $sources[$firstDir] : 'App\\Ui';
        $pagesDir = $this->project->pagesDir() ?? (($firstDir ?? ($this->project->basePath() . '/ui')) . '/Pages');
        $pagesNs = rtrim($baseNs, '\\') . '\\Pages';

        $fields = $fieldsSpec !== '' ? UiScaffold::parseFields($fieldsSpec) : null;
        $res = UiScaffold::generateCrud(
            modelOrName: $model,
            pagesDir: $pagesDir,
            namespace: $pagesNs,
            fields: $fields,
            virtual: $virtual,
            auth: $auth,
            overwrite: $force,
        );
        $this->project->refresh();

        $routePath = $this->project->routes()->forComponent($res['component'])?->path;
        return Response::json([
            'ok' => true,
            'path' => ltrim(str_replace($this->project->basePath(), '', $res['path']), '/\\'),
            'component' => $res['component'],
            'table' => $res['table'],
            'route' => $routePath,
            'mode' => $virtual ? 'VirtualList' : 'Paginated DataTable',
        ]);
    }

    private function apiUiExport(Request $request): Response
    {
        $payload = $request->json() ?? [];
        $relFile = ltrim(trim((string) ($payload['file'] ?? '')), '/\\');
        if ($relFile === '' || str_contains($relFile, '..')) {
            return Response::json(['error' => 'Valid project .lyn file is required'], 400);
        }
        $abs = $this->project->basePath() . DIRECTORY_SEPARATOR . $relFile;
        $realBase = realpath($this->project->basePath());
        $realFile = realpath($abs);
        $knownFiles = array_map(static fn (string $f): string => realpath($f) ?: $f, $this->project->files());
        if (
            $realBase === false
            || $realFile === false
            || !str_ends_with($realFile, '.lyn')
            || !str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)
            || !in_array($realFile, $knownFiles, true)
        ) {
            return Response::json(['error' => 'Only .lyn files inside configured project sources can be exported'], 404);
        }

        $bundle = UiKit::export($realFile, null, array_filter([
            'name' => trim((string) ($payload['name'] ?? '')) ?: null,
            'version' => trim((string) ($payload['version'] ?? '')) ?: '1.0.0',
            'author' => trim((string) ($payload['author'] ?? '')),
            'description' => trim((string) ($payload['description'] ?? '')) ?: null,
        ], static fn (mixed $v): bool => $v !== null));

        return Response::json(['ok' => true, 'bundle' => $bundle]);
    }

    private function apiUiInstall(Request $request): Response
    {
        $payload = $request->json() ?? [];
        $json = trim((string) ($payload['bundle'] ?? ''));
        $force = (bool) ($payload['force'] ?? false);
        if ($json === '') {
            return Response::json(['error' => 'Paste a .lyn-ui.json bundle to install'], 400);
        }
        [$compDir, $compNs] = $this->componentsTarget();
        $path = UiKit::install($json, $compDir, $compNs, overwrite: $force);
        $this->project->refresh();
        return Response::json([
            'ok' => true,
            'path' => ltrim(str_replace($this->project->basePath(), '', $path), '/\\'),
            'namespace' => $compNs,
        ]);
    }

    /** @return array{0: string, 1: string} */
    private function componentsTarget(): array
    {
        $sources = $this->project->sources();
        $firstDir = array_key_first($sources);
        $baseDir = $firstDir ?? ($this->project->basePath() . DIRECTORY_SEPARATOR . 'ui');
        $baseNs = $firstDir !== null ? $sources[$firstDir] : 'App\\Ui';
        return [rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR . 'Components', rtrim($baseNs, '\\') . '\\Components'];
    }

    private function resolveMigrationsDir(): string
    {
        return $this->migrationsDir ?? ($this->project->basePath() . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations');
    }

    private static function hasUnquotedSemicolon(string $sql): bool
    {
        $inSingle = false;
        $inDouble = false;
        $len = strlen($sql);
        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($ch === "'" && !$inDouble) {
                $inSingle = !$inSingle;
            } elseif ($ch === '"' && !$inSingle) {
                $inDouble = !$inDouble;
            } elseif ($ch === ';' && !$inSingle && !$inDouble) {
                return true;
            }
        }
        return false;
    }

    private static function renderHtml(): string
    {
        return <<<'HTML'
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Lyn Studio — Developer Management UI</title>
<style>
  :root{--bg:#0b0e11;--panel:#12161c;--panel2:#1a2028;--border:#262e38;--text:#e6edf3;--muted:#8b949e;--accent:#10b981;--accent2:#14b8a6;--ok:#10b981;--warn:#f59e0b;--err:#f43f5e;--topbar-h:52px}
  *{box-sizing:border-box}
  body{margin:0;background:var(--bg);color:var(--text);font:14px/1.5 ui-sans-serif,system-ui,-apple-system,sans-serif;min-height:100vh;display:flex;flex-direction:column}
  .topbar{position:sticky;top:0;z-index:30;height:var(--topbar-h);background:var(--panel);border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;gap:12px;padding:0 16px}
  .tb-left,.tb-center,.tb-right{display:flex;align-items:center;gap:8px;min-width:0}
  .tb-brand{display:flex;align-items:center;gap:9px;font-weight:700;font-size:15px;white-space:nowrap;padding-right:8px}
  .dot{width:9px;height:9px;border-radius:50%;background:linear-gradient(135deg,var(--accent),var(--accent2));flex-shrink:0}
  .icon-btn{background:var(--panel2);border:1px solid var(--border);color:var(--text);width:30px;height:30px;border-radius:7px;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;font-size:14px}
  .icon-btn:hover{border-color:#3a4656}
  .top-nav{background:none;border:1px solid transparent;color:var(--muted);padding:5px 10px;border-radius:7px;cursor:pointer;font:500 13px/1 ui-sans-serif,system-ui;white-space:nowrap}
  .top-nav:hover{background:var(--panel2);color:var(--text)}
  .top-nav.active{background:rgba(16,185,129,.14);border-color:rgba(16,185,129,.3);color:#6ee7b7}
  .pill{display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:999px;font-size:12px;background:var(--panel2);border:1px solid var(--border);color:var(--text);white-space:nowrap;cursor:pointer;text-decoration:none}
  .pill:hover{border-color:#3a4656}
  .pill.imp{background:rgba(245,158,11,.14);border-color:rgba(245,158,11,.35);color:#fcd34d}
  .shell{display:flex;flex:1;min-height:calc(100vh - var(--topbar-h))}
  aside.sidebar{width:236px;background:var(--panel);border-right:1px solid var(--border);padding:14px 12px;display:flex;flex-direction:column;gap:4px;flex-shrink:0;position:sticky;top:var(--topbar-h);height:calc(100vh - var(--topbar-h));overflow-y:auto;transition:width .15s ease,padding .15s ease}
  body.sidebar-collapsed aside.sidebar{width:0;padding:0;border-right:none;overflow:hidden}
  .side-group{font-size:11px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;color:#66707d;padding:12px 10px 4px}
  .side-group:first-child{padding-top:2px}
  .nav{background:none;border:none;color:var(--muted);text-align:left;padding:8px 10px;border-radius:8px;cursor:pointer;font:500 13px/1.3 ui-sans-serif,system-ui;display:flex;justify-content:space-between;align-items:center;gap:8px;width:100%}
  .nav:hover{background:var(--panel2);color:var(--text)} .nav.active{background:rgba(16,185,129,.14);color:#6ee7b7}
  .nav-count{font:600 11px/1 ui-monospace,monospace;padding:2px 6px;border-radius:999px;background:var(--panel2);color:var(--muted)}
  .nav.active .nav-count{background:rgba(16,185,129,.22);color:#6ee7b7}
  .side-foot{margin-top:auto;padding-top:12px;border-top:1px solid var(--border);display:flex;flex-direction:column;gap:6px}
  main{flex:1;padding:22px 26px;overflow:auto;max-width:1320px;min-width:0}
  h1{margin:0 0 18px;font-size:20px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
  .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(175px,1fr));gap:14px;margin-bottom:20px}
  .stat{background:var(--panel);border:1px solid var(--border);border-radius:10px;padding:16px}
  .stat .label{font-size:12px;color:var(--muted);text-transform:uppercase;letter-spacing:.05em}
  .stat .val{font-size:24px;font-weight:700;margin-top:4px}
  .card{background:var(--panel);border:1px solid var(--border);border-radius:10px;margin-bottom:18px;overflow:hidden}
  .card-head{display:flex;justify-content:space-between;align-items:center;padding:12px 16px;border-bottom:1px solid var(--border);font-weight:600;font-size:13px;color:var(--muted);text-transform:uppercase;letter-spacing:.05em;gap:10px;flex-wrap:wrap}
  table{width:100%;border-collapse:collapse;font-size:13px}
  th,td{padding:10px 14px;border-bottom:1px solid var(--border);text-align:left;vertical-align:top}
  th{color:var(--muted);font-weight:600;font-size:12px;background:rgba(255,255,255,.02)}
  tr:last-child td{border-bottom:none}
  code,pre{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px}
  pre{margin:0;padding:14px;background:#0d1117;overflow:auto;max-height:320px;border-radius:8px;border:1px solid var(--border)}
  .badge{display:inline-block;padding:2px 7px;border-radius:6px;font-size:11px;font-weight:600;font-family:ui-monospace,monospace}
  .b-get{background:rgba(16,185,129,.15);color:#6ee7b7} .b-post{background:rgba(14,165,233,.16);color:#7dd3fc}
  .b-err{background:rgba(244,63,94,.18);color:#fda4af} .b-warn{background:rgba(245,158,11,.18);color:#fcd34d}
  .b-attr{background:rgba(20,184,166,.14);color:#5eead4;margin-right:4px}
  .btn{background:var(--accent);color:#06281e;border:none;padding:7px 13px;border-radius:7px;font:600 12px/1 ui-sans-serif,system-ui;cursor:pointer}
  .btn:hover{filter:brightness(1.1)} .btn.sec{background:var(--panel2);border:1px solid var(--border);color:var(--text)}
  .btn.danger{background:var(--err);color:#fff}
  .row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
  input,textarea,select{background:#0d1117;border:1px solid var(--border);color:var(--text);border-radius:7px;padding:8px 10px;font:13px ui-monospace,monospace}
  textarea{width:100%;min-height:80px;resize:vertical}
  .pad{padding:16px} .muted{color:var(--muted)} .hidden{display:none}
  @media (max-width: 960px){.tb-center{display:none}}
</style>
</head>
<body>
<header class="topbar">
  <div class="tb-left">
    <button class="icon-btn" id="toggle-sidebar" title="Toggle sidebar" aria-label="Toggle sidebar">☰</button>
    <div class="tb-brand"><span class="dot"></span> Lyn Studio</div>
  </div>
  <nav class="tb-center" aria-label="Primary sections">
    <button class="top-nav active" data-tab="overview">Overview</button>
    <button class="top-nav" data-tab="routes">Routes &amp; RPC</button>
    <button class="top-nav" data-tab="auth">Auth &amp; Middleware</button>
    <button class="top-nav" data-tab="db">Database</button>
    <button class="top-nav" data-tab="ui">UI &amp; Generator</button>
    <button class="top-nav" data-tab="profiler">Profiler</button>
    <button class="top-nav" data-tab="diagnostics">Diagnostics</button>
  </nav>
  <div class="tb-right">
    <button class="pill" id="tb-user" onclick="switchTab('auth','impersonation')" title="Account Impersonation">Guest</button>
    <button class="pill" id="tb-db" onclick="switchTab('db','tables')" title="Database status">DB: —</button>
    <button class="icon-btn" onclick="loadTab(activeTab, activeSub)" title="Refresh active view" aria-label="Refresh">↻</button>
    <a class="pill" href="/" style="color:#38bdf8">Open App ↗</a>
  </div>
</header>
<div class="shell">
  <aside class="sidebar" id="sidebar" aria-label="Section menu"></aside>
  <main id="studio-main"></main>
</div>
<script>
const API = '/_lyn/studio/api/';
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
async function api(path, opts = {}) {
  const res = await fetch(API + path, {
    ...opts,
    headers: { 'X-Lyn-Studio': '1', ...(opts.body ? {'Content-Type':'application/json'} : {}), ...(opts.headers || {}) }
  });
  return res.json();
}

let activeTab = 'overview';
let activeSub = null;
const cache = {};

function switchTab(tab, sub = null) {
  activeTab = tab;
  activeSub = sub;
  document.querySelectorAll('.top-nav').forEach(b => b.classList.toggle('active', b.dataset.tab === tab));
  loadTab(tab, sub);
}
window.switchTab = switchTab;

document.querySelectorAll('.top-nav').forEach(btn => {
  btn.onclick = () => switchTab(btn.dataset.tab, null);
});
document.getElementById('toggle-sidebar').onclick = () => {
  document.body.classList.toggle('sidebar-collapsed');
};

function setSidebar(html) {
  document.getElementById('sidebar').innerHTML = html;
}
function setMain(html) {
  document.getElementById('studio-main').innerHTML = html;
}

async function refreshChrome() {
  try {
    const [ov, imp] = await Promise.all([api('overview'), api('impersonation')]);
    document.getElementById('tb-db').textContent = ov.dbConnected ? `${ov.dbDriver} · ${ov.tablesCount} tables` : 'DB: none';
    const userEl = document.getElementById('tb-user');
    const u = imp.currentUser;
    if (imp.isImpersonating && u) {
      userEl.classList.add('imp');
      userEl.textContent = 'Impersonating: ' + (u.name || u.fullName || u.email || ('#' + u.id));
    } else if (u) {
      userEl.classList.remove('imp');
      userEl.textContent = u.name || u.fullName || u.email || ('#' + u.id);
    } else {
      userEl.classList.remove('imp');
      userEl.textContent = 'Guest';
    }
  } catch (_) {}
}

async function loadTab(tab, sub = null) {
  if (tab === 'overview') return renderOverview(sub || 'summary');
  if (tab === 'routes') return renderRoutes(sub || 'pages');
  if (tab === 'auth') return renderAuth(sub || 'impersonation');
  if (tab === 'db') return renderDb(sub || 'tables');
  if (tab === 'ui') return renderUi(sub || 'catalog');
  if (tab === 'profiler') return renderProfiler(sub || 'all');
  if (tab === 'diagnostics') return renderDiagnostics();
}

// --- 1. OVERVIEW ---
async function renderOverview(sub) {
  activeSub = sub;
  const d = await api('overview');
  const envEntries = Object.entries(d.env || {});
  setSidebar(`
    <div class="side-group">Overview</div>
    <button class="nav ${sub === 'summary' ? 'active' : ''}" onclick="renderOverview('summary')"><span>Health &amp; Summary</span></button>
    <button class="nav ${sub === 'env' ? 'active' : ''}" onclick="renderOverview('env')"><span>Environment (.env)</span><span class="nav-count">${envEntries.length}</span></button>
    <div class="side-group">Quick Jump</div>
    <button class="nav" onclick="switchTab('routes','pages')"><span>Pages</span><span class="nav-count">${d.pagesCount}</span></button>
    <button class="nav" onclick="switchTab('routes','endpoints')"><span>JSON Endpoints</span><span class="nav-count">${d.endpointsCount}</span></button>
    <button class="nav" onclick="switchTab('routes','rpc')"><span>Server Functions</span><span class="nav-count">${d.serverFunctionsCount}</span></button>
    <button class="nav" onclick="switchTab('db','tables')"><span>DB Tables</span><span class="nav-count">${d.dbConnected ? d.tablesCount : '—'}</span></button>
  `);

  if (sub === 'env') {
    const envRows = envEntries.map(([k,v]) => `<tr><td><code>${esc(k)}</code></td><td><code>${esc(v)}</code></td></tr>`).join('')
      || '<tr><td colspan="2" class="muted">No .env variables loaded via Env::load()</td></tr>';
    setMain(`
      <h1>Environment (.env — secrets redacted) <button class="btn sec" onclick="renderOverview('env')">Refresh</button></h1>
      <div class="card"><table><thead><tr><th>Key</th><th>Value</th></tr></thead><tbody>${envRows}</tbody></table></div>
    `);
    return;
  }

  const lc = d.lastCompile;
  const compileVal = lc ? `${lc.durationMs} ms` : `${d.refreshMs ?? 0} ms`;
  const compileNote = lc ? `${lc.compiledFiles} file${lc.compiledFiles === 1 ? '' : 's'} at ${lc.time}` : 'cache check';

  setMain(`
    <h1>Overview <button class="btn sec" onclick="renderOverview('summary')">Refresh</button></h1>
    <div class="grid">
      <div class="stat"><div class="label">Components</div><div class="val">${d.componentsCount ?? 0}</div><div class="muted" style="font-size:11px;margin-top:2px">${d.interactiveComponentsCount ?? 0} interactive · ${d.staticComponentsCount ?? 0} static</div></div>
      <div class="stat"><div class="label">Last Compile</div><div class="val">${esc(compileVal)}</div><div class="muted" style="font-size:11px;margin-top:2px">${esc(compileNote)}</div></div>
      <div class="stat"><div class="label">Pages</div><div class="val">${d.pagesCount}</div></div>
      <div class="stat"><div class="label">JSON Endpoints</div><div class="val">${d.endpointsCount}</div></div>
      <div class="stat"><div class="label">Server Functions</div><div class="val">${d.serverFunctionsCount}</div></div>
      <div class="stat"><div class="label">DB Tables</div><div class="val">${d.dbConnected ? d.tablesCount : '—'}</div></div>
      <div class="stat"><div class="label">PHP Version</div><div class="val">${esc(d.phpVersion)}</div></div>
      <div class="stat"><div class="label">Recent Errors</div><div class="val" style="color:${d.recentErrors ? 'var(--err)' : 'var(--ok)'}">${d.recentErrors}</div></div>
    </div>
    <div class="card">
      <div class="card-head"><span>Project Info</span><span>Navigation: ${esc(d.navigation)}</span></div>
      <table><tbody>
        <tr><td class="muted" style="width:180px">Root</td><td><code>${esc(d.root)}</code></td></tr>
        <tr><td class="muted">Source Files</td><td>${d.filesCount ?? 0} <code>.lyn</code> files</td></tr>
        <tr><td class="muted">Last Compile Run</td><td><code>${esc(compileVal)}</code> (${esc(compileNote)}, check: ${d.refreshMs ?? 0} ms)</td></tr>
        <tr><td class="muted">Database</td><td><code>${d.dbConnected ? esc(d.dbDriver) + ' (' + d.tablesCount + ' tables)' : 'Not connected'}</code></td></tr>
        <tr><td class="muted">Recorded Requests</td><td>${d.recentRequests}</td></tr>
      </tbody></table>
    </div>`);
}

// --- 2. ROUTES & RPC ---
async function renderRoutes(sub) {
  activeSub = sub;
  const [d, svc] = await Promise.all([api('routes'), api('services')]);
  cache.routes = d;
  setSidebar(`
    <div class="side-group">Routes &amp; RPC</div>
    <button class="nav ${sub === 'pages' ? 'active' : ''}" onclick="renderRoutes('pages')"><span>Pages</span><span class="nav-count">${d.pages.length}</span></button>
    <button class="nav ${sub === 'endpoints' ? 'active' : ''}" onclick="renderRoutes('endpoints')"><span>JSON Endpoints</span><span class="nav-count">${d.endpoints.length}</span></button>
    <button class="nav ${sub === 'rpc' ? 'active' : ''}" onclick="renderRoutes('rpc')"><span>Server Functions</span><span class="nav-count">${d.serverFunctions.length}</span></button>
    <button class="nav ${sub === 'services' ? 'active' : ''}" onclick="renderRoutes('services')"><span>Microservices</span><span class="nav-count">${(svc.services || []).length}</span></button>
    <div class="side-group">Tools</div>
    <button class="nav ${sub === 'playground' ? 'active' : ''}" onclick="renderRoutes('playground')"><span>RPC Playground</span></button>
  `);

  const attrs = list => (list || []).map(a => `<span class="badge b-attr">${esc(a)}</span>`).join('');

  if (sub === 'services') {
    const sRows = (svc.services || []).map(s => `<tr>
      <td><strong>${esc(s.name)}</strong></td>
      <td><code>${esc(s.url)}</code></td>
      <td>${(s.prefixes || []).map(p => `<span class="badge b-attr">${esc(p)}</span>`).join('') || '<span class="muted">manual</span>'}</td>
      <td>${s.timeoutSeconds}s · ${s.retries} retr${s.retries === 1 ? 'y' : 'ies'}</td>
      <td>${s.signed ? '<span class="badge b-get">HMAC Signed</span>' : '<span class="badge b-warn">Unsigned</span>'}</td>
    </tr>`).join('') || '<tr><td colspan="5" class="muted">No remote microservices registered. Call <code>Mesh::register(\'billing\', \'http://.../rpc\', prefixes: [\'Billing\\\\\'])</code> in bootstrap.php.</td></tr>';
    setMain(`
      <h1>Microservices Mesh <span class="badge b-post">self: ${esc(svc.self || 'app')}</span></h1>
      <div class="card"><table><thead><tr><th>Service</th><th>RPC URL</th><th>Prefixes</th><th>Policy</th><th>Auth</th></tr></thead><tbody>${sRows}</tbody></table></div>`);
    return;
  }

  if (sub === 'playground') {
    const prefill = cache.rpcTarget || '';
    setMain(`
      <h1>RPC Playground (POST /_lyn/rpc)</h1>
      <div class="card"><div class="pad">
        <div class="row" style="margin-bottom:10px">
          <input id="rpc-fn" value="${esc(prefill)}" placeholder="Server function name (e.g. App\\Ui\\save)" style="flex:1">
          <button class="btn" onclick="runRpc()">Invoke</button>
        </div>
        <textarea id="rpc-args" placeholder='JSON args array or object, e.g. ["hello"]'>[]</textarea>
        <pre id="rpc-out" style="margin-top:10px" class="muted">Response will appear here...</pre>
      </div></div>`);
    return;
  }

  if (sub === 'endpoints') {
    const rows = d.endpoints.map(e => `<tr><td><span class="badge b-post">${esc(e.method)}</span></td><td><code>${esc(e.path)}</code></td><td><code>${esc(e.function)}</code></td><td>${attrs(e.attributes)}</td></tr>`).join('') || '<tr><td colspan="4" class="muted">No JSON endpoints</td></tr>';
    setMain(`<h1>JSON Endpoints (${d.endpoints.length}) <button class="btn sec" onclick="renderRoutes('endpoints')">Refresh</button></h1>
      <div class="card"><table><thead><tr><th>Method</th><th>Path</th><th>Function</th><th>Attributes</th></tr></thead><tbody>${rows}</tbody></table></div>`);
    return;
  }

  if (sub === 'rpc') {
    const rows = d.serverFunctions.map(f => `<tr><td><code>${esc(f.function)}(${f.params.map(p => p.type + ' $' + p.name).join(', ')})</code></td><td>${attrs(f.attributes)}</td><td style="text-align:right"><button class="btn sec" data-fn="${esc(f.function)}" onclick="fillRpc(this.dataset.fn)">Test</button></td></tr>`).join('') || '<tr><td colspan="3" class="muted">No server functions</td></tr>';
    setMain(`<h1>Server Functions (${d.serverFunctions.length}) <button class="btn sec" onclick="renderRoutes('rpc')">Refresh</button></h1>
      <div class="card"><table><thead><tr><th>Signature</th><th>Attributes</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>`);
    return;
  }

  const rows = d.pages.map(p => `<tr><td><span class="badge b-get">GET</span></td><td><a href="${esc(p.path)}" style="color:#38bdf8">${esc(p.path)}</a></td><td><code>${esc(p.component)}</code></td><td>${attrs(p.attributes)}</td></tr>`).join('') || '<tr><td colspan="4" class="muted">No pages</td></tr>';
  setMain(`<h1>Pages (${d.pages.length}) <button class="btn sec" onclick="renderRoutes('pages')">Refresh</button></h1>
    <div class="card"><table><thead><tr><th>Method</th><th>Path</th><th>Component</th><th>Attributes</th></tr></thead><tbody>${rows}</tbody></table></div>`);
}

window.fillRpc = fn => { cache.rpcTarget = fn; renderRoutes('playground'); };
window.runRpc = async () => {
  const fn = document.getElementById('rpc-fn').value.trim();
  const out = document.getElementById('rpc-out');
  try {
    const args = JSON.parse(document.getElementById('rpc-args').value || '[]');
    const t0 = performance.now();
    const res = await fetch('/_lyn/rpc', {
      method: 'POST',
      headers: {'Content-Type':'application/json', 'X-Lyn-Rpc':'1'},
      body: JSON.stringify({fn, args})
    });
    const body = await res.json();
    out.textContent = `HTTP ${res.status} (${(performance.now() - t0).toFixed(1)} ms)\n` + JSON.stringify(body, null, 2);
  } catch (e) { out.textContent = 'Error: ' + e.message; }
};

// --- 3. AUTH & MIDDLEWARE ---
let mwFilter = 'all';
let mwDataCache = null;

async function renderAuth(sub) {
  activeSub = sub;
  const [imp, mw] = await Promise.all([api('impersonation'), api('middlewares')]);
  mwDataCache = mw;

  setSidebar(`
    <div class="side-group">Auth &amp; Identity</div>
    <button class="nav ${sub === 'impersonation' ? 'active' : ''}" onclick="renderAuth('impersonation')"><span>Account Impersonation</span><span class="nav-count">${(imp.accounts || []).length}</span></button>
    <div class="side-group">Middleware</div>
    <button class="nav ${sub === 'matrix' ? 'active' : ''}" onclick="renderAuth('matrix')"><span>Route Matrix</span><span class="nav-count">${(mw.routes || []).length}</span></button>
    <button class="nav ${sub === 'global' ? 'active' : ''}" onclick="renderAuth('global')"><span>Global Stack</span><span class="nav-count">${(mw.global || []).length}</span></button>
    <button class="nav ${sub === 'builtin' ? 'active' : ''}" onclick="renderAuth('builtin')"><span>Built-in Guards</span><span class="nav-count">${(mw.builtin || []).length}</span></button>
  `);

  if (sub === 'global') {
    const rows = (mw.global || []).map((g, i) => `<tr><td>${i + 1}</td><td><code>${esc(g)}</code></td><td><span class="badge b-get">Active</span></td></tr>`).join('')
      || '<tr><td colspan="3" class="muted">No global middlewares registered via <code>$app->use(...)</code>.</td></tr>';
    setMain(`<h1>Global HTTP Middleware Stack (${(mw.global || []).length})</h1>
      <div class="card"><table><thead><tr><th>#</th><th>Middleware</th><th>Status</th></tr></thead><tbody>${rows}</tbody></table></div>`);
    return;
  }

  if (sub === 'builtin') {
    const rows = (mw.builtin || []).map(b => `<tr><td><code>${esc(b.name)}</code></td><td><code>${esc(b.usage)}</code></td><td class="muted">${esc(b.description)}</td></tr>`).join('');
    setMain(`<h1>Built-in Middlewares &amp; Guards</h1>
      <div class="card"><table><thead><tr><th>Name</th><th>Usage</th><th>Purpose</th></tr></thead><tbody>${rows}</tbody></table></div>`);
    return;
  }

  if (sub === 'matrix') {
    setMain(`
      <h1>Route &amp; RPC Middleware Matrix (${(mw.routes || []).length})
        <div class="row">
          <button class="btn sec" onclick="setMwFilter('all')">All</button>
          <button class="btn sec" onclick="setMwFilter('protected')">Protected</button>
          <button class="btn sec" onclick="setMwFilter('public')">Public</button>
          <button class="btn sec" onclick="setMwFilter('page')">Pages</button>
          <button class="btn sec" onclick="setMwFilter('endpoint')">Endpoints</button>
          <button class="btn sec" onclick="setMwFilter('rpc')">RPC</button>
        </div>
      </h1>
      <div class="card"><table><thead><tr><th>Kind</th><th>Route / Function</th><th>Middlewares &amp; Attributes</th><th>Access</th></tr></thead><tbody id="mw-matrix-body"></tbody></table></div>`);
    renderMwMatrix();
    return;
  }

  const user = imp.currentUser;
  const userLabel = user
    ? `${esc(user.name || user.fullName || user.email || ('User #' + (user.id ?? '?')))} ${user.email ? `(${esc(user.email)})` : ''}`
    : 'Guest (not signed in)';
  const statusBadge = imp.isImpersonating
    ? '<span class="badge b-warn">IMPERSONATING</span>'
    : (user ? '<span class="badge b-get">SIGNED IN</span>' : '<span class="badge" style="background:var(--panel2);color:var(--muted)">GUEST</span>');

  const accRows = (imp.accounts || []).map(a => {
    const id = a.id ?? '';
    const email = a.email ?? '';
    const name = a.name || a.fullName || email || ('#' + id);
    const role = a.role || a.roleLabel || a.status || '—';
    const isCurrent = user && ((id !== '' && String(user.id) === String(id)) || (email !== '' && user.email === email));
    return `<tr>
      <td><code>${esc(id)}</code></td>
      <td><strong>${esc(name)}</strong>${email ? `<div class="muted" style="font-size:12px">${esc(email)}</div>` : ''}</td>
      <td><span class="badge b-attr">${esc(role)}</span></td>
      <td style="text-align:right">${isCurrent
        ? '<span class="badge b-get">Active</span>'
        : `<button class="btn sec" data-id="${esc(id)}" data-email="${esc(email)}" onclick="impersonateAccount(this.dataset.id, this.dataset.email)">Impersonate</button>`}</td>
    </tr>`;
  }).join('') || '<tr><td colspan="4" class="muted">No accounts discovered. Connect a DB with a <code>users</code> table or configure <code>Auth::configure(accountsResolver: ...)</code>.</td></tr>';

  setMain(`
    <h1>Account Impersonation (Dev Only) <div class="row">${statusBadge}${imp.isImpersonating || user ? '<button class="btn danger" onclick="stopImpersonating()">Stop Impersonating / Sign Out</button>' : ''}</div></h1>
    <div class="card">
      <div class="pad" style="border-bottom:1px solid var(--border);display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap">
        <div>Active session: <strong>${userLabel}</strong></div>
        <div class="row">
          <input id="imp-id" placeholder="User ID or email..." style="width:200px">
          <button class="btn" onclick="impersonateManual()">Impersonate</button>
        </div>
      </div>
      <table><thead><tr><th>ID</th><th>Account</th><th>Role</th><th></th></tr></thead><tbody>${accRows}</tbody></table>
    </div>`);
}

function renderMwMatrix() {
  const body = document.getElementById('mw-matrix-body');
  if (!body || !mwDataCache) return;
  const rows = (mwDataCache.routes || []).filter(r => {
    if (mwFilter === 'protected') return r.protected;
    if (mwFilter === 'public') return !r.protected;
    if (mwFilter === 'page' || mwFilter === 'endpoint' || mwFilter === 'rpc') return r.kind === mwFilter;
    return true;
  });
  body.innerHTML = rows.map(r => {
    const attrs = (r.middlewares || []).map(a => `<span class="badge b-attr">${esc(a)}</span>`).join('') || '<span class="muted">none</span>';
    const access = r.protected ? '<span class="badge b-get">Protected</span>' : '<span class="badge b-warn">Public</span>';
    return `<tr>
      <td><span class="badge ${r.kind === 'page' ? 'b-get' : 'b-post'}">${esc(r.method)}</span></td>
      <td><code>${esc(r.target)}</code><div class="muted" style="font-size:11px">${esc(r.symbol)}</div></td>
      <td>${attrs}</td>
      <td>${access}</td>
    </tr>`;
  }).join('') || '<tr><td colspan="4" class="muted">No matching routes.</td></tr>';
}

window.setMwFilter = f => { mwFilter = f; renderMwMatrix(); };
window.impersonateAccount = async (id, email) => {
  await api('impersonation/start', {method:'POST', body: JSON.stringify({id, email})});
  renderAuth('impersonation');
  refreshChrome();
};
window.impersonateManual = async () => {
  const v = document.getElementById('imp-id').value.trim();
  if (!v) return;
  const payload = v.includes('@') ? {email: v} : {id: v};
  await api('impersonation/start', {method:'POST', body: JSON.stringify(payload)});
  renderAuth('impersonation');
  refreshChrome();
};
window.stopImpersonating = async () => {
  await api('impersonation/stop', {method:'POST'});
  renderAuth('impersonation');
  refreshChrome();
};

// --- 4. DATABASE & MIGRATIONS (Sidebar lists every table directly!) ---
async function renderDb(sub) {
  activeSub = sub;
  const [t, m] = await Promise.all([api('db/tables'), api('migrations')]);
  if (!t.connected) {
    setSidebar('<div class="side-group">Database</div><div class="pad muted" style="font-size:12px">Not connected</div>');
    setMain('<h1>Database &amp; Migrations</h1><div class="card"><div class="pad muted">No database connected. Call <code>Db::connect(\'sqlite:...\')</code> in your bootstrap file.</div></div>');
    return;
  }

  const tableNav = (t.tables || []).map(tb => {
    const key = 'table:' + tb.name;
    return `<button class="nav ${sub === key ? 'active' : ''}" data-t="${esc(tb.name)}" onclick="renderDb('table:' + this.dataset.t)"><span>${esc(tb.name)}</span><span class="nav-count">${tb.rows}</span></button>`;
  }).join('');

  setSidebar(`
    <div class="side-group">Tools</div>
    <button class="nav ${sub === 'tables' ? 'active' : ''}" onclick="renderDb('tables')"><span>All Tables</span><span class="nav-count">${t.tables.length}</span></button>
    <button class="nav ${sub === 'sql' ? 'active' : ''}" onclick="renderDb('sql')"><span>SQL Runner</span></button>
    <button class="nav ${sub === 'migrations' ? 'active' : ''}" onclick="renderDb('migrations')"><span>Migrations</span><span class="nav-count">${(m.migrations || []).length}</span></button>
    <div class="side-group">Tables (${esc(t.driver)})</div>
    ${tableNav}
  `);

  if (sub.startsWith('table:')) {
    const name = sub.slice(6);
    const d = await api('db/rows?table=' + encodeURIComponent(name));
    const cols = (d.columns || []).map(c => c.name);
    const head = cols.map(c => `<th>${esc(c)}</th>`).join('');
    const body = (d.items || []).map(r => '<tr>' + cols.map(c => `<td><code>${esc(r[c])}</code></td>`).join('') + '</tr>').join('') || `<tr><td colspan="${cols.length}" class="muted">Empty table</td></tr>`;
    setMain(`
      <h1>Table: ${esc(name)} <span class="badge b-get">${d.total} rows</span></h1>
      <div class="card"><div style="overflow:auto"><table><thead><tr>${head}</tr></thead><tbody>${body}</tbody></table></div></div>`);
    return;
  }

  if (sub === 'sql') {
    setMain(`
      <h1>SQL Query Runner (${esc(t.driver)})</h1>
      <div class="card">
        <div class="card-head"><span>Query</span><label style="font-weight:400;text-transform:none"><input type="checkbox" id="sql-write"> Allow write queries</label></div>
        <div class="pad">
          <textarea id="sql-input" placeholder="SELECT * FROM members LIMIT 20"></textarea>
          <div class="row" style="margin-top:8px"><button class="btn" onclick="runSql()">Execute</button></div>
          <pre id="sql-out" style="margin-top:10px" class="muted">Results appear here...</pre>
        </div>
      </div>`);
    return;
  }

  if (sub === 'migrations') {
    const migRows = (m.migrations || []).map(r => `<tr><td><code>${esc(r.migration)}</code></td><td><span class="badge ${r.status === 'ran' ? 'b-get' : 'b-warn'}">${esc(r.status)}</span></td><td>${r.batch ?? '—'}</td><td>${esc(r.ran_at ?? '—')}</td></tr>`).join('') || '<tr><td colspan="4" class="muted">No migrations found in ' + esc(m.directory) + '</td></tr>';
    setMain(`
      <h1>Migrations <div class="row"><button class="btn" onclick="runMigrate()">Run Migrations</button><button class="btn sec" onclick="runRollback()">Rollback Last Batch</button></div></h1>
      <div class="card"><div class="card-head"><span>Directory</span><code>${esc(m.directory)}</code></div><table><thead><tr><th>File</th><th>Status</th><th>Batch</th><th>Ran At</th></tr></thead><tbody>${migRows}</tbody></table></div>`);
    return;
  }

  const tableRows = t.tables.map(tb => `<tr><td><code>${esc(tb.name)}</code></td><td>${tb.rows}</td><td>${tb.columns.map(c => `<code>${esc(c.name)}</code>`).join(', ')}</td><td style="text-align:right"><button class="btn sec" data-t="${esc(tb.name)}" onclick="renderDb('table:' + this.dataset.t)">Browse</button></td></tr>`).join('') || '<tr><td colspan="4" class="muted">No tables yet</td></tr>';
  setMain(`
    <h1>Database Tables (${esc(t.driver)}) <div class="row"><button class="btn sec" onclick="renderDb('sql')">SQL Runner</button><button class="btn" onclick="renderDb('migrations')">Migrations</button></div></h1>
    <div class="card"><table><thead><tr><th>Table</th><th>Rows</th><th>Columns</th><th></th></tr></thead><tbody>${tableRows}</tbody></table></div>`);
}

window.runSql = async () => {
  const sql = document.getElementById('sql-input').value;
  const allowWrite = document.getElementById('sql-write').checked;
  const res = await api('db/query', {method:'POST', body: JSON.stringify({sql, allowWrite})});
  document.getElementById('sql-out').textContent = JSON.stringify(res, null, 2);
};
window.runMigrate = async () => { await api('migrations/run', {method:'POST'}); renderDb('migrations'); refreshChrome(); };
window.runRollback = async () => { await api('migrations/rollback', {method:'POST'}); renderDb('migrations'); refreshChrome(); };

// --- 4B. UI LIBRARY & MODEL CRUD GENERATOR ---
async function renderUi(sub) {
  activeSub = sub;
  const d = await api('ui/catalog');
  cache.ui = d;

  setSidebar(`
    <div class="side-group">UI Library</div>
    <button class="nav ${sub === 'catalog' ? 'active' : ''}" onclick="renderUi('catalog')"><span>Built-in UI Kit</span><span class="nav-count">${(d.catalog || []).length}</span></button>
    <button class="nav ${sub === 'remote' ? 'active' : ''}" onclick="renderUi('remote')"><span>Online Explorer</span><span class="nav-count">GH</span></button>
    <button class="nav ${sub === 'crud' ? 'active' : ''}" onclick="renderUi('crud')"><span>CRUD Generator</span></button>
    <div class="side-group">Share Online</div>
    <button class="nav ${sub === 'export' ? 'active' : ''}" onclick="renderUi('export')"><span>Export Bundle</span></button>
    <button class="nav ${sub === 'install' ? 'active' : ''}" onclick="renderUi('install')"><span>Install Bundle</span></button>
    <div class="pad muted" style="font-size:11px;margin-top:8px">Target: <code>${esc(d.componentsDir)}</code></div>
  `);

  if (sub === 'remote') {
    const repo = cache.remoteRepo || 'lyn-framework/components';
    const branch = cache.remoteBranch || 'main';
    cache.remCategory = '';
    cache.remTag = '';
    setMain(`
      <h1>Online Component Explorer <a href="https://github.com/${esc(repo)}" target="_blank" class="pill" style="color:#38bdf8;font-weight:500">${esc(repo)} ↗</a></h1>
      <div class="card"><div class="pad">
        <div class="row" style="margin-bottom:10px">
          <input id="rem-repo" value="${esc(repo)}" placeholder="owner/repo" style="width:220px">
          <input id="rem-branch" value="${esc(branch)}" placeholder="main" style="width:80px">
          <select id="rem-cat" onchange="cache.remCategory = this.value; renderRemoteList()" style="min-width:150px"><option value="">All Categories</option></select>
          <input id="rem-search" placeholder="Search name, description, tags..." oninput="renderRemoteList()" style="flex:1;min-width:180px">
          <button class="btn sec" onclick="loadRemoteCatalog(true)">Refresh</button>
        </div>
        <div id="rem-tags" class="row" style="gap:6px"></div>
      </div></div>
      <div id="rem-msg"></div>
      <div id="rem-preview"></div>
      <div id="rem-list"><div class="card"><div class="pad muted">Loading components from <code>${esc(repo)}</code>...</div></div></div>`);
    loadRemoteCatalog(false);
    return;
  }

  if (sub === 'crud') {
    const tableOpts = (d.tables || []).map(t => `<option value="${esc(t)}">${esc(t)}</option>`).join('');
    setMain(`
      <h1>Model / Table CRUD Generator</h1>
      <div class="card"><div class="pad">
        <div class="row" style="margin-bottom:12px">
          <div style="flex:1;min-width:200px">
            <div class="muted" style="font-size:12px;margin-bottom:4px">Pick existing DB table (optional)</div>
            <select id="crud-table" style="width:100%" onchange="if(this.value) document.getElementById('crud-model').value = this.value">
              <option value="">— Select table to introspect —</option>
              ${tableOpts}
            </select>
          </div>
          <div style="flex:1;min-width:200px">
            <div class="muted" style="font-size:12px;margin-bottom:4px">Model or Table Name</div>
            <input id="crud-model" placeholder="e.g. Product or store_products" style="width:100%">
          </div>
        </div>
        <div style="margin-bottom:12px">
          <div class="muted" style="font-size:12px;margin-bottom:4px">Fields override (leave blank to introspect Model / SQLite columns)</div>
          <input id="crud-fields" placeholder="title:string,price:float,category:string,notes:string:nullable" style="width:100%">
        </div>
        <div class="row" style="margin-bottom:14px">
          <label><input type="checkbox" id="crud-virtual"> VirtualList mode (10,000+ rows)</label>
          <label><input type="checkbox" id="crud-auth"> Protect with <code>#[Auth]</code></label>
          <label><input type="checkbox" id="crud-force"> Overwrite if exists</label>
        </div>
        <button class="btn" onclick="generateCrudUi()">Generate CRUD Page</button>
        <pre id="crud-out" style="margin-top:12px" class="muted">Generated file path and live route will appear here...</pre>
      </div></div>`);
    return;
  }

  if (sub === 'export') {
    const fileOpts = (d.files || []).map(f => `<option value="${esc(f)}">${esc(f)}</option>`).join('');
    setMain(`
      <h1>Export Shareable UI Bundle (<code>.lyn-ui.json</code>)</h1>
      <div class="card"><div class="pad">
        <div class="row" style="margin-bottom:10px">
          <select id="exp-file" style="flex:1;min-width:240px">${fileOpts}</select>
          <input id="exp-name" placeholder="Bundle name (optional)" style="width:180px">
          <input id="exp-ver" value="1.0.0" placeholder="Version" style="width:90px">
        </div>
        <div class="row" style="margin-bottom:12px">
          <input id="exp-author" placeholder="Author / GitHub handle" style="width:200px">
          <input id="exp-desc" placeholder="Short description for online UI libraries" style="flex:1;min-width:220px">
          <button class="btn" onclick="exportBundleUi()">Export JSON</button>
        </div>
        <pre id="exp-out" class="muted">Shareable lyn-ui/v1 JSON bundle will appear here...</pre>
      </div></div>`);
    return;
  }

  if (sub === 'install') {
    setMain(`
      <h1>Install Shared UI Bundle (<code>.lyn-ui.json</code>)</h1>
      <div class="card"><div class="pad">
        <div class="muted" style="font-size:12px;margin-bottom:6px">Paste any <code>lyn-ui/v1</code> JSON bundle from GitHub or an online UI library. Namespace is rewritten automatically to <code>${esc(d.componentsNamespace)}</code>.</div>
        <textarea id="inst-json" style="min-height:180px" placeholder='{"schema":"lyn-ui/v1","name":"MyCard","source":"<?php ..."}'></textarea>
        <div class="row" style="margin-top:10px">
          <label><input type="checkbox" id="inst-force"> Overwrite if exists</label>
          <button class="btn" onclick="installBundleUi()">Install Component</button>
        </div>
        <pre id="inst-out" style="margin-top:10px" class="muted">Installation result will appear here...</pre>
      </div></div>`);
    return;
  }

  const cards = (d.catalog || []).map(c => {
    const tags = (c.tags || []).map(t => `<span class="badge b-attr">${esc(t)}</span>`).join('');
    return `<div class="card" style="margin-bottom:12px"><div class="pad" style="display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap">
      <div style="flex:1;min-width:240px">
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px">
          <strong style="font-size:15px">${esc(c.name)}</strong>
          <span class="badge b-post">v${esc(c.version)}</span>
          ${c.installed ? '<span class="badge b-get">Installed</span>' : ''}
        </div>
        <div class="muted" style="font-size:13px;margin-bottom:8px">${esc(c.description)}</div>
        <div>${tags}</div>
      </div>
      <div>
        <button class="btn ${c.installed ? 'sec' : ''}" data-name="${esc(c.name)}" data-force="${c.installed ? '1' : '0'}" onclick="addUiComponent(this.dataset.name, this.dataset.force === '1')">
          ${c.installed ? 'Reinstall' : '+ Add to Project'}
        </button>
      </div>
    </div></div>`;
  }).join('');

  setMain(`
    <h1>Shareable UI Kit <span class="muted" style="font-size:13px;font-weight:400">Installs into <code>${esc(d.componentsDir)}</code> (${esc(d.componentsNamespace)})</span></h1>
    <div id="ui-msg"></div>
    ${cards}`);
}

window.loadRemoteCatalog = async (refresh = false) => {
  const repo = (document.getElementById('rem-repo')?.value || 'lyn-framework/components').trim();
  const branch = (document.getElementById('rem-branch')?.value || 'main').trim();
  cache.remoteRepo = repo;
  cache.remoteBranch = branch;
  const box = document.getElementById('rem-list');
  try {
    const res = await api(`ui/remote?repo=${encodeURIComponent(repo)}&branch=${encodeURIComponent(branch)}&refresh=${refresh ? '1' : '0'}`);
    if (res.error) {
      box.innerHTML = `<div class="card" style="border-left:3px solid var(--err)"><div class="pad" style="color:#fda4af">${esc(res.error)}</div></div>`;
      return;
    }
    cache.remoteData = res;
    renderRemoteList();
  } catch (e) {
    box.innerHTML = `<div class="card" style="border-left:3px solid var(--err)"><div class="pad" style="color:#fda4af">${esc(e.message)}</div></div>`;
  }
};

window.renderRemoteList = () => {
  const box = document.getElementById('rem-list');
  const d = cache.remoteData;
  if (!box || !d) return;

  const catSel = document.getElementById('rem-cat');
  if (catSel) {
    const curCat = cache.remCategory || '';
    const cats = d.categories || [];
    catSel.innerHTML = '<option value="">All Categories</option>' + cats.map(c => `<option value="${esc(c)}" ${c === curCat ? 'selected' : ''}>${esc(c)}</option>`).join('');
  }

  const tagsEl = document.getElementById('rem-tags');
  if (tagsEl) {
    const allTags = d.tags || [];
    const activeTag = cache.remTag || '';
    tagsEl.innerHTML = allTags.length
      ? '<span class="muted" style="font-size:12px">Tags:</span>'
        + (activeTag ? '<button class="btn sec" style="padding:3px 8px;font-size:11px" onclick="cache.remTag=\'\';renderRemoteList()">Clear tag ✕</button>' : '')
        + allTags.map(t => `<button class="btn ${t === activeTag ? '' : 'sec'}" style="padding:3px 8px;font-size:11px" data-tag="${esc(t)}" onclick="cache.remTag=(cache.remTag===this.dataset.tag?\'\':this.dataset.tag);renderRemoteList()">#${esc(t)}</button>`).join('')
      : '';
  }

  const q = (document.getElementById('rem-search')?.value || '').trim().toLowerCase();
  const selCat = cache.remCategory || '';
  const selTag = (cache.remTag || '').toLowerCase();
  const items = (d.items || []).filter(it => {
    if (selCat && it.category !== selCat) return false;
    if (selTag && !(it.tags || []).map(x => String(x).toLowerCase()).includes(selTag)) return false;
    if (!q) return true;
    return [it.name, it.description, it.category, ...(it.tags || [])].join(' ').toLowerCase().includes(q);
  });
  if (d.empty || !items.length) {
    box.innerHTML = `<div class="card"><div class="pad">
      <div style="margin-bottom:8px"><strong>${d.empty ? `No components published in ${esc(d.repo)} yet.` : 'No components match your filter.'}</strong></div>
      <div class="muted" style="font-size:13px;margin-bottom:10px">Organize components by category under <code>components/&lt;Category&gt;/&lt;Name&gt;/</code> with separate <code>component/</code>, <code>demo/</code>, <code>docs/</code>, and <code>faq/</code> folders (plus an optional root <code>registry.json</code>), push to <code>https://github.com/${esc(d.repo)}</code>, and click <strong>Refresh</strong>:</div>
      <pre>components/
  Overlay/
    Modal/
      component/Modal.lyn
      demo/Demo.lyn
      docs/README.md
      faq/FAQ.md

// registry.json (optional metadata)
{
  "components": [
    {
      "name": "Modal",
      "version": "1.0.0",
      "category": "Overlay",
      "description": "Accessible dialog modal",
      "tags": ["modal", "dialog", "a11y"],
      "file": "components/Overlay/Modal/component/Modal.lyn",
      "demo": "components/Overlay/Modal/demo/Demo.lyn",
      "docs": "components/Overlay/Modal/docs/README.md",
      "faq": "components/Overlay/Modal/faq/FAQ.md"
    }
  ]
}</pre>
    </div></div>`;
    return;
  }
  box.innerHTML = items.map(c => {
    const idx = (d.items || []).indexOf(c);
    const tags = (c.tags || []).map(t => `<button class="badge b-attr" style="border:none;cursor:pointer" data-tag="${esc(t)}" onclick="cache.remTag=this.dataset.tag;renderRemoteList()">#${esc(t)}</button>`).join('');
    return `<div class="card" style="margin-bottom:12px"><div class="pad" style="display:flex;justify-content:space-between;align-items:flex-start;gap:14px;flex-wrap:wrap">
      <div style="flex:1;min-width:240px">
        <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px">
          <strong style="font-size:15px">${esc(c.name)}</strong>
          <span class="badge b-post">v${esc(c.version)}</span>
          <button class="badge" style="background:var(--panel2);color:var(--muted);border:none;cursor:pointer" data-cat="${esc(c.category)}" onclick="cache.remCategory=this.dataset.cat;renderRemoteList()">${esc(c.category)}</button>
          ${c.installed ? '<span class="badge b-get">Installed</span>' : ''}
        </div>
        <div class="muted" style="font-size:13px;margin-bottom:8px">${esc(c.description)}</div>
        <div>${tags} <code class="muted" style="font-size:11px;margin-left:6px">${esc(c.file)}</code></div>
      </div>
      <div class="row">
        <button class="btn sec" data-idx="${idx}" onclick="inspectRemoteComponent(+this.dataset.idx, 'file')">Source</button>
        ${c.demo ? `<button class="btn sec" data-idx="${idx}" onclick="inspectRemoteComponent(+this.dataset.idx, 'demo')">Demo</button>` : ''}
        ${c.docs ? `<button class="btn sec" data-idx="${idx}" onclick="inspectRemoteComponent(+this.dataset.idx, 'docs')">Docs</button>` : ''}
        ${c.faq ? `<button class="btn sec" data-idx="${idx}" onclick="inspectRemoteComponent(+this.dataset.idx, 'faq')">FAQ</button>` : ''}
        <button class="btn ${c.installed ? 'sec' : ''}" data-file="${esc(c.file)}" data-force="${c.installed ? '1' : '0'}" onclick="installRemoteComponent(this.dataset.file, this.dataset.force === '1')">
          ${c.installed ? 'Reinstall' : '+ Install'}
        </button>
      </div>
    </div></div>`;
  }).join('');
};

window.inspectRemoteComponent = async (idx, section = 'file') => {
  const item = (cache.remoteData?.items || [])[idx];
  if (!item) return;
  const targetFile = item[section] || item.file;
  const repo = cache.remoteRepo || 'lyn-framework/components';
  const branch = cache.remoteBranch || 'main';
  const box = document.getElementById('rem-preview');
  box.innerHTML = '<div class="card"><div class="pad muted">Fetching ' + esc(targetFile) + '...</div></div>';
  const res = await api(`ui/remote/preview?file=${encodeURIComponent(targetFile)}&repo=${encodeURIComponent(repo)}&branch=${encodeURIComponent(branch)}`);
  if (res.error) {
    box.innerHTML = `<div class="card" style="border-left:3px solid var(--err)"><div class="pad" style="color:#fda4af">${esc(res.error)}</div></div>`;
    return;
  }
  const tabs = [
    ['file', 'Component'],
    ...(item.demo ? [['demo', 'Demo']] : []),
    ...(item.docs ? [['docs', 'Docs']] : []),
    ...(item.faq ? [['faq', 'FAQ']] : []),
  ].map(([k, label]) => `<button class="btn ${k === section ? '' : 'sec'}" data-idx="${idx}" data-sec="${k}" onclick="inspectRemoteComponent(+this.dataset.idx, this.dataset.sec)">${label}</button>`).join('');

  box.innerHTML = `<div class="card">
    <div class="card-head">
      <span>${esc(item.name)} — <code>${esc(res.file)}</code></span>
      <div class="row">${tabs}<button class="btn sec" onclick="document.getElementById('rem-preview').innerHTML=''">Close</button></div>
    </div>
    <div class="pad"><pre>${esc(res.source)}</pre></div>
  </div>`;
};

window.installRemoteComponent = async (file, force) => {
  const repo = cache.remoteRepo || 'lyn-framework/components';
  const branch = cache.remoteBranch || 'main';
  const res = await api('ui/remote/install', {method:'POST', body: JSON.stringify({file, repo, branch, force})});
  const msg = document.getElementById('rem-msg');
  msg.innerHTML = res.ok
    ? `<div class="card" style="border-left:3px solid var(--ok)"><div class="pad" style="color:#6ee7b7">Installed <code>${esc(res.path)}</code> (${esc(res.namespace)})</div></div>`
    : `<div class="card" style="border-left:3px solid var(--err)"><div class="pad" style="color:#fda4af">${esc(res.error)}</div></div>`;
  if (res.ok) loadRemoteCatalog(false);
};

window.addUiComponent = async (name, force) => {
  const res = await api('ui/add', {method:'POST', body: JSON.stringify({name, force})});
  const msg = document.getElementById('ui-msg');
  if (msg) {
    msg.innerHTML = res.ok
      ? `<div class="card" style="border-left:3px solid var(--ok)"><div class="pad" style="color:#6ee7b7">Installed <code>${esc(res.path)}</code> (${esc(res.namespace)})</div></div>`
      : `<div class="card" style="border-left:3px solid var(--err)"><div class="pad" style="color:#fda4af">${esc(res.error)}</div></div>`;
  }
  renderUi('catalog');
};
window.generateCrudUi = async () => {
  const out = document.getElementById('crud-out');
  const res = await api('ui/crud', {method:'POST', body: JSON.stringify({
    model: document.getElementById('crud-model').value,
    fields: document.getElementById('crud-fields').value,
    virtual: document.getElementById('crud-virtual').checked,
    auth: document.getElementById('crud-auth').checked,
    force: document.getElementById('crud-force').checked,
  })});
  out.textContent = JSON.stringify(res, null, 2);
  refreshChrome();
};
window.exportBundleUi = async () => {
  const out = document.getElementById('exp-out');
  const res = await api('ui/export', {method:'POST', body: JSON.stringify({
    file: document.getElementById('exp-file').value,
    name: document.getElementById('exp-name').value,
    version: document.getElementById('exp-ver').value,
    author: document.getElementById('exp-author').value,
    description: document.getElementById('exp-desc').value,
  })});
  out.textContent = res.ok ? JSON.stringify(res.bundle, null, 2) : ('Error: ' + res.error);
};
window.installBundleUi = async () => {
  const out = document.getElementById('inst-out');
  const res = await api('ui/install', {method:'POST', body: JSON.stringify({
    bundle: document.getElementById('inst-json').value,
    force: document.getElementById('inst-force').checked,
  })});
  out.textContent = JSON.stringify(res, null, 2);
};

// --- 5. PROFILER & SQL (Full Request Inspector: context, params, headers, response, SQL) ---
async function renderProfiler(sub) {
  activeSub = sub;
  const d = await api('profiler');
  const all = d.entries || [];
  cache.profiler = all;
  const withSql = all.filter(e => (e.queryCount || 0) > 0);
  const errs = all.filter(e => e.status >= 400 || e.error);
  const rpcs = all.filter(e => String(e.uri || '').includes('/_lyn/rpc'));

  const recentNav = all.slice(0, 15).map(e => {
    const key = 'req:' + e.id;
    const cls = e.status >= 500 ? 'b-err' : (e.status >= 400 ? 'b-warn' : 'b-get');
    return `<button class="nav ${sub === key ? 'active' : ''}" data-id="${esc(e.id)}" onclick="renderProfiler('req:' + this.dataset.id)" title="${esc(e.method + ' ' + e.uri)}">
      <span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><span class="badge ${cls}" style="margin-right:5px">${e.status}</span>${esc(e.path || e.uri)}</span>
      <span class="nav-count">${e.durationMs}ms</span>
    </button>`;
  }).join('');

  setSidebar(`
    <div class="side-group">Filters</div>
    <button class="nav ${sub === 'all' ? 'active' : ''}" onclick="renderProfiler('all')"><span>All Requests</span><span class="nav-count">${all.length}</span></button>
    <button class="nav ${sub === 'sql' ? 'active' : ''}" onclick="renderProfiler('sql')"><span>With SQL</span><span class="nav-count">${withSql.length}</span></button>
    <button class="nav ${sub === 'errors' ? 'active' : ''}" onclick="renderProfiler('errors')"><span>Errors (4xx/5xx)</span><span class="nav-count">${errs.length}</span></button>
    <button class="nav ${sub === 'rpc' ? 'active' : ''}" onclick="renderProfiler('rpc')"><span>RPC Calls</span><span class="nav-count">${rpcs.length}</span></button>
    <div class="side-group">Recent Requests</div>
    ${recentNav || '<div class="pad muted" style="font-size:12px">None yet</div>'}
    <div class="side-foot">
      <button class="btn danger" style="width:100%" onclick="clearProfiler()">Clear Profiler</button>
    </div>
  `);

  if (sub.startsWith('req:')) {
    const id = sub.slice(4);
    const e = all.find(x => x.id === id);
    if (!e) {
      setMain('<h1>Request not found</h1><div class="card"><div class="pad muted">This request is no longer in the buffer.</div></div>');
      return;
    }
    const cls = e.status >= 500 ? 'b-err' : (e.status >= 400 ? 'b-warn' : 'b-get');
    const kvTable = obj => {
      const entries = Object.entries(obj || {});
      if (!entries.length) return '<div class="pad muted">None</div>';
      return '<table><tbody>' + entries.map(([k, v]) => `<tr><td style="width:200px"><code>${esc(k)}</code></td><td><code>${esc(typeof v === 'object' && v !== null ? JSON.stringify(v) : v)}</code></td></tr>`).join('') + '</tbody></table>';
    };
    const qRows = (e.queries || []).map((q, i) => `<tr><td>${i + 1}</td><td><code>${esc(q.sql)}</code>${q.bindings && q.bindings.length ? `<div class="muted" style="font-size:11px;margin-top:3px">Bindings: <code>${esc(JSON.stringify(q.bindings))}</code></div>` : ''}</td><td>${q.rows}</td><td>${q.durationMs} ms</td></tr>`).join('')
      || '<tr><td colspan="4" class="muted">No SQL queries executed.</td></tr>';

    const ctx = e.context || {};
    const route = e.route || {};
    const params = e.params || {};
    const resp = e.response || {};

    setMain(`
      <h1><span><span class="badge ${cls}" style="margin-right:8px">${e.status}</span>${esc(e.method)} ${esc(e.uri)}</span>
        <button class="btn sec" onclick="renderProfiler('all')">← All Requests</button>
      </h1>
      ${e.error ? `<div class="card" style="border-left:3px solid var(--err)"><div class="pad" style="color:#fda4af"><strong>Error:</strong> ${esc(e.error)}</div></div>` : ''}
      <div class="grid">
        <div class="stat"><div class="label">Duration</div><div class="val">${e.durationMs} ms</div></div>
        <div class="stat"><div class="label">SQL Queries</div><div class="val">${e.queryCount} <span class="muted" style="font-size:13px">(${e.totalSqlMs ?? 0}ms)</span></div></div>
        <div class="stat"><div class="label">Memory Peak</div><div class="val">${e.memoryMb ?? '—'} MB</div></div>
        <div class="stat"><div class="label">Response Size</div><div class="val">${resp.size ?? 0} B</div></div>
        <div class="stat"><div class="label">Client IP</div><div class="val" style="font-size:16px">${esc(e.ip || '—')}</div></div>
      </div>
      <div class="card"><div class="card-head"><span>Context &amp; Route</span>${ctx.isImpersonating ? '<span class="badge b-warn">IMPERSONATING</span>' : ''}</div>
        ${kvTable({
          'Route Kind': route.kind || '—',
          'Route Pattern': route.pattern || '—',
          'Handler': route.handler || '—',
          'Active User': ctx.user ? ctx.user : 'Guest',
          'Lyn Context': ctx.values && Object.keys(ctx.values).length ? ctx.values : '(empty)',
        })}
      </div>
      <div class="card"><div class="card-head"><span>Route &amp; Query Params</span></div>
        ${kvTable({ ...(params.route || {}), ...(params.query || {}) })}
      </div>
      ${params.body !== null && params.body !== undefined ? `<div class="card"><div class="card-head"><span>Request Payload / RPC Args (secrets redacted)</span></div><div class="pad"><pre>${esc(typeof params.body === 'string' ? params.body : JSON.stringify(params.body, null, 2))}</pre></div></div>` : ''}
      <div class="card"><div class="card-head"><span>SQL Queries (${e.queryCount})</span><span>Total: ${e.totalSqlMs ?? 0} ms</span></div>
        <table><thead><tr><th>#</th><th>Query &amp; Bindings</th><th>Rows</th><th>Time</th></tr></thead><tbody>${qRows}</tbody></table>
      </div>
      <div class="card"><div class="card-head"><span>Request Headers (sensitive redacted)</span></div>${kvTable(e.headers)}</div>
      <div class="card"><div class="card-head"><span>Response Headers &amp; Preview</span><span>${resp.size ?? 0} bytes</span></div>
        ${kvTable(resp.headers)}
        ${resp.preview ? `<div class="pad" style="border-top:1px solid var(--border)"><pre>${esc(typeof resp.preview === 'string' ? resp.preview : JSON.stringify(resp.preview, null, 2))}</pre></div>` : ''}
      </div>`);
    return;
  }

  const list = sub === 'sql' ? withSql : (sub === 'errors' ? errs : (sub === 'rpc' ? rpcs : all));
  const rows = list.map(e => {
    const cls = e.status >= 500 ? 'b-err' : (e.status >= 400 ? 'b-warn' : 'b-get');
    const handler = e.route && e.route.handler ? `<div class="muted" style="font-size:11px">${esc(e.route.kind + ': ' + e.route.handler)}</div>` : '';
    const who = e.context && e.context.user ? `<span class="badge b-attr">${esc(e.context.user.email || e.context.user.name || ('#' + e.context.user.id))}</span>` : '<span class="muted">Guest</span>';
    return `<tr>
      <td>${esc(e.time)}</td>
      <td><span class="badge ${cls}">${e.status}</span></td>
      <td><code>${esc(e.method)} ${esc(e.uri)}</code>${handler}${e.error ? `<div style="color:var(--err);margin-top:3px;font-size:12px">${esc(e.error)}</div>` : ''}</td>
      <td>${who}</td>
      <td>${e.durationMs} ms</td>
      <td>${e.queryCount}</td>
      <td style="text-align:right"><button class="btn sec" data-id="${esc(e.id)}" onclick="renderProfiler('req:' + this.dataset.id)">Inspect</button></td>
    </tr>`;
  }).join('') || '<tr><td colspan="7" class="muted">No matching requests recorded.</td></tr>';

  setMain(`
    <h1>Requests &amp; SQL Profiler <div class="row"><button class="btn sec" onclick="renderProfiler('${esc(sub)}')">Refresh</button><button class="btn danger" onclick="clearProfiler()">Clear</button></div></h1>
    <div class="card"><table><thead><tr><th>Time</th><th>Status</th><th>Request &amp; Handler</th><th>User</th><th>Time</th><th>SQL</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>`);
}
window.clearProfiler = async () => { await api('profiler/clear', {method:'POST'}); renderProfiler('all'); };

// --- 6. DIAGNOSTICS ---
async function renderDiagnostics() {
  const d = await api('diagnostics');
  const cnt = (d.problems || []).length;
  setSidebar(`
    <div class="side-group">Diagnostics</div>
    <button class="nav active" onclick="renderDiagnostics()"><span>lyn check</span><span class="nav-count">${cnt}</span></button>
    <div class="pad muted" style="font-size:12px">Checked ${d.files} file(s).</div>
  `);
  const rows = (d.problems || []).map(p => `<tr><td><code>${esc(p.file)}:${p.line}:${p.column}</code></td><td>${esc(p.message)}</td></tr>`).join('')
    || '<tr><td colspan="2" style="color:var(--ok)">✓ No problems found across ' + d.files + ' file(s).</td></tr>';
  setMain(`
    <h1>Diagnostics (lyn check) <button class="btn sec" onclick="renderDiagnostics()">Re-check</button></h1>
    <div class="card"><table><thead><tr><th>Location</th><th>Message</th></tr></thead><tbody>${rows}</tbody></table></div>`);
}

renderOverview('summary');
refreshChrome();
</script>
</body>
</html>
HTML;
    }
}
