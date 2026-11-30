# Preliminary security analysis

This document records a source-based review of commit `cf017afb5370bb4a2d764754ac1c2d78430dff75`, the proposed OAuth design, and the standalone Phase 1 PoC. It is not a penetration test or production security review. Severity reflects potential impact on a firewall holding a highly sensitive configuration, not a confirmed exploit.

## Findings and mitigations

| Severity | Finding / evidence | Recommended mitigation |
|---|---|---|
| High | `GDrive.php:152` base64-encodes P12 private-key contents into `system.remotebackup`; Base64 is not encryption. The current configuration also stores backup encryption password at `GDrive.php:157`. | Treat `config.xml` and its exports as root-level secrets. For OAuth, assess a root-owned `0600` token file outside the ordinary config export; define persistence, backup, HA synchronization and migration semantics before choosing. Never serialize access/refresh tokens into logs or UI responses. |
| High | The current backup source is the full `/conf/config.xml`; it contains sensitive firewall, account and plugin settings. Remote encryption relies on inherited `Base::encrypt()` and a password kept in configuration. | Retain mandatory effective encryption and fail closed on encryption error. Document that a config export and backup decryption password are sensitive. Design recovery so a user can retrieve a backup without the only decryption secret being inaccessible after appliance loss. |
| High | The inspected core `Base::encrypt()` uses AES-256-CBC via `openssl enc`; CBC does not authenticate ciphertext. The plugin does not add an integrity tag. Framework source may differ by target release. | Preserve existing format for compatibility in an auth-only change, but plan versioned authenticated encryption or a MAC for a future format. Verify decrypt/integrity failures and never claim tamper detection today. |
| High | `GDrive.php:205` does not check inherited `encrypt()` for `null` before passing data to upload. PR #5341/#5342 describe the risk of a zero-byte artifact when encryption fails with an empty password. | Validate password when encryption is enabled; abort upload on false/empty result; surface failure. Never fall back silently to plaintext. Regression-test existing encrypted backup decryption. |
| High | OAuth refresh token and BYOC client secret will be long-lived credentials with authority over user-approved Drive files. Device code itself authorizes a pending grant. | Protect secrets at rest and in transit, keep device code private, limit its lifetime, set restrictive file permissions, avoid configuration exports, redact logs and expose only status to the UI. Keep scope `drive.file`. |
| High | A user-authenticated backup could be sent to the wrong folder/account if status/flow state is mixed across administrators or instances. | Bind each active flow to an authorized admin session and a random correlation ID; show explicit account/folder context if safely available; ensure state is per appliance and never accept a browser-supplied device code or token. Test multi-admin and HA cases. |
| Medium | Full Drive scope in `Drive.php:80` is broader than required and classified as restricted by current Google docs. | Preserve it only for legacy service accounts. New OAuth requests should ask for `drive.file` and verify granted scope before marking connected. |
| Medium | The current listing has no explicit pagination or `includeItemsFromAllDrives`; API query uses legacy `title`; shared drive retention can miss files. | Adopt Drive v3 `name` syntax, fields selection, `trashed=false`, page-token iteration, proper Shared Drive params and bounded API handling. Test listing/retention before enabling rotation on user OAuth. |
| Medium | There are no explicit network timeouts/retry limits in `Drive.php`; behavior is delegated to the installed Google library. | Set connect and total request deadlines, bound retries with backoff, honor `Retry-After` where relevant, and prevent a slow network request from blocking the scheduled backup indefinitely. Confirm PHP transport behavior on target OPNsense. |
| Medium | OAuth polling endpoints can be abused or called too quickly if exposed without controls. Device code and client secret must never be returned through an API. | Require WebGUI authentication and authorization, CSRF protection, session-bound random IDs, request throttling, one active flow and server-side `next_poll_at`; do not allow anonymous/public endpoints. |
| Medium | Two schedule/UI requests may refresh simultaneously and one may replace or invalidate token state. | Use an inter-process lock around refresh, re-read state after lock, refresh slightly before expiry, atomically persist response, preserve existing refresh token when refresh responses omit it, and release locks on errors. |
| Medium | Current catches suppress useful causes in `GDrive.php:198–212`, while other catches log exception strings. Exceptions can include sensitive request context. | Normalize errors into safe categories and short sanitized messages. Never log authorization headers, client secrets, device codes, access tokens or refresh tokens; avoid full exception dumps in production. |
| Medium | TLS verification is not explicitly configured in plugin source; transport defaults are inherited from the installed Google client. | Confirm CA validation, hostname validation and certificate expiry behavior in the target package. Never set insecure/disabled TLS verification. Pin endpoints to Google hosts and use HTTPS only. |
| Medium | `getConfigurationFields()` returns saved values, including password and P12 config values, to the central backup form. | Inspect how the core form masks file/password fields and how API responses serialize values. Ensure OAuth secret values cannot be emitted on GET/list/status routes or rendered in HTML. |
| Medium | `setConfiguration()` accepts and saves many config values with only password confirmation check; no local validation is applied for folder IDs, counts or Google OAuth fields because none exist. | Validate auth mode, client ID format, folder reference, count range and required encryption fields. Escape query values and use API library parameter models rather than string-concatenating untrusted names/IDs. |
| Medium | Drive delete/retention failure can be mistaken for successful cleanup; current catch namespace may not catch intended global exception. | Treat list, upload and delete outcomes explicitly; don't claim rotation succeeded unless confirmed. Respect shared-drive role capabilities, and if falling back to trash, clearly distinguish trash from permanent deletion. |
| Medium | Device-flow client secret is required in Google’s documented polling request, but Google describes device applications as unable to keep secrets. | Do not treat the device client secret as a strong server authentication credential. BYOC avoids publishing a project-wide client secret; still store/redact it as sensitive operational data. Seek Google policy clarity. |
| Low/Medium | The runtime dependency is declared as `php${PLUGIN_PHP}-google-api-php-client` without a version in the plugin Makefile. Package version and transitive supply chain are controlled elsewhere. | Review target OPNsense package metadata and update policy; minimize dependencies and test API behavior against supported PHP/client package versions. Do not vendor third-party libraries. |
| Medium | Google token revocation is part of account removal. Local deletion without remote revoke leaves consent active; remote revocation errors can leave apparent ambiguity. | Revoke via Google endpoint where possible, then delete local material, report both results and document Google's account settings as fallback. Never continue using locally retained tokens after disconnect. |
| Medium | A guessed or pasted folder ID is not an OAuth grant under `drive.file`; stale file IDs or a user-selected but inaccessible folder could break listing and retention. | Start with an app-created folder. Use Google Picker or a documented app file picker to share a pre-existing target; verify access before enabling backup/rotation. Do not broaden scope silently. |

