# Existing plugin analysis

## Snapshot and inspection limits

Findings below describe repository commit `cf017afb5370bb4a2d764754ac1c2d78430dff75` (`net/wol: use hostwatch dump_full for dual-stack online status in widget`), inspected 2026-11-30.

| Item | Observed state |
|---|---|
| Current branch | `poc/gdrive-device-flow` |
| `HEAD`, local `master`, `origin/master`, `origin/HEAD` | All resolve to `cf017afb5370bb4a2d764754ac1c2d78430dff75` |
| Configured remote | `origin` → `https://github.com/fred-head/opnsense-plugins.git` |
| Configured upstream remote | None |
| Working tree before documentation | Clean |
| Sparse checkout | Enabled; selection is `sysutils/gdrive-backup` |
| Clone mode | Partial clone (`blob:none`, promisor remote); not marked shallow |
| Repository instructions | No `AGENTS.md` found in this checkout |
| Plugin files available | Five tracked files listed below |

The remote could not be contacted from the shell because DNS/network access to GitHub was unavailable. `git remote show origin` failed, and a Git ancestry query attempted to fetch a missing promised object and also failed. Therefore, the configured fork's live state and its exact ancestry against `https://github.com/opnsense/plugins.git` were not independently verified. The checked-out refs do show `master` and the topic branch at the same commit. No sparse-checkout changes or Git mutations were made.

## Plugin tree

```text
sysutils/gdrive-backup/
├── Makefile
├── pkg-descr
└── src/
    ├── etc/inc/plugins.inc.d/gdrive.inc
    └── opnsense/mvc/app/library/
        ├── Google/API/Drive.php
        └── OPNsense/Backup/GDrive.php
```

There are no plugin-owned models, model XML, MVC controllers, views, templates, JavaScript, translations, tests, CI definitions, configd actions, or service scripts in the selected plugin tree. The current GUI and backup dispatch are supplied by OPNsense core.

## File and component responsibilities

### `sysutils/gdrive-backup/Makefile`

Lines 1–8 declare package name `gdrive-backup`, version `1.0`, revision `1`, description, maintainer `ad@opnsense.org`, and dependency `php${PLUGIN_PHP}-google-api-php-client`, then include `../../Mk/plugins.mk`. The exact `PLUGIN_PHP` value and package build recipes are not in this sparse checkout, so the target PHP version cannot be read here.

### `sysutils/gdrive-backup/pkg-descr`

Lines 1–4 describe a Google Drive configuration backup option and warn about sending sensitive data to public services. The description does not explain OAuth setup, encryption behavior, limitations, restore, or current account requirements.

### `sysutils/gdrive-backup/src/etc/inc/plugins.inc.d/gdrive.inc`

This file defines global function `gdrive_xmlrpc_sync()` at lines 33–40. It returns an XML-RPC synchronization descriptor for section `system.remotebackup` and id `remotebackup`, labelled “Backup - Google Drive”. It contains no OAuth, backup or GUI logic.

### `sysutils/gdrive-backup/src/opnsense/mvc/app/library/Google/API/Drive.php`

Namespace `Google\API`; class `Drive` at line 35 wraps Google API PHP Client objects. Its constructor (lines 50–54) loads `/usr/local/share/google-api-php-client/vendor/autoload.php` directly. It stores a `Google_Client` and `Google_Service_Drive` in private properties.

