# Phase 1 implementation report

**Updated:** 2026-11-30
**Branch:** `poc/gdrive-device-flow`
**Phase state:** Implementation authored. Automated execution and live Google validation remain pending because PHP is not installed and the Docker socket is inaccessible in this environment. Phase 2 has not started.

This document preserves the Phase 1 implementation snapshot and its original verification results. Phase 1.1 review changes and the current verification state are recorded separately in [the Phase 1.1 report](12-phase-1-1-review-and-hardening.md); historical results below have not been rewritten.

## 1. Summary

The standalone PHP CLI PoC now implements Google's OAuth 2.0 Device Authorization Flow, local token storage, explicit and automatic refresh, local status, and remote revocation. It requests only `https://www.googleapis.com/auth/drive.file` and keeps the device code inside the flow component's process memory.

No OPNsense plugin source, core source, or unrelated plugin was modified. The PoC makes no Drive API calls and does not create files, folders, or backups. The automated test suite is present, but it could not be executed in the available environment. Therefore the code has not met the full verification definition of done, and no live Google authentication claim is made.

## 2. Actual directory structure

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

## 3. Components

| Component | Responsibility |
|---|---|
| `src/Config.php` | Loads environment variables or a strict local `.env`, validates the Google client ID/secret, cURL/JSON availability, local token path and owner-only `.env` permissions. Defines the only permitted scope. |
| `src/TokenStoragePath.php` | Shared token, lock and temporary path validation, repository exclusion, ownership and permission checks. |
| `src/HttpClient.php` | Form-encoded HTTPS POST transport with fixed Google OAuth host validation, TLS verification, timeouts, no redirects, response-size cap and injectable fake transport. |
| `src/GoogleDeviceAuth.php` | Requests a device/user code; validates URL, code, interval and expiry; keeps device code private in memory; polls with bounded retries; handles pending, `slow_down`, denial, expiry, malformed replies, scope errors and Workspace/client errors; requires a refresh token. |
| `src/AuthorizationCommand.php` | Production CLI authorization orchestration, callback wiring, safe output, cancellation handling and token persistence. The same class is exercised by offline integration tests. |
| `src/TokenManager.php` | Secure local token persistence, safe status summary, refresh-if-needed, forced refresh, refresh-token preservation/rotation, invalid-grant handling, and remote revoke plus local deletion. Uses a lock and atomic replacement. |
| `src/OAuthException.php` | Safe error categories and messages that omit response bodies and credentials. |
| `bin/authorize.php` | Interactive CLI instructions, returned URL/user code/expiry, bounded polling, cancellation and token storage. |
| `bin/status.php` | Non-sensitive local state summary; it does not contact Google. |
| `bin/check-token.php` | Internal token acquisition that refreshes within 60 seconds of expiry; reports only whether refresh occurred and does not call Drive. |
| `bin/refresh.php` | Explicit forced refresh without another interactive login. |
| `bin/revoke.php` | Typed confirmation, remote revocation outcome and separate local deletion status. |
| `tests/run.php` | Lightweight synthetic-fixture test runner with fake HTTP, clock and sleeps; no external framework or credentials. |

The PoC uses PHP 7.4-compatible syntax. The Docker image is based on the official PHP 8.3 CLI image. Phase 0 established that `PLUGIN_PHP` is defined outside the preserved sparse checkout; the actual OPNsense target PHP version remains unknown and must be read from a full build checkout before integration.

## 4. OAuth flow

```mermaid
sequenceDiagram
    participant CLI
    participant Config
    participant Flow as GoogleDeviceAuth
    participant HTTP as HTTPS client
    participant Google
    participant Store as TokenManager
    CLI->>Config: Validate client settings and token path
    CLI->>Flow: Request device authorization
    Flow->>HTTP: POST device/code (client_id, drive.file)
    HTTP->>Google: HTTPS request with TLS checks
    Google-->>HTTP: device_code, user_code, URL, expiry, interval
    HTTP-->>Flow: validated response
    Note over Flow: device_code stays private in process memory
    Flow-->>CLI: URL, user_code, expiry and interval only
    CLI->>CLI: User approves from separate browser
    loop At Google's interval until terminal outcome or expiry
        Flow->>HTTP: POST token (device grant)
        HTTP->>Google: client ID, client secret and device code
        Google-->>HTTP: pending / slow_down / denial / token response
        HTTP-->>Flow: bounded, redacted response
    end
    Flow-->>CLI: access + refresh tokens, validated scope metadata
    CLI->>Store: Save atomically under exclusive lock
```

