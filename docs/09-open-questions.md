# Open questions and blockers

Status is as of 2026-11-30, after Phase 1.1 source hardening. These questions remain open; runtime checks and manual live integration are still needed before Phase 1 is considered validated. The next development phase still requires explicit authorization.

## Policy and Google Cloud setup

| Question | Why it matters | Next validation |
|---|---|---|
| Does Google consider OPNsense—an appliance administered in a browser on another device—an appropriate “TVs and Limited Input devices” application? | Docs cover limited-input devices and separate-browser approval, but do not explicitly name firewalls, remotely administered appliances or this plugin distribution model. | Test an actual BYOC device client and request authoritative policy clarification before release claims. |
| Does Google allow the device client ID/secret to be used in an open-source PHP application distributed to OPNsense users under BYOC? | The device flow requires the secret in the poll request while Google says device apps cannot keep secrets. | Validate with Google documentation/support and test the Cloud Console-created client type; do not treat the client secret as confidential from Google’s platform model. |
| Which audience modes currently allow the `TVs and Limited Input devices` client type? | Google Auth Platform's Personal-mode onboarding and general Clients workflow may offer different platform choices. Testing and External Production have different availability, warning and lifetime consequences. | Use the current Google Auth Platform Console in a dedicated project; if the device client type is unavailable, stop rather than substituting Desktop/Web OAuth. Record the project audience and client type. |
| Which OAuth audience setup should end-user docs recommend? | Personal mode is creator-only; External Testing has seven-day token lifetime; External Production can require verification; Internal is Workspace-only. | Test each intended account path with a dedicated project; obtain Google's current verification guidance. |
| What branding/homepage/privacy information does each BYOC project owner need? | OAuth policies call for valid app identity and production home/privacy/terms information. The plugin cannot supply one central publisher identity when users bring credentials. | Prepare precise per-user setup instructions and ask maintainers/Google if product-specific disclosures are required. |
| Are there API quotas, consent limitations or regional policy restrictions for frequent backup flows? | Device start quotas and OAuth rate controls can block authorization. | Document Google's current quotas and use bounded backoff. |

## Drive scope and account functionality

| Question | Why it matters | Next validation |
|---|---|---|
| Can an app-created visible folder be discovered and used robustly with `drive.file` in consumer and Workspace accounts? | It is the minimal alternative to full Drive access and a user-supplied folder ID. | Test folder create, persist ID, list children, token refresh and restart with dedicated accounts. |
| Can existing user folders be selected with Google Picker in OPNsense's current legacy backup page? | `drive.file` is per-file; manual ID entry does not grant access. Picker adds browser API key/origin/JS work. | Inspect current OPNsense GUI extension options and prototype separate Picker capability before committing. |
| Is a Shared Drive folder usable under `drive.file` when created/selected by the user app? | Drive API shared-drive flags and OAuth file-level grants are separate controls. | Test with Workspace roles and PR #5974 pagination/flags semantics. |
| What exact deletion behavior should retention use on Shared Drives? | Managers may permanently delete while Content Managers may trash; retention count means different cleanup timing. | Test actual roles and use `capabilities`/error responses to report truthful cleanup. |
| Is account identity needed in the status UI? | Showing the email might require `openid`/`email` scopes or another Drive API access path. | Start with generic connected status; add identity scope only if user benefit and least-privilege review justify it. |

## OPNsense integration

| Question | Why it matters | Next validation |
|---|---|---|
| What supported plugin mechanism adds asynchronous status/actions to the existing core backup page? | The current plugin only supplies dynamic fields and `backup()`; it has no API/controller/view/JS. | Inspect current core page/API and plugin MVC routing on the full target checkout; ask maintainers before choosing a cross-core extension. |
| Can auth state be safely stored outside ordinary `config.xml` while surviving reboot/HA and being manageable on restore? | A token file avoids routine config export exposure but changes migration/HA behavior. | Review OPNsense secret/config facilities and `/conf` persistence; define reauthorization after restore if tokens are intentionally omitted. |
| How does `gdrive_xmlrpc_sync()` interact with secrets across HA peers? | Current sync descriptor points to `system.remotebackup`; OAuth tokens should not silently replicate or leak. | Verify core XML-RPC sync semantics and decide whether peers should share OAuth identity or authorize independently. |
| What OPNsense, PHP, FreeBSD and Google API PHP Client versions must be supported? | The plugin Makefile inherits `PLUGIN_PHP`; sparse checkout omits defaults and current host cannot run PHP/build. | Use full target branch/build environment; pin a support matrix with maintainers. |
| What PHP version does the target OPNsense branch build as `PLUGIN_PHP`? | The standalone PoC uses PHP 7.4-compatible syntax and the optional Docker image runs PHP 8.3, but the shared `Mk/` files that define the package target are absent from this sparse checkout. | Inspect the full repository/build environment before integration. Do not infer target compatibility from the PoC Docker image. |
| Does the current core backup form show masked values in saved config fields? | `getConfigurationFields()` returns stored passwords and P12 values; OAuth secrets must not be echoed by status/config APIs. | Inspect the actual target core form and test HTML/API serialization. |

## Backup and security behavior

- Should encryption become explicitly optional (as PR #5342 proposes) or remain required for this plugin? Decide separately from OAuth; do not silently upload plaintext on failure.
- How should a user recover the encryption password if it is kept only in firewall configuration and the appliance is lost?
- Does core `Base::encrypt()` at the target release still use unauthenticated AES-CBC, and what versioned path can add integrity without breaking restore?
- Should legacy single-backup change detection and retention bugs be fixed in the OAuth contribution or split into a preparatory maintenance PR?
- What is the safe uninstallation/disconnect behavior for stored refresh tokens and client credentials?
- Are logs from the installed Google API client guaranteed to redact Authorization headers and request bodies? Verify before OAuth activation.
- Can the service-account path be tested with pre-2025 keys and target current accounts without needing to access production Drive content?

## Phase status and blockers

**Phase 1.1 source changes are authored; automated verification remains incomplete.** PHP CLI was absent and Docker Engine access was denied in the coding environment. The owner has since reported a successful External / Testing authorization after allowlisting the browser account under Audience > Test users, followed by a separate local status check confirming stored access/refresh-token metadata and `drive.file`. The owner has not reported the mock suite or full syntax checks, nor the explicit refresh, automatic refresh, revocation, denial, cancellation and expiry checks. Google policy suitability, other BYOC audience behavior, production token storage, POSIX extension availability on the eventual target, and actual OPNsense target PHP remain open. The sparse checkout remains restricted to `sysutils/gdrive-backup`; preserve it. Phase 2 must not start without explicit user authorization. Finding-level details are tracked in [the Phase 1.1 report](12-phase-1-1-review-and-hardening.md).
