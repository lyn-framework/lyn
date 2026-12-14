# Config, Validation, Auth & Middleware

Lyn provides a complete, zero-dependency backend security and HTTP layer built around plain PHP functions and PHP 8 attributes.

## `.env` & Configuration

```php
use Lyn\Config\Config;
use Lyn\Config\Env;

Env::load(__DIR__ . '/../.env');
$debug = env('APP_DEBUG', false);         // 'true'/'false'/'null' auto-coerced
$key   = Env::require('APP_KEY');         // throws if missing or empty

Config::load(__DIR__ . '/../config');     // loads config/*.php under filename keys
$dsn = config('db.dsn', 'sqlite::memory:');
```

The `.env` parser handles UTF-8 BOM, CRLF/LF, `export KEY=VAL`, single/double/multiline quotes, escape sequences, inline `#` comments outside quotes, and `${VAR}` / `${VAR:-default}` interpolation with cycle protection. `Env::masked()` redacts keys containing `SECRET`, `KEY`, `PASSWORD`, `TOKEN`, `AUTH`, or `DSN` (used by [Lyn Studio](studio.md)).

## Validation

Use `validate()` (or `Lyn\Validation\Validator::validate()`) inside server functions and JSON endpoints. It returns **only the validated subset** of keys (preventing mass assignment) and throws `ValidationError` (a `422` `RpcError`) on failure:

```php
function register(string $email, string $password, string $password_confirmation): array
{
    $clean = validate([
        'email' => $email,
        'password' => $password,
        'password_confirmation' => $password_confirmation,
    ], [
        'email' => 'required|email|unique:users,email',
        'password' => 'required|string|min:8|confirmed',
    ]);

    // $clean contains only 'email' and 'password'
    return $clean;
}
```

Supported rules: `required`, `nullable`, `sometimes`, `string`, `int`/`integer`, `float`/`numeric`, `bool`/`boolean`, `array`, `email`, `url` (http/https only), `uuid`, `ip`, `alpha`, `alpha_num`, `slug`, `date`, `min:N`, `max:N`, `between:A,B` (UTF-8 `mb_strlen` aware), `in:a,b`, `not_in:a,b`, `regex:/.../`, `confirmed`, `same:field`, `different:field`, `unique:table,col,exceptId`, `exists:table,col`, dot-notation (`user.email`), wildcards (`items.*.qty`), and custom closures.

## Sessions & CSRF

`Lyn\Auth\Session` configures `HttpOnly`, `SameSite=Lax`, `Secure` (on HTTPS), and strict mode, with an automatic in-memory fallback in CLI/tests (`Session::useMemory(true)`):

```php
use Lyn\Auth\Session;

Session::put('theme', 'dark');
Session::flash('notice', 'Saved!');
$msg = Session::getFlash('notice'); // read once, then removed

$token = Session::csrfToken();
$ok    = Session::verifyCsrf($candidate); // constant-time hash_equals
```

## Authentication, Gates & Signed Tokens

`Lyn\Auth` is **both** a PHP 8 attribute and a static API — one `use Lyn\Auth;` covers everything:

```php
use Lyn\Auth;
use Lyn\Route;

// Configure once in bootstrap
Auth::configure(table: 'users', loginRedirect: '/login', secret: (string) env('APP_KEY'));
Auth::defineGate('admin', static fn (array $u): bool => ($u['role'] ?? '') === 'admin');

// Sign in (Argon2id/bcrypt verify, dummy verify on missing user, session_regenerate_id on login)
if (Auth::attempt(['email' => $email, 'password' => $password])) {
    $user = Auth::user(); // password column automatically stripped
}

// Protect a page (redirects guests to /login, 403 on failed gate)
#[Auth]
function Dashboard(): mixed { ... }

// Protect a JSON endpoint or server function (401 JSON for guests, 403 on failed gate)
#[Auth('admin')]
#[Route('/api/admin/stats')]
function admin_stats(): array { ... }

// Stateless HMAC-SHA256 signed tokens (for APIs, email links, password resets)
$token   = Auth::issueToken(['sub' => $user['id']], ttlSeconds: 3600);
$payload = Auth::verifyToken($token); // null if tampered or expired
```

### Dev Account Impersonation

During development, `Auth::impersonate($user)` switches the active session while remembering the original user ID so `Auth::stopImpersonating()` restores it cleanly. Apps with custom session stores can hook into [Lyn Studio's](studio.md) one-click impersonation via `Auth::configure(currentUserResolver: ..., accountsResolver: ..., impersonateHandler: ..., stopImpersonatingHandler: ...)`.

## Rate Limiting

Protect any page, JSON endpoint, or server function with `#[RateLimit]`:

```php
use Lyn\RateLimit;

#[RateLimit(max: 5, decaySeconds: 60)]
function sign_in(string $email, string $password): string { ... }
```

When exceeded, Lyn returns HTTP `429 Too Many Requests` with `Retry-After` and `X-RateLimit-*` headers. For multi-worker PHP-FPM deployments, call `RateLimiter::useDirectory('/path/to/cache/ratelimit')` in your bootstrap file.

## HTTP Middleware

Register global middlewares on `Lyn\Http\App` or attach per-route/per-function middlewares with `#[Middleware]`:

```php
use Lyn\Http\App;
use Lyn\Http\Cors;
use Lyn\Http\Request;
use Lyn\Http\Response;
use Lyn\Http\SecurityHeaders;
use Lyn\Middleware;

// Global stack in public/index.php
App::fromConfig(__DIR__ . '/../lyn.json')
    ->use(new SecurityHeaders())
    ->use(new Cors(allowedOrigins: ['https://app.example.com']))
    ->run();

// Per-route or per-endpoint attribute (repeatable)
#[Middleware(AuditLog::class)]
#[Route('/api/orders', method: 'POST')]
function create_order(int $itemId): array { ... }
```

Any invokable class or callable matching `function (Request $request, Closure $next): Response` can be used as middleware.

### Writing a Custom Middleware Class

```php
<?php

namespace App\Middleware;

use Closure;
use Lyn\Auth;
use Lyn\Http\Request;
use Lyn\Http\Response;

final class AuditLog
{
    public function __invoke(Request $request, Closure $next): Response
    {
        $start = hrtime(true);
        $response = $next($request);
        $ms = round((hrtime(true) - $start) / 1e6, 2);

        $userId = Auth::id() ?? 'guest';
        error_log("[audit] {$request->method} {$request->path} -> {$response->status} ({$ms}ms) user={$userId}");

        return $response;
    }
}
```

### Authorization Gates (`Auth::define()`)

Register reusable ability gates in `bootstrap.php` and enforce them with `#[Auth('ability')]`:

```php
use Lyn\Auth;

Auth::define('manage-billing', static fn (array $user): bool =>
    in_array($user['role'] ?? '', ['owner', 'treasurer'], true)
);

// Enforced automatically on pages, JSON endpoints, and server functions:
#[Auth('manage-billing')]
function refund_invoice(int $invoiceId): array
{
    return ['refunded' => $invoiceId];
}
```

### Structured Validation Error Payload (HTTP 422)

When `validate($data, $rules)` fails inside a JSON endpoint or server function, Lyn returns HTTP `422` with per-field messages:

```json
{
  "ok": false,
  "error": "Validation failed",
  "data": {
    "errors": {
      "email": ["The email field must be a valid email address."],
      "password": ["The password field must be at least 8 characters."]
    }
  }
}
```