The device code is not returned in the public metadata from `requestDeviceAuthorization`, is never printed, and is cleared from the flow object after polling ends. The application sends only the one agreed scope. A returned broader/different scope is rejected; an omitted `scope` field is recorded as unconfirmed.

## 5. Token lifecycle

```mermaid
stateDiagram-v2
    [*] --> NotAuthorized
    NotAuthorized --> Pending: authorize.php requests code
    Pending --> Pending: authorization_pending / wait
    Pending --> Pending: slow_down / add 5 seconds
    Pending --> AuthorizedLocally: valid access + refresh token; atomic save
    Pending --> NotAuthorized: denied / expired / cancelled / malformed
    AuthorizedLocally --> AuthorizedLocally: access token valid
    AuthorizedLocally --> Refreshing: expired or within 60 seconds
    AuthorizedLocally --> Refreshing: refresh.php forced request
    Refreshing --> AuthorizedLocally: refresh succeeds; preserve or rotate refresh token
    Refreshing --> ReauthorizationRequired: invalid_grant; remove token values
    AuthorizedLocally --> Revoking: revoke.php confirmation
    Revoking --> NotAuthorized: remote result reported; local token file removed
```

`status.php` reports local state and explicitly says the remote Google connection was not checked. `check-token.php` checks local expiry and contacts only the token endpoint if refresh is needed. Neither command calls the Drive API.

## 6. Security decisions

- HTTPS is restricted to `oauth2.googleapis.com`; cURL peer and hostname checks remain enabled. Connect/total timeouts are 5/20 seconds, redirects are disabled, response bodies are capped at 64 KiB, and transient retries are bounded.
- Secrets, access tokens, refresh tokens, device codes and raw API bodies are omitted from CLI messages and exception strings. The test runner also avoids printing expected/actual values on assertion failures.
- `.env` must be mode `0600`; the token directory and data file are `0700` and `0600`; writes use a temporary file plus atomic rename; state-changing operations use an exclusive lock and reread state after acquiring it.
- A new authorization is not stored without both access and refresh tokens. Invalid refresh grant removes token values and records a reauthorization-needed state. Replacement refresh tokens are accepted; an omitted replacement preserves the existing one.
- Revocation requires typing `revoke`. The CLI distinguishes Google's HTTP 200 result from local file deletion and exits nonzero when remote revocation cannot be confirmed. Google documents that revocation may affect grants to other OAuth clients in the same project, so this PoC recommends a dedicated test project.
- Tokens are stored in plaintext protected by filesystem permissions. This mechanism is PoC-only and is not a production OPNsense secret-storage decision.

## 7. Tests and verification

The count and results in this section are the historical Phase 1 baseline, recorded before Phase 1.1. The regression coverage and current environment check are summarized in the Phase 1.1 addendum below.

The mocked suite currently contains **24 test cases** covering configuration validation, unsafe `.env` and token paths, device response parsing, exact scope, interval, pending/slow-down/expiry/denial/cancellation, missing refresh token, malformed and transient HTTP responses, invalid client/scope, bounded network retries, token expiry calculation, persisted state after constructing a new manager, token file permissions, automatic/forced refresh, refresh-token preservation/rotation, invalid grant, remote revoke success/failure, local deletion and response redaction. Some cases cover multiple invalid values. Fixtures use synthetic tokens only.

| Check | Result |
|---|---|
| Automated mock tests (`php tests/run.php`) | **Not run:** `php: command not found` (exit 127). |
| PHP syntax checks (`php -l`) | **Not run:** PHP CLI is absent. |
| Optional Docker image build | **Not verified by the coding agent:** Docker Engine access was denied in its environment. The repository owner has since run the PoC container successfully; whether the owner rebuilt the image is not reported. |
| Live Google OAuth | **Partially validated by the repository owner on 2026-11-30:** device authorization succeeded after the account was added as a test user; Google returned access and refresh tokens and the PoC reported owner-only local storage. A separate Docker Compose status run showed the stored authorization, an unexpired access-token timestamp, refresh-token availability and the `drive.file` scope. No token values or account identifiers are recorded. |
| OPNsense package/style/build checks | **Not run:** Phase 1 is standalone, the shared build files are not in this sparse checkout, and no target PHP version was established. |
| Repository whitespace/delimiter checks | **Passed:** `git diff --check`; custom whitespace/newline scan across tracked and untracked files; balanced-delimiter lexical scan across all 12 PHP files. These are not substitutes for `php -l`. |

