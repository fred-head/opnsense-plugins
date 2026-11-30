<?php

require_once __DIR__ . '/_bootstrap.php';

try {
    $manager = poc_token_manager();
    $status = $manager->status();
    if ($status['state'] === 'not_authorized') {
        fwrite(STDOUT, "No local authorization is stored.\n");
        exit(0);
    }

    fwrite(STDOUT, "This will ask Google to revoke this PoC authorization and remove the local token file.\n");
    fwrite(STDOUT, "Google notes revocation can affect other OAuth clients in the same Cloud project.\n");
    fwrite(STDOUT, "Type revoke to continue: ");
    $confirmation = fgets(STDIN);
    if (!is_string($confirmation) || trim($confirmation) !== 'revoke') {
        fwrite(STDOUT, "Cancelled. Local tokens were left unchanged.\n");
        exit(0);
    }

    $result = $manager->revoke();
    if ($result['remote_revoked'] === true) {
        fwrite(STDOUT, "[OK] Google accepted the remote revocation request.\n");
    } elseif ($result['remote_revoked'] === false) {
        fwrite(STDERR, "[ERROR] Google revocation failed or could not be confirmed.\n");
        if ($result['remote_http_status'] !== null) {
            fwrite(STDERR, "Google returned HTTP " . $result['remote_http_status'] . ".\n");
        }
        fwrite(STDERR, "Use Google Account Security > Your connections to remove the app if needed.\n");
    } else {
        fwrite(STDOUT, "[NOTE] No refresh token was available for remote revocation.\n");
    }

    if ($result['local_deleted']) {
        fwrite(STDOUT, "[OK] Local token data removed.\n");
    }
    exit($result['remote_revoked'] === false ? 1 : 0);
} catch (\Throwable $error) {
    exit(poc_report_error($error));
}
