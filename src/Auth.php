<?php

declare(strict_types=1);

namespace Lyn;

use Attribute;
use Closure;
use Lyn\Auth\Session;
use Lyn\Config\Env;
use Lyn\Db\Db;
use Lyn\Runtime\RpcError;
use RuntimeException;

/**
 * Dual-purpose Authentication & Authorization class and PHP 8 Attribute.
 *
 * As an attribute on a page, JSON endpoint, or server function:
 *
 *     #[Auth]                        // requires a signed-in user
 *     #[Auth('admin')]               // requires the 'admin' gate
 *     #[Auth(redirect: '/signin')]   // custom login redirect for pages
 *
 * As a plain PHP API:
 *
 *     Auth::attempt(['email' => $email, 'password' => $password]);
 *     $user = Auth::user();
 *     Auth::authorize('edit-post', $post);
 */
#[Attribute(Attribute::TARGET_FUNCTION)]
final class Auth
{
    private const SESSION_KEY = '_lyn_auth_id';
    private const IMPERSONATOR_KEY = '_lyn_impersonator_id';
    private const IMPERSONATING_KEY = '_lyn_impersonating';

    private static ?Closure $userResolver = null;
    private static ?Closure $currentUserResolver = null;
    private static ?Closure $accountsResolver = null;
    private static ?Closure $impersonateHandler = null;
    private static ?Closure $stopImpersonatingHandler = null;
    private static string $table = 'users';
    private static string $idColumn = 'id';
    private static string $passwordColumn = 'password';
    private static string $loginRedirect = '/login';
    private static ?string $secret = null;

    /** @var array<string, Closure> */
    private static array $gates = [];

    private static mixed $cachedUser = null;
    private static bool $userLoaded = false;

    /** @var array<string, mixed>|null propagated user from a verified ServiceAuth token */
    private static ?array $propagatedUser = null;

    public function __construct(
        public readonly ?string $ability = null,
        public readonly ?string $redirect = null,
    ) {
    }

    /**
     * Configures authentication defaults and optional custom hooks for dev impersonation.
     *
     * @param (callable(int|string $id): mixed)|null $userResolver custom user lookup by ID (default: Db::table($table)->find($id))
     * @param (callable(): mixed)|null $currentUserResolver custom active-user reader (for apps using their own session store)
     * @param (callable(): list<array<string, mixed>>)|null $accountsResolver lists impersonatable accounts for Lyn Studio
     * @param (callable(array<string, mixed>|int|string $target): void)|null $impersonateHandler custom impersonation hook
     * @param (callable(): void)|null $stopImpersonatingHandler custom stop-impersonation hook
     */
    public static function configure(
        ?callable $userResolver = null,
        ?string $table = null,
        ?string $idColumn = null,
        ?string $passwordColumn = null,
        ?string $loginRedirect = null,
        ?string $secret = null,
        ?callable $currentUserResolver = null,
        ?callable $accountsResolver = null,
        ?callable $impersonateHandler = null,
        ?callable $stopImpersonatingHandler = null,
    ): void {
        if ($userResolver !== null) {
            self::$userResolver = Closure::fromCallable($userResolver);
        }
        if ($currentUserResolver !== null) {
            self::$currentUserResolver = Closure::fromCallable($currentUserResolver);
        }
        if ($accountsResolver !== null) {
            self::$accountsResolver = Closure::fromCallable($accountsResolver);
        }
        if ($impersonateHandler !== null) {
            self::$impersonateHandler = Closure::fromCallable($impersonateHandler);
        }
        if ($stopImpersonatingHandler !== null) {
            self::$stopImpersonatingHandler = Closure::fromCallable($stopImpersonatingHandler);
        }
        if ($table !== null) {
            self::$table = $table;
        }
        if ($idColumn !== null) {
            self::$idColumn = $idColumn;
        }
        if ($passwordColumn !== null) {
            self::$passwordColumn = $passwordColumn;
        }
        if ($loginRedirect !== null) {
            self::$loginRedirect = $loginRedirect;
        }
        if ($secret !== null) {
            self::$secret = $secret;
        }
    }

    public static function loginRedirect(): string
    {
        return self::$loginRedirect;
    }

    /** Hashes a password with Argon2id (falling back to PASSWORD_DEFAULT if unavailable). */
    public static function hash(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        return password_hash($password, $algo);
    }

    public static function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    /**
     * Attempts to authenticate a user from the database table using the given credentials.
     * The 'password' key is verified against the stored hash; all other keys are matched as WHERE clauses.
     *
     * @param array<string, mixed> $credentials e.g. ['email' => 'a@b.com', 'password' => 'secret']
     */
    public static function attempt(array $credentials): bool
    {
        $password = $credentials[self::$passwordColumn] ?? null;
        if (!is_string($password) || $password === '') {
            return false;
        }

        $query = Db::table(self::$table);
        $hasCriteria = false;
        foreach ($credentials as $col => $val) {
            if ($col === self::$passwordColumn) {
                continue;
            }
            $query = $query->where((string) $col, $val);
            $hasCriteria = true;
        }
        if (!$hasCriteria) {
            return false;
        }

        $user = $query->first();
        if ($user === null || !isset($user[self::$passwordColumn]) || !is_string($user[self::$passwordColumn])) {
            // Constant-time dummy verify to mitigate user-enumeration timing attacks
            password_verify($password, '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG');
            return false;
        }

        if (!self::verify($password, $user[self::$passwordColumn])) {
            return false;
        }

        self::login($user);
        return true;
    }

