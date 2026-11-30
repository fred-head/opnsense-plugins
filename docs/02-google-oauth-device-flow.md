# Google OAuth 2.0 Device Authorization Flow research

**Research date:** 2026-11-30. The primary Google Device Flow page reports last update 2026-11-19; the Drive scopes page reports last update 2026-09-03. Recheck before implementation because Google OAuth and Cloud Console behavior changes.

## Findings at a glance

| Statement | Status |
|---|---|
| Google documents a Device Authorization Flow for TV and limited-input device applications that use a separate browser-capable device. | Verified fact. |
| The required registered OAuth client type is “TVs and Limited Input devices”. | Verified fact. |
| Google lists `https://www.googleapis.com/auth/drive.file` as an allowed Drive scope for the device flow. | Verified fact. |
| Google requires `client_secret` in the documented device-code polling request. | Verified fact. Google also describes the device application as unable to keep secrets. Treat this client secret as non-confidential from Google's client model even though it still needs local protection. |
| The flow will work for a PHP app on an OPNsense appliance and be acceptable for a firewall admin UI. | Not established. Must be validated in practice and against platform/OAuth policies. |
| `drive.file` can access any user-entered existing folder ID. | False as a general assumption. It is per-file permission; arbitrary IDs need not be in the app's accessible file set. |

## Device Authorization Flow protocol

### Client registration and scope

Register one OAuth client of type **TVs and Limited Input devices** for a Google Cloud project. Enable Drive API. Google states that the device flow is intended for applications running on devices without browser access or with limited input, and that a separate richer-input device completes consent. Incremental authorization is not supported for installed/device apps, so request the minimal full scope set at the initial grant.

The allowed Drive scopes include:

- `https://www.googleapis.com/auth/drive.file` — create files and modify files the user opened with the app or shared with the app through Google Picker/app file picker. This is the least-privilege choice for the project, but its file set must be designed around.
- `https://www.googleapis.com/auth/drive.appdata` — app's hidden data folder; unsuitable for user-visible backup files.

Google does not list broad `https://www.googleapis.com/auth/drive` among device-flow-allowed scopes. It is also a restricted Drive scope. `drive.file` is listed as non-sensitive and per-file. The user's agreed scope is appropriate to investigate; do not silently fall back to full Drive scope.

### Endpoints and state transitions

1. Send HTTPS form-encoded `POST` to `https://oauth2.googleapis.com/device/code` with `client_id` and space-delimited `scope`. Google recommends getting the endpoint from its discovery document. A successful response contains `device_code`, `user_code`, `verification_url`, `expires_in` and `interval`. The page's sample values are 1,800 seconds and 5 seconds; code must use returned values, not hard-code either.
2. Display the returned verification URL and case-sensitive user code. Google says not to modify either except optional removal of the URL scheme for display. It specifies UI capacity for a 15-character user code and URL at least 40 characters wide.
3. Poll `https://oauth2.googleapis.com/token` with `client_id`, `client_secret`, `device_code` and `grant_type=urn:ietf:params:oauth:grant-type:device_code`. Use the response `interval`; stop at `expires_in` or a terminal response.
4. Handle documented responses: `authorization_pending` (HTTP 428), `slow_down` (HTTP 403), `access_denied` (HTTP 403), `invalid_client`, `invalid_grant`, `unsupported_grant_type`, `org_internal`, `admin_policy_enforced`, and code-request `rate_limit_exceeded` (HTTP 403). The Google page requires spacing polls by the returned interval and says back off on quota errors. The OAuth Device Authorization Grant RFC says to add at least five seconds to the interval after `slow_down`.
5. A granted device-flow response includes access token, `expires_in`, granted `scope`, bearer token type and a refresh token (Google says refresh tokens are always returned for devices). Persist the refresh token; avoid needless reauthorization because Google limits refresh-token issuance.

The web request must not sleep while it polls. In a WebGUI implementation, use an auth-start action followed by client-side status requests. Each server poll should only execute when `next_poll_at` is due, with one active flow per configuration, CSRF and authorization checks, timeout and expiry checks, and no concurrent poll race.

### Refresh and revocation

Refresh by HTTPS `POST` to `https://oauth2.googleapis.com/token` with `client_id`, optional `client_secret`, `grant_type=refresh_token` and the stored `refresh_token`. Refresh when access token is expired or close to expiry; persist updated token metadata atomically. Serialize concurrent refresh attempts so scheduled work cannot overwrite another refresh result.

Refresh tokens are not guaranteed permanent. Google lists user revocation, six months of non-use, account token limits, time-based grant expiration and Workspace administrator policy changes among invalidation cases. External OAuth consent projects left in **Testing** generally issue seven-day refresh tokens when requesting Drive scopes. Personal mode has different constraints (creator-only; no seven-day limit or OAuth user cap according to current Google Cloud help). An external project set **In production** may require verification depending on requested scopes and app branding.

Programmatic revocation is `POST https://oauth2.googleapis.com/revoke` with a token. Google says a refresh token or access token can be revoked; revoking access token also revokes its corresponding refresh token. A successful response is HTTP 200. Delete locally stored tokens after the revocation attempt is resolved, and make the UI distinguish successful revocation from local disconnection with remote revocation failure. Google notes revocation can take time and removes all scopes granted to the project, which matters if a user's OAuth project is shared with other clients.

## BYOC, consent screen and audience

BYOC avoids a centrally shipped OAuth client. Each administrator owns/configures an OAuth project and enters its client ID and secret in the appliance. This shifts setup, branding, verification and administrative-policy work to that user.

