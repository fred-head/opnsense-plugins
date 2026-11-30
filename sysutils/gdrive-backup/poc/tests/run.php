<?php

use GDriveBackup\OAuth\Config;
use GDriveBackup\OAuth\GoogleDeviceAuth;
use GDriveBackup\OAuth\HttpClient;
use GDriveBackup\OAuth\HttpResponse;
use GDriveBackup\OAuth\OAuthException;
use GDriveBackup\OAuth\TokenManager;

require_once __DIR__ . '/../src/OAuthException.php';
require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/HttpClient.php';
require_once __DIR__ . '/../src/GoogleDeviceAuth.php';
require_once __DIR__ . '/../src/TokenManager.php';

// Make the fixture suite independent of a developer's real OAuth environment.
putenv('GOOGLE_OAUTH_CLIENT_ID');
putenv('GOOGLE_OAUTH_CLIENT_SECRET');
putenv('OAUTH_TOKEN_FILE');

$passed = 0;
$failed = 0;
$temporaryRoots = [];

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message);
    }
}

function expectOAuth(callable $callback, ?string $expectedCode = null): OAuthException
{
    try {
        $callback();
    } catch (OAuthException $error) {
        if ($expectedCode !== null) {
            assertSameValue($expectedCode, $error->oauthError(), 'Unexpected safe error category');
        }
        return $error;
    }
    throw new RuntimeException('Expected an OAuthException.');
}

function test(string $name, callable $callback): void
{
    global $passed, $failed;
    try {
        $callback();
        $passed++;
        fwrite(STDOUT, "[PASS] " . $name . "\n");
    } catch (Throwable $error) {
        $failed++;
        fwrite(STDERR, "[FAIL] " . $name . ': ' . $error->getMessage() . "\n");
    }
}

function temporaryRoot(): string
{
    global $temporaryRoots;
    $path = sys_get_temp_dir() . '/gdrive-device-poc-' . bin2hex(random_bytes(6));
    mkdir($path, 0700, true);
    $temporaryRoots[] = $path;
    return $path;
}

function cleanTemporaryRoots(): void
{
    global $temporaryRoots;
    foreach ($temporaryRoots as $root) {
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($root);
    }
}

function fakeHttp(array $responses, ?callable $onRequest = null): HttpClient
{
    $queue = $responses;
    return new HttpClient(static function (string $url, array $fields) use (&$queue, $onRequest) {
        if ($onRequest !== null) {
            call_user_func($onRequest, $url, $fields);
        }
        if ($queue === []) {
            throw new RuntimeException('No HTTP fixture response remains.');
        }
        $next = array_shift($queue);
        if ($next instanceof Throwable) {
            throw $next;
        }
        return $next;
    });
}

function response(int $status, array $body): HttpResponse
{
    return new HttpResponse($status, json_encode($body, JSON_UNESCAPED_SLASHES));
}

function deviceResponse(int $expires = 60, int $interval = 2): HttpResponse
{
    return response(200, [
        'device_code' => 'synthetic-device-code-never-print',
        'user_code' => 'ABCD-EFGH',
        'verification_url' => 'https://www.google.com/device',
        'expires_in' => $expires,
        'interval' => $interval,
    ]);
}

function tokenResponse(array $overrides = []): HttpResponse
{
    return response(200, array_merge([
        'access_token' => 'synthetic-access-token',
        'refresh_token' => 'synthetic-refresh-token',
        'expires_in' => 3600,
        'token_type' => 'Bearer',
        'scope' => Config::DRIVE_SCOPE,
    ], $overrides));
}

function validConfig(string $root): Config
{
    $envPath = $root . '/.env';
    file_put_contents($envPath, "GOOGLE_OAUTH_CLIENT_ID='123456-example.apps.googleusercontent.com'\nGOOGLE_OAUTH_CLIENT_SECRET='synthetic-client-secret'\nOAUTH_TOKEN_FILE='data/tokens.json'\n");
    chmod($envPath, 0600);
    return Config::fromEnvironment($root);
}

function fakeClock(int &$now, array &$sleeps): array
{
    $read = static function () use (&$now): int { return $now; };
    $sleep = static function (int $seconds) use (&$now, &$sleeps): void {
        $sleeps[] = $seconds;
        $now += $seconds;
    };
    return [$read, $sleep];
}

