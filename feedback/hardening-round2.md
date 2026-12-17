# Hardening round 2: Lyn PHP

A second pass over Lyn PHP and the shared browser runtime (H-36 to H-53, what round 1 left open, and leads from the other ports' audits), on top of
[hardening-baseline.md](hardening-baseline.md). Branch `hardening-round-2`, 2026-12-17.

Every fix has a test that was run against the old code and failed there. R = `tests/HardeningRound2RuntimeTest.php`,
P = `tests/HardeningRound2Test.php`, G = `hmr/main_test.go`.

| Item | Severity | Finding | Fix | Test |
|---|---|---|---|---|
| H-43 | High | `lyn hmr install` and the component explorer downloaded from this organisation's old GitHub name and relied on its redirect. | Everything uses `lynjsx`; a saved setting or lock file with the old component repository is read as the new one. | P `downloadsUseTheOrganisationsNewName` |
| H-50 | High (shared hosts) | `Lyn::compileFile()` ran compiled PHP from `/tmp/lyn-cache`, which any local account can create first and fill. Used service tokens, revocations, limits, locks, the dev router and LSP cache had guessable names too. | `Runtime\PrivateDir`: `/tmp/lyn-<uid>`, mode 0700; a link, another owner or a folder others can write to is refused. | P `tempFoldersBelongToThisAccount` |
| H-48 | High | SPA navigation parsed and ran whatever a same-origin link returned as HTML: an uploaded file served as an attachment or with a `sandbox` CSP ran its scripts in the app. | Such responses are full page loads. Scripts without a valid nonce of the fetched page's own CSP don't run. | R `navigationSwapsInOnlyPages` |
| H-48 | Medium | Markup inside `html={...}` could carry `data-pe-*` attributes or form controls named like DOM properties, and so call row handlers with arguments of its choice, hang the tab, or stop hydration. | Content inside `html={...}` is never looked at for handlers, islands or slots; the walks use the native getters. | R `htmlContentCannotReachRowHandlers`, `clobberingFormsLeaveIslandsAlone`, `clobberedZIndexState` |
| H-48 | Medium | `<object data={$url}>` accepted `javascript:` URLs, on the server and in the browser. | `data` is a URL attribute. | R `urlsInObjectData` |
| H-53 | High (Octane) | `Lyn\Auth` kept the signed-in user, and a sign-in made with it, in static state: in a long-running worker the next visitor was signed in as the one before. | Forgotten after each request (Laravel middleware); `App` asks a `currentUserResolver` again for each request. | `LaravelInProcessTest`, P `eachRequestAsksWhoTheVisitorIs` |
| H-37 | High (dev, `--host`) | Behind lyn-hmr, a client on the network that sent `X_Forwarded_For: 127.0.0.1` counted as local, which opens Studio (SQL, impersonation). Confirmed against the real binary and `php -S`. | The binary drops such headers; PHP refuses them too, so older binaries are covered. | P `underscoreHeadersDontChangeTheAddress`, G `TestProxyDropsUnderscoreForwardingHeaders` |
| H-45 | High | Anyone let into the console could use Access Control: give their own role `*`, join a stronger group, delete roles. | It needs an administrator or `admin.rbac`, whose holders can only hand out and change what they hold. | P `delegatesCantEscalate` |
| Guards | High | A function with `#[Auth]`, `#[Permission]`, `#[RateLimit]`, `#[Middleware]` or `#[Service]` that reactive markup called was compiled to JavaScript: no guard ran, and every visitor could read it. | It stays on the server; the browser asks for its value and the guard runs. | P `guardedFunctionsStayOnTheServer` |
| Guards | High | `#[Auth]` without `use Lyn\Auth;`, or misspelled, was ignored by PHP: the server function was open to everyone. So were guards on closures and parameters, and `#[Middleware]` without a class. | Compile errors. | P `guardsThatPhpWouldIgnoreAreErrors`, `guardsThatNeverRunAreReported` |
| Guards | High | On a component inside a page, `#[Auth]`, `#[RateLimit]`, `#[Middleware]` and `#[Service]` never ran, and `#[Permission]` didn't when the browser rendered it. | `#[Auth]` hides it, `#[Permission]` is checked in the browser too; the others are compile errors there, as is `#[Auth]` in markup the browser re-renders. | P `guardedComponentsAreGuardedWhereverTheyShow` |
| Guards | Medium | The guard of `ServerRegistry::configure()` wasn't asked for calls from the Admin Console. | It is. | P `theGlobalGuardCoversTheConsole` |
| Guards | Medium | A guard on a function only the app's own PHP calls never ran, without a word. | `lyn check` and `freeze` report it. | P `guardsThatNeverRunAreReported` |
| H-53 | Medium (long-running workers) | `Permissions::grant()` during a request gave the permissions to every later visitor; a sign-in made while a worker started was the first visitor's. | Grants end with the request; the session stand-in starts empty. | P `grantsEndWithTheRequest`, `LaravelInProcessTest` |
| H-39 | Medium | `/%61dmin`, `/api/admin/` and `//api/admin` opened `/admin` and `/api/admin` while a middleware saw another path than it compared with. | `Request::$path` is the path of what opens. | P `middlewareSeesThePathThatOpens` |
| H-36 | High (apps with a `date` rule) | 500 KB of `-` took the `date` rule 30 s; an 8 KB multipart boundary and a 5 MB body took 4.7 s in the raw parser. | Dates up to 100 characters, boundaries up to 200. | P `longInputIsCheap` |
| H-42 | Low | A gateway signed and sent a guest's call to a function with `#[Auth]` before the service refused it. | 401 at the gateway. | P `gatewaysRefuseGuests` |
| H-40 | Medium (PostgreSQL) | `Queue::retry()` queued the job before deleting the failed one: of 25 races between three retries, 19 queued the job more than once on PostgreSQL (none on MariaDB). | It deletes first, and queues only if that found the job: 0 of 25. | P `retryTakesTheFailedJobFirst` (the order; the race was run by hand) |
| H-46 | Low (dev) | Studio's SQL runner took writes for reads: `EXPLAIN ANALYZE DELETE`, `SELECT ... INTO OUTFILE`, `pg_read_file()`, `setval()`, `PRAGMA user_version(5)`. Whoever can call it may also turn writes on, so this protects from accidents. | `Dev\SqlGuard`, after Lyn Go's, and a read-only transaction. Tried against PostgreSQL 17 and MariaDB 12. | P `studioQueriesOnlyRead` |
| H-43 | Low | `lyn hmr install` followed redirects to any host or GitHub account, and the checksums come the same way. | Only to the same host and owner, or GitHub's storage. | P `downloadsStayWithTheirOwner` |
| H-45 | Medium (not production) | With a users table and no ability, guard or authenticator, every user of the app could sign in to the console. Production refuses that setup. | Only administrators' accounts. | P `ordinaryUsersStayOutOfTheConsole` |
| H-45 | Low | Effective permissions were cached by user id and role, so a token with fewer permissions got those of the user's other one within a request (or a worker's life). | They are part of the key. | P `permissionsOfATokenAreItsOwn` |
| H-45 | Medium | Every address of an IPv6 network had limits of its own, for sign-ins and `#[RateLimit]`. | Counted per `/64`. | P `ipv6NetworksCountOnce` |
| H-40 | Medium | `job_progress()` and the job channel sent the text of any exception to the page, in production too. | "The job failed", unless it is an `RpcError` or debug mode. | `QueueTest` |
| H-45 | Medium | Admin sign-in was limited only per address, and signing in to an account of one's own reset the count (48 guesses a minute instead of 10). | Also per account, and a successful sign-in no longer clears the address's count. Addresses that signed in before are exempt from the account limit, so nobody can lock the owner out. | P `adminLoginIsLimitedPerAccount` |
| H-45 | Low | `rbac/inspect` returned the whole users row minus the password (two-factor secrets, reset tokens). | Id, name, email and role only. | P `inspectorHidesOtherColumns` |
| H-53 | Medium | Changing a password, or `LYN_ADMIN_PASSWORD`, left every existing session signed in. | Sessions remember which password they were made with. | P `newPasswordEndsOldSessions`, `newAdminPasswordEndsOldSessions` |
| H-53 | Medium | After signing in as someone else during an impersonation, `stopImpersonating()` restored the admin. | A sign-in clears the impersonation. | P `signingInEndsImpersonation` |
| H-39 | Medium | Pages for visitors signed in with a token or a resolver had no `Cache-Control` (PHP adds one only with a session), so a CDN with a default lifetime could store them. | `Cache-Control: private, no-cache` when the visitor's identity was used. | P `pagesOfSignedInUsersArePrivate` |
| H-47 | Medium | A rate limit hit that waited for a bucket being deleted was lost, the clean-up deleted buckets in use, and a bucket being written read as empty. | The lock is taken again when the file was replaced; reads and clean-up lock. | P `rateLimitsCountEveryHit` |
| H-42 | Medium | The live hub's secret followed HTTP redirects. | No redirects, certificates checked. | P `hubSecretIsNotForwarded` |
| H-44 | Medium | CSV exported from the console kept cells that a spreadsheet runs as formulas. | They get a `'` in front; numbers don't. | P `exportedCellsAreNotFormulas` |
| H-40 | Low | Exception messages that quote input could add lines and terminal escapes to the log. | `Runtime\ErrorLog` shows control characters as `\n`, `\x1B`. | P `logEntriesStayOneLine` |
| H-43 | Low | Component installs wrote through symbolic links and took any text as the namespace; names from a registry weren't URL-encoded; downloads had no size limit. | Refused, encoded, limited (5 MB; 100 MB for the binary). | P `installsDontWriteThroughLinks`, `registryFileNamesAreEncoded` (the size limits have no test) |
| H-36 | Low | The raw multipart parser split a part's headers without limit: 25 MB of memory for a 3 MB body. | Headers of one part: 16 KB. | P `multipartHeadersAreLimited` |
| H-46 | Low (dev) | The lyn-hmr binary answered every Host and, on its own, every origin (`*`): any website could read the names of edited files. Left open in round 1. | Host and origin checks, at most 256 streams. | G `TestSidecarAllowsLocalOrigins`, `TestStreamRefusesOtherSites`, `TestStreamsAreLimited` |
| H-52 | Low | Actions were used by tag, checkouts kept their token, a repository name was put into a shell command. | Pinned to commits, `persist-credentials: false`, an environment variable; `npm ci --ignore-scripts`. The Composer archive leaves out `website/`. | P `workflowsArePinned` |

