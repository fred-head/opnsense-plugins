# Phase 1.1 – Review and hardening report

**Updated:** 2026-11-30
**Branch:** `poc/gdrive-device-flow`
**Starting commit:** `ccafd068075d8021a01247c15b7f3b3783a6c485`
**Scope:** Findings F01–F08 against the standalone PHP PoC only. No Google credentials were used and no live Google request was made.

## Review scope and starting state

The working tree was clean at the starting commit and the sparse checkout remained `sysutils/gdrive-backup`. Root `AGENTS.md`, project documentation and the Phase 1 implementation report were reviewed before changes. Each finding was checked against the source at the starting commit.

F01 was present as reported: `bin/authorize.php` passed the returned `$device` array in the second argument position, which the `GoogleDeviceAuth::waitForAuthorization()` signature reserves for a callable. F02–F06 also matched the source: the implementation chmodded existing token directories, accepted unsafe custom token paths, retried poll timeouts without increasing their interval, had request-boundary gaps around expiry/cancellation, and did not bind persisted tokens to a Client ID. F07 was valid because the test suite did not call the production authorization orchestration. F08 remains a verification blocker until the new and existing tests and syntax checks run under PHP.

## Finding tracker

| Finding ID | Severity | Description | Remediation | Verification | Status |
|---|---|---|---|---|---|
| F01 | High | Authorization CLI supplied `$device` where the pending callback is expected. | Added `AuthorizationCommand` and changed `authorize.php` to pass the three expected inputs: config, pending callback and cancellation callback. Device code remains private to the flow object. | Test `production CLI authorization orchestration persists tokens with safe output` calls the production orchestration with synthetic HTTP. PHP execution is pending. | Fixed – verification pending |
| F02 | Medium | Config and token writes changed existing directory permissions and path validation differed by operation. | Added shared `TokenStoragePath` validation for token, lock and temporary paths. Existing directories/files must be private and PHP-user-owned; existing modes are never changed. New directories are created mode `0700`; token and lock files are mode `0600`. Unsafe filesystem objects and symlinks are rejected. | Regression cases cover created/existing directory modes, unsafe permissions, symlinks, and validation during status/refresh/revoke. PHP execution is pending. | Fixed – verification pending |
| F03 | Medium | Custom token paths could write under tracked source or leak through Git/Docker build context. | Relative paths are limited to `data/tokens.json`; repository paths outside the ignored PoC data directory are rejected. An absolute external path must end in `tokens.json` in a private directory; writable ancestors require sticky-bit protection. Git and Docker ignore rules cover `.env*` (except `.env.example`), token/credential names, lock, log and temp files. | Regression cases cover traversal, repository paths and unsafe writable ancestors. `git check-ignore` confirmed `.env`, synthetic token/credential names, lock and temp names are excluded; `.env.example` is tracked and not ignored. Compose config parsed. Docker image build is blocked by environment restrictions. | Fixed – verification pending |
| F04 | Medium | Poll timeout retries reused the current interval. | Transport timeouts now double subsequent polling delay, bounded by the configured maximum and authorization expiry. `slow_down` retains its five-second increase; HTTP 429 increases the interval and respects a bounded `Retry-After`. | Deterministic clock/sleep tests cover exponential timeout timing and 429 `Retry-After`. PHP execution is pending. | Fixed – verification pending |
| F05 | Medium | A retry could poll at/after expiry or after cancellation; the limit counted poll cycles rather than requests. | Expiry and cancellation are checked immediately before each attempt and again after the response. Waits terminate at expiry; cancellation after an in-flight success is checked before token persistence. The global cap counts every request, including retries. | Tests cover exact expiry, expiry during retry delay, cancellation during retry delay, cancellation before polling and cancellation before persistence. PHP execution is pending. | Fixed – verification pending |
| F06 | Medium | Stored token data was not associated with its OAuth Client ID. | Authorized records now store `client_id`, never `client_secret`. Status flags mismatches, absent configuration and legacy records without association. Access-token return and refresh fail before network access on a mismatch. Revocation remains available for legacy records. | Tests cover matching/mismatching IDs, no refresh request on mismatch, legacy reauthorization, revocation, and absence of the Client Secret. PHP execution is pending. | Fixed – verification pending |
| F07 | Medium | Class-only tests missed CLI argument wiring; the cancellation test used a second flow instance without the original device code. | The actual production orchestration lives in `AuthorizationCommand`; the CLI calls it and tests invoke that same component using a synthetic transport. The cancellation fixture now uses the original active flow instance. | CLI orchestration tests cover persistence, safe output, meaningful success/denial/cancellation exit codes and cancellation after an in-flight response. PHP execution is pending. | Fixed – verification pending |
| F08 | High | Automated tests and PHP lint had not been run. | Checked the current environment and attempted the requested checks. No PHP CLI is installed. Docker Compose is present, but Docker Engine/buildx cannot build in the sandbox. No packages were installed and no permissions were bypassed. | `php -v`, `php -m`, `php tests/run.php` and all-file `php -l` were attempted and could not execute. See verification results below. | Blocked |

