# Standalone PHP Proof of Concept plan

The Phase 0 plan was to create a PoC under `sysutils/gdrive-backup/poc/`, independent of OPNsense as a PHP CLI app. Phase 1 implementation now exists there. Use only a dedicated Google test account, a dedicated OAuth project and synthetic data. Never use a production firewall configuration.

## Original proposed tree

The Phase 0 proposal below described a broader PoC that included Drive API operations. The user-authorized Phase 1 scope is narrower: OAuth authentication and token management only. Drive folder/file operations are deferred to Phase 2 and require separate authorization; the original proposal is retained here for traceability.

```text
sysutils/gdrive-backup/poc/
├── README.md
├── bin/
│   └── gdrive-poc.php
├── src/
│   ├── HttpClient.php
│   ├── DeviceFlow.php
│   ├── TokenStore.php
│   └── DriveClient.php
├── tests/
│   ├── fixtures/
│   └── run.php
└── .gitignore
```

No `composer.json` is needed initially unless the current package/API library proves necessary and compatible. Prefer PHP standard facilities for HTTPS form posts, JSON and files. First check which PHP version and extensions are available on the eventual PoC host. If PHP streams are used, explicitly set HTTPS peer/name verification and a timeout; if ext-curl is selected, check it as an existing runtime extension rather than adding a package without need. Optional Docker may pin PHP for reproducibility, but should not be required.

The `.gitignore` must exclude the local OAuth configuration, token JSON, lock/temp files, captured HTTP traffic and generated synthetic backup artifacts. Do not place secrets under a tracked fixture directory.

## Actual Phase 1 structure

```text
sysutils/gdrive-backup/poc/
├── .dockerignore
├── .env.example
├── .gitignore
├── Dockerfile
├── README.md
├── compose.yaml
├── bin/
│   ├── _bootstrap.php
│   ├── authorize.php
│   ├── check-token.php
│   ├── refresh.php
│   ├── revoke.php
│   └── status.php
├── data/
│   └── .gitkeep
├── src/
│   ├── AuthorizationCommand.php
│   ├── Config.php
│   ├── GoogleDeviceAuth.php
│   ├── HttpClient.php
│   ├── OAuthException.php
│   ├── TokenStoragePath.php
│   └── TokenManager.php
└── tests/
    └── run.php
```

The implementation adds a small configuration loader, safe OAuth exception type and CLI bootstrap. `check-token.php` is an additional non-sensitive command that exercises automatic refresh without calling Drive. One small in-house PHP test runner and fake HTTPS transport replace an external test framework. No Composer package is used.

## Original proposed commands and current disposition

Suggested CLI actions:

- `authorize.php` — request device/user code, print the returned URL and user code, then poll with the returned interval until granted, denied or expired.
- `status.php` — show only local authorization state and expiry metadata, never tokens.
- `refresh.php` — force a refresh-token exchange. This Phase 1 command checks the token endpoint only; it does not call Drive.
- `check-token.php` — return an access token internally, refreshing automatically when required, and print only non-sensitive result metadata.
- `folder create|show` — deferred to Phase 2; no Drive request is in this Phase 1 PoC.
- `file upload|list|download|delete` — deferred to Phase 2; no Drive request is in this Phase 1 PoC.
- `revoke.php` — call Google revocation and remove local tokens after resolved outcome.

Commands should return nonzero exit codes for failed authorization/API/integrity outcomes and print sanitized diagnostics. Use strict mode or explicit validation for missing credentials and expired test state.

## Phase 1 implementation decisions

- PHP uses 7.4-compatible syntax. The PoC Docker image uses the official PHP 8.3 CLI image. The actual `PLUGIN_PHP` target remains unknown in this sparse checkout; do not infer OPNsense compatibility from the PoC image.
- The application requests exactly `drive.file`. A returned different scope is rejected; if the response omits `scope`, the requested scope is stored as unconfirmed.
- Device authorization code stays in process memory and is not displayed or written to disk. Tokens are stored in `data/tokens.json` by default. Relative storage is limited to that ignored file; an absolute location outside the repository is allowed only as `tokens.json` in a PHP-user-owned `0700` directory with safe ancestors. `TokenStoragePath` validates token, lock and temporary paths. Existing directories are never chmodded; newly created directories are `0700`, and token/lock files are `0600`.
- Stored token records are bound to the authorizing OAuth Client ID, without persisting the Client Secret. A mismatched Client ID blocks token use and refresh. Legacy records without an association require reauthorization, while remote revocation remains available.
- `.env` is the local BYOC configuration file and is required to be owner-readable only. `.env`, token files, logs and temporary files are Git-ignored and Docker build context exclusions are explicit.
- cURL verifies TLS peer and hostname, uses HTTPS-only endpoint validation, 5-second connect and 20-second total timeouts, no redirects and a 64 KiB response cap. Poll retries are bounded; connection timeouts use exponential backoff, `slow_down` increases later intervals, 429 responses honor bounded `Retry-After`, and expiry/cancellation are checked before every request.
- `AuthorizationCommand` owns the production CLI authorization orchestration; tests inject synthetic HTTP, clock and output callbacks into that same code path.
- Token management includes forced refresh, refresh-if-needed, refresh-token preservation/rotation, revoked-token state, confirmation for revocation and distinct remote/local revocation outcomes.
- This Phase 1 implementation contains no Drive API request, OPNsense integration, backup handling or production storage design.