## Areas that remain unverified

- Effective owner/group/mode of OPNsense `config.xml`, temp files created by core encryption and plugin configuration files on supported releases.
- Exact masking and escaping behavior of the core backup form for `file`, `password` and `text` fields.
- Google PHP library TLS, retry, refresh and token-cache defaults in each supported package version.
- Whether XML-RPC config synchronization shares secrets with HA peers and how a separate token store would synchronize or recover.
- Whether Google classifies this BYOC firewall integration as an appropriate limited-input application.
- Whether native client secrets and refresh tokens can be excluded from all backup/export paths while meeting restore requirements.

## Operational security recommendations

1. Assume the firewall and `config.xml` contain secrets. Restrict WebGUI access and keep backups encrypted with a separate recovery secret.
2. Use synthetic data in the standalone PoC and isolated VM. Never use production `config.xml` as a test fixture.
3. Request only `drive.file`; keep a dedicated app-owned folder and avoid unnecessary access to users' other Drive files.
4. Never log credential values, OAuth tokens, device codes, P12 bytes, encryption passwords or complete config XML.
5. Make API errors actionable without exposing HTTP authorization headers or response bodies that may include secrets.
6. Treat refresh failure/revocation as “reauthorization required”; never retry indefinitely or fail open to service-account credentials/plaintext.
7. Ensure CSRF/session authorization and bounded polling before connecting OAuth actions to the WebGUI.
8. Validate confidentiality, restoreability, tamper behavior and HA migration in an isolated OPNsense VM before a production trial.