The automated mock suite and full PHP syntax checks have not been reported as run. The successful owner-reported authorization and status commands demonstrate that those CLI entry points ran in the owner's Docker environment, but do not replace the mock suite or a complete syntax check. Docker remains optional.

### Phase 1.1 addendum

Phase 1.1 corrects the authorization orchestration call, centralizes token path validation, preserves existing directory modes, binds records to the authorizing Client ID, adds timeout backoff and expiry/cancellation checks at every poll boundary, and honors bounded `Retry-After` values. Legacy token records without a Client ID are treated as requiring reauthorization; remote revocation remains available. The `AuthorizationCommand` test invokes the production orchestration with fake HTTP and verifies safe output, exit codes and persistence. These regression cases were authored after the Phase 1 baseline above; they have not passed a PHP runtime yet. Exact environment results and finding statuses are in [the Phase 1.1 report](12-phase-1-1-review-and-hardening.md).

### Owner-reported live authorization result (2026-11-30)

The owner first received Google's 403 `access_denied` page stating that the app was in testing and only approved testers could access it. After adding the Google account used in the browser to the OAuth project's **Audience > Test users** list, a fresh Device Authorization Flow completed successfully. The CLI reported that both access and refresh tokens were received and stored with owner-only permissions. A separate `docker compose run` of `status.php` confirmed local authorization metadata, refresh-token availability and the granted `drive.file` scope. This is evidence for one External / Testing setup and that account only; it does not validate Personal, Workspace/Internal or production audience behavior. The status command reads local state and does not remotely validate Google connectivity.

No device code, user code, Client ID, account identity or token value is retained in this report.

## 8. Known limitations

- No Google Drive API operations, Drive connectivity check, app-owned folder, backup, encryption, or OPNsense integration are included.
- Local `.env` and token JSON are not encrypted at rest. File mode restrictions do not protect against root, the same local user, process inspection, or a compromised host.
- The target OPNsense `PLUGIN_PHP` version is unresolved. PHP 7.4 compatibility is a source-level intent, not a tested compatibility claim.
- The Docker image build, full PHP syntax check, and automated mock suite have not been reported as completed by the repository owner. Docker execution of authorization and status commands has succeeded in the owner's environment.
- Google device authorization has been live-tested only once with an External / Testing project and an allowlisted account. Personal/Workspace behavior and the firewall's policy suitability remain unvalidated.
- Multi-process locking is implemented but no concurrent-process stress test was executed.
- Google may revoke refresh tokens or impose additional account and Workspace policy restrictions.

## 9. Deviations from the Phase 0 PoC plan

- The proposed single `gdrive-poc.php` command was replaced with separate `authorize.php`, `status.php`, `refresh.php`, `revoke.php`, and `check-token.php` scripts to make each lifecycle action reviewable and reduce accidental secret output.
- `Config.php`, `OAuthException.php`, and a shared CLI bootstrap were added; this keeps configuration and user-facing redaction consistent.
- `check-token.php` was added to expose automatic refresh without introducing a Drive API operation.
- The fake transport and JSON fixtures are inline in `tests/run.php`; no separate fixtures directory or Composer dependency is needed.
- The previous plan included Drive API v3 folder/file operations within the broader PoC. Those were excluded here to honor the authorized Phase 1 authentication/token-management scope. They remain Phase 2 work only after explicit authorization.
- The target OPNsense PHP version could not be determined from the sparse Phase 0 checkout. Code uses PHP 7.4-compatible syntax; the optional dev image uses PHP 8.3, and neither is a claim about `PLUGIN_PHP`.

## 10. Manual Google integration checklist

Run this only with a dedicated Google Cloud test project and account. Do not send the OAuth client ID/secret, user code, device code, access token, refresh token, or token file to the coding agent. Use a dedicated project because revocation may affect other clients in that project.

