# OPNsense Google Drive Backup project guide

## Project scope

- Repository: `https://github.com/fred-head/opnsense-plugins.git`.
- Official upstream: `https://github.com/opnsense/plugins.git`.
- Plugin: `sysutils/gdrive-backup/`.
- Current experimental branch: `poc/gdrive-device-flow`.
- Eventual upstream-compatible development branch: `feature/gdrive-device-flow`.
- Standalone PHP CLI PoC: `sysutils/gdrive-backup/poc/` (Phase 1.1 code hardening is authored; the owner reports one successful External / Testing authorization and local status check; automated tests, full syntax checks and remaining live lifecycle validation are pending).
- Current phase at this document's update: Phase 1.1 review and partial live verification. The analyzed plugin revision is `cf017afb5370bb4a2d764754ac1c2d78430dff75`.
- Project objective: extend the existing plugin with BYOC OAuth 2.0 Device Authorization Flow for personal and Workspace Google accounts while preserving service-account authentication and reusing Google Drive API v3, existing backup encryption, scheduling and retention where appropriate.
- Architectural decisions: PHP first; OAuth Device Flow; user-provided OAuth credentials; `drive.file` least privilege; no centralized credentials, authentication server, redirect service or public OPNsense endpoint; keep dependencies low; do not remove service-account support.
- Google policy suitability of a remote-WebGUI-administered firewall as a limited-input device is an open risk. Never describe technical endpoint support as policy approval.
- Project documentation is under `docs/`. Read `docs/README.md`, `docs/09-open-questions.md` and relevant technical docs before implementation.

## Development principles

- Keep changes minimal, reviewable and compatible with upstream OPNsense conventions.
- Preserve existing service-account configuration and backup behavior unless an explicitly reviewed fix is necessary.
- Do not modify unrelated plugins.
- Avoid unnecessary dependencies and frameworks.
- Separate authentication/token lifecycle from backup operations where appropriate; do not build abstractions without an actual need.
- Verify Google OAuth, Drive API and OPNsense behavior against official/current sources and practical tests.
- Treat `drive.file` as per-file access. A user-entered Drive folder ID alone is not proof of OAuth authorization.
- Keep the Phase 1 PoC independent of OPNsense. Phase 1 validates device grant and token lifecycle only; Drive API behavior remains a later phase.

## Git workflow

- Keep `master` aligned with official upstream.
- Use `poc/gdrive-device-flow` for experimental and PoC development.
- Use `feature/gdrive-device-flow` for the eventual upstream-compatible implementation.
- Preserve the original plugin and legacy service-account code while validating the PoC.
- Do not automatically copy or merge PoC-only files into the final upstream pull request.
- Do not force-push, reset or rebase without explicit user approval.
- Do not commit or push unless explicitly requested.
- Preserve current user changes, branch state and sparse-checkout configuration.
- Before Git operations, inspect status and relevant diffs. Do not infer upstream ancestry solely from a branch name or remote URL.

## Security requirements

- Never commit OAuth client secrets, access tokens, refresh tokens, device codes or real credentials.
- Never commit actual firewall configuration files or production backups.
- Never log or return confidential authentication material. Redact exception details if they may include request headers/bodies.
- Never disable TLS certificate/hostname verification.
- Use the least-privilege OAuth scope `https://www.googleapis.com/auth/drive.file`; do not silently request broad Drive scope.
- Treat OPNsense configuration and all config backups as sensitive.
- Use synthetic test data only.
- Prefer secure defaults and fail safely. Encryption failure must not fall back to plaintext or upload an empty backup.
- Bind WebGUI authorization actions to an authenticated administrator session and CSRF protection; never expose unauthenticated polling/status endpoints.
- Protect persisted token data, serialize concurrent refresh operations and remove tokens on disconnect/revocation as documented.
- In the standalone PoC, bind stored token records to the OAuth Client ID, validate token paths centrally, preserve permissions on existing directories, and make polling retries expiry- and cancellation-aware.

## Code quality

- Read existing source and documentation before editing.
- Follow the current PHP style and OPNsense class/namespace conventions.
- Use meaningful identifiers and small testable components.
- Handle OAuth, Drive API and filesystem errors explicitly; sanitize logs and user-facing messages.
- Respect Google's returned Device Flow polling interval and expiry, and apply documented/RFC backoff after `slow_down`.
- Set bounded network connect/total timeouts and retry limits.
- Use Drive API v3 field/query syntax, pagination and explicit Shared Drive flags where applicable.
- Document architectural decisions and preserve old service-account configuration.
- Verify PHP and dependency compatibility against the target OPNsense release; `PLUGIN_PHP` is inherited from repository build files.

## Testing requirements

- Keep Phase 1 work in the standalone PHP PoC under `sysutils/gdrive-backup/poc/`; do not integrate it into the plugin until the next phase is explicitly authorized.
- Use a dedicated Google Cloud project and test Google accounts, with synthetic files only.
- Integrate into an isolated OPNsense VM only after PoC validation.
- Use Parallels or VirtualBox for the test environment.
- Regression-test existing service-account configuration, token behavior and backup operations.
- Validate token refresh and persistence across restarts, denied/revoked credentials and network failure.
- Validate backup creation, duplicate/change detection, rotation, download and restoration.
- Run package/lint/style tasks in the full supported FreeBSD/OPNsense build environment; verify commands against repository infrastructure.
- Attempt a production trial only after successful laboratory testing, security review and recovery planning.

## Documentation requirements

- Write repository documentation in English.
- Keep docs synchronized with code and test evidence.
- Prefer official Google and OPNsense sources; include URLs and research/check date.
- Clearly separate verified facts, assumptions, recommendations, open questions and policy uncertainty.
- Update roadmap and open questions when decisions or evidence change.
- Provide setup, recovery, troubleshooting and privacy guidance suitable for upstream users.
- Do not copy external implementation code without checking license and compatibility.

## Agent working rules

- Read relevant existing code before making changes.
- Read this guide and relevant project docs before implementation.
- Do not invent file paths, classes, methods, build commands or API behavior; verify them or mark a proposal as provisional.
- Report uncertainties, blockers, assumptions and the limits of verification explicitly.
- Do not silently change agreed architectural decisions.
- Do not proceed to a new development phase without explicit user authorization.
- At task end, report modified files, material findings, tests or commands performed and unresolved issues.
