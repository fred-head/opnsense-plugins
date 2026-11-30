# Testing strategy

Phase 0 defined the test strategy below. Phase 1 includes a lightweight fake HTTP transport and standalone PHP test runner; Phase 1.1 adds command-orchestration, storage-path and retry-boundary regression cases. The owner reports one successful live Device Authorization Flow and a later status command in Docker; automated tests and full PHP syntax checks have not been reported as run. The original Phase 1 results are preserved in [the implementation report](11-phase-1-implementation-report.md); current Phase 1.1 environment results are in [the hardening report](12-phase-1-1-review-and-hardening.md).

## 1. Static and unit tests

Run in an environment with the full repository and the supported PHP versions:

- PHP syntax checks for added/changed PHP files.
- OPNsense plugin `lint`, `style`, and package targets documented by the repository's build system.
- Unit tests for OAuth response parsing, URL encoding, interval arithmetic, expiry, error mapping, granted-scope validation, atomic token-store writes and lock behavior.
- Unit tests for Drive v3 query construction, escaping, pagination, trashed filtering, metadata parsing, content hashes and retention ordering.
- Use an injectable fake HTTP transport; fixtures contain synthetic token/error responses only and no real credentials.
- Test that logs, API status payloads and CLI output redact all credentials/tokens/device codes.

### Phase 1 coverage

`sysutils/gdrive-backup/poc/tests/run.php` uses synthetic fixtures and controllable clock/sleep callbacks. It covers configuration validation; path traversal, tracked paths, symlinks, ownership and permissions; production authorization CLI wiring, safe output and exit codes; device response parsing and the exact requested scope; pending, `slow_down`, denial, expiry and cancellation boundaries; timeout exponential backoff, HTTP 429/`Retry-After`, bounded retries; token expiry, client association and legacy records; atomic owner-only persistence; automatic and forced refresh; refresh-token preservation/rotation; revoked refresh tokens; remote revocation success/failure; local token deletion; malformed responses and error redaction. Tests do not need a Google account and must not print synthetic token values. They are authored but still require PHP execution.

Phase 1 does not test Drive API file operations, OPNsense package/style targets, target PHP compatibility, concurrency across separate processes, a live Google grant or firewall integration. Those remain separate follow-up checks.

## 2. Device authorization integration tests

Use an isolated test Google Cloud project and a dedicated test account. Test the documented device client type and one scope (`drive.file`) against the real Google endpoints. Record the Cloud project audience/publishing state and account type. For **External / Testing**, add the exact account used in the browser under **Google Auth Platform > Audience > Test users**; confirm the browser selects that account. The owner reports that a missing test-user entry caused Google's testing-only 403 `access_denied` page, and adding the account allowed a fresh device flow to succeed. See the [Phase 1 implementation report](11-phase-1-implementation-report.md) for verified and pending checklist items.

- Start, display correct returned code/URL, authorize, deny, cancel, expire and restart the flow.
- Confirm actual token grant scope and refresh-token persistence.
- Simulate pending, `slow_down`, rate-limit, invalid client, Workspace admin policy and network timeout via test transport; verify no premature poll or infinite retry.
- Test External Testing seven-day behavior only as a documented short-term behavior; do not make it the normal production setup.
- Test refresh after process restart, revocation, invalid grant and Workspace policy block.

## 3. Google Drive API integration tests

Create a dedicated app-owned test folder and synthetic files only:

- Create folder and verify it is visible/listable under `drive.file`.
- Upload a generated harmless text file, list it using exact v3 fields, download and compare SHA-256, then delete and confirm expected trash/permanent-delete state.
- Use enough synthetic files or fake paginated responses to test `nextPageToken`; confirm retention only deletes plugin-owned backup files.
- Test folder ID not opened/shared through Picker, and document expected access failure instead of treating ID as permission.
- Test Shared Drive only with a dedicated Workspace test organization: membership roles, list flags, create folder, pagination, trash/delete capability and retention.
- Test storage quota/full-drive errors, 403, 404, rate limit, 429/5xx and slow network without excessive retries.

