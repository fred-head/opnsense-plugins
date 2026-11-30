# Standalone PHP Proof of Concept plan

The PoC is planned under `sysutils/gdrive-backup/poc/` in this fork and will run independently of OPNsense as a PHP CLI app. It is not part of the current Phase 0 work. Use only a dedicated Google test account, a dedicated OAuth project and synthetic files. Never use a production firewall configuration.

## Minimal proposed tree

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

## Planned commands

Suggested CLI actions:

- `auth start` — request device/user code, print the returned URL and user code, then poll with the returned interval until granted, denied or expired.
- `status` — show only connected/pending/expired state and expiry metadata, never tokens.
- `refresh` — force a refresh-token exchange and verify the new access token can call Drive.
- `folder create|show` — create/find the app-owned test folder.
- `file upload|list|download|delete` — operate on one synthetic file.
- `revoke` — call Google revocation and remove local tokens after resolved outcome.

Commands should return nonzero exit codes for failed authorization/API/integrity outcomes and print sanitized diagnostics. Use strict mode or explicit validation for missing credentials and expired test state.

## Implementation sequence

### 1. OAuth registration and prerequisites

Create a user-owned test Google Cloud project, enable Google Drive API, choose device client type and configure consent/audience correctly. Keep the project in Testing only for short tests and expect seven-day refresh-token expiry with Drive scope. Record consent screen mode, client type and account type for every run. Store only synthetic client credentials locally; do not add them to Git.

### 2. HTTP transport and Device Flow

Implement small form-encoded HTTPS POST and JSON decoding with certificate verification, connect/total timeouts, bounded response sizes and redacted errors. Verify device request fields, dynamic URL/code display, dynamic expiry, polling interval, pending/slow-down/denied/expired/invalid-client/admin-policy errors and quota failure. Honor `slow_down` by increasing future poll delay per RFC 8628. Do not busy-poll or sleep in any WebGUI request; CLI PoC may wait in a bounded loop.

### 3. Token persistence and refresh

Persist JSON with owner-only permissions, atomic temp-write/rename and an exclusive lock. Store `client_id`, `client_secret`, refresh token, access token, expiry timestamp, granted scope and token type; keep device code only while authorization is pending and remove it at terminal state. Force a refresh, then test a simulated expired access token. Verify restart/reload reads the refresh token and does not print it.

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
