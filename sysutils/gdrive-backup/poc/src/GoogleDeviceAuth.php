<?php

namespace GDriveBackup\OAuth;

final class GoogleDeviceAuth
{
    private const DEVICE_CODE_ENDPOINT = 'https://oauth2.googleapis.com/device/code';
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const DEVICE_GRANT = 'urn:ietf:params:oauth:grant-type:device_code';
    private const MAX_DEVICE_LIFETIME = 86400;
    private const MAX_POLL_INTERVAL = 3600;
    private const MAX_POLL_REQUESTS = 2000;

    /** @var HttpClient */
    private $http;

    /** @var callable */
    private $now;

    /** @var callable */
    private $sleep;

    /** @var string|null Kept in memory only and never returned to the CLI. */
    private $deviceCode;

    /** @var int */
    private $deviceExpiresAt = 0;

    /** @var int */
    private $deviceInterval = 0;

    public function __construct(HttpClient $http, ?callable $now = null, ?callable $sleep = null)
    {
        $this->http = $http;
        $this->now = $now ?? static function (): int { return time(); };
        $this->sleep = $sleep ?? static function (int $seconds): void { sleep($seconds); };
    }

    /** Keep the device code private and return only the fields the user needs. */
    public function requestDeviceAuthorization(Config $config): array
    {
        $attempt = 0;
        while (true) {
            try {
                $response = $this->http->postForm(self::DEVICE_CODE_ENDPOINT, [
                    'client_id' => $config->clientId,
                    'scope' => Config::DRIVE_SCOPE,
                ]);
            } catch (OAuthException $error) {
                if (in_array($error->oauthError(), ['network_error', 'network_timeout'], true) && $attempt < 2) {
                    $attempt++;
                    call_user_func($this->sleep, 2 ** $attempt);
                    continue;
                }
                throw $error;
            }

            $data = $this->decodeObject($response->body, 'device authorization');
            if ($response->status !== 200) {
                $code = $this->responseErrorCode($data);
                if ($code === 'rate_limit_exceeded' && $attempt < 2) {
                    $attempt++;
                    call_user_func($this->sleep, 5 * $attempt);
                    continue;
                }
                throw $this->mapError($code, $response->status, false);
            }

            $device = $this->validateDeviceResponse($data);
            $this->deviceCode = $device['device_code'];
            $this->deviceExpiresAt = $device['expires_at'];
            $this->deviceInterval = $device['interval'];
            unset($device['device_code']);
            return $device;
        }
    }

    /** Poll until authorization succeeds, is denied, expires, or fails safely. */
    public function waitForAuthorization(
        Config $config,
        ?callable $onPending = null,
        ?callable $isCancelled = null
    ): array {
        if ($this->deviceCode === null) {
            throw new OAuthException('No active device authorization exists. Run authorize.php to request a new code.', 'no_active_device_code');
        }
        try {
            return $this->pollForAuthorization($config, $onPending, $isCancelled);
        } finally {
            $this->deviceCode = null;
            $this->deviceExpiresAt = 0;
            $this->deviceInterval = 0;
        }
    }

    private function pollForAuthorization(Config $config, ?callable $onPending, ?callable $isCancelled): array
    {
        $interval = $this->deviceInterval;
        $timeoutBackoff = $interval;
        $expiresAt = $this->deviceExpiresAt;
        $nextPollAt = call_user_func($this->now) + $interval;
        $requests = 0;

        while (true) {
            $this->waitUntil($nextPollAt, $expiresAt, $isCancelled);

            $response = null;
            $retries = 0;
            while ($response === null) {
                $this->assertPollAllowed($expiresAt, $isCancelled);
                if ($requests >= self::MAX_POLL_REQUESTS) {
                    throw new OAuthException('The safe total polling request limit was reached. Run authorize.php to start a new authorization.', 'poll_limit');
                }
                $requests++;
                try {
                    $response = $this->http->postForm(self::TOKEN_ENDPOINT, [
                        'client_id' => $config->clientId,
                        'client_secret' => $config->clientSecret,
                        'device_code' => $this->deviceCode,
                        'grant_type' => self::DEVICE_GRANT,
                    ]);
                } catch (OAuthException $error) {
                    if (!in_array($error->oauthError(), ['network_error', 'network_timeout'], true) || $retries >= 2) {
                        throw new OAuthException(
                            'Google token polling failed after bounded retries. Check network access and run authorize.php again if needed.',
                            $error->oauthError()
                        );
                    }
                    $retries++;
                    if ($error->oauthError() === 'network_timeout') {
                        $timeoutBackoff = min(self::MAX_POLL_INTERVAL, max($interval, $timeoutBackoff * 2));
                        $interval = max($interval, $timeoutBackoff);
                    }
                    $this->waitUntil(call_user_func($this->now) + $interval, $expiresAt, $isCancelled);
                }

                if ($response !== null && ($response->status === 429 || $response->status >= 500)) {
                    if ($retries >= 2) {
                        throw new OAuthException('Google token polling returned a transient HTTP error after bounded retries.', 'transient_http_error', $response->status);
                    }
                    $retries++;
                    if ($response->status === 429) {
                        $interval = min(self::MAX_POLL_INTERVAL, $interval + 5);
                        $timeoutBackoff = max($timeoutBackoff, $interval);
                    }
                    $delay = max($interval, $this->retryAfterSeconds($response));
                    $response = null;
                    $this->waitUntil(call_user_func($this->now) + $delay, $expiresAt, $isCancelled);
                }
            }

            $this->assertPollAllowed($expiresAt, $isCancelled);
            $data = $this->decodeObject($response->body, 'token polling');
            $errorCode = $this->responseErrorCode($data);
            if ($response->status === 200 && $errorCode === '') {
                return $this->validateInitialTokenResponse($data);
            }
            if ($errorCode === 'authorization_pending') {
                if ($onPending !== null) {
                    call_user_func($onPending);
                }
                $nextPollAt = call_user_func($this->now) + $interval;
                continue;
            }
            if ($errorCode === 'slow_down') {
                // RFC 8628 §3.5 requires adding at least five seconds for all later polls.
                $interval = min(self::MAX_POLL_INTERVAL, $interval + 5);
                $timeoutBackoff = max($timeoutBackoff, $interval);
                $nextPollAt = call_user_func($this->now) + $interval;
                continue;
            }
            if ($errorCode === 'rate_limit_exceeded') {
                $interval = min(self::MAX_POLL_INTERVAL, $interval + 5);
                $timeoutBackoff = max($timeoutBackoff, $interval);
                $nextPollAt = call_user_func($this->now) + $interval;
                continue;
            }

            throw $this->mapError($errorCode, $response->status, true);
        }
    }

