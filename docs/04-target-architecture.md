# Proposed target architecture

## Goals and constraints

Extend the existing provider. Preserve its current service-account configuration and behavior for users who already have it. Add a selectable OAuth user-authentication path that uses Google Device Authorization Flow, BYOC credentials, Drive API v3 and the least-privilege `drive.file` scope. Reuse the provider interface, source configuration XML, encryption, scheduler and retention where appropriate. Keep OAuth state separate from the backup algorithm and avoid dependencies beyond the existing Google API PHP Client and standard PHP/runtime facilities.

This is a proposal, not a settled implementation. The WebGUI integration mechanism and Google product/policy fit remain validation gates.

## Proposed components

```mermaid
flowchart LR
    Admin[WebGUI administrator] --> UI[Existing remote-backup page plus OAuth status/action UI]
    UI --> API[Authenticated non-blocking start/status/disconnect API]
    API --> Flow[Device authorization coordinator]
    Flow --> GoogleOAuth[Google OAuth device/token/revoke endpoints]
    Flow --> Store[Local token store and refresh lock]
    Backup[Core remote-backup scheduler] --> Provider[OPNsense\\Backup\\GDrive]
    Provider --> Mode{Configured auth mode}
    Mode -->|legacy/default| SA[Drive::login service account]
    Mode -->|oauth| Auth[OAuth token manager]
    Auth --> Store
    SA --> Drive[Shared Drive API client]
    Auth --> Drive
    Drive --> GoogleDrive[Google Drive API v3]
    Provider --> Encrypt[Core Backup\\Base encryption]
    Provider --> Config[(Existing config.xml backup source)]
```

Suggested responsibilities:

- **`OPNsense\Backup\GDrive`** remains the provider adapter and backup orchestrator. It preserves legacy `GDriveEmail`/`GDriveP12key` settings, chooses service account when OAuth is not configured, and calls a shared Drive client for existing backup operations.
- **`Google\API\Drive`** remains the Drive API wrapper. Keep service-account `login()` behavior for compatibility; add an OAuth-client setup path that accepts a valid token provider or extend the wrapper with a configured Google client. Correct API v3 query syntax, page through results and centralize Shared Drive parameters.
- **Device authorization component** (suggested new file `src/opnsense/mvc/app/library/Google/API/DeviceFlow.php`) implements code acquisition and one due-at-a-time poll, response/error mapping, expiry and interval. It must not block a request until consent.
- **OAuth token manager/store** (suggested new file `src/opnsense/mvc/app/library/Google/API/OAuthTokenStore.php`, name/path subject to style review) owns token persistence, refresh-if-needed, a lock, atomic writes, disconnect and local deletion. Keep state storage separate from backup file logic.
- **UI/API integration** needs an OPNsense-authorized API action for start/status/disconnect, CSRF protection and browser-side polling. The plugin has no current MVC/controller or JavaScript file. Confirm whether the core backup page's extension contract permits this or whether a small plugin-owned view/controller is the accepted route. Do not introduce an unauthenticated PHP endpoint.

Potential device-only local state fields: active flow correlation ID, encrypted/secure `device_code`, user code, verification URL, expiry, `next_poll_at`, poll interval and state (`pending`, `connected`, `expired`, `denied`, `error`). Never return `device_code` to the browser. Do not persist it beyond the short authorization attempt. Only show `user_code` and verification URL to an authenticated administrator.

## Authentication mode and backwards compatibility

Use an explicit auth selector for newly configured instances, while treating old configuration with the current P12 fields and no OAuth fields as `service_account`. Do not repurpose or delete existing fields. Do not require migration just to install the feature. Preserve existing naming/prefix, encryption, changed-config and retention semantics initially; fix correctness defects with regression coverage as separate, reviewable behavior changes.

Service-account authentication should continue using existing `Drive::login($client_id, $privateKeyB64)`. OAuth should use the same Drive API operations after obtaining a user access token, with one shared backend path for list/upload/download/delete. OAuth storage must be separate from backup metadata and must not be included in a remotely uploaded OPNsense config backup without an explicit, secure export decision.

## Non-blocking authorization experience

```mermaid
sequenceDiagram
    participant Browser as Authorized WebGUI browser
    participant API as OPNsense API action
    participant Flow as DeviceFlow coordinator
    participant Google as Google OAuth
    participant Store as Local secure state
    Browser->>API: Start authorization (CSRF-protected)
    API->>Flow: request device/user code
    Flow->>Google: POST /device/code (client_id, scope)
    Google-->>Flow: codes, verification_url, expires_in, interval
    Flow->>Store: persist short-lived private device_code and next_poll_at
    API-->>Browser: verification_url, user_code, expiry only
    loop every interval while pending
        Browser->>API: get status
        API->>Flow: poll only if next_poll_at has arrived
        Flow->>Google: POST /token (device grant)
        Google-->>Flow: pending / slow_down / terminal token/error
        Flow->>Store: update poll state or persist refresh token
        API-->>Browser: safe status, no secret tokens
    end
```

