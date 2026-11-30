# Upstream, community and Home Assistant reference analysis

**Checked:** 2026-11-30. GitHub status was read via the connected GitHub integration because direct shell access to GitHub was unavailable. Status can change after this date.

## Upstream context

The configured Git remote is the user's fork, `fred-head/opnsense-plugins`; no `upstream` remote exists in the local repository. The current fork branch and local `master` both point at the same SHA as `origin/master`, but live ancestry was not confirmed because the sparse partial clone could not fetch promised objects. OPNsense repository guidance says to base pull requests on latest `master`, split changes by plugin `src/` directory and follow 2-Clause BSD terms. Preserve Phase 0 docs and PoC-only work deliberately; do not mix experiment files into a production PR unless maintainers agree.

## OPNsense pull request #5974

[PR #5974](https://github.com/opnsense/plugins/pull/5974), “sysutils/gdrive-backup: fix backups to Google shared drives, harden error handling and additional fixes/updates,” was **open**, not merged, and reported `mergeable: false` when checked. It had four commits and three changed files. Its head SHA was `2289a7b68b69b0bfbcc72522c79a621ba5883770`; base SHA was `5050cc17f5185bc832b74124600beb4856cc973d`. The API did not state why `mergeable` was false, so this analysis does not infer conflict details.

The proposed changes cover:

- Shared Drive listing flags and corpus, v3 `name` query syntax, trashed filtering, page-token iteration and selected fields.
- Deletion error handling, exception namespace, and moving to trash if the caller lacks permanent delete permissions.
- More useful logs and service-account identifier validation (email or numeric unique ID).
- Revision bump.

The PR reports manual testing on OPNsense 26.7.10-amd64 and a Workspace Shared Drive as Content Manager, with one noted uncertainty in change-detection evidence. It does **not** implement user OAuth or Device Authorization Flow. Its code is an external proposal, not an authoritative behavioral guarantee. Do not automatically merge or cherry-pick it. Its reported concerns align with gaps visible in this checkout and identify Shared Drive cases the eventual OAuth tests should cover.

## Other upstream work and discussions

- [PR #5341](https://github.com/opnsense/plugins/pull/5341) proposed falling back to unencrypted plaintext when inherited encryption returns an empty result. It was **closed, unmerged** (one file, three additions, one deletion). That fallback is not recommended: encryption failure should abort, never silently downgrade confidentiality.
- [PR #5342](https://github.com/opnsense/plugins/pull/5342) remains **open and unmerged** in the snapshot, reports `mergeable: false`, and proposes an encryption opt-in plus abort on encryption failure. It is a proposed change, not current baseline behavior. Its discussion is relevant to empty-password handling and migration semantics.
- [OPNsense core issue #7444](https://github.com/opnsense/core/issues/7444), closed as `not_planned`, describes Shared Drive backup-count retention failing because listing did not include Shared Drive items. PR #5974 cites it.
- [OPNsense docs issue #675](https://github.com/opnsense/docs/issues/675), closed as completed, includes Google's notice that new service accounts created after 2025-04-15 would not receive Workspace storage and could not own new Drive items. Existing service accounts created before the date were described as retaining existing storage. Google's current Drive API error guide gives the enduring operational recommendation: service accounts should use Shared Drives or OAuth on behalf of a human user.
- [OPNsense core issue #8343](https://github.com/opnsense/core/issues/8343) tracks the storage-policy notice. It supports distinguishing the new-service-account restriction from a claim that all previously configured service accounts instantly stopped working.
- [Core issue #7184](https://github.com/opnsense/core/issues/7184) records an earlier P12/OpenSSL failure after an OPNsense upgrade. It illustrates credential-format/runtime compatibility and the need for upgrade regression coverage; it is not an OAuth precedent.
- Forum search found setup/help discussions, including [os-gdrive-backup setup](https://forum.opnsense.org/index.php?topic=51587.0), [25.7 Google Drive backup](https://forum.opnsense.org/index.php?topic=48225.0), and [backup failures following the service-account storage changes](https://forum.opnsense.org/index.php?topic=48393.0). These help identify documentation friction but did not reveal an existing OPNsense device-flow implementation.

Search of OPNsense plugin issues for “Google Drive OAuth” returned no matching issue in the connected GitHub index; that is not proof no discussion exists. No OPNsense implementation of Drive Device Flow was identified in the checked issues, PRs, forum results or plugin tree.

## Community alternatives

The upstream repository lists related backup plugins such as SFTP, Nextcloud and Git. They avoid Google's OAuth policy but are different storage/operations options. A few external repositories and scripts appeared in search, but none inspected provided an OPNsense plugin-compatible device-flow implementation with stronger evidence than the official Google docs and Home Assistant example. They are not dependencies or code sources for this project.

Google's own current Drive guidance provides the best basis for account model: new service accounts cannot own files; use a Shared Drive or OAuth as a human user. The service-account path remains useful to existing deployments and organization Shared Drive configurations, so it should not be removed.

## Home Assistant Google Drive integration

References: [integration documentation](https://www.home-assistant.io/integrations/google_drive/), [core component](https://github.com/home-assistant/core/tree/dev/homeassistant/components/google_drive), [My Home Assistant redirect service](https://my.home-assistant.io/redirect/oauth).

The current Home Assistant integration provides a useful UX and architecture comparison:

| Area | Home Assistant behavior observed | Relevance to OPNsense |
|---|---|---|
| Credential provisioning | User creates a Google Cloud project, configures OAuth consent and supplies their Client ID/Secret through Application Credentials. The documented client type is Web application. | Supports BYOC documentation quality but requires a credential-registration flow. |
| Authorization | Authorization Code Flow with an HTTPS callback. HA uses the public static `https://my.home-assistant.io/redirect/oauth` callback when available; otherwise it uses the configured HA external URL. | Depends on redirect/callback architecture, browser reaching HA and registered callback. OPNsense may have private/local addresses and no public hostname. |
| Token lifecycle | HA core `OAuth2Session` manages token validity/refresh; setup explicitly validates that refresh works and requests reauth when invalid. | Reauth/status handling is essential; reuse the behavior concept, not Python code. |
| Scope | `drive.file`, as set in `config_flow.py`. | Confirms the narrow scope is practical for an app-owned folder use case, not that user-entered folder IDs work. |
| Folder behavior | On setup, the integration creates a “Home Assistant” root folder if missing, with app properties and an instance ID. Backup files are tagged with per-instance properties. | Strong reference for isolated app-owned folder discovery under `drive.file`. OPNsense can use its own app-private identifiers. |
| Backup operations | Separate API/client classes list, upload, download and delete files; integration maps errors to user-facing exceptions. | Useful separation and explicit failure reporting. HA also uses a third-party Python API library; avoid taking that dependency or porting its code. |
| Documentation | The instructions include Cloud Console screenshots/steps, exact redirect URI, unverified app warning, authorization sequence and account setup. | Match the setup, permission and troubleshooting quality while documenting BYOC-specific audience modes. |

### Authorization Code Flow and My Home Assistant redirect

Home Assistant uses Authorization Code Flow rather than Device Flow. A browser is redirected to Google and then to a registered HTTPS callback. `my.home-assistant.io` acts as a public static redirect URI that routes the callback to the user's Home Assistant instance; it avoids requiring each user to register a unique Google redirect URI for a private instance. The Home Assistant backend owns the token exchange and refresh token. It is a separate redirect service and an architecture dependency, not a Google authentication server.

OPNsense prefers Device Flow because an administrator can initiate authorization in the firewall WebGUI and approve it in a separate browser without a public inbound firewall endpoint, a registered dynamic per-firewall redirect, or a public callback relay. It better matches a headless appliance and the explicit project constraint to avoid public endpoints and centralized redirect services. Whether Google accepts this product platform remains open.

### Conditional fallback: Authorization Code with a static redirect relay

If Device Flow is unavailable for the target client/platform or Google policy rejects the use case, a fallback could use a static, public HTTPS redirect URI owned by a trusted redirect relay. Google returns the authorization code to the relay; it validates state and sends the user agent back to the private OPNsense WebGUI callback URL, where the appliance exchanges the code using the user's BYOC secret. This can avoid exposing an inbound firewall endpoint to the public Internet, but it introduces:

- A third-party/public redirect service and its availability/privacy/security terms.
- Browser reachability to the appliance's local WebGUI and HTTPS certificate issues.
- Open-redirect, state validation, login-CSRF and authorization-code leakage risks.
- A need to determine whether Google accepts that redirect architecture for this client type and use case.

This is a documented contingency only. It conflicts with current no-redirect-service preferences and is not a Phase 0 implementation choice.

## Licensing and contribution notes

Repository `CONTRIBUTING.md` requires 2-Clause BSD licensing for pull requests. Existing plugin files use BSD-2-Clause headers. Reuse design ideas from Home Assistant at the level of behavior; do not copy HA source or strings without checking the source license, compatibility, attribution requirements and OPNsense coding conventions. No source code was copied in this analysis.
