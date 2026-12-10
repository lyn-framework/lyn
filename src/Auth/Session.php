<?php

declare(strict_types=1);

namespace Lyn\Auth;

/**
 * Hardened session manager with CSRF token protection, flash messages, session-fixation regeneration,
 * and an automatic in-memory fallback for CLI/test environments where PHP sessions cannot start.
 */
final class Session
{
    private const CSRF_KEY = '_lyn_csrf';
    private const FLASH_KEY = '_lyn_flash';

    private static bool $memoryMode = false;

    /** @var array<string, mixed> */
    private static array $memoryStore = [];

    private static bool $started = false;

    /** Enables in-memory storage (ideal for tests and CLI). */
    public static function useMemory(bool $enabled = true): void
    {
        self::$memoryMode = $enabled;
        if ($enabled) {
            self::$started = true;
        }
    }

    public static function start(): void
    {
        if (self::$memoryMode) {
            self::$started = true;
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            self::$started = true;
            return;
        }
        if (PHP_SAPI === 'cli' || headers_sent()) {
            // Fall back to in-memory store safely when headers are sent or in CLI
            self::$memoryMode = true;
            self::$started = true;
            return;
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['SERVER_PORT'] ?? null) == 443)
            || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        session_start();
        self::$started = true;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        self::ensureStarted();
        $store = &self::store();
        return array_key_exists($key, $store) ? $store[$key] : $default;
    }

    public static function has(string $key): bool
    {
        self::ensureStarted();
        $store = &self::store();
        return array_key_exists($key, $store);
    }

    public static function put(string $key, mixed $value): void
    {
        self::ensureStarted();
        $store = &self::store();
        $store[$key] = $value;
    }

    public static function forget(string $key): void
    {
        self::ensureStarted();
        $store = &self::store();
        unset($store[$key]);
    }

    /** Stores a one-time flash value read and removed by getFlash(). */
    public static function flash(string $key, mixed $value): void
    {
        self::ensureStarted();
        $store = &self::store();
        if (!isset($store[self::FLASH_KEY]) || !is_array($store[self::FLASH_KEY])) {
            $store[self::FLASH_KEY] = [];
        }
        $store[self::FLASH_KEY][$key] = $value;
    }

    public static function getFlash(string $key, mixed $default = null): mixed
    {
        self::ensureStarted();
        $store = &self::store();
        if (!isset($store[self::FLASH_KEY]) || !is_array($store[self::FLASH_KEY]) || !array_key_exists($key, $store[self::FLASH_KEY])) {
            return $default;
        }
        $val = $store[self::FLASH_KEY][$key];
        unset($store[self::FLASH_KEY][$key]);
        return $val;
    }

    /** Regenerates session ID to defend against session fixation attacks. */
    public static function regenerate(): void
    {
        self::ensureStarted();
        if (!self::$memoryMode && session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
        // Rotate CSRF token on privilege change
        self::put(self::CSRF_KEY, bin2hex(random_bytes(32)));
    }

    /** Clears all session data and regenerates the session ID. */
    public static function invalidate(): void
    {
        self::ensureStarted();
        if (self::$memoryMode) {
            self::$memoryStore = [];
            return;
        }
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
    }

    /** Returns the per-session CSRF token, creating one lazily. */
    public static function csrfToken(): string
    {
        $token = self::get(self::CSRF_KEY);
        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            self::put(self::CSRF_KEY, $token);
        }
        return $token;
    }

    /** Constant-time CSRF token verification. */
    public static function verifyCsrf(?string $candidate): bool
    {
        if (!is_string($candidate) || $candidate === '') {
            return false;
        }
        $expected = self::get(self::CSRF_KEY);
        if (!is_string($expected) || $expected === '') {
            return false;
        }
        return hash_equals($expected, $candidate);
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        self::ensureStarted();
        return self::store();
    }

    public static function reset(): void
    {
        self::$memoryMode = false;
        self::$memoryStore = [];
        self::$started = false;
    }

    private static function ensureStarted(): void
    {
        if (!self::$started) {
            self::start();
        }
    }

    /** @return array<string, mixed> */
    private static function &store(): array
    {
        if (self::$memoryMode) {
            return self::$memoryStore;
        }
        return $_SESSION;
    }
}