function tokenManager(string $path, HttpClient $http, int &$now, array &$sleeps): TokenManager
{
    [$read, $sleep] = fakeClock($now, $sleeps);
    return new TokenManager($path, $http, $read, $sleep);
}

test('configuration rejects missing credentials before any network request', static function (): void {
    $root = temporaryRoot();
    putenv('GOOGLE_OAUTH_CLIENT_ID');
    putenv('GOOGLE_OAUTH_CLIENT_SECRET');
    $error = expectOAuth(static function () use ($root): void { Config::fromEnvironment($root); });
    assertTrue(strpos($error->getMessage(), 'GOOGLE_OAUTH_CLIENT_ID') !== false, 'Missing client ID message should be actionable.');
});

test('configuration validates OAuth client ID and secret', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    assertSameValue('123456-example.apps.googleusercontent.com', $config->clientId, 'Client ID was not loaded.');
    assertSameValue('synthetic-client-secret', $config->clientSecret, 'Client secret was not loaded.');
    assertSameValue('https://www.googleapis.com/auth/drive.file', Config::DRIVE_SCOPE, 'The only supported scope must be drive.file.');

    file_put_contents($root . '/.env', "GOOGLE_OAUTH_CLIENT_ID='not-a-google-client'\nGOOGLE_OAUTH_CLIENT_SECRET='synthetic'\n");
    chmod($root . '/.env', 0600);
    expectOAuth(static function () use ($root): void { Config::fromEnvironment($root); });

    file_put_contents($root . '/.env', "GOOGLE_OAUTH_CLIENT_ID='123456-example.apps.googleusercontent.com'\nGOOGLE_OAUTH_CLIENT_SECRET=''\n");
    chmod($root . '/.env', 0600);
    $error = expectOAuth(static function () use ($root): void { Config::fromEnvironment($root); });
    assertTrue(strpos($error->getMessage(), 'GOOGLE_OAUTH_CLIENT_SECRET') !== false, 'Missing client secret message should be actionable.');
});

test('configuration rejects a broadly readable .env file', static function (): void {
    $root = temporaryRoot();
    file_put_contents($root . '/.env', "GOOGLE_OAUTH_CLIENT_ID='123456-example.apps.googleusercontent.com'\n");
    chmod($root . '/.env', 0644);
    $error = expectOAuth(static function () use ($root): void { Config::fromEnvironment($root); }, '');
    assertTrue(strpos($error->getMessage(), 'chmod 600') !== false, 'Permission guidance is missing.');
});

test('configuration rejects a token path that is a directory before network requests', static function (): void {
    $root = temporaryRoot();
    mkdir($root . '/tokens', 0700);
    file_put_contents($root . '/.env', "GOOGLE_OAUTH_CLIENT_ID='123456-example.apps.googleusercontent.com'\nGOOGLE_OAUTH_CLIENT_SECRET='synthetic-client-secret'\nOAUTH_TOKEN_FILE='tokens'\n");
    chmod($root . '/.env', 0600);
    $error = expectOAuth(static function () use ($root): void { Config::fromEnvironment($root); });
    assertTrue(strpos($error->getMessage(), 'not a regular file') !== false, 'Invalid token storage path was not detected.');
});

test('device authorization response is parsed and requests only drive.file', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 1000;
    $sleeps = [];
    $calls = [];
    $http = fakeHttp([deviceResponse()], static function (string $url, array $fields) use (&$calls): void { $calls[] = [$url, $fields]; });
    [$read, $sleep] = fakeClock($now, $sleeps);
    $device = (new GoogleDeviceAuth($http, $read, $sleep))->requestDeviceAuthorization($config);
    assertSameValue('ABCD-EFGH', $device['user_code'], 'User code mismatch.');
    assertSameValue(1060, $device['expires_at'], 'Device expiration was not calculated from expires_in.');
    assertSameValue(['client_id' => $config->clientId, 'scope' => 'https://www.googleapis.com/auth/drive.file'], $calls[0][1], 'Device request included unexpected fields or scope.');
    assertTrue(!array_key_exists('device_code', $device), 'Device code escaped the auth component.');
});

