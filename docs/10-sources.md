# Sources and research register

**Research/check date:** 2026-11-30. Google pages below are authoritative primary sources unless labeled otherwise. Links were checked using the connected search/document tools for Phase 0 and again while preparing Phase 1 setup instructions. Local shell networking to GitHub failed. Since web content changes, revisit each source before relying on current setup labels or policy.

## Repository and OPNsense

| Source | Use |
|---|---|
| Local checkout, commit `cf017afb5370bb4a2d764754ac1c2d78430dff75` | Exact plugin code, tree, branch, remotes and status. |
| [OPNsense plugins README](https://github.com/opnsense/plugins/blob/master/README.md) | Repository purpose; root and per-plugin Make target descriptions; packaging model. |
| [OPNsense CONTRIBUTING.md](https://github.com/opnsense/plugins/blob/master/CONTRIBUTING.md) | Pull request expectations; 2-Clause BSD licensing requirement; contribution guidance. |
| [OPNsense plugin development example](https://docs.opnsense.org/development/examples/helloworld.html) | Framework/plugin structure and package development context. |
| [OPNsense development workflow](https://docs.opnsense.org/development/workflow.html) | FreeBSD/chroot-based development and project build context. |
| [OPNsense cloud backup manual](https://docs.opnsense.org/manual/how-tos/cloud_backup.html) | Existing remote backup schedule and user-visible flow. |
| [Core `Base.php`](https://github.com/opnsense/core/blob/master/src/opnsense/mvc/app/library/OPNsense/Backup/Base.php) and [`IBackupProvider.php`](https://github.com/opnsense/core/blob/master/src/opnsense/mvc/app/library/OPNsense/Backup/IBackupProvider.php) | Read-only framework context for encryption, provider contract; current core default branch is not the analyzed plugin SHA. |
| [Google Workspace Storage issue #675](https://github.com/opnsense/docs/issues/675) | Community-posted Google notice regarding new service accounts and Workspace storage. |
| [Core issue #8343](https://github.com/opnsense/core/issues/8343) | OPNsense discussion of the Google service-account change. |
| [Core issue #7444](https://github.com/opnsense/core/issues/7444) | Shared Drive retention/listing report; closed as not planned. |
| [Core issue #7184](https://github.com/opnsense/core/issues/7184) | Prior P12/OpenSSL compatibility failure report. |
| [Plugin PR #5974](https://github.com/opnsense/plugins/pull/5974) | Current status and proposed Shared Drive/error-handling patch; fetched 2026-11-30. |
| [Plugin PR #5341](https://github.com/opnsense/plugins/pull/5341) | Closed, unmerged proposal for encryption-failure plaintext fallback; not recommended. |
| [Plugin PR #5342](https://github.com/opnsense/plugins/pull/5342) | Open proposal for explicit encryption control/fail-closed behavior. |
| [OPNsense forum: plugin setup](https://forum.opnsense.org/index.php?topic=51587.0), [25.7 Google backup](https://forum.opnsense.org/index.php?topic=48225.0), [service-account storage discussion](https://forum.opnsense.org/index.php?topic=48393.0) | Community setup/friction context, not policy authority. |

## Google OAuth and Drive API

| Source | Use |
|---|---|
| [OAuth 2.0 for TV and Limited-Input Device Applications](https://developers.google.com/identity/protocols/oauth2/limited-input-device) | Client type, device code and token endpoints, polling, errors, token refresh/revocation and allowed scopes. Page last updated 2026-11-19. |
| [Using OAuth 2.0 to Access Google APIs](https://developers.google.com/identity/protocols/oauth2) | General Google OAuth flows and refresh token invalidation conditions. |
| [OAuth 2.0 Policies](https://developers.google.com/identity/protocols/oauth2/policies) | Client/platform registration, secret/token handling, least privilege and app/homepage policy. |
| [Google Auth Platform setup help](https://support.google.com/cloud/answer/15544987) | Current Branding, Audience, Personal mode and client setup guidance; revisited 2026-11-30. |
| [Google Auth Platform audience and publishing status](https://support.google.com/cloud/answer/15549945) | Personal/External/Internal audience behavior, test users and seven-day Testing authorization lifetime; revisited 2026-11-30. |
| [Google Drive API-specific authorization scopes](https://developers.google.com/workspace/drive/api/guides/api-specific-auth) | Current `drive.file` per-file access description and scope classifications; last updated 2026-09-03 and revisited 2026-11-30. |
| [Google OAuth web-server revocation reference](https://developers.google.com/identity/protocols/oauth2/web-server#tokenrevoke) | Revocation endpoint, successful HTTP status, delayed effect and project-wide grant implications; revisited 2026-11-30. |
| [Google API Services User Data Policy](https://developers.google.com/terms/api-services-user-data-policy) | Appropriate access, Limited Use, secure handling, user-data use and enforcement. |
| [Google OAuth production readiness](https://developers.google.com/identity/protocols/oauth2/production-readiness/overview) | Verification readiness and Workspace controls. |
| [Google OAuth best practices](https://developers.google.com/identity/protocols/oauth2/resources/best-practices) | Credential and refresh-token handling recommendations. |
| [OAuth 2.0 Device Authorization Grant, RFC 8628](https://www.rfc-editor.org/rfc/rfc8628) | Protocol semantics, polling interval and `slow_down` backoff rule. |
| [Google Drive API: search files](https://developers.google.com/workspace/drive/api/guides/search-files) | Drive v3 `q` search syntax and folder/file queries. |
| [Google Drive API: create and manage files](https://developers.google.com/workspace/drive/api/guides/create-file) | File creation and ownership behavior. |
| [Google Drive API: folders](https://developers.google.com/workspace/drive/api/guides/folder) | Folder creation and file parents. |
| [Google Drive API: Shared Drives](https://developers.google.com/workspace/drive/api/guides/about-shareddrives) | Shared Drive permissions and service-account storage constraints. |
| [Google Drive API: handle errors](https://developers.google.com/workspace/drive/api/guides/handle-errors) | `storageQuotaExceeded` and the current service-account upload guidance. |
| [Google Drive API: delete/trash](https://developers.google.com/workspace/drive/api/guides/delete) | Deletion behavior. |
| [Google OAuth web-server flow](https://developers.google.com/identity/protocols/oauth2/web-server) | Authorization Code Flow, redirect and refresh contrast. |

## Home Assistant reference

| Source | Use |
|---|---|
| [Home Assistant Google Drive integration documentation](https://www.home-assistant.io/integrations/google_drive/) | BYOC setup, consent screen, Web OAuth client, fixed redirect URI and end-user authorization/troubleshooting. |
| [Home Assistant `config_flow.py`](https://github.com/home-assistant/core/blob/dev/homeassistant/components/google_drive/config_flow.py) | `drive.file`, OAuth Code Flow, refresh behavior and setup-time folder creation. Fetched from mutable `dev` branch on 2026-11-30. |
| [Home Assistant `application_credentials.py`](https://github.com/home-assistant/core/blob/dev/homeassistant/components/google_drive/application_credentials.py) | Web OAuth endpoints and My HA/static or instance callback choice. |
| [Home Assistant `api.py`](https://github.com/home-assistant/core/blob/dev/homeassistant/components/google_drive/api.py) | App-owned folder properties, list/upload/download/delete and token adapter organization. |
| [Home Assistant `backup.py`](https://github.com/home-assistant/core/blob/dev/homeassistant/components/google_drive/backup.py) | API error mapping for backup upload/list/download/delete. |
| [My Home Assistant OAuth redirect](https://my.home-assistant.io/redirect/oauth) | Static public redirect relay reference; not a required OPNsense service. |

Only architecture and documentation patterns were reviewed. No Home Assistant source was copied.

## Source caveats

- OPNsense and Home Assistant `master`/`dev` URLs are mutable. The local repository findings remain pinned to `cf017afb5370bb4a2d764754ac1c2d78430dff75`; externally fetched current core/source results are cited for context and may differ from that commit's runtime.
- GitHub PR state and changes are not part of local plugin source. PR #5974, #5341 and #5342 are proposals and their status can change.
- Google's source documents platform behavior and policy requirements but does not grant a product-specific approval to this project.
- During the initial research, no live OAuth request or Google Cloud Console interaction was performed. On 2026-11-30 the repository owner later reported a successful External / Testing device authorization after adding the browser account to Test users, plus a separate status/persistence check. No Drive API test or OPNsense build/lint/package command has been reported.