- `login($client_id, $privateKeyB64)` (lines 61–84) base64-decodes a P12 container, parses it with `openssl_pkcs12_read(..., "notasecret")`, builds a `service_account` auth array, configures the client, requests the broad `https://www.googleapis.com/auth/drive` scope, and creates the Drive service. The Google client library performs the signing and token exchange; this plugin contains no JWT implementation.
- `listFiles($directoryId, $filename = null)` (lines 92–99) builds a parent query and, optionally, a `title` filter, then calls the Google client with only `supportsAllDrives => true`. It does not explicitly request pages or include all Shared Drive items. The `title` filter is legacy syntax for a Drive v3-shaped wrapper; PR #5974 also identifies the need for v3 `name` syntax.
- `download($fileHandle)` (lines 107–111) requests file media with `alt=media` and `supportsAllDrives` and returns the response body as a string. This is a wrapper utility; `GDrive::backup()` does use it for duplicate comparison, but the plugin exposes no restore operation.
- `upload(...)` (lines 121–138) creates a Drive file with name, description and parent, then uploads media. Metadata MIME type is set to `text/plain` at line 127 even though the method accepts a `$mimetype` argument and passes it to the request at line 133.
- `delete($fileHandle)` (lines 144–147) calls `files.delete` with `supportsAllDrives`; it does not fall back to trashing.

The HTTP stack, TLS behavior, API retries, connection/total timeouts and client token cache behavior are delegated to the packaged Google library. The plugin sets none of these explicitly. Their exact runtime defaults require checking the package version shipped by the target OPNsense release.

### `sysutils/gdrive-backup/src/opnsense/mvc/app/library/OPNsense/Backup/GDrive.php`

Namespace `OPNsense\Backup`; class `GDrive` at line 37 extends core `Base` and implements core `IBackupProvider`.

- `getConfigurationFields()` (lines 43–121) contributes fields to the existing OPNsense remote backup form: enable, service-account identifier (“Email Address”), P12 key, folder ID, hostname prefix, backup count (default 60), encryption password and confirmation. It reads their values from `Config::getInstance()->object()->system->remotebackup`.
- `setConfiguration($conf)` (lines 137–173) only validates that encryption password and confirmation match. It stores fields back under `system.remotebackup`, base64-encodes the P12 file contents, removes empty values and calls `Config::save()`. Disabling removes the P12 key only; other saved settings are not cleared by that special case. No field-level model constraints or OAuth credentials exist.
- `getName()` returns “Google Drive” (lines 127–130).
- `backup()` (lines 178–290) is the provider execution path. It checks enabled state, builds `config-<epoch>.xml` or `<hostname>.<domain>-<epoch>.xml`, logs into Drive, reads `/conf/config.xml`, invokes inherited encryption, lists the configured folder, filters names with `fnmatch`, sorts descending by filename, compares the latest file against current config and uploads if different, then deletes items beyond the configured count. Exceptions are handled in selected blocks and failures generally return an empty list.
- Change detection is guarded by `count($configfiles) > 1` (line 226). With zero or one matching backup, the current version is not downloaded and compared. Consequently, a run with only one saved file does not detect an unchanged configuration.
- Retention checks only that `GDriveBackupCount` is numeric (lines 264–279). There is no range or integer validation in this class. The listing is not explicitly paginated, so a large backup history can make rotation incomplete.
- Connection/list errors log generic messages (lines 198–212). Download comparison failure logs the filename description and exception string (lines 243–246). Upload logs the exception string (lines 256–258). The deletion catch at line 275 names `Google_Service_Exception` without a leading namespace separator while this class is in `OPNsense\Backup`; the class may resolve in the local namespace rather than to the global Google class, so the actual catch behavior needs correction/verification. The PR #5974 description calls out this namespace issue.
- `isEnabled()` reads the enable key from config (lines 296–305).

## Current architecture and execution

The plugin itself is a provider class plus a Google API wrapper. OPNsense core supplies the `Base` and `IBackupProvider` contracts, global backup form/page, configuration system, local backup encryption, remote-backup dispatcher and scheduler.

```mermaid
flowchart LR
    Admin[OPNsense WebGUI administrator] --> CoreUI[Core remote-backup page]
    CoreUI --> Provider[OPNsense\\Backup\\GDrive]
    Provider --> Config[(system.remotebackup in config.xml)]
    Provider --> Encrypt[Core Backup\\Base encryption]
    Provider --> Drive[Google\\API\\Drive]
    Drive --> Client[Google API PHP Client]
    Client --> Google[Google Drive API]
    Hook[gdrive_xmlrpc_sync] --> CoreSync[Core XML-RPC config synchronization]
    Config --> Provider
    CoreSchedule[Core configctl / cron remote backup] --> Provider
```

