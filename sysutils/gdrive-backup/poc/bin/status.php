<?php

require_once __DIR__ . '/_bootstrap.php';

try {
    $status = poc_token_manager()->status();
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
        fwrite(STDOUT, "Refresh token available: No\n");
        fwrite(STDOUT, "Run php bin/authorize.php to connect again.\n");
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
