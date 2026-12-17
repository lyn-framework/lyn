# Hardening round 2: Lyn PHP

A second pass over Lyn PHP and the shared browser runtime (H-36 to H-53, plus what round 1 left open), on top of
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

Commit "Browser runtime: swap in only pages, ...". `runtime/dist` was rebuilt.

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

## Upgrade notes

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
- User HTML with `<img name="querySelector">` and similar can still break the page it is on (no code runs).
- `lyn serve` on a single file answers `/_lyn/hmr` without a Host check; it holds only a hash.
- The dev profiler stores request URLs with their query, tokens included (development only).
- `LYN_ADMIN_PASSWORD` sessions from before the upgrade have no mark and aren't ended by a new password.
