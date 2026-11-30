<?php

require_once __DIR__ . '/_bootstrap.php';

try {
    $config = poc_config();
    $result = poc_token_manager($config)->getValidAccessToken($config->clientId, $config->clientSecret);
    if ($result['refreshed']) {
        fwrite(STDOUT, "[OK] An access token was refreshed automatically.\n");
    } else {
        fwrite(STDOUT, "[OK] The locally stored access token is not near expiry.\n");
    }
    fwrite(STDOUT, "Access token expiration: " . poc_format_time($result['expires_at']) . "\n");
    fwrite(STDOUT, "Google Drive API connectivity was not checked.\n");
    exit(0);
} catch (\Throwable $error) {
    exit(poc_report_error($error));
}
