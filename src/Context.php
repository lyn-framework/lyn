<?php

declare(strict_types=1);

namespace Lyn;

use Closure;

/**
 * Values for the whole request, so deep components don't need them passed down as props.
 *
 *     // public/index.php, a Laravel service provider or middleware: before pages render
 *     Context::set('locale', 'en');
 *     Context::define('user', fn () => current_user_summary());   // computed on first use, once per request
 *
 *     // any component or server function
 *     $user = Context::get('user');
 *
 * In a component, `$cart = context('cart', [])` reads the same value and also makes it state shared by every
 * island on the page: when one island changes $cart, every island that shows it updates, and the value
 * survives navigating to another page in place.
 */
final class Context
{
    /** @var array<string, mixed> */
    private static array $values = [];

    /** @var array<string, Closure(): mixed> */
    private static array $resolvers = [];

    public static function set(string $key, mixed $value): void
    {
        self::$values[$key] = $value;
    }

    /**
     * Computes the value the first time a request reads it. Definitions stay for every request (register them
     * once, at boot); the values they compute don't.
     *
     * @param Closure(): mixed $resolver
     */
    public static function define(string $key, Closure $resolver): void
    {
        self::$resolvers[$key] = $resolver;
        unset(self::$values[$key]);
    }

    public static function get(string $key, mixed $default = null): mixed
    {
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
     * @internal context('cart', $default) in a component: the request's value, or the default (which then is
     * the value, so every component on the page starts from the same one).
     */
    public static function use(string $key, mixed $default): mixed
    {
        if (!self::has($key)) {
            self::$values[$key] = $default;
        }
        return self::get($key);
    }

    /** Removes a value and its definition. */
    public static function forget(string $key): void
    {
        unset(self::$values[$key], self::$resolvers[$key]);
    }

    /** Forgets the request's values (long-running servers call it between requests); definitions stay. */
    public static function reset(): void
    {
        self::$values = [];
    }
}
