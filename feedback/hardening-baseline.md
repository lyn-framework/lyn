# Hardening baseline: Lyn PHP

The common hardening baseline (H-01 to H-35) is the union of the security fixes that landed in at least one of the
six Lyn ports. This file checks Lyn PHP against it, on top of [feedback3.md](feedback3.md), which had already fixed
most of it. Branch `common-hardening`, 2026-12-16.

Every item was checked in the code, and the ones that looked plausible were probed. **Before** is the state found:
**Met**, **Gap** (missing, or only partly done) or **N/A** (the feature doesn't exist). All gaps are fixed on
this branch. Every fix has a test in `tests/HardeningBaselineTest.php` (method named in the table); the suite fails
on the old code.

**Totals:** 14 Met, 21 Gap (all fixed), 0 N/A.

| # | Item | Before | What changed | Test |
|---|---|---|---|---|
| H-01 | Dev tools: off in production, loopback, Host check, same-site, no proxy, no CORS | Gap | Studio already had production refusal, the loopback peer (`REMOTE_ADDR`), the Host check and same-origin checks on mutations. But its read endpoints (`db/rows`, `overview`…) answered `Sec-Fetch-Site: cross-site` and foreign `Origin`, and PHP's `/_lyn/hmr` had no Host or same-site check and ran behind the app's middleware, so `Cors(['*'])` covered it. Now `Studio::refuseRequest()` (Host, then cross-site, then Origin) runs for every Studio request and for `/_lyn/hmr`, which `App::handle()` answers before global middleware. `src/Dev/Studio.php`, `src/Http/App.php` | `devEndpointsRefuseOtherSites` |
| H-02 | Production detected explicitly; no debug output there | Gap | Only `APP_ENV=production` counted, and `ServerRegistry::configure(debug: true)` (or `APP_DEBUG=true` under Laravel) sent exception messages in production. New `Env::isProduction()`: `LYN_ENV`, else `APP_ENV`, is `production` or `prod`. Used by `hot()`/`studio()`/unguarded `admin()`, Admin's dev login, Mailer. `ServerRegistry::isDebug()` and `ComponentRegistry::isDebug()` (source maps) are always false in production. `src/Config/Env.php`, `src/Runtime/ServerRegistry.php`, `src/Runtime/ComponentRegistry.php`, `src/Http/App.php`, `src/Admin/AdminPanel.php`, `src/Mail/Mailer.php` | `productionIsDetectedAndSecretsChecked` |
| H-03 | No default secret; ≥ 32 bytes in production | Gap | There was no built-in secret (signing without one throws), but any length was accepted. `Env::checkSecret()` refuses secrets under 32 bytes in production for user tokens (`Auth`), OAuth state, `LocalDisk` signed URLs and HMAC service tokens. `LocalDisk` read `APP_KEY` with `getenv()` only, ignoring `.env`; it now uses `Env::get()`. Development still throws without a secret rather than inventing one (see Open). `src/Auth.php`, `src/Auth/OAuth.php`, `src/Storage/LocalDisk.php`, `src/Service/ServiceAuth.php` | `productionIsDetectedAndSecretsChecked` |
| H-04 | Health endpoints don't show versions | Gap | The framework has no health route, but the `api` starter's `/api/health` returned `PHP_VERSION`, and PHP's `expose_php` adds `X-Powered-By: PHP/x.y.z`. The starter no longer returns the version; `Response::send()` removes `X-Powered-By`. `src/Cli/AppScaffold.php`, `src/Http/Response.php` | `healthDoesNotShowVersions`, `overRealHttp` |
| H-05 | Default security headers, overridable | Gap | `SecurityHeaders` was opt-in (`->use(new SecurityHeaders())`) and had no `Cross-Origin-Opener-Policy`. `App` now adds `SecurityHeaders` to every response (pages, endpoints, RPC, the 500 page already had them), unless the app registered its own instance (which then decides) or calls `$app->withoutSecurityHeaders()`. COOP `same-origin` is in the defaults. HSTS stays HTTPS-only. `src/Http/App.php`, `src/Http/SecurityHeaders.php` | `securityHeadersByDefault`, `overRealHttp` |
| H-06 | Body size, JSON depth, multipart counts, 413 | Gap | RPC (1 MB, depth 64, 100 calls), endpoints (413, 50 MB uploads, depth 64) and PHP's own `max_input_vars`/`max_file_uploads` were in place. But the raw multipart parser (PUT, `App::handle`) split a body into any number of parts. It now reads at most `Request::MAX_MULTIPART_PARTS` (1000) and logs the rest as ignored. `src/Http/Request.php` | `multipartPartsAreLimited` |
| H-07 | CSRF on state-changing requests | Met | RPC: JSON only, `X-Lyn-Rpc`, `Sec-Fetch-Site`, Origin vs Host, `Origin: null` refused. Endpoints refuse non-JSON bodies from other sites (`Request::isCrossSite()`). Admin and Studio mutations need their header and the same origin. Laravel routes run behind `web` (CSRF). | existing (`Feedback3HttpTest`, `SecurityAndConcurrencyTest`) |
| H-08 | No CR/LF/NUL in headers | Met | PHP's `header()` refuses CR, LF and NUL; mail headers and names refuse them; Redis is length-prefixed. Hardened anyway: `Page::redirect()` throws on control characters (instead of PHP dropping the `Location` with a warning), and outgoing request headers are validated (`Outbound::options()`). `src/Routing/Redirect.php`, `src/Http/Outbound.php` | `redirectsStayOnTheSite`, `outboundRequestsDontFollowRedirects` |
| H-09 | No open redirects | Gap | The canonical redirect and `//host` routing were fixed in feedback3 (#4, #18). But `Page::redirect($url)` went anywhere, on the server and, compiled, in the browser, so `Page::redirect($_GET['next'])` was an open redirect. It now throws for a URL naming another host (`https://x`, `//x`, `/\x`, `\\x`, any scheme with or without a host) unless `external: true`; the same host is allowed. In browser code, the compiled call passes `sameOrigin` to `navigate()`, which refuses another origin with a `lyn:error`. `src/Page.php`, `src/Routing/Redirect.php`, `src/Routing/Pages.php`, `src/Compiler/Client/Emitter.php`, `runtime/lyn.js`, `runtime/nav.js` | `redirectsStayOnTheSite`, `browserRedirectsAndAttributes` |
| H-10 | Static files: traversal, dotfiles, symlinks | Gap | In production the web server serves files; Lyn only serves its runtime. The `lyn serve` router already used `realpath` containment (traversal and escaping links), but served dotfiles from `public/` (`.env`, `.htaccess`, `.git`). It now skips any path with a segment starting with `.`, except `.well-known`. `src/Cli/Application.php` (`pagesRouter`) | `devServerHidesDotfiles` |
| H-11 | Session cookies | Gap | HttpOnly, SameSite=Lax, strict mode, a new id and CSRF token on login, server-side invalidation on logout were in place; the lifetime is the browser session plus PHP's `gc_maxlifetime`. But `Secure` was set only when the request looked like HTTPS, so a TLS proxy without `X-Forwarded-Proto` gave a non-Secure cookie. In production the cookie is now always Secure (`SESSION_SECURE_COOKIE=false` overrides). `src/Auth/Session.php` | `productionIsDetectedAndSecretsChecked` |
| H-12 | Client IP only from trusted proxies | Met | `Request::clientIp()` reads `X-Forwarded-For` only from `Request::trustProxies()`/`LYN_TRUSTED_PROXIES`, right to left; Studio uses the socket address; mesh nodes take the visitor address only from a verified token. | existing (`Feedback3HttpTest`, `MeshClientAddressTest`) |
| H-13 | Guards fail closed, apply everywhere | Met | `Auth::can()` denies guests and unknown abilities, `Permissions` denies users without grants, guards need `=== true`, and `#[Auth]`/`#[RateLimit]`/`#[Middleware]` wrap pages, layouts, endpoints and RPC alike. | existing |
| H-14 | Rate limiting on, keyed on the real IP, bounded | Gap | File buckets by default outside the CLI, keyed on the trusted client IP, with expired-file cleanup. But the in-memory store (CLI, long-running workers) grew with every key, and the default temp folder was created 0775. Memory now keeps at most `RateLimiter::MAX_MEMORY_BUCKETS` (10,000): expired first, then oldest. The temp folder is 0700. `src/Auth/RateLimiter.php` | `rateLimitMemoryIsBounded` |
| H-15 | Passwords | Met | Argon2id (`password_hash`), no iteration count from input, `password_verify`, a dummy hash of the same algorithm for unknown users (Auth and Admin), rehash on login. | existing (`Feedback3AuthTest`) |
| H-16 | Constant-time compares, CSPRNG | Met | Every token, signature, state and CSRF compare uses `hash_equals`; randomness is `random_bytes`/`random_int`. `Math.random` appears only in the browser's `rand()`/`mt_rand()` and poll jitter, which aren't security uses. | n/a |
| H-17 | Tokens have a purpose and expiry | Gap | `Auth` tokens have `typ`, `aud`, `exp` and `jti`; storage URLs sign `METHOD:path:expires`, a different format. But the OAuth state cookie was signed with `APP_KEY` in the same `payload.hmac` format as `Auth` tokens, with no purpose, so an `issueToken()` token carrying `p`/`s` keys could pass as a state. The state now carries `typ: lyn-oauth-state` (`OAuth::STATE_TYPE`), which verification requires. `src/Auth/OAuth.php` | `oauthStateHasItsOwnPurpose` |
| H-18 | Service mesh signatures, window, replay | Gap | Nodes always verify (no key: every call refused), 60 s tokens with 30 s leeway, bound to the target service, the caller and a hash of the body (function and arguments; the path is fixed). But the replay cache was opt-in (`preventReplay()`). It is now on by default (files in the temp folder; `preventReplay($store)` for a shared one, `allowReplay()` to turn it off). The gateway signs each attempt, retries included, with a new token. `src/Service/ServiceAuth.php`, `src/Service/Mesh.php` | `serviceTokensWorkOnce` |
| H-19 | Live channels default-deny | Met | Every channel needs a guard returning `true`, a request without channels gets 400, at most 32 channels, guards are rechecked on every poll; job progress uses `Queue::jobGuard()` with an owner. | existing (`LiveTest`, `Feedback3QueueLiveTest`) |
| H-20 | OAuth: verified emails, bound state | Met | `OAuthUser::$email` is only a provider-verified address. State is random, in a signed HttpOnly cookie bound to the browser and the provider, expires in 10 minutes, with PKCE S256; `OAuth::clearStateCookie()` removes it. It isn't remembered server-side (see Open). | existing (`OAuthTest`) |
| H-21 | Mass assignment closed | Met | `$guarded = ['*']` by default, normalized guard names, only typed `Relation` methods reachable from `getAttribute()`/`with()`. | existing (`Feedback3DataTest`) |
| H-22 | SQL identifiers and values | Met | Identifiers must match `^[A-Za-z_][A-Za-z0-9_]*\z` (so no NUL) and are quoted per driver; values are always bound, emulated prepares off, arrays refused; nested transactions use savepoints, and run on PostgreSQL and MySQL in CI. | existing |
| H-23 | Validation numeric rules, unknown rules | Met | `min`/`max`/`between` compare numbers with `integer`/`numeric`; an unknown rule throws. | existing (`ValidationTest`) |
| H-24 | RPC arguments typed, no extras, minimal state | Met | Arguments are strictly type-checked, unknown named and extra positional arguments refused; only the parts of values a handler reads are sent to the page. | existing |
| H-25 | URL attributes and navigate() | Gap | `javascript:`/`vbscript:`/`data:` were blocked after stripping whitespace and control characters, case-insensitively, on `href`, `src`, `action`, `formaction`, `poster`, `cite`, `xlink:href`, and in `navigate()`; lowercase `on*={...}` was a compile error. Gaps: `srcset` wasn't checked, `data:image/` was kept on links and form actions too, and `<iframe srcdoc={$x}>` could put data into a same-origin page. Now each `srcset` URL is checked, `data:image/` is kept only on `src`, `poster` and `srcset` (and `navigate()` refuses it), and `srcdoc={...}` on an element is a compile error. Server and browser alike. `src/Runtime/Html.php`, `runtime/lyn.js`, `src/Compiler/JsxParser.php` | `urlAttributes`, `browserRedirectsAndAttributes` |
| H-26 | Prototype pollution | Met | `php.at()`/`setKey()`, own-key iteration, the state proxy never answers `__proto__`/`constructor`/`prototype`. | existing (`JsIslandTest`, `CoreRuntimeTest`) |
| H-27 | Embedded JSON escaping, bad UTF-8 | Met | Island state uses `JSON_HEX_TAG\|AMP\|APOS\|QUOT`; U+2028/2029 are escaped (PHP's default); `JSON_INVALID_UTF8_SUBSTITUTE` everywhere state is encoded. | existing |
| H-28 | SMTP | Gap | STARTTLS was required with `tls`, AUTH refused in plaintext, headers and display names checked, dot-stuffing done, bare LF made CRLF. But a bare CR wasn't normalized before dot-stuffing (a server that ends lines on CR could see a hidden `.` line), and certificate checks relied on php.ini defaults. Now `SmtpTransport::dataSection()` makes every CR, LF or CRLF a CRLF before stuffing, and the socket gets an explicit TLS context (`verify_peer`, `verify_peer_name`, `peer_name`, no self-signed) for SMTPS and STARTTLS. Lyn's own MIME bodies are base64 or quoted, so this is defence in depth. `src/Mail/SmtpTransport.php` | `smtpNormalizesLineEndings` |
| H-29 | Upload extensions and names | Gap | The stored extension already came from the sniffed type, never a server-run or page-like one. But the client's name was only `basename()`d, which on Linux keeps `..\..\x`, control characters and a leading dot. `UploadedFile::safeName()` (last segment after `/` or `\`, no control characters, no leading dots or spaces, at most 200 bytes, else `upload.bin`) now names files from `$_FILES`, raw multipart and `fake()`. `src/Http/UploadedFile.php` | `uploadNamesAreSanitized` |
| H-30 | Storage paths, permissions, expiring URLs | Gap | `..`, backslashes, NUL and absolute paths were refused, and signed URLs expired. But a symlink inside a `LocalDisk` root that leads outside it was followed, and the mail log (whole messages with reset links in development) was created with default permissions. `LocalDisk` now refuses a path whose nearest existing part resolves outside the root; the mail log is 0600 in a 0700 folder. Token revocations and the jti store were already 0700. `src/Storage/LocalDisk.php`, `src/Mail/LogTransport.php` | `storageStaysInItsRoot` |
| H-31 | Outbound HTTP | Gap | TLS verification (PHP's default) and timeouts were on, and S3 keys are encoded per segment. But PHP's http wrapper follows up to 20 redirects and sends the same headers to the new host, so a redirecting OAuth, S3, mail API, Mercure or mesh endpoint would get the `Authorization`/API key. New `Outbound` context: no redirects, explicit `verify_peer`/`verify_peer_name`, a timeout, header names and values checked. Used by OAuth, the HTTP mail transports, S3, Mercure and Mesh. `src/Http/Outbound.php` and those five files | `outboundRequestsDontFollowRedirects` |
| H-32 | SECURITY.md | Gap | Added: GitHub private vulnerability reporting on lynjsx/lyn-php, supported versions (0.8.x), scope. `SECURITY.md` | n/a |
| H-33 | Dependabot | Gap | Added weekly updates for composer, npm (root and `editors/vscode`), gomod (`hmr/`) and github-actions. `.github/dependabot.yml` | n/a |
| H-34 | .gitignore for secrets and local data | Gap | Added `.env`, `.env.*` (except `.env.example`), `*.pem`, `*.key`, `*.p12`, SQLite and `*.db` files, `/storage/`, coverage output. No tracked file is newly ignored. `.gitignore` | n/a |
| H-35 | Dependency audit | Gap | Not recorded before. Run now: `composer audit` has nothing to check (the package requires only PHP and ext-json; no lock file, no installed packages). `npm audit --omit=dev` and the full `npm audit`: 0 vulnerabilities (terser only, dev). The Go module in `hmr/` has no dependencies outside the standard library; govulncheck isn't installed here (see Open). | n/a |

## Upgrade notes

Changes apps will notice:

- **Security headers by default.** Every `App` response gets `X-Frame-Options: SAMEORIGIN`,
  `Cross-Origin-Opener-Policy: same-origin`, nosniff, `Referrer-Policy`, `Permissions-Policy` and the baseline CSP
  (HSTS on HTTPS). A page framed by another site, or a popup flow that needs `window.opener` across origins
  (some OAuth and payment popups), needs `->use(new SecurityHeaders(['X-Frame-Options' => '',
  'Cross-Origin-Opener-Policy' => 'same-origin-allow-popups']))` or `$app->withoutSecurityHeaders()`. Apps that
  already registered `SecurityHeaders` see only the new COOP header.
- **`Page::redirect()` stays on the site.** A URL with another host, or any scheme, throws on the server
  (`InvalidArgumentException`, a 500) and is refused in browser code (a `lyn:error`, no navigation). Pass
  `external: true` for real external redirects (checkout, SSO). Control characters in the URL throw too. In a
  component body's reactive `Page::redirect()`, the browser side always stays on the site; use a handler with
  `external: true` to leave it.
- **URL attributes.** `data:image/...` on `href`, `action` or `formaction` now renders `about:blank` (it still
  works on `src`, `poster`, `srcset`). A `srcset` with any unsafe URL renders `about:blank`.
  `<iframe srcdoc={...}>` is a compile error; write a literal or use `src`.
- **Production detection.** `LYN_ENV` (checked first) or `APP_ENV` equal to `production` or `prod` means
  production. `prod` is new for `hot()`, `studio()` and unguarded `admin()`, which now refuse to start there.
  Setting `LYN_ENV=staging` on a host whose `APP_ENV` is `production` makes it non-production for Lyn.
- **Debug output is off in production**, whatever `ServerRegistry::configure(debug:)`, `APP_DEBUG` or
  `ComponentRegistry::debug()` say.
- **Secrets in production must be at least 32 bytes**: `APP_KEY` (or `Auth::configure(secret:)`),
  `OAuth::setStateSecret()`, a `LocalDisk` signing key and `INTERNAL_SERVICE_KEY`. Signing or verifying with a
  shorter one throws. `lyn new` already writes a 64-character key.
- **Session cookie is Secure in production**, also behind proxies that don't send `X-Forwarded-Proto`. A
  production site served over plain HTTP must set `SESSION_SECURE_COOKIE=false`.
- **Service tokens work once.** Nodes remember used token ids in the system temp folder. Replicas on several
  hosts are fine (a token names one call to one node); a node that can't write to the temp folder needs
  `ServiceAuth::preventReplay($sharedStore)` or `ServiceAuth::allowReplay()`. Gateways must run this version
  too, so retries carry fresh tokens.
- **OAuth sign-ins in progress during the deploy fail once**: state cookies from before have no `typ`.
- **Outgoing requests don't follow redirects** (OAuth, S3, Resend/Postmark/Mailgun, Mercure, Mesh). An endpoint
  configured with a URL that redirects (for example `http://` to `https://`) now fails; configure the final URL.
- **Upload names**: `UploadedFile::$name` no longer has directories, control characters or leading dots
  (`.htaccess` becomes `htaccess`, an empty name `upload.bin`).
- **`LocalDisk`** refuses paths through a symlink that leads outside its root. Point the disk's root at the real
  folder instead of linking a subfolder elsewhere.
- **Raw multipart bodies** (PUT, `App::handle()`) are read up to 1000 parts.
- **Dev only:** `lyn serve` doesn't serve dotfiles from `public/` (except `.well-known`); Studio answers no
  request the browser marks as cross-site, including a link to it on another site (open it directly);
  `/_lyn/hmr` is no longer behind the app's middleware or CORS.

## Runtime JS changed (for the lyn-rails sync)

Only `runtime/lyn.js` and `runtime/nav.js` (and their builds in `runtime/dist/`, rebuilt with `npm run build`):

- `runtime/lyn.js`
  - `URL_ATTRS`: adds `srcset`; new `IMAGE_ATTRS` (`src`, `poster`, `srcset`).
  - `safeUrl(url, attr)`: new `attr` argument; `srcset` lists are checked URL by URL; `data:image/` only when
    `attr` is in `IMAGE_ATTRS`.
  - `applyAttr()`: passes the attribute name to `safeUrl()`.
  - `pageUrl(href, sameOrigin)`: new `sameOrigin` argument; refuses (and reports) another origin when set.
  - `lyn.navigate()`: passes `opts.sameOrigin` to `pageUrl()`.
  - `updatePage()` (reactive `Page::redirect()` effect): calls `navigate(dest, { replace: true, sameOrigin: true })`.
- `runtime/nav.js`
  - `navigate()`: passes `opts.sameOrigin` to `pageUrl()`.

The compiler change that goes with them: `src/Compiler/Client/Emitter.php` compiles a handler's
`Page::redirect($url)` to `navigate(url, {replace: true, sameOrigin: true})`, and with `external: $x` to
`sameOrigin: !($x)`.

## Left open

- **govulncheck on `hmr/`**: run on 2026-12-17. The code has no findings with Go 1.27.5, but 29 in the standard
  library with Go 1.24, which the release workflow used up to v0.9.0. The workflow now builds with the latest stable
  Go (from v0.9.1). Run `govulncheck ./...` in `hmr/` again before each binary release.
- **The lyn-hmr binary's own `/_lyn/hmr` stream** (`hmr/hub.go`) still answers with
  `Access-Control-Allow-Origin: *` and no Host check, and the single-file `lyn serve file.lyn` router serves
  `/_lyn/hmr` without checks. Both send only "something changed" notifications or content hashes, no code or
  data. Changing the binary needs a rebuild and release, so it was left for that.
- **No random development secret.** Without `APP_KEY`, signing throws in development too, rather than using a
  per-process key (which PHP-FPM would forget between requests). This fails closed, so it meets the intent.
- **OAuth state isn't remembered server-side.** It is bound to the browser by a signed cookie, expires in 10
  minutes and is cleared by `OAuth::clearStateCookie()`; the authorization code it comes with is single-use at the
  provider. A server-side "used" list would need a shared store.
- **Uploaded files keep the default permissions** (umask). Files on a public disk must stay readable by the web
  server, so 0600 isn't applied there.
- **Memory rate limits in long-running workers** evict the oldest buckets past 10,000 keys. With
  `#[RateLimit(by: ...)]` on attacker-chosen values, a flood of new keys can reset older counts. Use a file or shared
  store (`RateLimiter::useDirectory()`) for such workers.
- **Laravel** apps get headers, sessions and CSRF from Laravel; Lyn's own changes there are production detection
  (Laravel's `APP_ENV` counts), debug off in production, and the shared `src/` fixes.
