<?php

namespace GDriveBackup\OAuth;

/** The production CLI authorization orchestration, injectable for offline integration tests. */
final class AuthorizationCommand
{
    public static function run(
        Config $config,
        GoogleDeviceAuth $flow,
        TokenManager $tokens,
        callable $writeOutput,
        callable $writeError,
        ?callable $isCancelled = null
    ): int {
        call_user_func($writeOutput, "Google Drive Device Authorization\n");
        call_user_func($writeOutput, "---------------------------------\n\n");

        try {
            call_user_func($writeOutput, "Requesting authorization...\n\n");
            $device = $flow->requestDeviceAuthorization($config);
            call_user_func($writeOutput, 'Open: ' . $device['verification_url'] . "\n");
            call_user_func($writeOutput, 'Enter code: ' . $device['user_code'] . "\n\n");
            call_user_func($writeOutput, 'Code expires in: ' . $device['expires_in'] . ' seconds; polling interval: ' . $device['interval'] . " seconds\n");
            call_user_func($writeOutput, "On a separate device, open the URL, enter the code, sign in and authorize access to Drive files created or explicitly shared with this app.\n");
            call_user_func($writeOutput, 'Requested scope: ' . Config::DRIVE_SCOPE . "\n\n");
            call_user_func($writeOutput, "Waiting for authorization... (Ctrl+C cancels)\n");

            $authorization = $flow->waitForAuthorization(
                $config,
                static function () use ($writeOutput): void { call_user_func($writeOutput, "[still waiting]\n"); },
                $isCancelled
            );
            if ($isCancelled !== null && call_user_func($isCancelled)) {
                throw new OAuthException('Authorization cancelled. No tokens were stored.', 'cancelled');
            }
            $tokens->saveAuthorization($authorization, $config->clientId);

            call_user_func($writeOutput, "\n[OK] Authorization successful\n");
            call_user_func($writeOutput, "[OK] Access token received\n");
            call_user_func($writeOutput, "[OK] Refresh token received\n");
            call_user_func($writeOutput, "[OK] Credentials stored locally with owner-only permissions\n");
            if (!$authorization['scope_confirmed']) {
                call_user_func($writeOutput, "[NOTE] Google omitted the scope field; the stored scope reflects the sole requested scope and was not independently confirmed in the response.\n");
            }
            return 0;
        } catch (OAuthException $error) {
            if ($error->oauthError() === 'cancelled' || ($isCancelled !== null && call_user_func($isCancelled))) {
                call_user_func($writeOutput, "\n[CANCELLED] Authorization stopped. No tokens were stored.\n");
                return 130;
            }
            call_user_func($writeError, '[ERROR] ' . $error->getMessage() . "\n");
            return 1;
        } catch (\Throwable $error) {
            call_user_func($writeError, "[ERROR] The command failed unexpectedly. No sensitive details were printed.\n");
            return 1;
        }
    }
}
