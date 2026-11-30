<?php

namespace GDriveBackup\OAuth;

/** Local PoC token storage and OAuth refresh/revocation lifecycle. */
final class TokenManager
{
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const REVOKE_ENDPOINT = 'https://oauth2.googleapis.com/revoke';
    private const REFRESH_EARLY_SECONDS = 60;

    /** @var string */
    private $tokenFile;

    /** @var HttpClient */
    private $http;

    /** @var callable */
    private $now;

    /** @var callable */
    private $sleep;

    /** @var string */
    private $projectRoot;

    public function __construct(string $tokenFile, HttpClient $http, ?callable $now = null, ?callable $sleep = null, ?string $projectRoot = null)
    {
        $this->projectRoot = $projectRoot ?? dirname(__DIR__);
        $this->tokenFile = TokenStoragePath::prepare($tokenFile, $this->projectRoot);
        $this->http = $http;
        $this->now = $now ?? static function (): int { return time(); };
        $this->sleep = $sleep ?? static function (int $seconds): void { sleep($seconds); };
    }

    public function saveAuthorization(array $tokens, string $clientId): void
    {
        Config::validateClientId($clientId);
        $accessToken = $tokens['access_token'] ?? null;
        $refreshToken = $tokens['refresh_token'] ?? null;
        $expiresAt = $tokens['expires_at'] ?? null;
        if (!$this->validTokenValue($accessToken) || !$this->validTokenValue($refreshToken)
            || (!is_int($expiresAt) && !(is_string($expiresAt) && ctype_digit($expiresAt))) || (int)$expiresAt < 1) {
            throw new OAuthException('Refusing to store an incomplete authorization. A refresh token is required.', 'incomplete_authorization');
        }
        $scopes = $tokens['granted_scopes'] ?? [Config::DRIVE_SCOPE];
        if (!is_array($scopes) || count($scopes) !== 1 || !is_string(reset($scopes))) {
            throw new OAuthException('Refusing to store authorization with an invalid scope set.', 'scope_mismatch');
        }
        $scopes = array_values($scopes);
        $expectedScopes = [Config::DRIVE_SCOPE];
        sort($scopes);
        sort($expectedScopes);
        if ($scopes !== $expectedScopes) {
            throw new OAuthException('Refusing to store authorization with scopes other than drive.file.', 'scope_mismatch');
        }

        $record = [
            'state' => 'authorized',
            'client_id' => $clientId,
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'token_type' => 'Bearer',
            'expires_at' => (int)$expiresAt,
            'granted_scopes' => $scopes,
            'scope_confirmed' => (bool)($tokens['scope_confirmed'] ?? false),
            'updated_at' => call_user_func($this->now),
        ];

        $this->withLock(function () use ($record): void {
            $this->writeRecord($record);
        });
    }

    /** Safe local summary; this method never returns access or refresh tokens. */
    public function status(?string $clientId = null): array
    {
        if ($clientId !== null) {
            Config::validateClientId($clientId);
        }
        $record = $this->readRecord();
        if ($record === null) {
            return ['state' => 'not_authorized'];
        }
        if (($record['state'] ?? '') === 'reauthorization_required') {
            return [
                'state' => 'reauthorization_required',
                'reason' => ($record['reason'] ?? '') === 'refresh_token_invalid' ? 'refresh_token_invalid' : 'invalid_credentials',
                'refresh_token_available' => $this->validTokenValue($record['refresh_token'] ?? null),
                'updated_at' => (int)($record['updated_at'] ?? 0),
            ];
        }
        $record = $this->validateAuthorizedRecord($record);
        if (!isset($record['client_id']) || !is_string($record['client_id'])
            || !preg_match('/^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/D', $record['client_id'])) {
            return [
                'state' => 'reauthorization_required',
                'reason' => 'client_id_unknown',
                'refresh_token_available' => $this->validTokenValue($record['refresh_token'] ?? null),
                'updated_at' => (int)($record['updated_at'] ?? 0),
            ];
        }
        if ($clientId === null) {
            return [
                'state' => 'reauthorization_required',
                'reason' => 'client_id_unconfigured',
                'refresh_token_available' => $this->validTokenValue($record['refresh_token'] ?? null),
                'updated_at' => (int)($record['updated_at'] ?? 0),
            ];
        }
        if (!hash_equals((string)$record['client_id'], $clientId)) {
            return [
                'state' => 'reauthorization_required',
                'reason' => 'client_id_mismatch',
                'refresh_token_available' => $this->validTokenValue($record['refresh_token'] ?? null),
                'updated_at' => (int)($record['updated_at'] ?? 0),
            ];
        }

        $expiresAt = (int)($record['expires_at'] ?? 0);
        $now = call_user_func($this->now);
        $expiryState = $expiresAt <= $now
            ? 'expired'
            : ($expiresAt <= $now + self::REFRESH_EARLY_SECONDS ? 'expires_soon' : 'valid');

        return [
            'state' => 'authorized_locally',
            'expiry_state' => $expiryState,
            'expires_at' => $expiresAt,
            'refresh_token_available' => true,
            'granted_scopes' => array_values($record['granted_scopes'] ?? []),
            'scope_confirmed' => (bool)($record['scope_confirmed'] ?? false),
            'updated_at' => (int)($record['updated_at'] ?? 0),
        ];
    }