test('successful authorization waits for the returned interval and requires a refresh token', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 100;
    $sleeps = [];
    $pollTimes = [];
    $http = fakeHttp([
        deviceResponse(30, 2),
        response(428, ['error' => 'authorization_pending']),
        tokenResponse(),
    ], static function (string $url, array $fields) use (&$now, &$pollTimes, $config): void {
        if (strpos($url, '/token') !== false && ($fields['grant_type'] ?? '') === 'urn:ietf:params:oauth:grant-type:device_code') {
            $pollTimes[] = $now;
            assertSameValue($config->clientSecret, $fields['client_secret'], 'Device poll omitted client secret.');
        }
    });
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $device = $flow->requestDeviceAuthorization($config);
    $tokens = $flow->waitForAuthorization($config);
    assertSameValue([102, 104], $pollTimes, 'Polling did not honor Google interval.');
    assertSameValue(3704, $tokens['expires_at'], 'Access-token expiration calculation is wrong.');
    assertSameValue(true, $tokens['scope_confirmed'], 'Returned scope should be marked confirmed.');
    assertSameValue([Config::DRIVE_SCOPE], $tokens['granted_scopes'], 'Unexpected granted scopes.');
});

test('slow_down adds at least five seconds to subsequent polling', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 200;
    $sleeps = [];
    $pollTimes = [];
    $http = fakeHttp([
        deviceResponse(60, 1),
        response(403, ['error' => 'slow_down']),
        tokenResponse(),
    ], static function (string $url, array $fields) use (&$now, &$pollTimes): void {
        if (($fields['grant_type'] ?? '') === 'urn:ietf:params:oauth:grant-type:device_code') {
            $pollTimes[] = $now;
        }
    });
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $device = $flow->requestDeviceAuthorization($config);
    $flow->waitForAuthorization($config);
    assertSameValue([201, 207], $pollTimes, 'slow_down did not extend the next poll interval by five seconds.');
});

test('device authorization expires without a poll when interval exceeds expiry', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 300;
    $sleeps = [];
    $pollCount = 0;
    $http = fakeHttp([deviceResponse(2, 5)], static function (string $url, array $fields) use (&$pollCount): void {
        if (($fields['grant_type'] ?? '') !== '') {
            $pollCount++;
        }
    });
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $device = $flow->requestDeviceAuthorization($config);
    expectOAuth(static function () use ($flow, $config): void { $flow->waitForAuthorization($config); }, 'expired_token');
    assertSameValue(0, $pollCount, 'Expired device code was polled.');
});

test('authorization can be cancelled during polling without storing tokens', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 350;
    $sleeps = [];
    $http = fakeHttp([deviceResponse(30, 3)]);
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $device = $flow->requestDeviceAuthorization($config);
    $cancelled = false;
    $sleep = static function (int $seconds) use (&$now, &$cancelled): void { $now += $seconds; $cancelled = true; };
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $error = expectOAuth(static function () use ($flow, $config, $device, &$cancelled): void {
        $flow->waitForAuthorization($config, null, static function () use (&$cancelled): bool { return $cancelled; });
    }, 'cancelled');
    assertTrue(strpos($error->getMessage(), 'No tokens were stored') !== false, 'Cancellation result is unclear.');
    assertTrue(!file_exists($root . '/data/tokens.json'), 'Cancellation wrote a token file.');
});

test('access denial is reported without exposing response details', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 400;
    $sleeps = [];
    $http = fakeHttp([deviceResponse(), response(403, ['error' => 'access_denied', 'error_description' => 'synthetic private text'])]);
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $device = $flow->requestDeviceAuthorization($config);
    $error = expectOAuth(static function () use ($flow, $config): void { $flow->waitForAuthorization($config); }, 'access_denied');
    assertTrue(strpos($error->getMessage(), 'synthetic private text') === false, 'Response detail leaked into error message.');
});

test('missing refresh token prevents successful lifecycle completion', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 500;
    $sleeps = [];
    $http = fakeHttp([deviceResponse(), response(200, [
        'access_token' => 'synthetic-access-token', 'expires_in' => 3600, 'token_type' => 'Bearer', 'scope' => Config::DRIVE_SCOPE,
    ])]);
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $device = $flow->requestDeviceAuthorization($config);
    expectOAuth(static function () use ($flow, $config): void { $flow->waitForAuthorization($config); }, 'missing_refresh_token');
    assertTrue(!file_exists($config->tokenFile), 'An authorization without a refresh token created local token data.');
});

