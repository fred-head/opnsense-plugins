<?php

use GDriveBackup\OAuth\GoogleDeviceAuth;
use GDriveBackup\OAuth\OAuthException;

require_once __DIR__ . '/_bootstrap.php';

fwrite(STDOUT, "Google Drive Device Authorization\n");
fwrite(STDOUT, "---------------------------------\n\n");

$cancelled = false;
if (function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, static function () use (&$cancelled): void { $cancelled = true; });
    if (defined('SIGTERM')) {
        pcntl_signal(SIGTERM, static function () use (&$cancelled): void { $cancelled = true; });
    }
}

try {
    $config = poc_config();
    $tokens = poc_token_manager($config);
    $flow = new GoogleDeviceAuth(poc_http());

    fwrite(STDOUT, "Requesting authorization...\n\n");
    $device = $flow->requestDeviceAuthorization($config);
    fwrite(STDOUT, 'Open: ' . $device['verification_url'] . "\n");
    fwrite(STDOUT, 'Enter code: ' . $device['user_code'] . "\n\n");
    fwrite(STDOUT, 'Code expires in: ' . $device['expires_in'] . ' seconds; polling interval: ' . $device['interval'] . " seconds\n");
    fwrite(STDOUT, "On a separate device, open the URL, enter the code, sign in and authorize access to Drive files created or explicitly shared with this app.\n");
    fwrite(STDOUT, "Requested scope: https://www.googleapis.com/auth/drive.file\n\n");
    fwrite(STDOUT, "Waiting for authorization... (Ctrl+C cancels)\n");

    $authorization = $flow->waitForAuthorization(
        $config,
        $device,
        static function (): void { fwrite(STDOUT, "[still waiting]\n"); },
        static function () use (&$cancelled): bool { return $cancelled; }
    );
    $tokens->saveAuthorization($authorization);

    fwrite(STDOUT, "\n[OK] Authorization successful\n");
    fwrite(STDOUT, "[OK] Access token received\n");
    fwrite(STDOUT, "[OK] Refresh token received\n");
    fwrite(STDOUT, "[OK] Credentials stored locally with owner-only permissions\n");
    if (!$authorization['scope_confirmed']) {
        fwrite(STDOUT, "[NOTE] Google omitted the scope field; the stored scope reflects the sole requested scope and was not independently confirmed in the response.\n");
    }
    exit(0);
} catch (OAuthException $error) {
    if ($error->oauthError() === 'cancelled' || $cancelled) {
        fwrite(STDOUT, "\n[CANCELLED] Authorization stopped. No tokens were stored.\n");
        exit(130);
    }
    exit(poc_report_error($error));
} catch (\Throwable $error) {
    exit(poc_report_error($error));
}
