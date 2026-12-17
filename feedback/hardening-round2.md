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
| H-45 | High | A role that was given the console's ability could give itself `*`, join a stronger group, or delete roles. | Changes need the permissions involved, `*` or `rbac.manage`. | P `delegatesCantEscalate` |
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

## Upgrade notes

- **Password changes sign the user out**, in the session that made the change too. Call `Auth::login($id)` after it. Code
  that re-hashes a password itself after `Auth::login()` ends that session once. `Auth::id()` may now run the query that
  `Auth::user()` runs. Custom resolvers are unaffected.
- **Access Control** in the console: when `ability:` is a permission given by roles, users without `*` or `rbac.manage` can
  only hand out what they hold. Give administrators `*` or `rbac.manage` before upgrading if they have neither.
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
- A gate, guard or authenticator that lets staff into the console lets them change Access Control unless an `rbac.manage`
  gate is defined (kept for compatibility; documented in `docs/admin.md`).
- User HTML with `<img name="querySelector">` and similar can still break the page it is on (no code runs).
- `lyn serve` on a single file answers `/_lyn/hmr` without a Host check; it holds only a hash.
- The dev profiler stores request URLs with their query, tokens included (development only).
- `LYN_ADMIN_PASSWORD` sessions from before the upgrade have no mark and aren't ended by a new password.