test('a broader granted scope is rejected before any token is saved', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 550;
    $sleeps = [];
    $http = fakeHttp([
        deviceResponse(),
        tokenResponse(['scope' => 'https://www.googleapis.com/auth/drive.file https://www.googleapis.com/auth/drive']),
    ]);
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $flow->requestDeviceAuthorization($config);
    expectOAuth(static function () use ($flow, $config): void { $flow->waitForAuthorization($config); }, 'scope_mismatch');
    assertTrue(!file_exists($config->tokenFile), 'A broader-scope token was stored.');
});

test('malformed JSON and unsupported scope responses fail safely', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $flow = new GoogleDeviceAuth(fakeHttp([new HttpResponse(200, '{bad json')]));
    expectOAuth(static function () use ($flow, $config): void { $flow->requestDeviceAuthorization($config); }, 'malformed_response');

    $flow = new GoogleDeviceAuth(fakeHttp([response(200, ['user_code' => 'ABCD', 'verification_url' => 'https://www.google.com/device', 'expires_in' => 30, 'interval' => 2])]));
    expectOAuth(static function () use ($flow, $config): void { $flow->requestDeviceAuthorization($config); }, 'malformed_response');

    $flow = new GoogleDeviceAuth(fakeHttp([response(400, ['error' => 'invalid_scope'])]));
    $error = expectOAuth(static function () use ($flow, $config): void { $flow->requestDeviceAuthorization($config); }, 'invalid_scope');
    assertTrue(strpos($error->getMessage(), Config::DRIVE_SCOPE) !== false, 'Scope rejection needs an actionable message.');

    $flow = new GoogleDeviceAuth(fakeHttp([response(200, [
        'device_code' => 'synthetic-device-code', 'user_code' => 'ABCD', 'verification_url' => 'http://attacker.example/device',
        'expires_in' => 30, 'interval' => 2,
    ])]));
    expectOAuth(static function () use ($flow, $config): void { $flow->requestDeviceAuthorization($config); }, 'malformed_response');
});

test('invalid client credentials are identified without printing response bodies', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $flow = new GoogleDeviceAuth(fakeHttp([response(401, ['error' => 'invalid_client', 'error_description' => 'synthetic client secret'])]));
    $error = expectOAuth(static function () use ($flow, $config): void { $flow->requestDeviceAuthorization($config); }, 'invalid_client');
    assertTrue(strpos($error->getMessage(), 'synthetic client secret') === false, 'Response body leaked.');
});

test('network failures use bounded retries and do not expose transport exception text', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 600;
    $sleeps = [];
    $http = new HttpClient(static function (): void { throw new RuntimeException('synthetic secret in low-level error'); });
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $error = expectOAuth(static function () use ($flow, $config): void { $flow->requestDeviceAuthorization($config); }, 'network_error');
    assertSameValue([2, 4], $sleeps, 'Device request retry count/backoff changed.');
    assertTrue(strpos($error->getMessage(), 'synthetic secret') === false, 'Transport exception leaked.');
});

test('transient token-poll HTTP failures retry a bounded number of times', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 650;
    $sleeps = [];
    $polls = 0;
    $http = fakeHttp([
        deviceResponse(60, 1),
        new HttpResponse(503, '{"error":"backend_error"}'),
        new HttpResponse(503, '{"error":"backend_error"}'),
        new HttpResponse(503, '{"error":"backend_error"}'),
    ], static function (string $url, array $fields) use (&$polls): void {
        if (($fields['grant_type'] ?? '') === 'urn:ietf:params:oauth:grant-type:device_code') {
            $polls++;
        }
    });
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $device = $flow->requestDeviceAuthorization($config);
    $error = expectOAuth(static function () use ($flow, $config): void { $flow->waitForAuthorization($config); }, 'transient_http_error');
    assertSameValue(3, $polls, 'Transient poll retries were not bounded at two retries.');
    assertTrue(strpos($error->getMessage(), 'backend_error') === false, 'Raw transient response was printed.');
});