## Phase 1 PoC security decisions and residual risks

The standalone PoC implements the following local controls:

- OAuth HTTP requests use HTTPS to a fixed Google OAuth host, cURL peer and hostname verification, no redirects, a 5-second connect timeout, a 20-second total timeout, and a 64 KiB response cap. Error messages do not include OAuth response bodies, exception details, tokens, or the device code.
- Only `drive.file` is requested. A returned scope set other than exactly that scope is rejected before storage. If Google omits the scope field, status labels it as requested but unconfirmed.
- `.env` credentials and token files are Git-ignored. The loader rejects `.env` permissions broader than `0600`; token data and lock files are written with `0600` in a `0700` directory. Writes use a temporary file plus atomic rename. Refresh, token replacement, and revocation serialize through an exclusive lock and re-read stored state after locking.
- Access tokens refresh automatically within 60 seconds of expiry. If Google returns no replacement refresh token, the old token is retained. On `invalid_grant`, token values are removed and a reauthorization-required marker remains.
- Revocation requires a typed confirmation. The CLI separately reports Google's HTTP 200 acceptance and local token deletion. A failed remote request still removes local tokens, but exits nonzero and directs the user to Google's account connections page.
- The optional container uses a read-only root, no published ports, source mounted read-only, token directory mounted writable, and a non-root UID. Docker build context excludes `.env` and generated token data.

These controls protect against common accidental disclosure and partial-write failures; they do not encrypt secrets at rest. A local user with the same account, root access, process inspection access, or a compromised host can read the refresh token and `.env`. The Docker volume is also host-readable according to host permissions. This storage is only for isolated PoC validation and must not be copied into production OPNsense design without a separate secret-storage review.

The CLI makes no Drive API calls, so it does not prove the actual Google grant can access a file, that `drive.file` fits the later backup behavior, or that firewall use meets Google's policy. Google says revocation can affect other clients registered under the same Cloud project; the PoC README recommends a dedicated project and requires confirmation before revocation. The project owner must complete manual device grant, refresh, deny, expiry and revoke checks. No live credentials were used by the implementation.

## Phase 1.1 review findings and changes

The independent review at the Phase 1 starting commit `ccafd068075d8021a01247c15b7f3b3783a6c485` confirmed F01: the CLI passed the device metadata array in the callback position of `waitForAuthorization()`. F02–F06 also matched the inspected code: existing directories were chmodded, token paths were insufficiently constrained, connection timeouts did not increase polling delay, retries could approach expiry/cancellation boundaries, and stored records lacked a Client ID association. F07 was valid because tests exercised classes but not the actual authorization command wiring. F08 remains an environment verification blocker until PHP checks run.

The Phase 1.1 implementation adds the following controls, subject to PHP runtime verification:

- `TokenStoragePath` centralizes path checks for configuration and every token/lock/temp storage operation. Relative storage is limited to `data/tokens.json`; repository paths outside that ignored PoC data path are rejected. External absolute storage must use a dedicated `tokens.json` in a PHP-user-owned `0700` directory, and writable ancestors require sticky-bit protection. Existing directories/files are validated and never chmodded; newly created directories are `0700`, and token/lock files are `0600`.
- Token records carry only the authorizing Client ID (never the Client Secret). Status reports reauthorization for legacy unbound records or Client ID mismatch; automatic and explicit refresh reject either condition before token use. Remote revocation remains available for legacy records.
- Polling checks expiry and cancellation at every request boundary, counts retries against a total request cap, exponentially increases the interval after transport timeouts, keeps the `slow_down` increment, and honors bounded `Retry-After` values for HTTP 429.
- The CLI now calls a shared `AuthorizationCommand` orchestration component. Synthetic tests exercise the production method wiring, output redaction, exit codes, cancellation and persistence without adding a production test transport switch.

These changes do not encrypt token data and do not establish that a firewall is an approved limited-input device. Phase 1.1 runtime status and finding-by-finding evidence are recorded separately in [the Phase 1.1 report](12-phase-1-1-review-and-hardening.md). The original plugin storage and backup findings above remain applicable and unchanged.