## Runtime functions changed, for the ports

One commit, 8812fc8 "Browser runtime: swap in only pages, ...". `runtime/dist` was rebuilt. (The compiler now also emits
`__pe.php.is_allowed(...)` around components with `#[Permission]`; that function already existed.)

- `lyn.js`: `URL_ATTRS` (`data`), new `nativeClosest`, `nativeParent`, `closestOf`, `parentElementOf`; `inHtml`,
  `hydrateIsland`, `hydrateAll`; `lyn.extend` also passes `inHtml`, `closestOf`, `parentElementOf`.
- `blocks.js`: `delegatedDispatch`, `invokeRowHandler`.
- `nav.js`: new `isPage`, `cspNonces`, `allowedBy`; `fetchPage`, `slotOf`, `mergeHead`, `swapPage`, `navigate`.
- `php.js`: `zState`.
- On the server: the list of URL attributes needs `data` too (`Html::URL_ATTRS`).

## Checked because of the Rails audit, and not a problem here

- Helpers only server code calls aren't in the browser bundle: only those the markup or other sent helpers use.
- Queue: 80 jobs and six workers on one SQLite file gave 80 runs. Each PHP process has its own connection, so no request
  can join another's transaction.
- JSON, form and query numbers of a million digits take 2 to 3 ms.
- The development quick sign-in refuses a Host that isn't local (403, already in round 1).
- Database exceptions hold no SQL text. MySQL's and PostgreSQL's own messages can name the duplicate value.