1. [ ] Create/select the test project, enable Google Drive API, configure Branding and Audience, and record audience, publishing state, account type and date.
2. [x] For External / Testing, add the exact browser authorization account under Google Auth Platform > Audience > Test users. Confirm the browser uses that account. The owner reported that this resolved Google's testing-only 403 `access_denied` page.
3. [x] In Google Auth Platform > Clients, use the **TVs and Limited Input devices** client. The reported device authorization completed with this client; do not substitute another client type or flow.
4. [ ] Configure local credentials from `.env.example`; run `chmod 600 .env` and `chmod 700 data`; keep the default ignored `data/tokens.json` path if its parent directories are not group/world writable, or choose a dedicated absolute `tokens.json` outside the repository in a PHP-user-owned `0700` directory with safe parent permissions.
5. [x] Run `php bin/authorize.php` (the owner used Docker Compose). Confirm Google returns a verification URL, user code, expiry and interval, and that the CLI displays the URL/user code as returned without displaying the device code.
6. [x] Open the URL on a separate browser device, enter the case-sensitive code, sign into the allowlisted account, inspect consent, and grant only `drive.file`.
7. [x] Confirm authorization finishes and reports access-token and refresh-token receipt. The owner reported both; token values are not recorded or shared.
8. [x] Run `php bin/status.php` in a separate Docker Compose invocation. The owner confirmed local authorized state, unexpired access-token metadata, refresh-token availability and the reported `drive.file` scope. This is not a Drive API connection test.
9. [x] Exit the authorization process, start a separate process/container and run `php bin/status.php` again. The reported status run confirmed that local token metadata persisted across invocations.
10. [ ] Temporarily change only the configured Client ID to another syntactically valid value, run `php bin/status.php`, `php bin/check-token.php` and `php bin/refresh.php`, then restore the original ID. Status must require reauthorization and token acquisition/refresh must fail before using the stored authorization.
11. [ ] Run `php bin/refresh.php` while the test account is still authorized. Confirm it refreshes without another Google login and reports only non-sensitive expiry/rotation information.
12. [ ] To exercise automatic renewal, wait until the displayed access-token expiry is within 60 seconds, then run `php bin/check-token.php`. Confirm it reports automatic refresh and never prints a token. It does not call the Drive API.
13. [ ] For denial, revoke/remove the previous local test grant, run authorization again and deny on Google's consent page. Confirm the CLI exits with an access-denied message and does not store a new token.
14. [ ] For cancellation, ensure no previous local authorization remains, start authorization, then press Ctrl+C while polling. Confirm the command exits with cancellation status and no token file is created.
15. [ ] For device-code expiry, start a fresh authorization and do not approve it. Wait past the `Code expires in` duration displayed by the CLI. Confirm polling stops with an expired-code message and no token data is stored.
16. [ ] Authorize once more, run `php bin/revoke.php`, and type `revoke`. Confirm remote revocation acceptance and local token deletion are reported separately; then confirm `php bin/status.php` reports no local authorization. Verify the app connection in [Google Account Security](https://myaccount.google.com/connections) if needed.
17. [ ] Repeat account/audience checks with a dedicated Workspace test account only if available; record any `org_internal` or `admin_policy_enforced` behavior. Do not use production Drive data.

If revocation fails, the CLI still deletes local tokens and exits nonzero. Use Google's account connections page to remove consent and record that remote revocation was not confirmed. External Testing Drive grants expire after seven days; that short lifetime is expected and should not be reported as durable authorization.

## 11. Remaining blockers and Phase 2 requirements

Phase 1 manual validation is partial: one External / Testing authorization, token acquisition, local persistence and a separate status invocation have succeeded according to the repository owner. Explicit refresh, automatic refresh, revocation, denial, cancellation, expiry, Workspace behavior and the remaining checklist are still pending. The automated mock suite and full PHP syntax checks also remain unreported. Before treating Phase 1 as validated, complete those checks and record non-sensitive audience/account-type results. Google's policy suitability for an OPNsense appliance and BYOC source distribution remains unresolved; technical success is not policy approval.

Phase 2 requires separate explicit user authorization. Its scope may validate refresh/persistence/revocation more broadly and then Drive API v3 operations with a synthetic file/folder under `drive.file`, including app-owned folder, list/download/delete semantics and consumer plus Workspace behavior. It must not integrate the code into the OPNsense plugin, use production configuration, or claim compatibility until the actual supported OPNsense PHP/FreeBSD/build matrix is established.

## 12. Commands

Native:

```sh
cd sysutils/gdrive-backup/poc
php tests/run.php
find src bin tests -name '*.php' -print0 | xargs -0 -n1 php -l
php bin/authorize.php
php bin/status.php
php bin/check-token.php
php bin/refresh.php
php bin/revoke.php
```

Optional Docker from the PoC directory:

```sh
docker compose build
LOCAL_UID="$(id -u)" LOCAL_GID="$(id -g)" docker compose run --rm poc php tests/run.php
LOCAL_UID="$(id -u)" LOCAL_GID="$(id -g)" docker compose run --rm poc php bin/authorize.php
```

The `find` command is a convenience for syntax checks; it checks PHP syntax only and does not establish the target OPNsense build compatibility.