    /**
     * Signs in a user (array with ID column, or scalar ID) and regenerates the session ID.
     *
     * @param array<string, mixed>|int|string $user
     */
    public static function login(array|int|string $user): void
    {
        Session::regenerate();
        if (is_array($user)) {
            $id = $user[self::$idColumn] ?? throw new RuntimeException("User array is missing '" . self::$idColumn . "' key");
            Session::put(self::SESSION_KEY, $id);
            self::$cachedUser = self::stripPassword($user);
            self::$userLoaded = true;
        } else {
            Session::put(self::SESSION_KEY, $user);
            self::$cachedUser = null;
            self::$userLoaded = false;
        }
    }

    /** Signs out the current user and invalidates the session. */
    public static function logout(): void
    {
        self::$cachedUser = null;
        self::$userLoaded = false;
        Session::invalidate();
    }

    public static function id(): int|string|null
    {
        $id = Session::get(self::SESSION_KEY);
        return (is_int($id) || is_string($id)) ? $id : null;
    }

    /**
     * Enables stateless HMAC-SHA256 authentication from a cookie or Authorization: Bearer header
     * (ideal for sharing user identity across microservices with zero shared session storage).
     */
    public static function useStatelessToken(string $cookieName = 'lyn_token', ?string $secret = null): void
    {
        if ($secret !== null) {
            self::$secret = $secret;
        }
        self::$currentUserResolver = static function () use ($cookieName, $secret): ?array {
            $raw = null;
            if (isset($_COOKIE[$cookieName]) && is_string($_COOKIE[$cookieName]) && $_COOKIE[$cookieName] !== '') {
                $raw = $_COOKIE[$cookieName];
            } elseif (isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION'])
                && preg_match('/^Bearer\s+(.+)$/i', trim($_SERVER['HTTP_AUTHORIZATION']), $m) === 1) {
                $raw = trim($m[1]);
            }
            if ($raw === null) {
                return null;
            }
            return self::verifyToken($raw, $secret);
        };
        self::clearCache();
    }

    /**
     * Sets a trusted user identity propagated from an authenticated service-to-service call (ServiceAuth).
     *
     * @internal
     * @param array<string, mixed> $user
     */
    public static function setPropagatedUser(array $user): void
    {
        self::$propagatedUser = self::stripPassword($user);
        self::$cachedUser = self::$propagatedUser;
        self::$userLoaded = true;
    }

    /** @internal */
    public static function clearPropagatedUser(): void
    {
        self::$propagatedUser = null;
        self::clearCache();
    }