    /** Return a usable token for internal callers, refreshing within one minute of expiry. */
    public function getValidAccessToken(string $clientId, string $clientSecret): array
    {
        return $this->withLock(function () use ($clientId, $clientSecret): array {
            $record = $this->requireAuthorizedRecord();
            $this->assertClientAssociation($record, $clientId);
            if ((int)$record['expires_at'] > call_user_func($this->now) + self::REFRESH_EARLY_SECONDS) {
                return [
                    'access_token' => $record['access_token'],
                    'expires_at' => (int)$record['expires_at'],
                    'refreshed' => false,
                ];
            }
            $record = $this->refreshLocked($record, $clientId, $clientSecret);
            return [
                'access_token' => $record['access_token'],
                'expires_at' => (int)$record['expires_at'],
                'refreshed' => true,
            ];
        });
    }

    /** Force a refresh even when the stored access token has not expired. */
    public function refreshAccessToken(string $clientId, string $clientSecret): array
    {
        return $this->withLock(function () use ($clientId, $clientSecret): array {
            $record = $this->requireAuthorizedRecord();
            $this->assertClientAssociation($record, $clientId);
            $record = $this->refreshLocked($record, $clientId, $clientSecret);
            return [
                'expires_at' => (int)$record['expires_at'],
                'refresh_token_rotated' => $record['_refresh_token_rotated'],
            ];
        });
    }

    /**
     * Attempt remote revocation and always remove local token material after the attempt.
     * A false remote_revoked result is intentionally visible to the CLI.
     */
    public function revoke(): array
    {
        return $this->withLock(function (): array {
            clearstatcache(true, $this->tokenFile);
            $record = $this->readRecord();
            if (is_array($record) && ($record['state'] ?? '') === 'authorized') {
                $record = $this->validateAuthorizedRecord($record);
            }
            $hadLocalTokens = is_array($record) && $this->validTokenValue($record['refresh_token'] ?? null);
            $remoteRevoked = null;
            $remoteStatus = null;

            if ($hadLocalTokens) {
                try {
                    $response = $this->http->postForm(self::REVOKE_ENDPOINT, ['token' => $record['refresh_token']]);
                    $remoteStatus = $response->status;
                    $remoteRevoked = $response->status === 200;
                } catch (OAuthException $error) {
                    $remoteRevoked = false;
                }
            }

            $this->validateStoragePath();
            if (is_file($this->tokenFile) && !@unlink($this->tokenFile)) {
                $remoteMessage = $remoteRevoked === true
                    ? 'Google accepted remote revocation, but the local token file could not be removed.'
                    : 'The remote revocation result is uncertain and the local token file could not be removed.';
                throw new OAuthException($remoteMessage . ' Check file ownership and remove the token file securely.', 'local_delete_failed');
            }
            clearstatcache(true, $this->tokenFile);

            return [
                'had_local_tokens' => $hadLocalTokens,
                'remote_revoked' => $remoteRevoked,
                'remote_http_status' => $remoteStatus,
                'local_deleted' => true,
            ];
        });
    }

