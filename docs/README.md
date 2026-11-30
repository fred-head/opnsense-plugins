# OPNsense Google Drive Backup: OAuth Device Flow project

This project evaluates an OAuth 2.0 Device Authorization Flow option for the existing `sysutils/gdrive-backup` plugin. It aims to support user-owned Google Drive accounts while retaining service-account authentication for installations that still use it.

## Project status

- Analyzed repository revision: `cf017afb5370bb4a2d764754ac1c2d78430dff75`.
- Working branch: `poc/gdrive-device-flow`.
- Current phase: Phase 1.1 code hardening and regression coverage are authored. The owner reports a successful External / Testing device authorization and a separate status check; automated mock tests, full PHP syntax checks and the remaining live lifecycle checks are still pending.
- The standalone authentication/token lifecycle PoC is under `sysutils/gdrive-backup/poc/`. Existing OPNsense plugin source remains unchanged.
- Google documents Device Authorization Flow for limited-input devices and lists `drive.file` as a supported scope. Whether the OPNsense appliance plus external browser workflow is an appropriate production use under Google's OAuth policies remains an open question pending practical validation and policy confirmation.

## Documents

1. [Current plugin analysis](01-current-plugin-analysis.md) — repository snapshot, source structure, behavior, framework integration and build limits.
2. [Google OAuth Device Flow](02-google-oauth-device-flow.md) — verified protocol details, Google policy and consent-screen requirements, scope limits and uncertainties.
3. [Upstream and reference analysis](03-upstream-and-reference-analysis.md) — OPNsense issues and pull requests, community discussions, and Home Assistant architecture.
4. [Target architecture](04-target-architecture.md) — minimum proposed changes, migration compatibility and sequence diagrams.
5. [Security analysis](05-security-analysis.md) — preliminary findings, severity and mitigations for a firewall appliance.
6. [PoC plan](06-poc-plan.md) — isolated PHP CLI structure, staged implementation and acceptance criteria.
7. [Development roadmap](07-development-roadmap.md) — Phases 0 through 8 and exit gates.
8. [Testing strategy](08-testing-strategy.md) — planned verification; no tests were run in Phase 0.
9. [Open questions](09-open-questions.md) — policy, scope, UI, storage and compatibility questions.
10. [Sources](10-sources.md) — authoritative and community source register, checked 2026-11-30.
11. [Phase 1 implementation report](11-phase-1-implementation-report.md) — implementation, test results, security decisions, manual integration checklist and Phase 2 gates.
12. [Phase 1.1 review and hardening](12-phase-1-1-review-and-hardening.md) — independent findings F01–F08, code remediation, regression coverage and current verification status.

## Key architectural constraints

- Extend the current plugin and keep the service-account path operational.
- Reuse the existing OPNsense backup provider, encryption, scheduling and retention mechanisms where their behavior is suitable.
- Google supports the device flow only with a set of allowed scopes that includes `https://www.googleapis.com/auth/drive.file`; the device flow requires the registered OAuth client type “TVs and Limited Input devices”.
- `drive.file` grants per-file access. An ID for an arbitrary existing Drive folder does not establish that the app can list or modify it. A later separately authorized Drive API validation phase should create and use an app-owned folder; selecting existing folders or Shared Drive locations needs a separate access design and validation. Phase 1 makes no Drive API calls.
- Do not ship shared OAuth credentials. Users supply credentials for their own Google Cloud project (BYOC).
- Phase 1 was explicitly authorized. Do not begin Phase 2 until the user explicitly authorizes it.

## Phase status

Phase 1.1 adds regression coverage and hardening. The owner reports that adding the authorization account under Google Auth Platform > Audience > Test users resolved a testing-only 403 `access_denied`; a fresh Docker-run authorization received access and refresh tokens, and a separate status run confirmed locally stored authorization metadata and `drive.file`. The mock suite and full PHP syntax checks have not been reported as run, and the remaining live refresh/revocation/error-path checks are pending. Phase 1 is not fully validated. The OPNsense target PHP version remains unconfirmed because the sparse checkout does not include the shared build files defining `PLUGIN_PHP`; full results are in [the Phase 1 report](11-phase-1-implementation-report.md) and [the Phase 1.1 report](12-phase-1-1-review-and-hardening.md).

## Evidence and traceability

Plugin findings refer to paths and line numbers in the analyzed commit above. Google and GitHub pages are live sources and may change; the research date and links are recorded in [10-sources.md](10-sources.md). The checkout is a sparse, partial clone; its sparse-checkout selection was preserved during analysis.