## Implementation details

### Components and affected files

- [`TokenStoragePath.php`](../sysutils/gdrive-backup/poc/src/TokenStoragePath.php) centralizes token-path and filesystem checks. It rejects traversal, symlinked path components, repository files outside the ignored PoC data directory, non-`tokens.json` paths, non-regular objects, unsafe owner/mode, and unrecognized existing token files. It requires PHP POSIX support to compare owner IDs with the effective PHP user.
- [`Config.php`](../sysutils/gdrive-backup/poc/src/Config.php) uses the shared path validator and exposes a validated, secret-free Client ID lookup for local status.
- [`TokenManager.php`](../sysutils/gdrive-backup/poc/src/TokenManager.php) validates paths on status/read/write/refresh/revocation, persists Client ID association, rejects mismatches before token use, and validates the lock file without changing existing directory modes.
- [`GoogleDeviceAuth.php`](../sysutils/gdrive-backup/poc/src/GoogleDeviceAuth.php) uses exponential timeout backoff, bounded `Retry-After`, a total request cap, and expiry/cancellation checks before each request and after each response.
- [`HttpClient.php`](../sysutils/gdrive-backup/poc/src/HttpClient.php) classifies cURL operation timeouts and captures only `Retry-After` response metadata.
- [`AuthorizationCommand.php`](../sysutils/gdrive-backup/poc/src/AuthorizationCommand.php) is the production authorization orchestration exercised by CLI-level offline tests.
- [`authorize.php`](../sysutils/gdrive-backup/poc/bin/authorize.php) delegates to that orchestration; [`status.php`](../sysutils/gdrive-backup/poc/bin/status.php) compares local token ownership with the configured Client ID.
- [`tests/run.php`](../sysutils/gdrive-backup/poc/tests/run.php) now contains 42 synthetic test cases, including the new regression coverage. None were executed in this environment.
- [`poc/.gitignore`](../sysutils/gdrive-backup/poc/.gitignore) and [`poc/.dockerignore`](../sysutils/gdrive-backup/poc/.dockerignore) exclude generated credentials, tokens, lock files, logs and temporary files while preserving `.env.example`.
- [`poc/README.md`](../sysutils/gdrive-backup/poc/README.md) documents the POSIX extension, private data directory requirement, supported token path rules, Client ID binding and expanded manual checks.

