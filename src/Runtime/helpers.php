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