    private function validateDeviceResponse(array $data): array
    {
        $deviceCode = $data['device_code'] ?? null;
        $userCode = $data['user_code'] ?? null;
        $url = $data['verification_url'] ?? ($data['verification_uri'] ?? null);
        $expiresIn = $this->positiveInteger($data['expires_in'] ?? null, self::MAX_DEVICE_LIFETIME);
        $interval = $this->positiveInteger($data['interval'] ?? null, self::MAX_POLL_INTERVAL);

        if (!is_string($deviceCode) || $deviceCode === '' || strlen($deviceCode) > 4096) {
            throw new OAuthException('Google returned a malformed device code response. Check the client and try again.', 'malformed_response');
        }
        if (!is_string($userCode) || !preg_match('/^[\x20-\x7E]{1,64}$/D', $userCode)) {
            throw new OAuthException('Google returned a malformed user code. No code was displayed or stored.', 'malformed_response');
        }
        if (!$this->validVerificationUrl($url)) {
            throw new OAuthException('Google returned an untrusted verification URL. No authorization was started.', 'malformed_response');
        }
        if ($expiresIn === null || $interval === null) {
            throw new OAuthException('Google returned an invalid expiration or polling interval.', 'malformed_response');
        }

        return [
            'device_code' => $deviceCode,
            'user_code' => $userCode,
            'verification_url' => $url,
            'expires_in' => $expiresIn,
            'expires_at' => call_user_func($this->now) + $expiresIn,
            'interval' => $interval,
        ];
    }

    private function validateInitialTokenResponse(array $data): array
    {
        $accessToken = $data['access_token'] ?? null;
        $refreshToken = $data['refresh_token'] ?? null;
        $tokenType = $data['token_type'] ?? null;
        $expiresIn = $this->positiveInteger($data['expires_in'] ?? null, 31536000);

        if (!is_string($accessToken) || $accessToken === '' || strlen($accessToken) > 16384) {
            throw new OAuthException('Google returned an invalid access token. No credentials were stored.', 'malformed_response');
        }
        if (!is_string($refreshToken) || $refreshToken === '' || strlen($refreshToken) > 16384) {
            throw new OAuthException('Google did not return a refresh token. The token lifecycle is incomplete; check consent settings and authorize again.', 'missing_refresh_token');
        }
        if (!is_string($tokenType) || strtolower($tokenType) !== 'bearer' || $expiresIn === null) {
            throw new OAuthException('Google returned invalid token type or expiration data. No credentials were stored.', 'malformed_response');
        }

        $scope = $this->validateScopeResponse($data['scope'] ?? null);
        return [
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'token_type' => 'Bearer',
            'expires_at' => call_user_func($this->now) + $expiresIn,
            'granted_scopes' => $scope['scopes'],
            'scope_confirmed' => $scope['confirmed'],
        ];
    }

    private function validateScopeResponse($scope): array
    {
        if ($scope === null || $scope === '') {
            return ['scopes' => [Config::DRIVE_SCOPE], 'confirmed' => false];
        }
        if (!is_string($scope)) {
            throw new OAuthException('Google returned an invalid scope response. No credentials were stored.', 'malformed_response');
        }
        $scopes = preg_split('/\s+/', trim($scope), -1, PREG_SPLIT_NO_EMPTY);
        $expected = [Config::DRIVE_SCOPE];
        sort($scopes);
        sort($expected);
        if ($scopes !== $expected) {
            throw new OAuthException('Google returned scopes different from the requested drive.file scope. No credentials were stored.', 'scope_mismatch');
        }
        return ['scopes' => $scopes, 'confirmed' => true];
    }