- **Personal audience mode:** Google currently says no app verification, no user cap and no seven-day expiry, but only the app creator's Google account can authorize. It can fit a single-user self-managed setup, not an arbitrary collection of different end users on one client.
- **External / Testing:** up to 100 listed test users; Google shows an unverified warning; consent expires after seven days for Drive scopes, including any refresh token. Useful for PoC only, not a durable production setting.
- **External / In production:** available to Google accounts generally, but branding and scopes may trigger verification. `drive.file` is non-sensitive and has a more limited verification path than restricted scopes, but it is not a blanket exemption from OAuth policy or user-data obligations.
- **Workspace Internal:** only organization accounts; admin policy can still block or restrict. `admin_policy_enforced` and `org_internal` need actionable UI guidance.
- Workspace admin settings, advanced protection, app access control and tenant policy may block authorization regardless of flow.

Documentation should tell users not to leave a long-running production integration in External Testing. It should not claim that Publishing status alone guarantees a long-lived token.

## `drive.file` and existing folder/rotation behavior

The current plugin accepts a folder ID typed by the user and lists every backup below that ID. The proposed `drive.file` scope does not mean “all files in the user's Drive.” Google describes access to files created/opened by the app or explicitly shared with the app using Picker/app file selection. Therefore:

1. **App-created folder (recommended first PoC):** create a named OPNsense folder using Drive API v3 under the authenticated user's My Drive. Keep its ID and an app-private marker locally. Create and list only backups in that folder. The folder and backups are app-created, so this is a plausible way to retain `drive.file` while allowing listing, duplicate detection, download and deletion.
2. **User-selected existing folder:** likely requires Google Picker or a supported file picker so the user explicitly shares the folder with the app. Picker is a browser-side integration and brings API key, origin and WebGUI work; evaluate instead of assuming it is free.
3. **Manually typed existing folder ID:** insufficient evidence to claim access under `drive.file`; test against a folder not created/shared through the app. Do not ship as if it works.
4. **Shared Drive:** `supportsAllDrives`, `includeItemsFromAllDrives`, correct corpus and permissions may be required by API calls. Those flags do not by themselves grant `drive.file` authorization. Test a folder created or selected with the user OAuth identity, backup listing, page tokens, trash/permanent-delete capabilities and retention under realistic Workspace roles.

For a later Drive API validation phase, Home Assistant's current Google Drive integration is a useful example: it uses `drive.file`, creates an app-owned root folder and tags it with application properties. Its folder approach supports the app-owned-folder design; it does not prove our OPNsense flows or Shared Drive semantics. Phase 1 itself is restricted to authentication and token management and does not call Drive.

## Policy assessment: is OPNsense a limited-input application?

**Technical match:** OPNsense itself is normally administered in a browser on a separate workstation and does not use a local Google sign-in browser. The Google device flow explicitly supports showing a code on one device and approving it on a separate browser-capable device. This is a credible technical fit for a network appliance with limited local input.

**Policy uncertainty:** Google's docs describe TVs, consoles, printers and devices without browser access or with limited input. They say the client type should best match the platform and separately say device apps cannot keep secrets. They do not explicitly name firewalls, routers, appliances administered through a remote WebGUI, or source-distributed BYOC add-ons. Technical endpoint support alone does not establish eligibility or policy compliance. Before integration, create test clients of the documented client type, run the end-to-end flow with personal and Workspace test accounts, and seek authoritative Google clarification if the intended production use remains ambiguous. Do not advertise approval as a fact.

## User-data and OAuth policy obligations

Google OAuth policies apply to every OAuth developer. They require a correctly registered platform client, secure handling of credentials and tokens, least-privilege scopes, truthful app identity, and policy-compliant user-data use. The User Data Policy limits use to user-facing features or other stated permitted purposes, restricts human access and onward transfer, and requires secure handling for sensitive/restricted scope applications. The backup is a user-requested feature; documentation and UI still need to explain data use, local retention and disconnection. A project administrator's client name/privacy information belongs to that BYOC project owner; an upstream package cannot supply universal organization branding for every user's app.

`drive.file` is non-sensitive under the current Drive scope table, reducing verification burden relative to full Drive access. This does not mean there are no OAuth terms, verification, Workspace controls, privacy notices, local security or account-consent requirements.

## Verified facts, assumptions, recommendations and open validation

### Verified facts

- Google publishes device flow endpoints and parameters and requires the device client type.
- `drive.file` is supported by device flow and listed as a non-sensitive Drive scope.
- The Google device response supplies polling interval and expiry; granted device response returns a refresh token.
- The current API scope docs describe `drive.file` access per file, with Google Picker/app file selection for user-shared files.
- External Testing tokens with a Drive scope expire after seven days; personal mode is creator-only per current Cloud help.

### Assumptions to test

- Google Cloud Console currently allows the required client type for a user's BYOC project and the device flow is enabled for the client.
- A PHP token transport and current OPNsense's Google client can use resulting user OAuth tokens without adding runtime dependencies.
- A folder created by the app and its child backups are fully operable under `drive.file` for a consumer account and an appropriately configured Workspace account.
- Device code polling can be represented in the existing OPNsense backup page without a blocking request or core modification.

### Recommendations

- Start with one app-owned folder and a test Google account; request only `drive.file` (add `openid`/`email` only if the product requires showing account identity and the user approves that extra scope).
- Keep device code private; show only user code/verification URL to an authorized WebGUI user.
- Test a Workspace tenant with restrictive OAuth app access and a Shared Drive separately.
- Treat flow eligibility, Google consent-screen setup, verification needs and refresh-token lifetime as release gates.

### Open questions

See [09-open-questions.md](09-open-questions.md), especially policy interpretation, BYOC audience selection, existing-folder UX, and WebGUI API support.