Current code touchpoints: F01 is wired in [`authorize.php:20`](../sysutils/gdrive-backup/poc/bin/authorize.php#L20) and [`AuthorizationCommand.php:8`](../sysutils/gdrive-backup/poc/src/AuthorizationCommand.php#L8), with the corrected call at line 29. F02/F03 path policy begins at [`TokenStoragePath.php:8`](../sysutils/gdrive-backup/poc/src/TokenStoragePath.php#L8); repeated operation checks are in [`TokenManager.php:347`](../sysutils/gdrive-backup/poc/src/TokenManager.php#L347) and `:431`. F04/F05 polling checks and backoff are in [`GoogleDeviceAuth.php:96`](../sysutils/gdrive-backup/poc/src/GoogleDeviceAuth.php#L96), with final expiry/cancellation checks at `:357`; cURL timeout classification is [`HttpClient.php:115`](../sysutils/gdrive-backup/poc/src/HttpClient.php#L115). F06 association checks are [`TokenManager.php:314`](../sysutils/gdrive-backup/poc/src/TokenManager.php#L314), while configured-ID status lookup is [`Config.php:62`](../sysutils/gdrive-backup/poc/src/Config.php#L62). F07's production command regression coverage starts at [`tests/run.php:595`](../sysutils/gdrive-backup/poc/tests/run.php#L595).

### Token record and migration behavior

New records include `state`, `client_id`, `access_token`, `refresh_token`, `token_type`, `expires_at`, `granted_scopes`, `scope_confirmed` and `updated_at`. They never include the OAuth Client Secret. An older authorized record without `client_id` is not used or refreshed; status requires reauthorization. Its stored refresh token remains available only for the explicit revoke command. A Client ID mismatch similarly blocks status as authorized, access-token return and refresh.

### Polling and cancellation behavior

The device authorization interval is the lower bound. A transport timeout doubles the current interval for later attempts up to the implementation's cap; `slow_down` adds five seconds. A 429 response adds five seconds and waits at least the bounded `Retry-After` delay. Every sleep is bounded by the device expiry. Expiry and cancellation are checked immediately before each token HTTP request; successful in-flight responses are discarded if cancellation or expiry is observed before token storage. Retry attempts count toward the 2,000-request cap.

### Deviations and additional implementation constraints

- Two small in-house classes were added: `AuthorizationCommand` makes the real CLI orchestration testable, and `TokenStoragePath` keeps sensitive path/permission rules in one place. No framework, OAuth library or third-party dependency was added.
- The Docker token bind mount now targets `/data`, separate from the read-only source mount. This lets the path validator protect token storage even when the repository itself has writable parent directories.
- PHP POSIX support is now required to compare filesystem owners with the process effective UID. This is a runtime extension constraint beyond the original cURL/JSON requirement; the owner must confirm it in `php -m`.
- The OAuth flow, client type, BYOC model and exact `drive.file` scope remain unchanged. No Phase 2 work or plugin integration was added.

## Verification results

| Check | Result |
|---|---|
| `php -v` | **Blocked:** `/bin/bash: php: command not found` (exit 127). |
| `php -m` | **Blocked:** PHP CLI unavailable (exit 127); cURL, JSON and POSIX modules could not be inspected. |
| `php tests/run.php` | **Not executed:** PHP CLI unavailable (exit 127). Test cases authored: 42; passed/failed counts are therefore unavailable, not zero-pass. |
| `find src bin tests -name '*.php' -print0 \| xargs -0 -n1 php -l` | **Not executed:** `xargs: php: No such file or directory` (exit 127). The 14 PHP files have no runtime syntax result. |
| `docker compose config` | **Passed:** Compose configuration parsed; source is read-only, `data/` is a separate writable mount, no ports are published. |
| `docker compose build` | **Blocked:** Buildx could not write `/home/fredmin/.docker/buildx/activity/...` because that path is read-only in the managed sandbox. Earlier Docker Engine inspection also reported permission denied for `/var/run/docker.sock`. No attempt was made to bypass either restriction. |
| `git diff --check` | **Passed:** no whitespace errors in the current diff. |
| Synthetic Git ignore checks | **Passed:** `git check-ignore` excluded `.env`, `data/tokens.json`, `data/credentials.json`, synthetic `.lock`, `.tmp`, and `.tmp.*` names. `git check-ignore --no-index -q .env.example` returned 1 (not ignored), and `git ls-files` confirmed `.env.example` is tracked. |
| Live Google OAuth | **Not performed during this review:** no credentials were requested or used. The repository owner later reported a successful authorization; see the follow-up below and [the Phase 1 implementation report](11-phase-1-implementation-report.md). |
| Original plugin source | **Unchanged:** all source changes are under `poc/`; no Drive operations or OPNsense integration were added. |

## Remaining limitations and readiness

- Runtime correctness and PHP syntax are not yet verified. The repository owner must run the native checks below (or run them in an available PHP 8.3 CLI environment) before live Google testing.
- Docker remains optional. If the owner wants container verification, `docker compose build` and the test command should be run in an environment with a writable Docker buildx state directory and accessible daemon.
- The local token JSON remains plaintext protected by filesystem ownership and permissions. This is not an OPNsense production secret-storage design.
- Path ownership validation requires PHP POSIX support. Compatibility with an eventual OPNsense PHP package remains unknown because this sparse checkout does not contain the shared `PLUGIN_PHP` definition.
- The OPNsense limited-input-device policy question, BYOC client/audience availability, Workspace behavior and all live Google integration behavior remain open. Technical endpoint support is not policy approval.
- A same-user process can still race filesystem checks or read local tokens; filesystem permissions do not protect against the PHP user, root, or a compromised host.

**Additional implementation constraint:** Accurate effective-UID comparison makes the PHP POSIX extension a runtime requirement for token storage. The official PHP CLI image is expected to include it, but the Docker image was not built here; the owner must confirm `posix` appears in `php -m`.

**Manual Google integration readiness at the time of this review: CONDITIONAL GO.** The focused source changes and offline test cases are authored, but the review had not yet observed live authentication. The owner later reported the partial live result below. Automated tests and full PHP syntax verification remain outstanding.

### Owner live follow-up (2026-11-30)

After this review, the owner reported that an External / Testing project initially showed Google's testing-only 403 `access_denied` page. Adding the browser account to **Google Auth Platform > Audience > Test users** allowed a fresh device authorization to complete. Docker Compose output confirmed receipt of access and refresh tokens and owner-only local storage; a separate status invocation showed persisted local authorization metadata and `drive.file`. The owner did not provide credentials or token values. This validates only the initial authorization and local status path for one test setup; explicit refresh, automatic refresh, revocation and error-path checks remain pending. The [Phase 1 implementation report](11-phase-1-implementation-report.md) tracks the checklist.

## Owner verification commands

Native execution from `sysutils/gdrive-backup/poc/`:

```sh
php -v
php -m
php tests/run.php
find src bin tests -name '*.php' -print0 | xargs -0 -n1 php -l
```

Optional Docker verification, from the same directory:

```sh
docker compose build
chmod 700 data
LOCAL_UID="$(id -u)" LOCAL_GID="$(id -g)" docker compose run --rm poc php tests/run.php
```

Then verify from the repository root:

```sh
git diff --check
git check-ignore -v -- sysutils/gdrive-backup/poc/.env
git check-ignore -v -- sysutils/gdrive-backup/poc/data/tokens.json
git check-ignore -v -- sysutils/gdrive-backup/poc/data/credentials.json
```

The manual Google checklist remains in [the Phase 1 report](11-phase-1-implementation-report.md), including changed Client ID, cancellation, denial, expiry and revocation scenarios. Use a dedicated Google Cloud test project and do not share OAuth credentials or token files.