    private function refreshLocked(array $record, string $clientId, string $clientSecret): array
    {
        $attempt = 0;
        while (true) {
            try {
                $response = $this->http->postForm(self::TOKEN_ENDPOINT, [
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $record['refresh_token'],
                ]);
            } catch (OAuthException $error) {
                if (in_array($error->oauthError(), ['network_error', 'network_timeout'], true) && $attempt < 2) {
                    $attempt++;
                    call_user_func($this->sleep, 2 ** $attempt);
                    continue;
                }
                throw new OAuthException('Google token refresh failed. Check network access and try again.', $error->oauthError());
            }

            if (($response->status === 429 || $response->status >= 500) && $attempt < 2) {
                $attempt++;
                call_user_func($this->sleep, 2 ** $attempt);
                continue;
            }

            $data = $this->decodeObject($response->body);
            $errorCode = $this->responseErrorCode($data);
            if ($response->status !== 200 || $errorCode !== '') {
                if ($errorCode === 'invalid_grant') {
                    $this->writeRecord([
                        'state' => 'reauthorization_required',
                        'reason' => 'refresh_token_invalid',
                        'updated_at' => call_user_func($this->now),
                    ]);
                    throw new OAuthException('Google rejected the refresh token. Reauthorize with php bin/authorize.php.', 'invalid_grant', $response->status);
                }
                if ($errorCode === 'admin_policy_enforced') {
                    throw new OAuthException('The Google Workspace administrator blocked token refresh. Ask the administrator to allow the OAuth client.', $errorCode, $response->status);
                }
                if ($errorCode === 'invalid_client') {
                    throw new OAuthException('Google rejected the OAuth client during refresh. Check the local client ID and secret.', $errorCode, $response->status);
                }
                throw new OAuthException('Google token refresh failed with HTTP ' . $response->status . '. Check the OAuth client and try again.', $errorCode, $response->status);
            }

            $accessToken = $data['access_token'] ?? null;
            $expiresIn = $this->positiveInteger($data['expires_in'] ?? null);
            $tokenType = $data['token_type'] ?? null;
            if (!is_string($accessToken) || $accessToken === '' || strlen($accessToken) > 16384
                || $expiresIn === null || !is_string($tokenType) || strtolower($tokenType) !== 'bearer') {
                throw new OAuthException('Google returned malformed refresh data. Existing local tokens were retained.', 'malformed_response');
            }

            $scopes = $record['granted_scopes'] ?? [Config::DRIVE_SCOPE];
            $scopeConfirmed = (bool)($record['scope_confirmed'] ?? false);
            if (isset($data['scope'])) {
                $scope = $this->validateScopeResponse($data['scope']);
                $scopes = $scope['scopes'];
                $scopeConfirmed = true;
            }

            $replacementRefresh = $data['refresh_token'] ?? null;
            if ($replacementRefresh !== null && (!is_string($replacementRefresh) || $replacementRefresh === '' || strlen($replacementRefresh) > 16384)) {
                throw new OAuthException('Google returned malformed refresh-token data. Existing local tokens were retained.', 'malformed_response');
            }
            $rotated = is_string($replacementRefresh) && $replacementRefresh !== '';

            $updated = [
                'state' => 'authorized',
                'client_id' => $record['client_id'],
                'access_token' => $accessToken,
                'refresh_token' => $rotated ? $replacementRefresh : $record['refresh_token'],
                'token_type' => 'Bearer',
                'expires_at' => call_user_func($this->now) + $expiresIn,
                'granted_scopes' => array_values($scopes),
                'scope_confirmed' => $scopeConfirmed,
                'updated_at' => call_user_func($this->now),
            ];
            $this->writeRecord($updated);
            $updated['_refresh_token_rotated'] = $rotated;
            return $updated;
        }
    }

    private function requireAuthorizedRecord(): array
    {
        $record = $this->readRecord();
        if ($record === null) {
            throw new OAuthException('No local authorization is stored. Run php bin/authorize.php first.', 'not_authorized');
        }
        if (($record['state'] ?? '') === 'reauthorization_required') {
            throw new OAuthException('Reauthorization is required. Run php bin/authorize.php to connect again.', 'reauthorization_required');
        }
        return $this->validateAuthorizedRecord($record);
    }