    private function decodeObject(string $body, string $stage): array
    {
        try {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable $error) {
            throw new OAuthException('Google returned malformed JSON during ' . $stage . '. No response content was printed.', 'malformed_response');
        }
        if (!is_array($data)) {
            throw new OAuthException('Google returned a malformed response during ' . $stage . '. No response content was printed.', 'malformed_response');
        }
        return $data;
    }

    private function responseErrorCode(array $data): string
    {
        $code = $data['error'] ?? ($data['error_code'] ?? '');
        if (!is_string($code) || !preg_match('/^[A-Za-z0-9_.-]{1,80}$/D', $code)) {
            return '';
        }
        return $code;
    }

    private function mapError(string $code, int $status, bool $polling): OAuthException
    {
        switch ($code) {
            case 'authorization_pending':
                return new OAuthException('Authorization is still pending.', $code, $status);
            case 'slow_down':
                return new OAuthException('Google asked the client to poll more slowly.', $code, $status);
            case 'access_denied':
                return new OAuthException('Google account access was denied. Run authorize.php when you are ready to try again.', $code, $status);
            case 'expired_token':
            case 'invalid_grant':
                return new OAuthException('The device code expired or is no longer valid. Run authorize.php to start again.', 'expired_token', $status);
            case 'invalid_client':
                return new OAuthException('Google rejected the OAuth client. Verify the client ID, client secret and “TVs and Limited Input devices” client type.', $code, $status);
            case 'invalid_scope':
                return new OAuthException('Google rejected the requested scope. This PoC requests only drive.file; check the client type and enabled Google Drive API.', $code, $status);
            case 'unsupported_grant_type':
                return new OAuthException('Google rejected the device grant type. Confirm the OAuth client is “TVs and Limited Input devices”.', $code, $status);
            case 'admin_policy_enforced':
                return new OAuthException('The Google Workspace administrator blocked this app or scope. Ask the administrator to allow the OAuth client.', $code, $status);
            case 'org_internal':
                return new OAuthException('This OAuth client is restricted to its Google Cloud organization. Use an account allowed by that project audience.', $code, $status);
            case 'rate_limit_exceeded':
                return new OAuthException('Google rate-limited device authorization. Wait before starting a new authorization.', $code, $status);
            default:
                $stage = $polling ? 'token polling' : 'device authorization';
                return new OAuthException('Google ' . $stage . ' failed with HTTP ' . $status . '. Check the OAuth client and try again.', $code, $status);
        }
    }

    private function positiveInteger($value, int $maximum): ?int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            return null;
        }
        $integer = (int)$value;
        if ($integer < 1 || $integer > $maximum) {
            return null;
        }
        return $integer;
    }

    private function validVerificationUrl($url): bool
    {
        if (!is_string($url) || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F]/', $url)) {
            return false;
        }
        $parsed = parse_url($url);
        if (!is_array($parsed) || strtolower($parsed['scheme'] ?? '') !== 'https') {
            return false;
        }
        $host = strtolower($parsed['host'] ?? '');
        if ($host !== 'google.com' && substr($host, -11) !== '.google.com') {
            return false;
        }
        if (isset($parsed['user']) || isset($parsed['pass']) || (isset($parsed['port']) && $parsed['port'] !== 443)) {
            return false;
        }
        return true;
    }

    private function waitUntil(int $target, int $expiresAt, ?callable $isCancelled): void
    {
        while (call_user_func($this->now) < $target) {
            if ($isCancelled !== null && call_user_func($isCancelled)) {
                throw new OAuthException('Authorization cancelled. No tokens were stored.', 'cancelled');
            }
            $now = call_user_func($this->now);
            if ($now >= $expiresAt) {
                throw new OAuthException('The device code expired before authorization completed. Run authorize.php to start again.', 'expired_token');
            }
            call_user_func($this->sleep, 1);
        }
    }

    private function assertPollAllowed(int $expiresAt, ?callable $isCancelled): void
    {
        if ($isCancelled !== null && call_user_func($isCancelled)) {
            throw new OAuthException('Authorization cancelled. No tokens were stored.', 'cancelled');
        }
        if (call_user_func($this->now) >= $expiresAt) {
            throw new OAuthException('The device code expired before authorization completed. Run authorize.php to start again.', 'expired_token');
        }
    }

    private function retryAfterSeconds(HttpResponse $response): int
    {
        $value = $response->headers['retry-after'] ?? ($response->headers['Retry-After'] ?? null);
        if (!is_string($value) || $value === '') {
            return 0;
        }
        if (ctype_digit($value)) {
            return min(self::MAX_POLL_INTERVAL, max(0, (int)$value));
        }
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return 0;
        }
        return min(self::MAX_POLL_INTERVAL, max(0, $timestamp - call_user_func($this->now)));
    }
}
