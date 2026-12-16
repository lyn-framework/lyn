<?php

declare(strict_types=1);

namespace Lyn;

use Closure;
use Lyn\Runtime\RpcError;

/**
 * Values for the whole request, so deep components don't need them passed down as props.
 *
 *     // app/boot.php (referenced by "bootstrap" in lyn.json)
 *     use Lyn\Context;
 *
 *     Context::set('locale', 'en');
 *     Context::define(
 *         'admin.flags',
 *         fn () => load_admin_flags(),
 *         guard: fn () => Auth::can('admin'),
 *         allow: ['App\\Ui\\Pages\\Admin\\*'],
 *         readonly: true,
 *     );
 *
 *     // any component or server function
 *     $locale = Context::get('locale');
 *
 * In a component, `$cart = context('cart', [])` reads the same value and also makes it state shared by every
 * island on the page. Access policies (guard, allow, readonly, serverOnly) are enforced at render time and
 * verified statically by `lyn check`.
 */
final class Context
{
    /** @var array<string, mixed> */
    private static array $values = [];

    /** @var array<string, Closure(): mixed> */
    private static array $resolvers = [];

    /**
     * @var array<string, array{
     *     guard: ?Closure,
     *     allow: list<string>,
     *     readonly: bool,
     *     serverOnly: bool
     * }>
     */
    private static array $policies = [];

    private static bool $strict = false;

    /**
     * Enables strict mode: reading or binding an undeclared context key fails in `lyn check` and at runtime.
     */
    public static function strict(bool $enabled = true): void
    {
        self::$strict = $enabled;
    }

    public static function isStrict(): bool
    {
        return self::$strict;
    }

    /**
     * @param (callable(?string $component): bool)|null $guard runtime permission check: access only when it
     *        returns true (anything else, null included, denies)
     * @param list<string> $allow component FQN allow-list (supports `*` wildcards, e.g. 'App\Ui\Admin\*')
     */
    public static function set(
        string $key,
        mixed $value,
        ?callable $guard = null,
        array $allow = [],
        bool $readonly = false,
        bool $serverOnly = false,
    ): void {
        self::$values[$key] = $value;
        if ($guard !== null || $allow !== [] || $readonly || $serverOnly || isset(self::$policies[$key])) {
            self::$policies[$key] = [
                'guard' => $guard !== null ? Closure::fromCallable($guard) : (self::$policies[$key]['guard'] ?? null),
                'allow' => $allow !== [] ? array_values($allow) : (self::$policies[$key]['allow'] ?? []),
                'readonly' => $readonly || (self::$policies[$key]['readonly'] ?? false),
                'serverOnly' => $serverOnly || (self::$policies[$key]['serverOnly'] ?? false),
            ];
        }
    }

    /**
     * Computes the value the first time a request reads it. Definitions and policies stay for every request
     * (register them once, at boot); the computed values reset between requests.
     *
     * @param Closure(): mixed $resolver
     * @param (callable(?string $component): bool)|null $guard runtime permission check: access only when it
     *        returns true (anything else, null included, denies)
     * @param list<string> $allow component FQN allow-list (supports `*` wildcards)
     */
    public static function define(
        string $key,
        Closure $resolver,
        ?callable $guard = null,
        array $allow = [],
        bool $readonly = false,
        bool $serverOnly = false,
    ): void {
        self::$resolvers[$key] = $resolver;
        unset(self::$values[$key]);
        self::$policies[$key] = [
            'guard' => $guard !== null ? Closure::fromCallable($guard) : null,
            'allow' => array_values($allow),
            'readonly' => $readonly,
            'serverOnly' => $serverOnly,
        ];
    }

    public static function get(string $key, mixed $default = null, ?string $component = null): mixed
    {
        if (self::$strict && !self::has($key)) {
            throw new RpcError("Unknown context key '{$key}'" . self::suggest($key), 400);
        }
        self::assertAccess($key, $component, forBrowser: false);

        if (array_key_exists($key, self::$values)) {
            return self::$values[$key];
        }
        if (isset(self::$resolvers[$key])) {
            return self::$values[$key] = (self::$resolvers[$key])();
        }
        return $default;
    }

    public static function has(string $key): bool
    {
        return array_key_exists($key, self::$values) || isset(self::$resolvers[$key]);
    }

    /**
     * Checks whether $component is allowed to access context $key.
     */
    public static function canAccess(string $key, ?string $component = null, bool $forBrowser = false): bool
    {
        $policy = self::$policies[$key] ?? null;
        if ($policy === null) {
            return true;
        }
        if ($forBrowser && $policy['serverOnly']) {
            return false;
        }
        if ($policy['allow'] !== [] && $component !== null) {
            if (!self::matchesAllow($component, $policy['allow'])) {
                return false;
            }
        }
        return $policy['guard'] === null || self::runGuard($policy['guard'], $component) === true;
    }