The exact core page and dispatcher code are outside the sparse checkout. The plugin implements the core provider methods but does not own the page or scheduler. The core `Base`/`IBackupProvider` files were checked read-only in the current `opnsense/core` GitHub default branch as framework context; this is not the analyzed plugin commit. The interface defines configuration fields, save, name, `backup()` and enabled state. Its `Base::encrypt()`/`decrypt()` uses OpenSSL shell commands and a temporary file.

### Existing authentication flow

```mermaid
sequenceDiagram
    participant Admin as WebGUI administrator
    participant Core as OPNsense backup UI/core
    participant G as GDrive provider
    participant D as Google API Drive wrapper
    participant Google as Google OAuth/Drive
    Admin->>Core: enter service-account email, P12 key and folder ID
    Core->>G: setConfiguration(fields)
    G->>Core: save system.remotebackup to config.xml
    Core->>G: backup()
    G->>D: login(identifier, base64 P12)
    D->>D: decode P12 and parse private key
    D->>Google: Google client service-account assertion/token request
    Google-->>D: API access token
    G->>D: list/download/upload/delete
    D->>Google: Drive API v3-shaped client calls, scope drive
    Google-->>D: files/results/errors
    D-->>G: response
    G-->>Core: filenames or empty list
```

The plugin does not manage a user OAuth consent flow, a refresh token, account-disconnect operation, or visible authentication status. Service account token handling is delegated to Google API PHP Client. The code does not persist the API access token in plugin configuration.

## Configuration, credentials and lifecycle

All current settings live under `system.remotebackup` in OPNsense configuration. The P12 bytes are base64-encoded, not encrypted by this plugin, before they are saved. Base64 is an encoding only. OPNsense configuration exports and backups therefore must be treated as sensitive. The plugin's inherited backup encryption protects the uploaded configuration only when encryption returns valid ciphertext; it does not make local `config.xml` secret storage safe.

The form currently contains no explicit auth mode. Existing systems are implicitly service-account mode because the fields `GDriveEmail` and `GDriveP12key` feed the only `Drive::login()` method. A compatible addition should preserve those keys and behavior.

## Google Drive API behavior

| Operation | Wrapper / call | Current behavior and gap |
|---|---|---|
| Folder selection | Configured `GDriveFolderID` | User supplies a folder ID. Plugin does not create or verify a folder at setup. |
| List | `Drive::listFiles()` | Parent query, optional v2-style `title` query, `supportsAllDrives`; no explicit pagination, fields, trashed filter or `includeItemsFromAllDrives`. |
| Download | `Drive::download()` | `files.get` media. Used for change detection, no separate restore workflow. |
| Upload | `Drive::upload()` | File media upload with a parent ID; no resumable upload configuration or integrity check. |
| Delete | `Drive::delete()` | Permanent delete call; no trash fallback. |
| Retry/timeouts | Google client defaults | No explicit plugin limits or retry budget. |
| API errors | Provider catches selected `Error`/`Exception` | Messages are sometimes suppressed and sometimes include exception text. No structured status reporting. |

The current scope is full Drive access (`drive`), which Google classifies as restricted. For the proposed `drive.file` scope, Google documents access only to files the app created/opened or the user explicitly shared with the app through Google Picker or its file picker. Rotation over backups created in an app-owned folder is a plausible fit; finding and operating an arbitrary pre-existing folder by ID is not established. Shared Drive flags do not override OAuth per-file authorization. Both scenarios need integration tests.

## Backup, encryption, scheduling and restore