    /**
     * Returns the signed-in user (password column stripped if array), or null for guests.
     */
    public static function user(): mixed
    {
        if (self::$propagatedUser !== null) {
            return self::$propagatedUser;
        }
        if (self::$userLoaded) {
            return self::$cachedUser;
        }
        if (self::$currentUserResolver !== null) {
            $user = (self::$currentUserResolver)();
            self::$cachedUser = is_array($user) ? self::stripPassword($user) : $user;
            self::$userLoaded = true;
            return self::$cachedUser;
        }
        $id = self::id();
        if ($id === null) {
            self::$cachedUser = null;
            self::$userLoaded = true;
            return null;
        }

        if (self::$userResolver !== null) {
            $user = (self::$userResolver)($id);
        } elseif (Db::hasConnection()) {
            $user = Db::table(self::$table)->find($id, self::$idColumn);
        } else {
            $user = [self::$idColumn => $id];
        }

        self::$cachedUser = is_array($user) ? self::stripPassword($user) : $user;
        self::$userLoaded = true;
        return self::$cachedUser;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function guest(): bool
    {
        return !self::check();
    }

    /**
     * Defines an authorization gate:
     *     Auth::defineGate('admin', fn(array $user) => ($user['role'] ?? '') === 'admin');
     */
    public static function defineGate(string $ability, callable $callback): void
    {
        self::$gates[$ability] = Closure::fromCallable($callback);
    }

    public static function can(string $ability, mixed ...$args): bool
    {
        $user = self::user();
        if ($user === null || !isset(self::$gates[$ability])) {
            return false;
        }
        return (bool) (self::$gates[$ability])($user, ...$args);
    }

    /**
     * Ensures the current user is authenticated and passes $ability, or throws RpcError (401/403).
     *
     * @throws RpcError
     */
    public static function authorize(?string $ability = null, mixed ...$args): void
    {
        if (self::guest()) {
            throw new RpcError('Unauthenticated', 401);
        }
        if ($ability !== null && !self::can($ability, ...$args)) {
            throw new RpcError('Forbidden', 403);
        }
    }

    /**
     * Issues an HMAC-SHA256 signed stateless token (for APIs, email verification, password reset).
     *
     * @param array<string, mixed> $payload
     */
    public static function issueToken(array $payload, int $ttlSeconds = 3600, ?string $secret = null): string
    {
        $key = self::resolveSecret($secret);
        $data = $payload + ['iat' => time(), 'exp' => time() + max(1, $ttlSeconds)];
        $encoded = self::base64UrlEncode((string) json_encode($data, JSON_THROW_ON_ERROR));
        $sig = self::base64UrlEncode(hash_hmac('sha256', $encoded, $key, true));
        return "{$encoded}.{$sig}";
    }

    /**
     * Verifies a signed token and returns its payload, or null if invalid/expired.
     *
     * @return array<string, mixed>|null
     */
    public static function verifyToken(string $token, ?string $secret = null): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return null;
        }
        [$encoded, $sig] = $parts;
        $key = self::resolveSecret($secret);
        $expected = self::base64UrlEncode(hash_hmac('sha256', $encoded, $key, true));
        if (!hash_equals($expected, $sig)) {
            return null;
        }
        $raw = self::base64UrlDecode($encoded);
        if ($raw === null) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return null;
        }
        if (!isset($data['exp']) || !is_int($data['exp']) || $data['exp'] < time()) {
            return null;
        }
        return $data;
    }

    /**
     * Switches the current session to impersonate $user (dev/admin helper).
     * Remembers the original user ID so stopImpersonating() can restore it cleanly.
     *
     * @param array<string, mixed>|int|string $user
     */
    public static function impersonate(array|int|string $user): void
    {
        if (!self::isImpersonating()) {
            $originalId = self::id();
            if ($originalId !== null) {
                Session::put(self::IMPERSONATOR_KEY, $originalId);
            } else {
                Session::forget(self::IMPERSONATOR_KEY);
            }
        }
        Session::put(self::IMPERSONATING_KEY, true);

        if (self::$impersonateHandler !== null) {
            (self::$impersonateHandler)($user);
            self::clearCache();
            return;
        }

        self::login($user);
    }

    /**
     * Stops impersonating and restores the original user session (or signs out if started as guest).
     */
    public static function stopImpersonating(): void
    {
        $originalId = self::impersonatorId();
        Session::forget(self::IMPERSONATING_KEY);
        Session::forget(self::IMPERSONATOR_KEY);

        if (self::$stopImpersonatingHandler !== null) {
            (self::$stopImpersonatingHandler)();
            self::clearCache();
            return;
        }

        if ($originalId !== null) {
            self::login($originalId);
        } else {
            self::logout();
        }
    }

    public static function isImpersonating(): bool
    {
        return Session::get(self::IMPERSONATING_KEY) === true;
    }

    public static function impersonatorId(): int|string|null
    {
        $id = Session::get(self::IMPERSONATOR_KEY);
        return (is_int($id) || is_string($id)) ? $id : null;
    }

    /**
     * Lists accounts available for dev impersonation in Lyn Studio (passwords always stripped).
     *
     * @return list<array<string, mixed>>
     */
    public static function impersonatableAccounts(int $limit = 50): array
    {
        if (self::$accountsResolver !== null) {
            $list = (self::$accountsResolver)();
            return array_values(array_map(
                static fn (array $u): array => self::stripPassword($u),
                array_slice($list, 0, $limit),
            ));
        }

        if (Db::hasConnection() && \Lyn\Db\Schema::hasTable(self::$table)) {
            $rows = Db::table(self::$table)->limit($limit)->get();
            return array_values(array_map(static fn (array $u): array => self::stripPassword($u), $rows));
        }

        return [];
    }

    /** Clears cached user (call between requests in long-lived workers or tests). */
    public static function clearCache(): void
    {
        self::$cachedUser = null;
        self::$userLoaded = false;
        self::$propagatedUser = null;
    }

    public static function reset(): void
    {
        self::$userResolver = null;
        self::$currentUserResolver = null;
        self::$accountsResolver = null;
        self::$impersonateHandler = null;
        self::$stopImpersonatingHandler = null;
        self::$table = 'users';
        self::$idColumn = 'id';
        self::$passwordColumn = 'password';
        self::$loginRedirect = '/login';
        self::$secret = null;
        self::$gates = [];
        self::$cachedUser = null;
        self::$userLoaded = false;
        self::$propagatedUser = null;
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private static function stripPassword(array $user): array
    {
        unset($user[self::$passwordColumn]);
        return $user;
    }

    private static function resolveSecret(?string $secret): string
    {
        $key = $secret ?? self::$secret ?? (string) Env::get('APP_KEY', '');
        if ($key === '') {
            throw new RuntimeException('No signing secret configured. Set APP_KEY in .env or call Auth::configure(secret: ...)');
        }
        return $key;
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): ?string
    {
        $padded = strtr($data, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem !== 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }
        $decoded = base64_decode($padded, true);
        return $decoded === false ? null : $decoded;
    }
}
