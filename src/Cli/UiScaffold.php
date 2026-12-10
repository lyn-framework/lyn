<?php

declare(strict_types=1);

namespace Lyn\Cli;

use Lyn\Db\Db;
use Lyn\Db\Model;
use Lyn\Db\Schema;
use ReflectionClass;
use RuntimeException;

/**
 * Generates full-stack, database-backed CRUD pages (with Advanced Paginated Table OR VirtualList mode)
 * directly from a Lyn ORM Model class or a `--fields` specification.
 */
final class UiScaffold
{
    /**
     * Generates a complete `.lyn` CRUD page with server functions (list/search/sort/paginate, save with validate(),
     * delete) and reactive UI.
     *
     * @param list<array{name: string, type: string, label: string, required: bool}>|null $fields
     * @return array{path: string, component: string, table: string, fields: list<array{name: string, type: string, label: string, required: bool}>}
     */
    public static function generateCrud(
        string $modelOrName,
        string $pagesDir,
        string $namespace = 'App\\Ui\\Pages',
        ?array $fields = null,
        bool $virtual = false,
        bool $auth = false,
        bool $overwrite = false,
    ): array {
        [$singular, $table, $resolvedFields] = self::introspect($modelOrName, $fields);
        $plural = self::pluralize($singular);
        $component = ucfirst($plural);
        $slug = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $singular) ?? $singular);
        $pluralSlug = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $plural) ?? $plural);

        if (!is_dir($pagesDir)) {
            mkdir($pagesDir, 0775, true);
        }
        $path = rtrim($pagesDir, '/\\') . DIRECTORY_SEPARATOR . $component . '.lyn';
        if (is_file($path) && !$overwrite) {
            throw new RuntimeException("CRUD page already exists: {$path} (pass --force to overwrite)");
        }

        $code = self::renderCrudSource(
            namespace: trim($namespace, '\\'),
            component: $component,
            singular: $singular,
            plural: $plural,
            slug: $slug,
            pluralSlug: $pluralSlug,
            table: $table,
            fields: $resolvedFields,
            virtual: $virtual,
            auth: $auth,
        );

        file_put_contents($path, $code);
        return [
            'path' => $path,
            'component' => trim($namespace, '\\') . '\\' . $component,
            'table' => $table,
            'fields' => $resolvedFields,
        ];
    }

    /** @var list<string> */
    private const ALLOWED_FIELD_TYPES = ['string', 'text', 'int', 'integer', 'float', 'number', 'bool', 'boolean', 'email'];

    /**
     * Parses `--fields="title:string,price:float,published:bool,notes:text"` into structured field specs.
     *
     * @return list<array{name: string, type: string, label: string, required: bool}>
     */
    public static function parseFields(string $spec): array
    {
        $out = [];
        foreach (explode(',', $spec) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $bits = explode(':', $part);
            $name = preg_replace('/[^A-Za-z0-9_]/', '', trim($bits[0])) ?? '';
            if ($name === '' || $name === 'id') {
                continue;
            }
            $rawType = strtolower(trim($bits[1] ?? 'string'));
            $type = in_array($rawType, self::ALLOWED_FIELD_TYPES, true) ? $rawType : 'string';
            $required = strtolower(trim($bits[2] ?? 'required')) !== 'nullable';
            $out[] = [
                'name' => $name,
                'type' => $type,
                'label' => ucwords(str_replace('_', ' ', $name)),
                'required' => $required,
            ];
        }
        return $out;
    }

    /**
     * @param list<array{name: string, type: string, label: string, required: bool}>|null $explicitFields
     * @return array{0: string, 1: string, 2: list<array{name: string, type: string, label: string, required: bool}>}
     */
    private static function introspect(string $modelOrName, ?array $explicitFields): array
    {
        $short = $modelOrName;
        if (($pos = strrpos($short, '\\')) !== false) {
            $short = substr($short, $pos + 1);
        }
        $singular = ucfirst(preg_replace('/[^A-Za-z0-9_]/', '', $short) ?? '');
        if ($singular === '' || !ctype_alpha($singular[0])) {
            throw new RuntimeException("Invalid model name: '{$modelOrName}'");
        }

        $table = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', self::pluralize($singular)));
        $fields = $explicitFields ?? [];

        if (class_exists($modelOrName) && is_subclass_of($modelOrName, Model::class)) {
            $table = $modelOrName::tableName();
            if ($fields === []) {
                $ref = new ReflectionClass($modelOrName);
                $props = $ref->getDefaultProperties();
                $fillable = is_array($props['fillable'] ?? null) ? $props['fillable'] : [];
                $hidden = is_array($props['hidden'] ?? null) ? $props['hidden'] : [];
                $casts = is_array($props['casts'] ?? null) ? $props['casts'] : [];

                if ($fillable !== []) {
                    foreach ($fillable as $col) {
                        if (in_array($col, $hidden, true)) {
                            continue;
                        }
                        $fields[] = [
                            'name' => (string) $col,
                            'type' => (string) ($casts[$col] ?? 'string'),
                            'label' => ucwords(str_replace('_', ' ', (string) $col)),
                            'required' => true,
                        ];
                    }
                } elseif (Db::hasConnection() && Schema::hasTable($table)) {
                    foreach (Schema::columns($table) as $col) {
                        if ($col['pk'] || in_array($col['name'], ['created_at', 'updated_at', 'deleted_at'], true) || in_array($col['name'], $hidden, true)) {
                            continue;
                        }
                        $fields[] = [
                            'name' => $col['name'],
                            'type' => self::sqlTypeToFieldType($col['type']),
                            'label' => ucwords(str_replace('_', ' ', $col['name'])),
                            'required' => !$col['nullable'],
                        ];
                    }
                }
            }
        } elseif ($fields === [] && Db::hasConnection() && Schema::hasTable($table)) {
            foreach (Schema::columns($table) as $col) {
                if ($col['pk'] || in_array($col['name'], ['created_at', 'updated_at', 'deleted_at'], true)) {
                    continue;
                }
                $fields[] = [
                    'name' => $col['name'],
                    'type' => self::sqlTypeToFieldType($col['type']),
                    'label' => ucwords(str_replace('_', ' ', $col['name'])),
                    'required' => !$col['nullable'],
                ];
            }
        }

        if ($fields === []) {
            $fields = [
                ['name' => 'name', 'type' => 'string', 'label' => 'Name', 'required' => true],
                ['name' => 'status', 'type' => 'string', 'label' => 'Status', 'required' => false],
            ];
        }

        return [$singular, $table, $fields];
    }

    private static function sqlTypeToFieldType(string $sqlType): string
    {
        $t = strtolower($sqlType);
        if (str_contains($t, 'int')) {
            return 'int';
        }
        if (str_contains($t, 'real') || str_contains($t, 'float') || str_contains($t, 'double') || str_contains($t, 'dec')) {
            return 'float';
        }
        if (str_contains($t, 'bool')) {
            return 'bool';
        }
        return 'string';
    }

    private static function pluralize(string $word): string
    {
        if (str_ends_with(strtolower($word), 'y') && !preg_match('/[aeiou]y$/i', $word)) {
            return substr($word, 0, -1) . 'ies';
        }
        if (str_ends_with(strtolower($word), 's')) {
            return $word;
        }
        return $word . 's';
    }

    /**
     * @param list<array{name: string, type: string, label: string, required: bool}> $fields
     */
    private static function renderCrudSource(
        string $namespace,
        string $component,
        string $singular,
        string $plural,
        string $slug,
        string $pluralSlug,
        string $table,
        array $fields,
        bool $virtual,
        bool $auth,
    ): string {
        // Strictly validate table identifier and field metadata before emitting PHP code
        Db::quoteIdentifier($table);

        $authImport = $auth ? "use Lyn\\Auth;\n" : '';
        $authAttr = $auth ? "#[Auth]\n" : '';
        $colNames = array_map(static fn (array $f): string => $f['name'], $fields);
        $sortableExport = var_export(array_merge(['id'], $colNames), true);

        $rulesLines = [];
        foreach ($fields as $f) {
            $safeType = in_array($f['type'], self::ALLOWED_FIELD_TYPES, true) ? $f['type'] : 'string';
            $r = [];
            $r[] = $f['required'] ? 'required' : 'nullable';
            $r[] = match ($safeType) {
                'int', 'integer' => 'int',
                'float', 'number' => 'numeric',
                'bool', 'boolean' => 'bool',
                'email' => 'email',
                default => 'string',
            };
            $rulesLines[] = '        ' . var_export($f['name'], true) . ' => ' . var_export(implode('|', $r), true) . ',';
        }
        $rulesCode = implode("\n", $rulesLines);

        $columnsPhp = [];
        foreach ($fields as $f) {
            $safeType = in_array($f['type'], self::ALLOWED_FIELD_TYPES, true) ? $f['type'] : 'string';
            $columnsPhp[] = '        ['
                . "'key' => " . var_export($f['name'], true) . ', '
                . "'label' => " . var_export($f['label'], true) . ', '
                . "'type' => " . var_export($safeType, true)
                . '],';
        }
        $columnsCode = implode("\n", $columnsPhp);

        $listFn = "list_{$pluralSlug}";
        $saveFn = "save_{$slug}";
        $deleteFn = "delete_{$slug}";

        $bodySection = $virtual
            ? <<<PHP
            <div style="display:flex;padding:8px 14px;border-bottom:1px solid #e2e8f0;background:#f8fafc;font-weight:600;color:#475569;font-size:13px">
                <div style="width:64px">ID</div>
                {array_map(fn (array \$c) => <div key={\$c['key']} style="flex:1">{\$c['label']}</div>, \$columns)}
                <div style="width:130px;text-align:right">Actions</div>
            </div>
            <div
                onScroll={(e) => \$vTop = (int) floor(e.target.scrollTop / 42)}
                style="height:420px;overflow-y:auto;position:relative"
            >
                <div style={'height:' . (count(\$items) * 42) . 'px;position:relative'}>
                    <div style={'transform:translateY(' . (max(0, \$vTop - 5) * 42) . 'px)'}>
                        {array_map(fn (array \$row) => (
                            <div key={\$row['id']} style="height:42px;display:flex;align-items:center;padding:0 14px;border-bottom:1px solid #f1f5f9;font-size:13px">
                                <div style="width:64px;color:#64748b">#{\$row['id']}</div>
                                {array_map(fn (array \$c) => <div key={\$c['key']} style="flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">{(string) (\$row[\$c['key']] ?? '')}</div>, \$columns)}
                                <div style="width:130px;text-align:right">
                                    <button onClick={() => { \$editingId = (int) \$row['id']; \$draft = \$row; \$error = ''; \$showForm = true; }} style="padding:4px 8px;border:1px solid #cbd5e1;border-radius:5px;background:#fff;cursor:pointer;margin-right:4px">Edit</button>
                                    <button onClick={() => { {$deleteFn}((int) \$row['id']); \$res = {$listFn}(\$search, \$sortBy, \$sortDir, 1, 500); \$items = \$res['items']; \$total = \$res['total']; }} style="padding:4px 8px;border:1px solid #fecdd3;border-radius:5px;background:#fff1f2;color:#be123c;cursor:pointer">Delete</button>
                                </div>
                            </div>
                        ), array_slice(\$items, max(0, \$vTop - 5), 22))}
                    </div>
                </div>
            </div>
PHP
            : <<<PHP
            <div style="overflow-x:auto">
                <table style="width:100%;border-collapse:collapse;font-size:13px">
                    <thead>
                        <tr style="background:#f8fafc;border-bottom:1px solid #e2e8f0">
                            <th onClick={() => { \$sortDir = (\$sortBy === 'id' && \$sortDir === 'ASC') ? 'DESC' : 'ASC'; \$sortBy = 'id'; \$res = {$listFn}(\$search, \$sortBy, \$sortDir, 1, \$perPage); \$items = \$res['items']; \$total = \$res['total']; \$page = 1; \$lastPage = \$res['lastPage']; }} style="padding:10px 14px;text-align:left;cursor:pointer;color:#475569">ID{\$sortBy === 'id' ? (\$sortDir === 'ASC' ? ' ▲' : ' ▼') : ''}</th>
                            {array_map(fn (array \$c) => (
                                <th key={\$c['key']} onClick={() => { \$sortDir = (\$sortBy === \$c['key'] && \$sortDir === 'ASC') ? 'DESC' : 'ASC'; \$sortBy = \$c['key']; \$res = {$listFn}(\$search, \$sortBy, \$sortDir, 1, \$perPage); \$items = \$res['items']; \$total = \$res['total']; \$page = 1; \$lastPage = \$res['lastPage']; }} style="padding:10px 14px;text-align:left;cursor:pointer;color:#475569">{\$c['label']}{\$sortBy === \$c['key'] ? (\$sortDir === 'ASC' ? ' ▲' : ' ▼') : ''}</th>
                            ), \$columns)}
                            <th style="padding:10px 14px;text-align:right;color:#475569">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        {count(\$items) === 0
                            ? <tr><td colspan={count(\$columns) + 2} style="padding:24px;text-align:center;color:#64748b">No {$plural} found.</td></tr>
                            : array_map(fn (array \$row) => (
                                <tr key={\$row['id']} style="border-bottom:1px solid #f1f5f9">
                                    <td style="padding:10px 14px;color:#64748b">#{\$row['id']}</td>
                                    {array_map(fn (array \$c) => <td key={\$c['key']} style="padding:10px 14px">{(string) (\$row[\$c['key']] ?? '')}</td>, \$columns)}
                                    <td style="padding:10px 14px;text-align:right;white-space:nowrap">
                                        <button onClick={() => { \$editingId = (int) \$row['id']; \$draft = \$row; \$error = ''; \$showForm = true; }} style="padding:4px 9px;border:1px solid #cbd5e1;border-radius:5px;background:#fff;cursor:pointer;margin-right:6px">Edit</button>
                                        <button onClick={() => { {$deleteFn}((int) \$row['id']); \$res = {$listFn}(\$search, \$sortBy, \$sortDir, \$page, \$perPage); \$items = \$res['items']; \$total = \$res['total']; \$lastPage = \$res['lastPage']; }} style="padding:4px 9px;border:1px solid #fecdd3;border-radius:5px;background:#fff1f2;color:#be123c;cursor:pointer">Delete</button>
                                    </td>
                                </tr>
                            ), \$items)}
                    </tbody>
                </table>
            </div>
            <div style="display:flex;align-items:center;justify-content:space-between;padding:10px 16px;border-top:1px solid #e2e8f0;background:#f8fafc;font-size:13px">
                <span style="color:#64748b">{\$total} total</span>
                <div style="display:flex;gap:8px;align-items:center">
                    <button disabled={\$page <= 1} onClick={() => { \$next = max(1, \$page - 1); \$res = {$listFn}(\$search, \$sortBy, \$sortDir, \$next, \$perPage); \$items = \$res['items']; \$total = \$res['total']; \$page = \$res['page']; \$lastPage = \$res['lastPage']; }} style="padding:5px 10px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;cursor:pointer">Prev</button>
                    <span>Page <strong>{\$page}</strong> / {\$lastPage}</span>
                    <button disabled={\$page >= \$lastPage} onClick={() => { \$next = min(\$lastPage, \$page + 1); \$res = {$listFn}(\$search, \$sortBy, \$sortDir, \$next, \$perPage); \$items = \$res['items']; \$total = \$res['total']; \$page = \$res['page']; \$lastPage = \$res['lastPage']; }} style="padding:5px 10px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;cursor:pointer">Next</button>
                </div>
            </div>
PHP;

        $initialPerPage = $virtual ? 500 : 15;
        $vTopState = $virtual ? "    \$vTop = state(0);\n" : '';

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

{$authImport}use Lyn\Db\Db;
use Lyn\Page;
use Lyn\RateLimit;

{$authAttr}function {$listFn}(string \$search = '', string \$sortBy = 'id', string \$sortDir = 'DESC', int \$page = 1, int \$perPage = {$initialPerPage}): array
{
    \$allowedSort = {$sortableExport};
    \$col = in_array(\$sortBy, \$allowedSort, true) ? \$sortBy : 'id';
    \$dir = strtoupper(\$sortDir) === 'ASC' ? 'ASC' : 'DESC';

    \$q = Db::table('{$table}');
    \$needle = trim(\$search);
    if (\$needle !== '') {
        \$like = '%' . \$needle . '%';
        \$q = \$q->where(static function (\$sub) use (\$like, \$allowedSort) {
            \$first = true;
            foreach (\$allowedSort as \$c) {
                if (\$c === 'id') {
                    continue;
                }
                \$sub = \$first ? \$sub->where(\$c, 'LIKE', \$like) : \$sub->orWhere(\$c, 'LIKE', \$like);
                \$first = false;
            }
            return \$sub;
        });
    }

    return \$q->orderBy(\$col, \$dir)->paginate(\$perPage, \$page);
}

{$authAttr}#[RateLimit(max: 60, decaySeconds: 60)]
function {$saveFn}(array \$input): array
{
    \$clean = validate(\$input, [
{$rulesCode}
    ]);

    \$id = isset(\$input['id']) ? (int) \$input['id'] : 0;
    if (\$id > 0) {
        Db::table('{$table}')->where('id', \$id)->update(\$clean);
        return Db::table('{$table}')->find(\$id) ?? (['id' => \$id] + \$clean);
    }

    \$newId = Db::table('{$table}')->insertGetId(\$clean);
    return Db::table('{$table}')->find((int) \$newId) ?? (['id' => (int) \$newId] + \$clean);
}

{$authAttr}#[RateLimit(max: 30, decaySeconds: 60)]
function {$deleteFn}(int \$id): bool
{
    return Db::table('{$table}')->where('id', \$id)->delete() > 0;
}

{$authAttr}function {$component}(): mixed
{
    Page::title('{$plural}');
    \$columns = [
{$columnsCode}
    ];

    \$initial = {$listFn}('', 'id', 'DESC', 1, {$initialPerPage});
    \$items = state(\$initial['items']);
    \$total = state(\$initial['total']);
    \$page = state(\$initial['page']);
    \$lastPage = state(\$initial['lastPage']);
    \$perPage = state({$initialPerPage});
    \$search = state('');
    \$sortBy = state('id');
    \$sortDir = state('DESC');
    \$showForm = state(false);
    \$editingId = state(0);
    \$draft = state([]);
    \$error = state('');
{$vTopState}
    return (
        <main style="max-width:1040px;margin:32px auto;padding:0 16px;font:14px/1.5 ui-sans-serif,system-ui,sans-serif">
            <section style="border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;background:#fff;color:#0f172a">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:14px 16px;border-bottom:1px solid #e2e8f0;background:#f8fafc">
                    <h1 style="margin:0;font-size:18px">{$plural}</h1>
                    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                        <input
                            type="search"
                            value={\$search}
                            placeholder="Search {$plural}..."
                            onInput={(e) => {
                                \$search = e.target.value;
                                \$res = {$listFn}(\$search, \$sortBy, \$sortDir, 1, \$perPage);
                                \$items = \$res['items'];
                                \$total = \$res['total'];
                                \$page = \$res['page'];
                                \$lastPage = \$res['lastPage'];
                            }}
                            style="padding:6px 10px;border:1px solid #cbd5e1;border-radius:6px;font:13px inherit;min-width:200px"
                        />
                        <button
                            onClick={() => { \$editingId = 0; \$draft = []; \$error = ''; \$showForm = true; }}
                            style="padding:7px 13px;border:none;border-radius:6px;background:#10b981;color:#fff;font-weight:600;cursor:pointer"
                        >+ New {$singular}</button>
                    </div>
                </div>

                {\$showForm ? (
                    <div style="padding:14px 16px;border-bottom:1px solid #e2e8f0;background:#f0fdf4">
                        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
                            <strong>{\$editingId > 0 ? ('Edit {$singular} #' . \$editingId) : 'New {$singular}'}</strong>
                            <button onClick={() => \$showForm = false} style="background:none;border:none;cursor:pointer;color:#64748b">✕</button>
                        </div>
                        {\$error !== '' ? <p style="color:#dc2626;margin:0 0 8px;font-size:13px">{\$error}</p> : null}
                        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;margin-bottom:12px">
                            {array_map(fn (array \$c) => (
                                <label key={\$c['key']} style="display:flex;flex-direction:column;gap:4px;font-size:12px;color:#334155">
                                    <span>{\$c['label']}</span>
                                    <input
                                        value={(string) (\$draft[\$c['key']] ?? '')}
                                        onInput={(e) => {
                                            \$next = \$draft;
                                            \$next[\$c['key']] = e.target.value;
                                            \$draft = \$next;
                                        }}
                                        style="padding:6px 8px;border:1px solid #cbd5e1;border-radius:6px;font:13px inherit;background:#fff"
                                    />
                                </label>
                            ), \$columns)}
                        </div>
                        <div style="display:flex;gap:8px">
                            <button
                                onClick={() => {
                                    try {
                                        \$payload = \$draft;
                                        if (\$editingId > 0) {
                                            \$payload['id'] = \$editingId;
                                        }
                                        {$saveFn}(\$payload);
                                        \$res = {$listFn}(\$search, \$sortBy, \$sortDir, \$page, \$perPage);
                                        \$items = \$res['items'];
                                        \$total = \$res['total'];
                                        \$lastPage = \$res['lastPage'];
                                        \$showForm = false;
                                        \$error = '';
                                    } catch (\Throwable \$e) {
                                        \$error = \$e->getMessage();
                                    }
                                }}
                                style="padding:7px 14px;border:none;border-radius:6px;background:#10b981;color:#fff;font-weight:600;cursor:pointer"
                            >Save</button>
                            <button onClick={() => \$showForm = false} style="padding:7px 12px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;cursor:pointer">Cancel</button>
                        </div>
                    </div>
                ) : null}

{$bodySection}
            </section>
        </main>
    );
}
PHP;
    }
}
