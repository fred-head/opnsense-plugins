<?php

require_once __DIR__ . '/_bootstrap.php';

try {
    $clientId = GDriveBackup\OAuth\Config::configuredClientId(poc_root());
    $status = poc_token_manager()->status($clientId);
    fwrite(STDOUT, "Google Drive authorization status\n");
    fwrite(STDOUT, "---------------------------------\n");

    if ($status['state'] === 'not_authorized') {
        fwrite(STDOUT, "Authorization status: Not authorized locally\n");
        fwrite(STDOUT, "Reauthorization required: Yes\n");
        fwrite(STDOUT, "Run php bin/authorize.php to connect.\n");
        exit(0);
    }
    if ($status['state'] === 'reauthorization_required') {
        fwrite(STDOUT, "Authorization status: Reauthorization required\n");
        fwrite(STDOUT, "Stored reason: " . $status['reason'] . "\n");
        fwrite(STDOUT, 'Refresh token available locally: ' . (!empty($status['refresh_token_available']) ? 'Yes, but it is not used with the current configuration' : 'No') . "\n");
        fwrite(STDOUT, $status['reason'] === 'client_id_mismatch'
            ? "The configured OAuth Client ID differs from the one that authorized these tokens. Restore the original Client ID or run php bin/authorize.php to connect again.\n"
            : "Run php bin/authorize.php to connect again.\n");
        exit(0);
    }

    fwrite(STDOUT, "Authorization status: Authorized locally (Google connection not remotely checked)\n");
    fwrite(STDOUT, "Access token expiration: " . poc_format_time($status['expires_at']) . ' (' . str_replace('_', ' ', $status['expiry_state']) . ")\n");
    fwrite(STDOUT, "Refresh token available: Yes\n");
    if ($status['granted_scopes'] !== []) {
        fwrite(STDOUT, 'Granted scope(s): ' . implode(' ', $status['granted_scopes']) . "\n");
        fwrite(STDOUT, $status['scope_confirmed']
            ? "Scope reported by Google: Yes\n"
            : "Scope reported by Google: No; the requested scope is shown\n");
    } else {
        fwrite(STDOUT, "Granted scope(s): Not recorded\n");
    }
    if ($status['expiry_state'] === 'expired' || $status['expiry_state'] === 'expires_soon') {
        fwrite(STDOUT, "Reauthorization required: Not determined; run php bin/check-token.php to try refresh\n");
    } else {
        fwrite(STDOUT, "Reauthorization required: No\n");
    }
    exit(0);
} catch (\Throwable $error) {
    exit(poc_report_error($error));
}