test('access tokens persist atomically with owner-only permissions and status omits token values', static function (): void {
    $root = temporaryRoot();
    $now = 1000;
    $sleeps = [];
    $path = $root . '/data/tokens.json';
    $manager = tokenManager($path, fakeHttp([]), $now, $sleeps);
    $manager->saveAuthorization([
        'access_token' => 'synthetic-access-token',
        'refresh_token' => 'synthetic-refresh-token',
        'expires_at' => 4600,
        'granted_scopes' => [Config::DRIVE_SCOPE],
        'scope_confirmed' => true,
    ]);
    $status = $manager->status();
    assertSameValue('authorized_locally', $status['state'], 'Local authorization status mismatch.');
    assertSameValue('valid', $status['expiry_state'], 'Token expiry status mismatch.');
    assertTrue(!array_key_exists('access_token', $status) && !array_key_exists('refresh_token', $status), 'Status returned token values.');
    assertSameValue(0600, fileperms($path) & 0777, 'Token file permissions are not owner-only.');
    assertSameValue(0700, fileperms(dirname($path)) & 0777, 'Token directory permissions are not owner-only.');
    $afterRestart = new TokenManager($path, fakeHttp([]), static function (): int { return 1000; });
    assertSameValue('authorized_locally', $afterRestart->status()['state'], 'Persisted token state did not survive a new process manager.');
    $siblings = glob($root . '/data/.*.tmp.*');
    assertSameValue([], $siblings, 'Atomic token write left a temporary file behind.');
});

test('expired tokens refresh automatically and preserve an omitted refresh token', static function (): void {
    $root = temporaryRoot();
    $now = 2000;
    $sleeps = [];
    $path = $root . '/data/tokens.json';
    $pollFields = [];
    $manager = tokenManager($path, fakeHttp([tokenResponse(['access_token' => 'synthetic-refreshed-access', 'refresh_token' => null])], static function (string $url, array $fields) use (&$pollFields): void { $pollFields = $fields; }), $now, $sleeps);
    $manager->saveAuthorization([
        'access_token' => 'synthetic-expired-access', 'refresh_token' => 'synthetic-original-refresh',
        'expires_at' => 1999, 'granted_scopes' => [Config::DRIVE_SCOPE], 'scope_confirmed' => true,
    ]);
    $result = $manager->getValidAccessToken('123456-example.apps.googleusercontent.com', 'synthetic-client-secret');
    assertSameValue(true, $result['refreshed'], 'Expired token was not refreshed automatically.');
    assertSameValue('synthetic-refreshed-access', $result['access_token'], 'Refreshed token mismatch.');
    assertSameValue('synthetic-original-refresh', $pollFields['refresh_token'], 'Wrong refresh token was sent.');
    $stored = json_decode(file_get_contents($path), true);
    assertSameValue('synthetic-original-refresh', $stored['refresh_token'], 'Existing refresh token was not preserved.');
    assertTrue(!isset($stored['_refresh_token_rotated']), 'Internal refresh metadata was persisted.');
});

test('explicit refresh accepts a replacement refresh token', static function (): void {
    $root = temporaryRoot();
    $now = 3000;
    $sleeps = [];
    $path = $root . '/data/tokens.json';
    $manager = tokenManager($path, fakeHttp([tokenResponse(['access_token' => 'synthetic-new-access', 'refresh_token' => 'synthetic-new-refresh'])]), $now, $sleeps);
    $manager->saveAuthorization([
        'access_token' => 'synthetic-old-access', 'refresh_token' => 'synthetic-old-refresh',
        'expires_at' => 9000, 'granted_scopes' => [Config::DRIVE_SCOPE], 'scope_confirmed' => true,
    ]);
    $result = $manager->refreshAccessToken('123456-example.apps.googleusercontent.com', 'synthetic-client-secret');
    assertSameValue(true, $result['refresh_token_rotated'], 'Refresh-token rotation was not reported.');
    $stored = json_decode(file_get_contents($path), true);
    assertSameValue('synthetic-new-refresh', $stored['refresh_token'], 'Replacement refresh token was not stored.');
});

test('invalid refresh token clears secrets and marks reauthorization required', static function (): void {
    $root = temporaryRoot();
    $now = 4000;
    $sleeps = [];
    $path = $root . '/data/tokens.json';
    $manager = tokenManager($path, fakeHttp([response(400, ['error' => 'invalid_grant', 'error_description' => 'synthetic refresh token'])]), $now, $sleeps);
    $manager->saveAuthorization([
        'access_token' => 'synthetic-old-access', 'refresh_token' => 'synthetic-old-refresh',
        'expires_at' => 9000, 'granted_scopes' => [Config::DRIVE_SCOPE], 'scope_confirmed' => true,
    ]);
    expectOAuth(static function () use ($manager): void { $manager->refreshAccessToken('client.apps.googleusercontent.com', 'synthetic-client-secret'); }, 'invalid_grant');
    $status = $manager->status();
    assertSameValue('reauthorization_required', $status['state'], 'Invalid refresh did not set reauthorization state.');
    $contents = file_get_contents($path);
    assertTrue(strpos($contents, 'synthetic-old-access') === false && strpos($contents, 'synthetic-old-refresh') === false, 'Invalid token values were retained.');
});