    private function assertClientAssociation(array $record, string $clientId): void
    {
        Config::validateClientId($clientId);
        if (!isset($record['client_id']) || !is_string($record['client_id']) || $record['client_id'] === '') {
            throw new OAuthException('Stored tokens have no OAuth Client ID association. Reauthorize with php bin/authorize.php before using or refreshing them.', 'client_id_unknown');
        }
        if (!hash_equals($record['client_id'], $clientId)) {
            throw new OAuthException('The configured OAuth Client ID differs from the one that authorized these tokens. Reauthorize with php bin/authorize.php.', 'client_id_mismatch');
        }
    }

    private function validateAuthorizedRecord(array $record): array
    {
        if (($record['state'] ?? '') !== 'authorized'
            || !$this->validTokenValue($record['access_token'] ?? null)
            || !$this->validTokenValue($record['refresh_token'] ?? null)
            || !isset($record['expires_at'])
            || (!is_int($record['expires_at']) && !(is_string($record['expires_at']) && ctype_digit($record['expires_at'])))) {
            throw new OAuthException('The local token file is incomplete or unrecognized. Run authorize.php again.', 'invalid_token_file');
        }
        $scopes = $record['granted_scopes'] ?? null;
        if (!is_array($scopes) || count($scopes) !== 1 || !is_string(reset($scopes)) || reset($scopes) !== Config::DRIVE_SCOPE) {
            throw new OAuthException('The local token file contains an unsupported scope. Run authorize.php again.', 'invalid_token_file');
        }
        $record['expires_at'] = (int)$record['expires_at'];
        return $record;
    }

    private function validTokenValue($value): bool
    {
        return is_string($value) && $value !== '' && strlen($value) <= 16384 && !preg_match('/[\r\n\x00]/', $value);
    }

    private function readRecord(): ?array
    {
        $this->validateStoragePath();
        clearstatcache(true, $this->tokenFile);
        if (!is_file($this->tokenFile)) {
            return null;
        }
        TokenStoragePath::validatePrivateFile($this->tokenFile, 'token file', $this->projectRoot);
        $contents = file_get_contents($this->tokenFile);
        if ($contents === false) {
            throw new OAuthException('Cannot read the local token file. Check its owner and permissions.', 'token_read_failed');
        }
        try {
            $data = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            throw new OAuthException('The local token file is malformed. Remove it and run authorize.php again.', 'invalid_token_file');
        }
        if (!is_array($data)) {
            throw new OAuthException('The local token file is malformed. Remove it and run authorize.php again.', 'invalid_token_file');
        }
        return $data;
    }

    private function writeRecord(array $record): void
    {
        $this->validateStoragePath();
        $directory = dirname($this->tokenFile);
        if (file_exists($this->tokenFile)) {
            $existing = $this->readRecord();
            $existingState = is_array($existing) ? ($existing['state'] ?? '') : '';
            if ($existingState === 'authorized') {
                $this->validateAuthorizedRecord($existing);
            } elseif ($existingState === 'reauthorization_required') {
                if (($existing['reason'] ?? '') !== 'refresh_token_invalid'
                    || isset($existing['access_token']) || isset($existing['refresh_token'])) {
                    throw new OAuthException('Refusing to overwrite an unrecognized file at the token path. Move it and retry.', 'invalid_token_file');
                }
            } else {
                throw new OAuthException('Refusing to overwrite an unrecognized file at the token path. Move it and retry.', 'invalid_token_file');
            }
        }

        try {
            $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        } catch (\Throwable $error) {
            throw new OAuthException('Could not encode local token data.', 'token_write_failed');
        }

        $temporary = $directory . DIRECTORY_SEPARATOR . '.' . basename($this->tokenFile) . '.tmp.' . bin2hex(random_bytes(8));
        $handle = @fopen($temporary, 'x');
        if ($handle === false) {
            throw new OAuthException('Cannot create a temporary token file. Check directory permissions.', 'token_write_failed');
        }
        $writeFailed = false;
        try {
            if (!@chmod($temporary, 0600)) {
                $writeFailed = true;
            }
            $length = strlen($json);
            $written = 0;
            while (!$writeFailed && $written < $length) {
                $count = fwrite($handle, substr($json, $written));
                if ($count === false || $count === 0) {
                    $writeFailed = true;
                    break;
                }
                $written += $count;
            }
            if (!$writeFailed && !fflush($handle)) {
                $writeFailed = true;
            }
        } finally {
            fclose($handle);
        }

        if ($writeFailed || !@rename($temporary, $this->tokenFile)) {
            @unlink($temporary);
            throw new OAuthException('Could not atomically store local token data. Check filesystem space and permissions.', 'token_write_failed');
        }
        clearstatcache(true, $temporary);
        clearstatcache(true, $this->tokenFile);
        TokenStoragePath::validatePrivateFile($this->tokenFile, 'token file', $this->projectRoot);
    }