- Source: `/conf/config.xml` is read into memory at `GDrive.php:203–205`.
- Encryption: `GDrive` invokes inherited `Base::encrypt()`. In the inspected current OPNsense core default branch, `Base::encrypt()` uses OpenSSL `aes-256-cbc`, SHA-512, PBKDF2, 100,000 iterations and emits a metadata wrapper. It returns `null` on encryption failure. AES-CBC in `openssl enc` does not authenticate ciphertext. This framework implementation is external to the plugin commit and must be checked against the eventual target OPNsense release.
- Empty-password failure: the plugin calls `encrypt()` without checking for `null` before upload. A current open PR #5342 describes zero-byte uploads on empty encryption password; PR #5341 proposed plaintext fallback but is closed and unmerged. Do not silently fall back to plaintext. A failed encryption should abort clearly.
- Naming: timestamped XML names, optionally prefixed by hostname and domain.
- Change detection: compares newest backup after decrypting it, but only when more than one matching file exists.
- Retention: defaults to 60 and attempts deletions after a new/no-change decision. Listing completeness and delete success are not verified before returning the list.
- Scheduling: provided by core remote-backup scheduling. Official OPNsense cloud-backup documentation says an initial backup is made after setup and a changed configuration is backed up once daily early in the morning; additional cron jobs can run more often. `configctl system remote backup` is the documented task. The plugin has no schedule code of its own.
- Restore: no GDrive restore method or download UI is implemented by this plugin. The core WebGUI's general restore process is separate. The download helper in `Drive.php` supports retrieval for comparison, not a complete restore workflow.

```mermaid
sequenceDiagram
    participant Cron as Core cron/configctl scheduler
    participant Core as Remote backup dispatcher
    participant G as GDrive::backup()
    participant Config as /conf/config.xml
    participant Drive as Google Drive wrapper/API
    Cron->>Core: trigger remote backup (default nightly / configured job)
    Core->>G: call enabled provider
    G->>Config: read configuration XML
    G->>G: encrypt with configured backup password
    G->>Drive: list matching backup files
    alt history contains more than one matching file
        Drive-->>G: list
        G->>Drive: download newest and decrypt/compare
    else no or one matching file
        G->>G: skip duplicate comparison
    end
    opt changed or comparison skipped
        G->>Drive: upload timestamped backup
    end
    G->>Drive: delete files beyond retention count
    G-->>Core: return filenames or empty list
```

## OPNsense integration, build and licensing

The provider uses the existing core `Base` and `IBackupProvider` extension point. The three existing files are not a standalone MVC app. A device-code WebGUI experience will need an asynchronous, authenticated route and browser polling/status presentation; there is no plugin-owned controller or JS to extend in this tree. Its exact fit into the current core backup page must be established before implementation.

The repository root `README.md` documents root targets `clean`, `lint`, `list`, `style`, `sweep` and per-plugin targets including `clean`, `collect`, `install`, `lint`, `package`, `upgrade`, `remove`, `style`, `sweep`. The root Makefile includes `Mk/defaults.mk`, `Mk/common.mk` and `Mk/git.mk`; the plugin includes `../../Mk/plugins.mk`. Those build files are absent because sparse checkout selects only the plugin path. The Phase 0 host is Debian Linux and has no `make`, `bmake`, PHP or Composer executable. No build/lint/test/install command was run. Packaging must use the OPNsense/FreeBSD build environment and the repository's complete Make infrastructure; no local command is claimed as verified by execution.

The repository `CONTRIBUTING.md` requires pull requests to adhere to 2-Clause BSD licensing. Plugin source headers use 2-Clause BSD terms. Preserve the existing headers and use licensing compatible with upstream. Home Assistant is a behavioral/documentation reference only; no code was copied.

## Reuse versus change

Reuse the `IBackupProvider` entry point, existing provider class, config XML compatibility, Google Drive files wrapper/library dependency, config XML source, core encrypt/decrypt and core schedule/retention where correct. Add an OAuth authentication path and persistent token lifecycle, improve listing and error/timeout handling, make duplicate comparison correct for a single file, and add a non-blocking status/authorization UI route. None of those implementation changes are part of Phase 0.