    /**
     * Enforces access policy for $key, throwing RpcError (403) if forbidden.
     *
     * @throws RpcError
     */
    public static function assertAccess(string $key, ?string $component = null, bool $forBrowser = false): void
    {
        $policy = self::$policies[$key] ?? null;
        if ($policy === null) {
            return;
        }
        if ($forBrowser && $policy['serverOnly']) {
            $who = $component !== null ? " in <{$component}>" : '';
            throw new RpcError("Context '{$key}' is server-only and cannot be bound to the browser{$who}", 403);
        }
        if ($policy['allow'] !== [] && $component !== null && !self::matchesAllow($component, $policy['allow'])) {
            throw new RpcError("Component <{$component}> is not allowed to access context '{$key}'", 403);
        }
        if ($policy['guard'] !== null) {
            $ok = self::runGuard($policy['guard'], $component);
            if ($ok !== true) {
                // A guard that returns a user, null or 1 is almost always a mistake: say so instead of guessing
                $why = is_bool($ok) ? '' : ' (its guard must return true or false, not ' . get_debug_type($ok) . ')';
                throw new RpcError("Access to context '{$key}' is forbidden{$why}", 403);
            }
        }
    }

    /**
     * Runs a guard. Access is allowed only when it returns exactly true: a guard like fn () => Auth::user()
     * returns null for guests, and treating anything but false as "allowed" would let them in.
     */
    private static function runGuard(Closure $guard, ?string $component): mixed
    {
        $ref = new \ReflectionFunction($guard);
        return $ref->getNumberOfParameters() > 0 ? $guard($component) : $guard();
    }

    public static function isReadonly(string $key): bool
    {
        return self::$policies[$key]['readonly'] ?? false;
    }

    public static function isServerOnly(string $key): bool
    {
        return self::$policies[$key]['serverOnly'] ?? false;
    }

    /**
     * @return array{guard: ?Closure, allow: list<string>, readonly: bool, serverOnly: bool}|null
     */
    public static function policy(string $key): ?array
    {
        return self::$policies[$key] ?? null;
    }

    /**
     * @return array<string, array{guard: ?Closure, allow: list<string>, readonly: bool, serverOnly: bool}>
     */
    public static function policies(): array
    {
        return self::$policies;
    }

    /** @return list<string> all declared context keys */
    public static function keys(): array
    {
        $keys = array_unique(array_merge(array_keys(self::$values), array_keys(self::$resolvers), array_keys(self::$policies)));
        sort($keys);
        return $keys;
    }

    /**
     * Matches a component FQN against wildcard patterns (e.g. 'App\Ui\Admin\*').
     *
     * @param list<string> $patterns
     */
    public static function matchesAllow(string $component, array $patterns): bool
    {
        $norm = ltrim($component, '\\');
        foreach ($patterns as $pattern) {
            $p = ltrim($pattern, '\\');
            $regex = '/^' . str_replace('\\*', '.*', preg_quote($p, '/')) . '$/i';
            if (preg_match($regex, $norm) === 1) {
                return true;
            }
        }
        return false;
    }

    /** Suggests the closest declared key if one is within Levenshtein distance 2. */
    public static function suggest(string $key): string
    {
        $best = null;
        $bestDist = 3;
        foreach (self::keys() as $candidate) {
            $d = levenshtein($key, $candidate);
            if ($d < $bestDist) {
                $bestDist = $d;
                $best = $candidate;
            }
        }
        return $best !== null ? " (did you mean '{$best}'?)" : '';
    }

    /**
     * @internal context('cart', $default) in a component: checks access policy and returns the request's value
     * or the default (which then becomes the value for the request).
     */
    public static function use(string $key, mixed $default, ?string $component = null): mixed
    {
        if (self::$strict && !self::has($key)) {
            throw new RpcError("Unknown context key '{$key}'" . self::suggest($key), 400);
        }
        self::assertAccess($key, $component, forBrowser: true);

        if (!self::has($key)) {
            self::$values[$key] = $default;
        }
        return self::get($key, $default, $component);
    }

    /** Removes a value, its definition, and its policy. */
    public static function forget(string $key): void
    {
        unset(self::$values[$key], self::$resolvers[$key], self::$policies[$key]);
    }

    /** Forgets the request's values (long-running servers call it between requests); definitions & policies stay. */
    public static function reset(): void
    {
        self::$values = [];
    }

    /** Clears everything including definitions, policies, and strict mode (for tests). */
    public static function resetAll(): void
    {
        self::$values = [];
        self::$resolvers = [];
        self::$policies = [];
        self::$strict = false;
    }

    /**
     * Returns already-resolved context values for the current request (used by dev profiler).
     *
     * @return array<string, mixed>
     */
    public static function snapshot(): array
    {
        $out = [];
        foreach (self::$values as $k => $v) {
            if (!self::isServerOnly($k)) {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