## Checked because of the Go and C# audits, and not a problem here

- Every guard on every target (page, layout, component, endpoint, server function, batched call, Admin Console item), as a
  guest and as a member without the ability: all refuse, except where the table says otherwise.
- Guards written with a wrong option, a wrong type, an undefined constant, `#[Auth]` twice or a middleware that doesn't
  exist end in an error, not a weaker guard: PHP evaluates the attribute itself.
- Query builder: `where('token', $input)` counts its arguments, so `"!="` is a value; arrays are refused. `null` means
  `IS NULL` (now documented): require a token before looking it up.
- Markup can't be forged with JSON: the server checks for the `RawHtml` class, the browser for its own `VNode` class.
  Lyn has no spread attributes, so a posted `html` key can't become one.
- Nothing is downloaded from `lyn-framework`. The name remains in the Composer package and the VS Code publisher, which are
  Packagist's and the Marketplace's own names; Packagist reads `lynjsx/lyn-php`.
- Style maps escape their keys and values. `/admin%0A`, `/admin%20`, `/ADMIN`, `/admin%2f`, `/admin;x` and `/./admin` are 404.
- The other validation rules took under 5 ms for 500 KB. Token revocations are one file per key, written atomically.
- SMTP addresses are validated one by one and can't carry parameters. CORS lists add `Vary: Origin`. The Laravel controllers
  keep Lyn's headers. Impersonation is per session.

## Upgrade notes