## Phase 1 status

Phase 1.1 adds regression cases for findings F01–F07, but PHP syntax checks and automated execution remain pending because PHP is absent and Docker cannot access its daemon in the coding environment. The owner has since reported one successful External / Testing device authorization after adding the browser account to Audience > Test users, plus a separate status/persistence check. The remaining manual token-lifecycle validation is required; details and rerun commands are recorded in [the Phase 1 implementation report](11-phase-1-implementation-report.md) and [the Phase 1.1 report](12-phase-1-1-review-and-hardening.md). Phase 2 must not start without separate authorization.

## Original Phase 0 implementation sequence

### 1. OAuth registration and prerequisites

Create a user-owned test Google Cloud project, enable Google Drive API, choose device client type and configure consent/audience correctly. Keep the project in Testing only for short tests and expect seven-day refresh-token expiry with Drive scope. Record consent screen mode, client type and account type for every run. Store only synthetic client credentials locally; do not add them to Git.

### 2. HTTP transport and Device Flow

Implement small form-encoded HTTPS POST and JSON decoding with certificate verification, connect/total timeouts, bounded response sizes and redacted errors. Verify device request fields, dynamic URL/code display, dynamic expiry, polling interval, pending/slow-down/denied/expired/invalid-client/admin-policy errors and quota failure. Honor `slow_down` by increasing future poll delay per RFC 8628. Do not busy-poll or sleep in any WebGUI request; CLI PoC may wait in a bounded loop.

### 3. Token persistence and refresh

The Phase 0 proposal suggested persisting client ID and secret with tokens. Phase 1 keeps those settings in the owner-only `.env` file and stores access/refresh tokens, expiry timestamp, granted scope and token type in owner-only JSON with atomic temp-write/rename and an exclusive lock. The device code stays in process memory and is cleared at terminal state. Force a refresh, then test a simulated expired access token. Verify restart/reload reads the refresh token and does not print it.

### 4. Google Drive API v3

Use only the Google Drive REST API v3. Verify a `drive.file` token can create one app-owned visible folder, then upload a synthetic file to it. List with exact `fields`, `trashed=false`, `name`/parent queries and pagination; download bytes and compare SHA-256 with the synthetic source; delete the synthetic file and verify it is absent/trash-state as expected. Test folder creation/list/rotation under a Google Workspace test account separately from a personal consumer account. Do not assume existing folder-ID access.

### 5. Revocation and recovery

Revoke the refresh token, remove local token material, verify new Drive requests fail, and verify the CLI reports reauthorization-required without retry loops. Test access-denied and expired-code cases with synthetic/fake HTTP fixtures where practical.

## Acceptance criteria

All criteria must pass before Phase 2 completion:

1. Device authorization request uses a TVs/Limited Input client and exactly `drive.file` (plus any separately approved identity scopes).
2. CLI displays Google's returned verification URL and user code without modifying them.
3. Polling honors returned interval/expiry and handles pending, slow-down, denied, expired, malformed, quota and admin-policy responses.
4. Grant returns a usable access token and refresh token; actual granted scopes are checked.
5. Tokens persist across process restart and are not printed or committed; files have restrictive permissions and writes are atomic/locked.
6. An expired access token is renewed using the refresh token and the new token works.
7. The client creates an app-owned Drive folder using the user account.
8. A synthetic text file uploads with a stable ID and expected metadata.
9. File listing returns the created file; pagination behavior is tested using fixtures or multiple pages.
10. Downloaded file bytes match the original SHA-256.
11. File deletion succeeds and subsequent listing confirms expected state.
12. Token revocation is requested; local token data is erased; UI/CLI reports outcome safely.
13. Failure paths exit cleanly with sanitized messages and bounded timeouts.
14. No production configuration, real firewall secrets, or test account credentials are in Git.
15. If using an actual Google account, repeat separately for a consumer account and a Workspace account; document any admin controls and consent-screen state.

## Out of scope for the first PoC

- OPNsense WebGUI, controller/API endpoints, XML config persistence, package installation and cron jobs.
- Existing-folder selection, Google Picker and Shared Drive support until the app-owned My Drive case works.
- Production credentials, centrally managed OAuth apps, redirect service, backup encryption integration and production firewall state.
- Full security certification or a claim of Google policy approval.

## Risks to resolve before integration

- Device client secret semantics and Google policy approval for firewall appliance software.
- Token and client-secret storage/recovery model that avoids accidental config export while surviving restart.
- `drive.file` access to app-created folder through the selected PHP Drive client/library.
- Long-term consent configuration: Personal mode is creator-only, Testing expires and External production may require verification.
- Existing WebGUI page extension path for non-blocking auth status and controls.