    private function withLock(callable $callback)
    {
        $this->validateStoragePath();
        $directory = dirname($this->tokenFile);
        $lockPath = $this->tokenFile . '.lock';
        if (is_link($lockPath)) {
            throw new OAuthException('The token lock path is a symbolic link. Remove it and try again.', 'unsafe_token_path');
        }
        if (file_exists($lockPath)) {
            TokenStoragePath::validatePrivateFile($lockPath, 'token lock file', $this->projectRoot);
        }
        $createdLock = false;
        if (!file_exists($lockPath)) {
            $previousUmask = umask(0077);
            try {
                $lock = @fopen($lockPath, 'x');
                $createdLock = $lock !== false;
            } finally {
                umask($previousUmask);
            }
            if ($lock === false && file_exists($lockPath)) {
                TokenStoragePath::validatePrivateFile($lockPath, 'token lock file', $this->projectRoot);
                $lock = @fopen($lockPath, 'c');
            }
        } else {
            $lock = @fopen($lockPath, 'c');
        }
        if ($lock === false) {
            throw new OAuthException('Cannot open the local token lock. Check directory permissions.', 'token_lock_failed');
        }
        if ($createdLock && !@chmod($lockPath, 0600)) {
            fclose($lock);
            throw new OAuthException('Cannot restrict the new token lock file to owner-only permissions.', 'token_lock_failed');
        }
        clearstatcache(true, $lockPath);
        $lockPermissions = fileperms($lockPath);
        if ($lockPermissions === false || ($lockPermissions & 0077) !== 0) {
            fclose($lock);
            throw new OAuthException('The token lock file must be accessible only by the PHP user. Remove it and retry.', 'unsafe_token_permissions');
        }
        TokenStoragePath::validatePrivateFile($lockPath, 'token lock file', $this->projectRoot);
        if (!flock($lock, LOCK_EX)) {
            fclose($lock);
            throw new OAuthException('Cannot lock the local token file. Try again.', 'token_lock_failed');
        }
        try {
            return call_user_func($callback);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function validateStoragePath(): void
    {
        $validated = TokenStoragePath::prepare($this->tokenFile, $this->projectRoot);
        if ($validated !== $this->tokenFile) {
            throw new OAuthException('The configured token path changed after initialization. Re-run the command with a stable OAUTH_TOKEN_FILE.', 'unsafe_token_path');
        }
    }

    private function decodeObject(string $body): array
    {
        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            throw new OAuthException('Google returned malformed refresh JSON. No response content was printed.', 'malformed_response');
        }
        if (!is_array($data)) {
            throw new OAuthException('Google returned a malformed refresh response. No response content was printed.', 'malformed_response');
        }
        return $data;
    }

    private function responseErrorCode(array $data): string
    {
        $code = $data['error'] ?? ($data['error_code'] ?? '');
        return is_string($code) && preg_match('/^[A-Za-z0-9_.-]{1,80}$/D', $code) ? $code : '';
    }

    private function positiveInteger($value): ?int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            return null;
        }
        $integer = (int)$value;
        return ($integer >= 1 && $integer <= 31536000) ? $integer : null;
    }

    private function validateScopeResponse($scope): array
    {
        if (!is_string($scope)) {
            throw new OAuthException('Google returned an invalid refresh scope. Existing local tokens were retained.', 'scope_mismatch');
        }
        $scopes = preg_split('/\s+/', trim($scope), -1, PREG_SPLIT_NO_EMPTY);
        $expected = [Config::DRIVE_SCOPE];
        sort($scopes);
        sort($expected);
        if ($scopes !== $expected) {
            throw new OAuthException('Google returned scopes different from drive.file. Existing local tokens were retained.', 'scope_mismatch');
        }
        return ['scopes' => $scopes];
    }
}