test('remote revocation success removes local token data', static function (): void {
    $root = temporaryRoot();
    $now = 5000;
    $sleeps = [];
    $path = $root . '/data/tokens.json';
    $sent = [];
    $manager = tokenManager($path, fakeHttp([new HttpResponse(200, '')], static function (string $url, array $fields) use (&$sent): void { $sent[] = [$url, $fields]; }), $now, $sleeps);
    $manager->saveAuthorization([
        'access_token' => 'synthetic-access', 'refresh_token' => 'synthetic-refresh',
        'expires_at' => 9000, 'granted_scopes' => [Config::DRIVE_SCOPE],
    ]);
    $result = $manager->revoke();
    assertSameValue(true, $result['remote_revoked'], 'Remote revoke success was not reported.');
    assertSameValue(true, $result['local_deleted'], 'Local token deletion was not reported.');
    assertTrue(!file_exists($path), 'Local token file still exists.');
    assertSameValue('synthetic-refresh', $sent[0][1]['token'], 'Revocation did not use the refresh token.');
});

test('failed remote revocation is distinguished from local token deletion', static function (): void {
    $root = temporaryRoot();
    $now = 6000;
    $sleeps = [];
    $path = $root . '/data/tokens.json';
    $manager = tokenManager($path, fakeHttp([response(400, ['error' => 'invalid_token'])]), $now, $sleeps);
    $manager->saveAuthorization([
        'access_token' => 'synthetic-access', 'refresh_token' => 'synthetic-refresh',
        'expires_at' => 9000, 'granted_scopes' => [Config::DRIVE_SCOPE],
    ]);
    $result = $manager->revoke();
    assertSameValue(false, $result['remote_revoked'], 'Remote failure was reported as success.');
    assertSameValue(true, $result['local_deleted'], 'Local tokens were not removed after failed remote revoke.');
    assertTrue(!file_exists($path), 'Local token file remains after disconnect.');
});

test('unexpected scopes are never stored', static function (): void {
    $root = temporaryRoot();
    $now = 7000;
    $sleeps = [];
    $path = $root . '/data/tokens.json';
    $manager = tokenManager($path, fakeHttp([]), $now, $sleeps);
    expectOAuth(static function () use ($manager): void {
        $manager->saveAuthorization([
            'access_token' => 'synthetic-access', 'refresh_token' => 'synthetic-refresh',
            'expires_at' => 9000, 'granted_scopes' => ['https://www.googleapis.com/auth/drive'],
        ]);
    }, 'scope_mismatch');
    assertTrue(!file_exists($path), 'Unexpected authorization was stored.');
});

test('refresh errors redact raw response fields', static function (): void {
    $root = temporaryRoot();
    $now = 8000;
    $sleeps = [];
    $path = $root . '/data/tokens.json';
    $manager = tokenManager($path, fakeHttp([response(400, ['error' => 'invalid_grant', 'error_description' => 'private synthetic refresh token'])]), $now, $sleeps);
    $manager->saveAuthorization([
        'access_token' => 'synthetic-private-access', 'refresh_token' => 'synthetic-private-refresh',
        'expires_at' => 9000, 'granted_scopes' => [Config::DRIVE_SCOPE],
    ]);
    $error = expectOAuth(static function () use ($manager): void { $manager->refreshAccessToken('client.apps.googleusercontent.com', 'synthetic-client-secret'); }, 'invalid_grant');
    assertTrue(strpos($error->getMessage(), 'private synthetic') === false, 'Response details leaked.');
    assertTrue(strpos($error->getMessage(), 'synthetic-private-refresh') === false, 'Refresh token leaked.');
});

cleanTemporaryRoots();
fwrite(STDOUT, "\n" . $passed . ' passed; ' . $failed . " failed\n");
exit($failed === 0 ? 0 : 1);
