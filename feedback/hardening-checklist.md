# Lyn common hardening baseline (all ports)

The union of the fixes that landed in at least one port's security audit
(phpeir feedback3, lyn-java feedback1+2, lyn-rails feedback1, lyn-python feedback1,
lyn-perl feedback1, lyn-go reports/feedback1+2). Every port should meet every item.
Where a port's idiom differs, meet the intent, not the letter.

## A. Dev tooling and environment
- H-01 Studio / dev panels / HMR endpoints: off in production; in dev, loopback peer only (real socket peer,
  never X-Forwarded-For / X-Real-IP), Host header must be localhost/127.0.0.1/[::1] (DNS rebinding),
  cross-site Origin / Sec-Fetch-Site: cross-site rejected; not reachable via the framework's own dev proxy;
  not covered by app-wide CORS.
- H-02 Production is detected explicitly (LYN_ENV=production or the host framework's env); the dev panic /
  debug page and exception messages are never sent in production (generic 500 body, details logged server-side).
- H-03 No known/default/hardcoded signing secret: in production refuse to boot (or refuse to sign) without a
  configured secret of >= 32 bytes; in dev use a random per-process (or per-project, 0600 file) secret.
- H-04 /_lyn/health (and similar) does not disclose framework/runtime versions in production.

## B. HTTP layer
- H-05 Default security headers on framework responses (overridable): X-Content-Type-Options: nosniff,
  X-Frame-Options: SAMEORIGIN (or CSP frame-ancestors 'self'), Referrer-Policy: strict-origin-when-cross-origin,
  Cross-Origin-Opener-Policy: same-origin; HSTS only when opted in / request is HTTPS in production.
- H-06 Request size limits: max body (default ~10 MB for uploads, ~1 MB for JSON/RPC), JSON nesting depth
  limit, multipart part/field count limits; over-limit -> 413 without buffering the whole body.
- H-07 CSRF for state-changing requests (RPC, endpoints/routes taking form/multipart/Request, live writes):
  reject when Sec-Fetch-Site is cross-site, or Origin present and not same-origin / not allow-listed.
  "simple" content types (form, multipart, text/plain) from cross-site must not reach handlers.
- H-08 Header/response splitting: CR, LF, NUL rejected (or stripped) in every header value the framework
  sets, including redirect Location and Set-Cookie.
- H-09 Open redirects: trailing-slash / canonical redirects never produce `//host` or `/\host`; redirect
  helpers reject absolute cross-origin URLs unless explicitly allowed; `//host/path` and absolute-form request
  targets do not route as `/path`.
- H-10 Static files: path traversal (including %2e%2e, %2f, backslash, double-decoding) blocked; dotfiles not
  served; symlinks escaping the root not followed.
- H-11 Session/auth cookies: HttpOnly, SameSite=Lax (or Strict), Secure in production/HTTPS, bounded lifetime;
  session id / token rotated on login and privilege change; logout invalidates server-side.
- H-12 Client IP: X-Forwarded-For / X-Real-IP only trusted from configured trusted proxies.

## C. Auth and access control
- H-13 Auth guards fail closed: ability checks on users without a permission method deny; auth/ability/
  rate-limit annotations apply equally to pages, RPC, HTTP endpoints/routes; unknown guard -> deny.
- H-14 Rate limiting: on by default where declared (no silent no-op store), keyed on the trusted client IP,
  bounded memory (bucket eviction).
- H-15 Passwords: modern hash (argon2id/bcrypt/PBKDF2 >= 600k SHA-256), iteration count not taken from
  attacker-controlled input beyond sane bounds, constant-time compare, dummy-hash on unknown user (timing),
  rehash-on-login when parameters change.
- H-16 All secret/token/signature comparisons constant-time. Randomness from a CSPRNG only (no fallback).
- H-17 Signed tokens carry a purpose/audience and expiry; a token minted for one purpose (OAuth state,
  storage URL, password reset, session) is rejected for another.
- H-18 Service mesh / split workers: signatures always verified (refuse to run in production with no key),
  timestamp window + nonce/replay cache, signature covers method, path and body.
- H-19 Live/SSE/broadcast channels: private channels default-deny unless an authorizer allows; a request with
  no channel list does not get every event; job/queue progress channels are authorized.
- H-20 OAuth: only provider-verified emails are used to link/log in; state bound to the session and single-use.

## D. Data
- H-21 Mass assignment default-closed (fillable allow-list, or guarded with normalized names: trim + case-fold);
  dynamic property/method access from user input cannot reach methods like delete().
- H-22 SQL: identifiers from user input are quoted/allow-listed; no string-built SQL with values; NUL bytes
  rejected; transactions really transactional on each driver.
- H-23 Validation: numeric rules (integer/min/max) check the numeric value, not string length; unknown rule ->
  error, not silent pass.
- H-24 RPC arguments: coerced to declared types; undeclared keyword args rejected; values a handler only reads
  are not serialized back to the page in full.

## E. Output and browser runtime
- H-25 URL attributes (href, src, action, formaction, xlink:href, srcset) and runtime navigate(): javascript:,
  vbscript:, data: (except safe image data: on img src) blocked, after stripping whitespace/control chars and
  case-folding. on* and srcdoc attributes never bound from data.
- H-26 Prototype pollution: compiled code / runtime object merges and dynamic key writes ignore or map
  __proto__, constructor, prototype.
- H-27 Island/state JSON embedded in HTML escapes <, >, &, U+2028, U+2029; invalid UTF-8 in state does not 500.

## F. Mail, uploads, storage, outbound
- H-28 SMTP: STARTTLS required when AUTH is used (no silent downgrade), server certificate verified for
  STARTTLS and SMTPS, CR/LF stripped/rejected in all header values and display names, dot-stuffing, bare LF
  normalized (SMTP smuggling).
- H-29 Uploads: stored extension derived from server-side content sniffing / allow-list, not the client name
  or client MIME; filename sanitized (no path separators, NUL, control chars, leading dot).
- H-30 Storage: keys/paths cannot escape the root (traversal, symlinks); persisted files created 0600 / dirs 0700
  where the framework creates them; signed storage URLs expire.
- H-31 Outbound HTTP (OAuth, S3, webhooks, mail APIs): TLS verification on, timeouts set; URLs built from user
  input cannot inject sub-resources / query (SSRF-style path injection).

## G. Repo hygiene
- H-32 SECURITY.md at repo root: how to report a vulnerability privately (GitHub private vulnerability
  reporting on the lynjsx repo), supported versions, no personal email address.
- H-33 .github/dependabot.yml for the repo's ecosystems (its package manager + npm for runtime/ + github-actions
  if .github/workflows exists), weekly.
- H-34 .gitignore covers .env, .env.*, *.pem, *.key, local DB files, storage/ secrets, coverage output.
- H-35 Dependency audit run with the ecosystem's tool (composer audit, mvn dependency-check or OSV, bundle
  audit / gem list check, pip-audit, cpan-audit if available, govulncheck, npm audit for runtime/) and real
  findings fixed or recorded.