## 4. Service-account regression

Keep fixture-free and test using a dedicated old-style service account in a test Workspace Shared Drive where permitted:

- Existing `GDriveEmail`/`GDriveP12key` configuration loads without migration.
- P12 parsing and token acquisition continue to work with supported PHP/OpenSSL/Google client versions.
- Upload/list/download-comparison/delete behavior is unchanged unless explicitly corrected and documented.
- Preserve configured folder, prefix, encryption password and backup count through upgrade/save cycles.
- Run shared-drive listing and deletion tests where policy allows; confirm no OAuth branch affects service-account scope/config.

## 5. Backup behavior and data recovery

- Changed config creates one new named backup; unchanged config does not create redundant files even when exactly one historical file exists.
- Retention at 0, 1, default, invalid and over-page-size counts is validated before defining allowable values; failed deletions are not reported as successful cleanup.
- Encryption failures abort, never upload zero bytes or silently use plaintext.
- Decrypt an existing legacy encrypted backup and restore it through the OPNsense UI in a disposable VM.
- Confirm recovery when the original appliance is lost and how the encryption secret is available.
- Confirm no OAuth token/client secret appears in the uploaded configuration backup or is accidentally needed to restore firewall operation.
- Test tampering/corruption detection and clearly document current format limitations.

## 6. WebGUI, authorization and resilience

- Only authorized WebGUI roles can start, poll, cancel or disconnect; verify CSRF, session binding and response encoding.
- Device code and OAuth tokens never appear in HTML, API payloads, browser console, syslog or reverse-proxy logs.
- Multiple administrators and simultaneous scheduled backup/auth requests do not duplicate polling or race refresh-token writes.
- Refresh failure reports reauthorization required and scheduled backup exits within timeout.
- TLS validation, DNS failure, captive portal, wrong system clock and CA error produce distinct, safe user-facing statuses.
- UI closes/reloads while auth is pending; server state expires and cleans itself safely.

## 7. Isolated OPNsense VM test matrix

After PoC and code review, run in a disposable OPNsense VM using Parallels or VirtualBox. Use a snapshot and synthetic config data. Cover at least the supported current release and the oldest version maintainers say is supported; record OPNsense, FreeBSD, PHP, OpenSSL and `php-google-api-php-client` package versions.

| Scenario | Expected result |
|---|---|
| Legacy service-account config | Continues to save/run with old fields. |
| OAuth connect, reboot, scheduled run | Token survives restart; backup runs without interactive user. |
| Access token expiry | Refresh occurs once and atomically. |
| Refresh revoked/expired | Clear status and request reauthorization; no plaintext fallback. |
| Network timeout / Google 429 or 5xx | Bounded retry and safe error; cron does not hang. |
| Drive folder inaccessible | No upload/retention; clear permission error. |
| Backup count rotation | Only intended app-owned files are removed/trash-marked. |
| Restore | Download and restore synthetic backup through documented OPNsense path. |
| Disable/disconnect/uninstall | Token revocation/removal behavior matches docs; legacy settings preserved as agreed. |

## 8. Production validation gate

A production trial is a later explicit phase. It requires successful lab/regression/security review, verified recovery backup, user consent to use a dedicated Google account/project and folder, monitored failures, documented rollback, and an agreed cleanup/disconnect plan. Do not use actual firewall configuration in the standalone PoC.

## Phase 1 live integration status

The owner has completed an initial External / Testing authorization, token acquisition and local status/persistence check. The remaining dedicated-project checklist is in [the Phase 1 implementation report](11-phase-1-implementation-report.md). A passing mock suite demonstrates code paths and token handling under fixtures; it does not establish that Google accepts every BYOC client/audience combination or that an OPNsense appliance qualifies under Google's limited-input policies. Do not proceed to Phase 2 Drive operations or OPNsense integration before the user authorizes that phase.
