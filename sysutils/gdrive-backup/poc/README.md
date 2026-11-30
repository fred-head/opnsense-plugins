# Google Drive OAuth Device Flow PoC

This standalone CLI demonstrates Google's OAuth 2.0 Device Authorization Flow and local token lifecycle. It is independent of OPNsense and does not call the Drive API, create folders, upload files, or back up firewall configuration. It requests exactly `https://www.googleapis.com/auth/drive.file`.

For a reproducible standalone runtime, this PoC targets PHP 8.3; its syntax is compatible with PHP 7.4. The Phase 0 sparse checkout does not contain the repository build files that define `PLUGIN_PHP`, so this does **not** establish the PHP version supported by an OPNsense release. Check the target OPNsense build environment before any integration work.

Google describes this OAuth client for devices with no browser or limited input. That is a technical fit to evaluate, not approval for a remotely administered OPNsense firewall. The policy question remains open; see [project documentation](../../../docs/09-open-questions.md#policy-and-google-cloud-setup).

## 1. Requirements

For native execution:

- PHP 8.3 CLI with the `curl`, `json` and `posix` extensions (the same version used by the optional Docker image). POSIX support is used to verify token-directory and file ownership against the PHP process user.
- Valid system CA certificates, DNS and outbound HTTPS access to `oauth2.googleapis.com`.
- A Google account and a Google Cloud project that you control.

Docker is optional. Normal execution does not require Docker.

Run the automated mock tests with `php tests/run.php`. They do not contact Google and do not need credentials.

## 2. Create a Google Cloud project and enable Drive API

Use a dedicated test project and account for the manual test. Do not use production firewall configuration or real backup files.

1. [Create a Google Cloud project](https://console.cloud.google.com/projectcreate), or select a dedicated project you own.
2. [Enable Google Drive API](https://console.cloud.google.com/apis/library/drive.googleapis.com) for that project. Google may ask you to accept API terms; billing is not normally needed for this PoC but follow any current Console prompt.
3. Open [Google Auth Platform](https://console.cloud.google.com/auth/overview). Configure **Branding** with an accurate app name, support email and the information requested by Console. Use contact and privacy information appropriate to your own project. Do not imply that this repository's maintainers operate your BYOC project.
4. Configure **Audience** for the accounts you intend to test:
   - **Personal** is limited to the Google account that created the app. Current Google help says it has no seven-day test-token expiration and does not require app verification. It is a one-time project choice and is not suitable for authorizing other accounts.
   - **External / Testing** is limited to listed test users (Google currently documents up to 100). Drive authorizations expire after seven days, including refresh tokens. This is useful for a short PoC, not a durable setup.
   - **External / In production** is available to Google accounts generally. Google may require verification depending on the app's scopes and branding. Do not assume that verification is universally unnecessary.
   - **Internal** is for accounts in the project's Google Cloud organization. Workspace administrator policy can still block the client or scope.
   - For **External / Testing**, add the exact Google account that will complete authorization under **Audience > Test users** before starting the CLI. In the browser, sign in with that same account. If it is not allowlisted, Google can stop the browser flow with a 403 saying that the app is in testing and only approved testers may access it. After adding the account, start a fresh CLI authorization and use its new user code.
5. If Console asks you to configure **Data Access**, add only `https://www.googleapis.com/auth/drive.file`. This PoC itself sends exactly that scope. Do not add broad Drive scopes.
6. In **Clients**, select **Create client** and choose **TVs and Limited Input devices**. Copy the resulting Client ID and Client Secret. Do not choose a Web, Desktop, or other client type as a fallback. If the required client type is unavailable for your project/audience, stop and investigate the current Google setup; this PoC does not switch OAuth flows.

Google's current instructions: [Device Authorization Flow](https://developers.google.com/identity/protocols/oauth2/limited-input-device), [Google Auth Platform setup](https://support.google.com/cloud/answer/15544987), and [audience and publishing status](https://support.google.com/cloud/answer/15549945). Google lists `drive.file` as a supported device-flow scope and a non-sensitive, per-file Drive scope. It allows access to files created/opened by the app or explicitly shared through a picker; a manually entered folder ID is not an authorization grant. This PoC does not exercise Drive access.

Google's device-client model assumes the application cannot keep secrets, and the documented token-poll request includes the client secret. Treat the secret as sensitive operational data locally, but do not treat it as a strong confidential credential from Google's client model.

## 3. Configure this PoC

From this directory:

```sh
cp .env.example .env
chmod 600 .env
chmod 700 data
```

Edit `.env` and replace the two placeholder values. Keep the quotes, especially if a value contains `$` or `#`. The PHP CLI reads `.env` directly; shell-exporting the values is not required. You can alternatively set `GOOGLE_OAUTH_CLIENT_ID`, `GOOGLE_OAUTH_CLIENT_SECRET`, and `OAUTH_TOKEN_FILE` in the process environment. Never pass credentials as command-line arguments.

The default token file is `data/tokens.json`. Relative `OAUTH_TOKEN_FILE` values are restricted to that path. You may instead provide an absolute path outside the Git repository; it must be named `tokens.json` in a directory owned by the PHP user with mode `0700`. Path ancestors must not be group/world writable unless the sticky bit protects them (as on `/tmp`). The PoC creates missing directories with mode `0700`, writes token and lock files with mode `0600`, uses atomic replacement, and refuses symlinks, unsafe existing directories, tracked repository paths or unrecognized files. It never changes the permissions of an existing directory. The token file contains bearer and refresh tokens in plaintext protected by local filesystem permissions. This storage mechanism is for an isolated PoC; it is **not** an approved OPNsense production secret store.

The `chmod 700 data` step is required because a normal Git checkout may create the directory with group/world access. The same host directory is mounted into Docker, so make it private before using either runtime.

Do not add `.env`, token files, logs, or test credentials to Git. The repository ignores them. The example file contains placeholders only.

## 4. Run the authorization flow

Native PHP:

```sh
php bin/authorize.php
```

The CLI prints Google's returned verification URL and user code. On a separate browser-capable device, open the URL, enter the case-sensitive code, sign in, review the requested `drive.file` permission, and authorize. Leave the CLI running while it polls. Press Ctrl+C to cancel; where PHP's `pcntl` extension is available, the CLI handles cancellation cleanly and stores no tokens.

The implementation uses Google's returned polling interval and expiry. It handles pending and slow-down responses, denial, expiry, invalid client/scope, Workspace policy errors, malformed responses, HTTP failures and bounded network retries. On `slow_down`, it adds five seconds to the interval for later polls, as required by RFC 8628. Transport timeouts use exponential polling backoff; HTTP 429 increases the interval and honors a bounded `Retry-After` value. Expiry and cancellation are checked immediately before every poll, and the global poll cap includes retries. It never prints or persists the device code.

The PoC requires both access and refresh tokens for a successful result. If Google omits the `scope` field, the requested scope is recorded as unconfirmed rather than being presented as independently verified. A response containing any different or broader scope is rejected and is not stored.

## 5. Check, refresh and revoke

```sh
php bin/status.php
php bin/check-token.php
php bin/refresh.php
php bin/revoke.php
```

- `status.php` shows local state, token expiration, refresh-token availability and scope metadata. It does not contact Google, so “authorized locally” is not a remotely validated connection.
- Token records are associated with the configured OAuth Client ID. Changing it makes status require reauthorization and prevents an existing access token from being returned or refreshed. Earlier records without an association require reauthorization; the revoke command can still send their stored refresh token to Google's revocation endpoint. The Client Secret is never copied into the token record.
- `check-token.php` returns an access token to the internal caller and automatically refreshes it when it is expired or within 60 seconds of expiry. It prints only whether refresh occurred and does not call the Drive API. This is the PoC's automatic refresh path for future consumers.
- `refresh.php` forces a token-endpoint refresh, even when the current access token is not near expiry. It reports only expiration and whether a replacement refresh token was returned.
- `revoke.php` asks you to type `revoke`, sends the refresh token to Google's revocation endpoint, then removes local token data. It reports remote revocation and local deletion separately. Google says revocation may affect all OAuth clients in the same Cloud project and may take time to take effect. Use a dedicated test project. If Google's request fails, local data is still removed; use [Google Account Security](https://myaccount.google.com/connections) to remove the app if needed.

If Google rejects a refresh token with `invalid_grant`, the stored secret values are removed and status changes to **reauthorization required**. Network failures do not discard usable stored tokens.

## 6. Optional Docker environment

Build the PHP CLI image and run tests:

```sh
docker compose build
chmod 700 data
LOCAL_UID="$(id -u)" LOCAL_GID="$(id -g)" docker compose run --rm poc php tests/run.php
```

Run a command, for example:

```sh
LOCAL_UID="$(id -u)" LOCAL_GID="$(id -g)" docker compose run --rm poc php bin/authorize.php
LOCAL_UID="$(id -u)" LOCAL_GID="$(id -g)" docker compose run --rm poc php bin/status.php
```

The image uses the official `php:8.3-cli-bookworm` image and the cURL extension; the base CLI image supplies the POSIX and JSON extensions. The container runs as the supplied local UID/GID, mounts source read-only and the private host `data/` directory at `/data`, has a read-only root filesystem and exposes no ports. Compose sets the token path to `/data/tokens.json`; do not bake credentials into the image. Native PHP remains supported.

## 7. Troubleshooting

| Message or symptom | Check |
|---|---|
| Missing/invalid client ID or secret | Check the Client ID and Secret in Google Auth Platform > Clients. Keep them paired and use the `TVs and Limited Input devices` client. |
| `invalid_client` | Verify the client ID/secret and client type. Do not substitute another OAuth flow. |
| `invalid_scope` or scope mismatch | Enable Drive API, configure only `drive.file`, and make sure no other scope was added to the application. The PoC will not fall back to full Drive access. |
| Google browser page says the app is in testing and only approved testers may access it (403 `access_denied`) | In the Google Cloud project that owns the configured Client ID, add the exact browser account under **Google Auth Platform > Audience > Test users**. Confirm the browser selected that account, then rerun `php bin/authorize.php` and use the newly displayed code. This is an audience/test-user setting; do not change the OAuth flow or broaden the scope. |
| `access_denied` | The user denied consent. Run authorization again when ready. |
| `org_internal` | The project is restricted to its Cloud organization; use an account in the intended audience or configure the correct project. |
| `admin_policy_enforced` | Ask the Google Workspace administrator to allow the OAuth client/scope. |
| Authorization expires | Start a new run and complete consent before Google's returned expiry. The device code is not reusable. |
| Refresh returns `invalid_grant` | Consent may have been revoked or expired. Check audience/publishing state and run authorization again. External Testing Drive grants expire after seven days. |
| `.env` permission error | Run `chmod 600 .env` and confirm it is owned by the user running PHP. |
| cURL/TLS/network error | Check outbound HTTPS/DNS, the system clock, CA certificates and PHP cURL. TLS certificate and hostname verification stay enabled. |
| Token file permission error | Keep the file owner-only. The PoC refuses to read group/world-accessible token files. |
| Token path or directory rejected | Use `data/tokens.json` or an absolute `tokens.json` outside the repository in a PHP-user-owned `0700` directory whose parents are not group/world writable (except sticky-bit directories such as `/tmp`). Existing directory permissions are preserved; fix them yourself with `chmod 700 <directory>` if appropriate. |
| Client ID mismatch / reauthorization required | Restore the Client ID that authorized the stored tokens or run `php bin/authorize.php` with the intended client. The PoC will not reuse tokens with another OAuth client. |
| Ownership cannot be verified | Enable PHP POSIX support and run the CLI as the owner of the private token directory. |

## 8. Scope and open policy question

Phase 1 covers OAuth authentication, token storage, refresh and revocation only. No Drive API call is made, so it does not demonstrate that `drive.file` can operate an app-created folder or prove full Drive connectivity. Those operations are a separately authorized later phase.

Google's published device-flow documentation names devices such as TVs, consoles and printers; it does not specifically approve a remote-WebGUI-administered firewall or this BYOC distribution model. The OPNsense policy fit, available client/audience combinations, and any verification or branding requirements remain open. Technical endpoint support is not policy approval.

The repository owner reported a successful External / Testing device authorization on 2026-11-30 after adding the authorizing account to **Audience > Test users**. A separate Docker Compose status run confirmed that local token metadata persisted and showed the expected scope; status is not a remote Drive/API check. The documented manual checklist records exactly which lifecycle checks remain. For test steps and Phase 1.1 offline verification status, see [the Phase 1 implementation report](../../../docs/11-phase-1-implementation-report.md) and [the Phase 1.1 hardening report](../../../docs/12-phase-1-1-review-and-hardening.md). Google sources were checked 2026-11-30; revisit them before relying on current Console labels or policy:

- [TV and limited-input device flow](https://developers.google.com/identity/protocols/oauth2/limited-input-device)
- [Google Drive API scopes](https://developers.google.com/workspace/drive/api/guides/api-specific-auth)
- [Google Auth Platform setup](https://support.google.com/cloud/answer/15544987)
- [Audience and publishing status](https://support.google.com/cloud/answer/15549945)
- [OAuth 2.0 policies](https://developers.google.com/identity/protocols/oauth2/policies)
- [Token revocation](https://developers.google.com/identity/protocols/oauth2/web-server#tokenrevoke)