- **Guards** (also in [docs/auth-and-middleware.md](../docs/auth-and-middleware.md#what-guards-cover)): run `lyn check`
  before deploying. New errors: a guard that isn't imported or is misspelled, on a closure, a parameter or (`#[RateLimit]`,
  `#[Middleware]`, `#[Service]`) a component inside a page, `#[Auth]` on a component in markup the browser re-renders, and
  a guard on a function only PHP calls. Each was a guard that never ran.
- A guarded function used in reactive markup is now asked from the server: its value arrives a moment later, and
  `#[RateLimit]` counts those calls. Passing its name as a callback there is an error.
- A component with `#[Auth]` inside a page, or rendered with `Lyn::render()`, shows nothing to those who may not see it.
- **`ServerRegistry::configure(guard: ...)`** is asked for Admin Console calls too, by name for `Admin::register()` items.
- **`Request::$path`** has no trailing or repeated slashes and no needless percent-encoding; `$uri` has what was sent.
- **`Permissions::grant()`** called during a request ends with it.
- Studio's SQL runner needs "Allow write queries" for more: `FOR UPDATE`, `EXPLAIN ANALYZE`, `#` comments, backslashes in quotes.
- A mirror in `LYN_HMR_RELEASES` may redirect only within its own host.
- The `date` rule refuses more than 100 characters; a multipart boundary over 200 characters gives an empty form.

- **Password changes sign the user out**, in the session that made the change too. Call `Auth::login($id)` after it. Code
  that re-hashes a password itself after `Auth::login()` ends that session once. `Auth::id()` may now run the query that
  `Auth::user()` runs. Custom resolvers are unaffected.
- **Access Control** in the console needs an administrator (a `role` of `admin`, `super`, `superadmin`, `super_admin` or
  `owner`, `*`, or the `admin` ability) or the new `admin.rbac` permission. If yours are called something else, define the
  gate: `Auth::defineGate('admin', ...)`. `LYN_ADMIN_PASSWORD` and `authenticate:` sign-ins aren't affected.
- **The console with a users table and no ability** (development) lets in only administrators' accounts.
- **Rate limits** count an IPv6 `/64` network as one address.
- **Job errors**: outside debug mode `job_progress()['error']` is "The job failed". Throw an `RpcError` for a message
  visitors should see; `Queue::failed()` and `Queue::recentProgress()` keep the exception.
- **Admin sign-in** allows 20 attempts in 5 minutes per account from new addresses. Changing `LYN_ADMIN_PASSWORD` ends
  sessions made from now on; those from before the upgrade run out on their own.
- **Temp files moved** to `/tmp/lyn-<uid>/`. Compiled files are made again; limits kept in the temp folder start over.
  During a rolling upgrade old and new schedulers on one host don't see each other's locks. Revocations in the old folder
  are still used when nobody else could write to it. If another account made `/tmp/lyn-<uid>`, Lyn stops with an error
  that says so. Processes that run as different users no longer share revocations or used tokens by default.
- **Responses for signed-in visitors** get `Cache-Control: private, no-cache` unless they set their own.
- **SPA navigation** does a full load for attachments and sandboxed responses, and a script in a fetched page with a nonce
  CSP needs a valid nonce. `<object data="data:...">` becomes `about:blank`.
- **lyn-hmr** (with the next release's binary): custom host names go in `LYN_STUDIO_HOSTS`; pages on other origins than
  localhost, `.localhost`, `.test` and loopback addresses need `-origin`.
- **Components**: a custom repository that was renamed on GitHub must be given by its current name.
- **CSV exports**: text such as `+49 30 1` or `=A1` starts with a `'`.
- Log entries show line breaks as `\n`. A multipart part with more than 16 KB of headers is ignored.

## Left open

- Released versions still download from the organisation's old name: upgrade.
- In a long-running worker that calls `App::handle()` itself (not Laravel), sessions aren't kept apart: PHP has none on the
  command line, and the stand-in is one for the whole process. `App` doesn't claim to support that.
- A guarded function that a page calls itself while rendering runs: guards check calls from outside (documented).
- Components rendered by name from PHP or Blade don't run `#[RateLimit]` or `#[Middleware]`; only tags are checked.
- User HTML with `<img name="querySelector">` and similar can still break the page it is on (no code runs).
- `lyn serve` on a single file answers `/_lyn/hmr` without a Host check; it holds only a hash.
- The dev profiler stores request URLs with their query, tokens included (development only).
- `LYN_ADMIN_PASSWORD` sessions from before the upgrade have no mark and aren't ended by a new password.
