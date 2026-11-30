<?php

require_once __DIR__ . '/_bootstrap.php';

try {
    $config = poc_config();
    $result = poc_token_manager($config)->refreshAccessToken($config->clientId, $config->clientSecret);
    fwrite(STDOUT, "[OK] Access token refreshed without another Google login.\n");
    fwrite(STDOUT, "[OK] New access token expires: " . poc_format_time($result['expires_at']) . "\n");
    fwrite(STDOUT, "[OK] Refresh token " . ($result['refresh_token_rotated'] ? 'was replaced by Google' : 'was preserved') . ".\n");
    fwrite(STDOUT, "The token endpoint accepted the refresh; no Drive API request was made.\n");
    exit(0);
} catch (\Throwable $error) {
    exit(poc_report_error($error));
}
