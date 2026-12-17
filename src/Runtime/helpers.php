<?php

declare(strict_types=1);

use Lyn\Runtime\ComponentRegistry;

if (!function_exists('state')) {
    /**
     * Declares a reactive state variable inside a capitalized Lyn component.
     */
    function state(mixed $initial = null, string $name = 'state'): mixed
    {
        $ctx = ComponentRegistry::currentContext();
        if ($ctx === null) {
            return $initial;
        }

        return $ctx->state($name, $initial);
    }
}

if (!function_exists('useState')) {
    function useState(mixed $initial = null, string $name = 'state'): mixed
    {
        return state($initial, $name);
    }
}

if (!function_exists('env')) {
    /** Reads an environment variable with automatic true/false/null coercion. */
    function env(string $key, mixed $default = null): mixed
    {
        return \Lyn\Config\Env::get($key, $default);
    }
}

if (!function_exists('config')) {
    /** Reads a dot-notation configuration value (or all config when $key is null). */
    function config(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? \Lyn\Config\Config::all() : \Lyn\Config\Config::get($key, $default);
    }
}

if (!function_exists('validate')) {
    /**
     * Validates $data against $rules and returns only the validated subset, or throws ValidationError (HTTP 422).
     *
     * @param array<string, mixed> $data
     * @param array<string, string|list<string|\Closure>> $rules
     * @param array<string, string> $messages
     * @return array<string, mixed>
     */
    function validate(array $data, array $rules, array $messages = []): array
    {
        return \Lyn\Validation\Validator::validate($data, $rules, $messages);
    }
}

if (!function_exists('db')) {
    /** Starts a fluent query on $table: db('users')->where('active', 1)->get(). */
    function db(string $table, string $connection = 'default'): \Lyn\Db\Query
    {
        return \Lyn\Db\Db::table($table, $connection);
    }
}

if (!function_exists('z_index')) {
    /** Returns the base z-index for a named UI layer ('base', 'sticky', 'dropdown', 'overlay', 'drawer', 'modal', 'popover', 'toast', 'tooltip') plus an optional offset. */
    function z_index(string $layer = 'base', int $offset = 0): int
    {
        return \Lyn\Ui\ZIndex::layer($layer, $offset);
    }
}

if (!function_exists('z_index_next')) {
    /** Allocates and returns the next stacked z-index for a named UI layer (e.g. nested modals). */
    function z_index_next(string $layer = 'modal'): int
    {
        return \Lyn\Ui\ZIndex::next($layer);
    }
}

if (!function_exists('z_index_current')) {
    /** Returns the current top z-index for a named UI layer (or its base value if empty). */
    function z_index_current(string $layer = 'modal'): int
    {
        return \Lyn\Ui\ZIndex::current($layer);
    }
}

if (!function_exists('z_index_release')) {
    /** Releases a previously allocated z-index from a named UI layer's stack. */
    function z_index_release(string $layer, int $value): bool
    {
        return \Lyn\Ui\ZIndex::release($layer, $value);
    }
}

if (!function_exists('call')) {
    /**
     * Declares a reactive external/async client call inside a Lyn component:
     *   `[$data, $status, $error, $loading, $run] = call('https://api.example.com/items', initial: []);`
     *   `[$saved, $status, $error, $loading, $save] = call(($text) => save_note($text));`
     *
     * Returns `[data, status ('idle'|'loading'|'success'|'error'), error (?string), loading (bool), trigger (Closure),
     * progress (int), errorData (mixed), code (int: the HTTP status of the last response, 0 before one)]`.
     *
     * @param string|callable $target URL string or callback function executed in the browser
     * @param array<string, string> $headers
     * @return array{0: mixed, 1: string, 2: ?string, 3: bool, 4: \Closure, 5: int, 6: mixed, 7: int}
     */
    function call(
        string|callable $target,
        mixed $initial = null,
        string $method = 'GET',
        array $headers = [],
        mixed $body = null,
        ?string $credentials = null,
        ?bool $lazy = null,
    ): array {
        return [$initial, 'idle', null, false, static fn (mixed ...$args): mixed => null, 0, null, 0];
    }
}

if (!function_exists('live')) {
    /**
     * Subscribes a component state variable to live updates:
     *   - 1-arg: `live(list_orders())` — auto-tracks queried DB tables during SSR.
     *   - 2-arg: `live('orders', list_orders())` or `live("job:{$id}", job_progress($id))` — explicit channel.
     */
    function live(mixed $channelOrInitial, mixed $initial = null): mixed
    {
        $ctx = \Lyn\Runtime\ComponentRegistry::currentContext();
        if (func_num_args() === 1) {
            return $channelOrInitial;
        }
        if ($ctx === null) {
            return $initial;
        }
        $ch = (string) $channelOrInitial;
        return $ctx->live('live_' . substr(md5($ch), 0, 8), $ch, $initial);
    }
}

if (!function_exists('dispatch')) {
    /**
     * Dispatches a durable background job onto the Lyn Queue and returns its job ID.
     *
     * @param array<string, mixed> $payload
     */
    function dispatch(
        string $job,
        array $payload = [],
        string $queue = 'default',
        int $delaySeconds = 0,
        int $maxAttempts = 3,
        ?string $uniqueKey = null,
        int $priority = 0,
        int|string|null $owner = null,
    ): int {
        return \Lyn\Queue\Queue::dispatch($job, $payload, $queue, $delaySeconds, $maxAttempts, $uniqueKey, $priority, owner: $owner);
    }
}

if (!function_exists('job_progress')) {
    /**
     * Returns live progress & status for a dispatched job ID (`pending`, `running`, `completed`, `failed`),
     * or `null` if unknown or expired.
     *
     * @return array{jobId: int, queue: string, name: string, status: string, progress: int, message: ?string, result: mixed, error: ?string, updatedAt: int}|null
     */
    function job_progress(int $jobId, ?string $connection = null): ?array
    {
        return \Lyn\Queue\Queue::progress($jobId, $connection);
    }
}

if (!function_exists('is_allowed')) {
    /**
     * Returns true when the current (or given) user holds the specified granular Permission Object key.
     * Supports OR lists ('tasks.edit|tasks.manage') and wildcards ('*', 'tasks.*').
     */
    function is_allowed(string $permission, mixed $user = null): bool
    {
        return \Lyn\Permissions::allowed($permission, $user);
    }
}

if (!function_exists('isAllowed')) {
    /**
     * CamelCase alias for is_allowed(): checks whether the current (or given) user holds $permission.
     */
    function isAllowed(string $permission, mixed $user = null): bool
    {
        return \Lyn\Permissions::allowed($permission, $user);
    }
}