The browser poll should be scheduled from Google's returned `interval`. Each status action must be short. The server should reject premature polls, throttle repeated starts, enforce one in-flight flow, expire state, and apply RFC 8628 `slow_down` interval increase. Use a random state/correlation token bound to the logged-in WebGUI session; do not use the device code as a browser-visible identifier.

## Drive folder strategy under `drive.file`

For a later, separately authorized Drive API validation phase, create an app-owned visible root folder in the authorized user's My Drive. Store its Drive ID and an app-private metadata marker in local state. Upload test files as children and list only app-owned files. Do not start with arbitrary manually entered folder IDs. Phase 1 is limited to OAuth authentication and token management and makes no Drive API calls.

Before offering existing folder selection or Shared Drive targets, validate how Google Picker can be introduced through OPNsense's WebGUI and how the selected item is shared with the app. `supportsAllDrives`, `includeItemsFromAllDrives`, `corpora`, `pageToken`, trash state and role-based deletion need separate API checks. A manually pasted folder ID must never be treated as an authorization grant.

## Token refresh lifecycle

```mermaid
stateDiagram-v2
    [*] --> Disconnected
    Disconnected --> Pending: admin starts Device Flow
    Pending --> Pending: authorization_pending / wait interval
    Pending --> Pending: slow_down / increase interval
    Pending --> Connected: tokens granted; persist refresh token
    Pending --> Disconnected: denied / expired / cancelled
    Connected --> Connected: access token valid
    Connected --> Refreshing: token expired or near expiry
    Refreshing --> Connected: refresh succeeds; atomically store new token data
    Refreshing --> ReauthorizationRequired: revoked / invalid_grant / admin policy
    Connected --> Disconnecting: admin requests disconnect
    Disconnecting --> Disconnected: revoke attempt resolved and local tokens removed
    ReauthorizationRequired --> Pending: admin reauthorizes
```

Refresh-token storage must survive reboot. Protect refresh and write with a lock; re-read after acquiring the lock; write a temp file with restrictive mode and atomically rename. Treat refresh-token invalidation as an explicit reauthorization state. A successful local disconnect should revoke remotely when possible, remove local state, clear UI status and report if Google revocation failed.

## Exact existing files expected to change

These are the minimal candidates based on the current tree; implementation may adjust after OPNsense UI conventions are verified.

1. `sysutils/gdrive-backup/src/opnsense/mvc/app/library/OPNsense/Backup/GDrive.php` — add auth-mode/config-field handling and route user-authenticated requests through shared API behavior while preserving current provider contract.
2. `sysutils/gdrive-backup/src/opnsense/mvc/app/library/Google/API/Drive.php` — expose OAuth client configuration or accept a token provider; fix v3 request/query/list behavior and common Drive operations.
3. `sysutils/gdrive-backup/Makefile` — only if verified API-client, PHP-extension or UI/runtime dependency changes are actually needed. Do not add a package for Device Flow prematurely.
4. `sysutils/gdrive-backup/src/etc/inc/plugins.inc.d/gdrive.inc` — only if the UI/config-sync lifecycle requires another hook; current XML-RPC mapping alone is not a device-flow route.

Potential new files:

- `sysutils/gdrive-backup/src/opnsense/mvc/app/library/Google/API/DeviceFlow.php` — protocol state and OAuth HTTP requests.
- `sysutils/gdrive-backup/src/opnsense/mvc/app/library/Google/API/OAuthTokenStore.php` — local token persistence, refresh serialization and disconnect.
- One OPNsense API controller and one JS/view integration if the current core page has a supported extension point. Their exact class/file paths must be selected after checking current MVC plugin routing and core page implementation; the current sparse plugin does not establish those conventions.

No POC-only CLI files should be copied wholesale into an eventual upstream PR. The standalone PoC is evidence and may inform a smaller production implementation.

## Scheduled backup execution

Core remains in charge of scheduling. Its dispatcher calls `GDrive::backup()`, which retrieves valid credentials, encrypts `/conf/config.xml`, lists files in the authorized app folder, performs change detection, uploads if needed and applies retention. Device authorization and refresh occur before the Drive API operations, not in the scheduler itself. A scheduled run with invalid/revoked refresh token should fail safely and report reauthorization required; it must not wait for an administrator or leave the cron process hung.

## Decisions to keep open

- Whether the approved target requires a shared Google Cloud OAuth client type supported by end users' projects.
- How to store client secret and refresh token securely without unintentionally exporting them through `config.xml`, XML-RPC synchronization or backups.
- Whether the web UI uses the existing core page extension contract or a plugin-owned config/auth page.
- Whether app-managed folder only is acceptable or Google Picker is required for existing folders/Shared Drives.
- Whether Google API PHP Client can be configured with user OAuth tokens and refreshed without adding dependencies.
