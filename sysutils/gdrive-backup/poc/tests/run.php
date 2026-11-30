<?php

use GDriveBackup\OAuth\Config;
use GDriveBackup\OAuth\AuthorizationCommand;
use GDriveBackup\OAuth\GoogleDeviceAuth;
use GDriveBackup\OAuth\HttpClient;
use GDriveBackup\OAuth\HttpResponse;
use GDriveBackup\OAuth\OAuthException;
use GDriveBackup\OAuth\TokenManager;

require_once __DIR__ . '/../src/OAuthException.php';
require_once __DIR__ . '/../src/TokenStoragePath.php';
require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/HttpClient.php';
require_once __DIR__ . '/../src/GoogleDeviceAuth.php';
require_once __DIR__ . '/../src/TokenManager.php';
require_once __DIR__ . '/../src/AuthorizationCommand.php';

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

function saveTestAuthorization(TokenManager $manager, array $tokens): void
{
    $manager->saveAuthorization($tokens, '123456-example.apps.googleusercontent.com');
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
    mkdir($root . '/data', 0700);
    mkdir($root . '/data/tokens.json', 0700);
    file_put_contents($root . '/.env', "GOOGLE_OAUTH_CLIENT_ID='123456-example.apps.googleusercontent.com'\nGOOGLE_OAUTH_CLIENT_SECRET='synthetic-client-secret'\nOAUTH_TOKEN_FILE='data/tokens.json'\n");
    chmod($root . '/.env', 0600);
    $error = expectOAuth(static function () use ($root): void { Config::fromEnvironment($root); });
    assertTrue(strpos($error->getMessage(), 'regular file') !== false, 'Invalid token storage path was not detected.');
});

test('configuration rejects traversal and tracked repository token paths', static function (): void {
    $root = temporaryRoot();
    file_put_contents($root . '/.env', "GOOGLE_OAUTH_CLIENT_ID='123456-example.apps.googleusercontent.com'\nGOOGLE_OAUTH_CLIENT_SECRET='synthetic-client-secret'\nOAUTH_TOKEN_FILE='../README.md'\n");
    chmod($root . '/.env', 0600);
    expectOAuth(static function () use ($root): void { Config::fromEnvironment($root); });

    $projectRoot = realpath(__DIR__ . '/..');
    $repositoryRoot = dirname(dirname(dirname($projectRoot)));
    putenv('GOOGLE_OAUTH_CLIENT_ID=123456-example.apps.googleusercontent.com');
    putenv('GOOGLE_OAUTH_CLIENT_SECRET=synthetic-client-secret');
    putenv('OAUTH_TOKEN_FILE=' . $repositoryRoot . '/docs/tokens.json');
    $error = expectOAuth(static function () use ($projectRoot): void { Config::fromEnvironment($projectRoot); });
    assertTrue(strpos($error->getMessage(), 'Git repository') !== false, 'Tracked repository token path was not identified.');
    putenv('GOOGLE_OAUTH_CLIENT_ID');
    putenv('GOOGLE_OAUTH_CLIENT_SECRET');
    putenv('OAUTH_TOKEN_FILE');
});

test('token path accepts a private external directory and rejects unsafe existing directories without chmod', static function (): void {
    $root = temporaryRoot();
    $externalRoot = temporaryRoot();
    $external = $externalRoot . '/private/tokens.json';
    file_put_contents($root . '/.env', "GOOGLE_OAUTH_CLIENT_ID='123456-example.apps.googleusercontent.com'\nGOOGLE_OAUTH_CLIENT_SECRET='synthetic-client-secret'\nOAUTH_TOKEN_FILE='" . $external . "'\n");
    chmod($root . '/.env', 0600);
    $config = Config::fromEnvironment($root);
    assertSameValue($external, $config->tokenFile, 'A private absolute token location should be accepted.');
    assertSameValue(0700, fileperms(dirname($external)) & 0777, 'A newly created external token directory is not private.');

    mkdir($root . '/shared', 0750);
    $error = expectOAuth(static function () use ($root): void { new TokenManager($root . '/shared/tokens.json', fakeHttp([])); }, 'unsafe_token_permissions');
    assertTrue(strpos($error->getMessage(), 'permissions were not changed') !== false, 'Unsafe directory error lacks remediation context.');
    assertSameValue(0750, fileperms($root . '/shared') & 0777, 'Existing directory permissions were changed.');
});

test('token paths reject symbolic links and non-private token files', static function (): void {
    $root = temporaryRoot();
    mkdir($root . '/target', 0700);
    file_put_contents($root . '/target/tokens.json', '{}');
    chmod($root . '/target/tokens.json', 0600);
    mkdir($root . '/linked', 0700);
    symlink($root . '/target/tokens.json', $root . '/linked/tokens.json');
    expectOAuth(static function () use ($root): void { new TokenManager($root . '/linked/tokens.json', fakeHttp([])); }, 'unsafe_token_path');

    symlink($root . '/target', $root . '/directory-link');
    expectOAuth(static function () use ($root): void { new TokenManager($root . '/directory-link/tokens.json', fakeHttp([])); }, 'unsafe_token_path');

    mkdir($root . '/shared', 0700);
    file_put_contents($root . '/shared/tokens.json', '{}');
    chmod($root . '/shared/tokens.json', 0644);
    expectOAuth(static function () use ($root): void { new TokenManager($root . '/shared/tokens.json', fakeHttp([])); }, 'unsafe_token_permissions');
});

test('an existing private token directory remains usable without permission changes', static function (): void {
    $root = temporaryRoot();
    mkdir($root . '/private', 0700);
    $manager = new TokenManager($root . '/private/tokens.json', fakeHttp([]));
    assertSameValue('not_authorized', $manager->status()['state'], 'A private existing directory was rejected.');
    assertSameValue(0700, fileperms($root . '/private') & 0777, 'An existing private directory was modified.');
});

test('token paths reject unsafe writable ancestors without sticky-bit protection', static function (): void {
    $root = temporaryRoot();
    mkdir($root . '/shared-parent', 0777);
    chmod($root . '/shared-parent', 0777);
    mkdir($root . '/shared-parent/private', 0700);
    $error = expectOAuth(static function () use ($root): void {
        new TokenManager($root . '/shared-parent/private/tokens.json', fakeHttp([]));
    }, 'unsafe_token_permissions');
    assertTrue(strpos($error->getMessage(), 'sticky-bit') !== false, 'Unsafe parent path was not explained.');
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
    $cancelled = false;
    $read = static function () use (&$now): int { return $now; };
    $sleep = static function (int $seconds) use (&$now, &$cancelled): void { $now += $seconds; $cancelled = true; };
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $flow->requestDeviceAuthorization($config);
    $error = expectOAuth(static function () use ($flow, $config, &$cancelled): void {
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

test('polling timeouts use exponential backoff and count every request', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 900;
    $sleeps = [];
    $pollTimes = [];
    $http = fakeHttp([
        deviceResponse(60, 1),
        new OAuthException('synthetic timeout', 'network_timeout'),
        new OAuthException('synthetic timeout', 'network_timeout'),
        tokenResponse(),
    ], static function (string $url, array $fields) use (&$now, &$pollTimes): void {
        if (($fields['grant_type'] ?? '') === 'urn:ietf:params:oauth:grant-type:device_code') {
            $pollTimes[] = $now;
        }
    });
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $flow->requestDeviceAuthorization($config);
    $flow->waitForAuthorization($config);
    assertSameValue([901, 903, 907], $pollTimes, 'Timeout retries did not use exponential intervals.');
    assertSameValue(7, count($sleeps), 'Timeout backoff sleep duration was not bounded and deterministic.');
});

test('HTTP 429 honors Retry-After and increases later polling interval', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 950;
    $sleeps = [];
    $pollTimes = [];
    $http = fakeHttp([
        deviceResponse(60, 1),
        new HttpResponse(429, '{"error":"rate_limited"}', ['retry-after' => '4']),
        tokenResponse(),
    ], static function (string $url, array $fields) use (&$now, &$pollTimes): void {
        if (($fields['grant_type'] ?? '') === 'urn:ietf:params:oauth:grant-type:device_code') {
            $pollTimes[] = $now;
        }
    });
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $flow->requestDeviceAuthorization($config);
    $flow->waitForAuthorization($config);
    assertSameValue([951, 957], $pollTimes, '429 Retry-After/backoff was not respected.');
});

test('poll expiry at the exact timestamp prevents the first token request', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 1000;
    $sleeps = [];
    $polls = 0;
    $http = fakeHttp([deviceResponse(1, 1)], static function (string $url, array $fields) use (&$polls): void {
        if (($fields['grant_type'] ?? '') !== '') { $polls++; }
    });
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $flow->requestDeviceAuthorization($config);
    expectOAuth(static function () use ($flow, $config): void { $flow->waitForAuthorization($config); }, 'expired_token');
    assertSameValue(0, $polls, 'A token request was sent at the expiry boundary.');
});

test('expiry during timeout backoff prevents another token request', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 1100;
    $sleeps = [];
    $polls = 0;
    $http = fakeHttp([
        deviceResponse(3, 1),
        new OAuthException('synthetic timeout', 'network_timeout'),
    ], static function (string $url, array $fields) use (&$polls): void {
        if (($fields['grant_type'] ?? '') !== '') { $polls++; }
    });
    [$read, $sleep] = fakeClock($now, $sleeps);
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $flow->requestDeviceAuthorization($config);
    expectOAuth(static function () use ($flow, $config): void { $flow->waitForAuthorization($config); }, 'expired_token');
    assertSameValue(1, $polls, 'A retry was sent after device authorization expired.');
});

test('cancellation during retry backoff prevents another token request', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 1200;
    $cancelled = false;
    $polls = 0;
    $http = fakeHttp([
        deviceResponse(30, 1),
        new OAuthException('synthetic timeout', 'network_timeout'),
    ], static function (string $url, array $fields) use (&$polls): void {
        if (($fields['grant_type'] ?? '') !== '') { $polls++; }
    });
    $read = static function () use (&$now): int { return $now; };
    $sleep = static function (int $seconds) use (&$now, &$cancelled): void { $now += $seconds; $cancelled = true; };
    $flow = new GoogleDeviceAuth($http, $read, $sleep);
    $flow->requestDeviceAuthorization($config);
    expectOAuth(static function () use ($flow, $config, &$cancelled): void {
        $flow->waitForAuthorization($config, null, static function () use (&$cancelled): bool { return $cancelled; });
    }, 'cancelled');
    assertSameValue(1, $polls, 'A token request was sent after cancellation.');
});

test('production CLI authorization orchestration persists tokens with safe output', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 1300;
    $sleeps = [];
    $output = '';
    $errors = '';
    $http = fakeHttp([deviceResponse(30, 1), tokenResponse()]);
    [$read, $sleep] = fakeClock($now, $sleeps);
    $manager = new TokenManager($config->tokenFile, fakeHttp([]), $read, $sleep);
    $exitCode = AuthorizationCommand::run(
        $config,
        new GoogleDeviceAuth($http, $read, $sleep),
        $manager,
        static function (string $message) use (&$output): void { $output .= $message; },
        static function (string $message) use (&$errors): void { $errors .= $message; }
    );
    assertSameValue(0, $exitCode, 'The production authorization command returned a failure exit code.');
    assertSameValue('', $errors, 'Successful authorization wrote an error.');
    assertTrue(strpos($output, 'https://www.google.com/device') !== false && strpos($output, 'ABCD-EFGH') !== false, 'CLI omitted the user-facing verification details.');
    assertTrue(strpos($output, '[OK] Credentials stored locally') !== false, 'CLI did not confirm local persistence.');
    foreach (['synthetic-device-code-never-print', 'synthetic-access-token', 'synthetic-refresh-token', 'synthetic-client-secret'] as $secret) {
        assertTrue(strpos($output . $errors, $secret) === false, 'CLI output leaked sensitive fixture data.');
    }
    assertSameValue('authorized_locally', $manager->status($config->clientId)['state'], 'CLI authorization did not persist an associated token record.');
});

test('production CLI cancellation after an in-flight poll does not persist tokens', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 1400;
    $sleeps = [];
    $cancelled = false;
    $output = '';
    $errors = '';
    $http = fakeHttp([deviceResponse(30, 1), tokenResponse()], static function (string $url, array $fields) use (&$cancelled): void {
        if (($fields['grant_type'] ?? '') === 'urn:ietf:params:oauth:grant-type:device_code') {
            $cancelled = true;
        }
    });
    [$read, $sleep] = fakeClock($now, $sleeps);
    $manager = new TokenManager($config->tokenFile, fakeHttp([]), $read, $sleep);
    $exitCode = AuthorizationCommand::run(
        $config,
        new GoogleDeviceAuth($http, $read, $sleep),
        $manager,
        static function (string $message) use (&$output): void { $output .= $message; },
        static function (string $message) use (&$errors): void { $errors .= $message; },
        static function () use (&$cancelled): bool { return $cancelled; }
    );
    assertSameValue(130, $exitCode, 'Cancellation did not return the conventional CLI exit code.');
    assertTrue(strpos($output, '[CANCELLED]') !== false, 'Cancellation was not visible to the user.');
    assertTrue(!file_exists($config->tokenFile), 'Tokens were persisted after cancellation.');
});

test('authorization expiry after an in-flight success is checked before persistence', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 1450;
    $sleeps = [];
    $output = '';
    $errors = '';
    $http = fakeHttp([deviceResponse(2, 1), tokenResponse()], static function (string $url, array $fields) use (&$now): void {
        if (($fields['grant_type'] ?? '') === 'urn:ietf:params:oauth:grant-type:device_code') {
            $now++;
        }
    });
    [$read, $sleep] = fakeClock($now, $sleeps);
    $manager = new TokenManager($config->tokenFile, fakeHttp([]), $read, $sleep);
    $exitCode = AuthorizationCommand::run($config, new GoogleDeviceAuth($http, $read, $sleep), $manager,
        static function (string $message) use (&$output): void { $output .= $message; },
        static function (string $message) use (&$errors): void { $errors .= $message; });
    assertSameValue(1, $exitCode, 'An expired in-flight authorization returned success.');
    assertTrue(strpos($errors, 'expired') !== false, 'Expiry was not clearly reported.');
    assertTrue(!file_exists($config->tokenFile), 'Tokens were persisted after the device code expired.');
});

test('CLI authorization denial has a meaningful exit code and redacted output', static function (): void {
    $root = temporaryRoot();
    $config = validConfig($root);
    $now = 1500;
    $sleeps = [];
    $output = '';
    $errors = '';
    [$read, $sleep] = fakeClock($now, $sleeps);
    $manager = new TokenManager($config->tokenFile, fakeHttp([]), $read, $sleep);
    $flow = new GoogleDeviceAuth(fakeHttp([deviceResponse(30, 1), response(403, ['error' => 'access_denied', 'error_description' => 'synthetic-private-value'])]), $read, $sleep);
    $exitCode = AuthorizationCommand::run($config, $flow, $manager,
        static function (string $message) use (&$output): void { $output .= $message; },
        static function (string $message) use (&$errors): void { $errors .= $message; });
    assertSameValue(1, $exitCode, 'Authorization denial did not return a failure exit code.');
    assertTrue(strpos($errors, 'access was denied') !== false, 'Authorization denial output is not actionable.');
    assertTrue(strpos($errors, 'synthetic-private-value') === false, 'CLI denial output exposed raw API details.');
    assertTrue(!file_exists($config->tokenFile), 'Denied authorization created a token file.');
});

test('access tokens persist atomically with owner-only permissions and status omits token values', static function (): void {
    $root = temporaryRoot();
    $now = 1000;
    $sleeps = [];
    $path = $root . '/data/tokens.json';
    $manager = tokenManager($path, fakeHttp([]), $now, $sleeps);
    saveTestAuthorization($manager, [
        'access_token' => 'synthetic-access-token',
        'refresh_token' => 'synthetic-refresh-token',
        'expires_at' => 4600,
        'granted_scopes' => [Config::DRIVE_SCOPE],
        'scope_confirmed' => true,
    ]);
    $status = $manager->status('123456-example.apps.googleusercontent.com');
    assertSameValue('authorized_locally', $status['state'], 'Local authorization status mismatch.');
    assertSameValue('valid', $status['expiry_state'], 'Token expiry status mismatch.');
    assertTrue(!array_key_exists('access_token', $status) && !array_key_exists('refresh_token', $status), 'Status returned token values.');
    assertSameValue(0600, fileperms($path) & 0777, 'Token file permissions are not owner-only.');
    assertSameValue(0700, fileperms(dirname($path)) & 0777, 'Token directory permissions are not owner-only.');
    assertSameValue(0600, fileperms($path . '.lock') & 0777, 'Token lock permissions are not owner-only.');
    $afterRestart = new TokenManager($path, fakeHttp([]), static function (): int { return 1000; });
    assertSameValue('authorized_locally', $afterRestart->status('123456-example.apps.googleusercontent.com')['state'], 'Persisted token state did not survive a new process manager.');
    $siblings = glob($root . '/data/.*.tmp.*');
    assertSameValue([], $siblings, 'Atomic token write left a temporary file behind.');
});

test('stored tokens are bound to their OAuth Client ID and omit the Client Secret', static function (): void {
    $root = temporaryRoot();
    $now = 1600;
    $sleeps = [];
    $requests = 0;
    $path = $root . '/data/tokens.json';
    $manager = tokenManager($path, fakeHttp([tokenResponse()], static function () use (&$requests): void { $requests++; }), $now, $sleeps);
    saveTestAuthorization($manager, [
        'access_token' => 'synthetic-bound-access', 'refresh_token' => 'synthetic-bound-refresh',
        'expires_at' => 9000, 'granted_scopes' => [Config::DRIVE_SCOPE],
    ]);
    $record = json_decode(file_get_contents($path), true);
    assertSameValue('123456-example.apps.googleusercontent.com', $record['client_id'], 'The Client ID association was not persisted.');
    assertTrue(!array_key_exists('client_secret', $record), 'The Client Secret was stored.');
    assertSameValue('reauthorization_required', $manager->status('987654-other.apps.googleusercontent.com')['state'], 'Status allowed a changed Client ID.');
    assertSameValue('client_id_mismatch', $manager->status('987654-other.apps.googleusercontent.com')['reason'], 'Client ID mismatch reason is missing.');
    expectOAuth(static function () use ($manager): void { $manager->getValidAccessToken('987654-other.apps.googleusercontent.com', 'synthetic-client-secret'); }, 'client_id_mismatch');
    expectOAuth(static function () use ($manager): void { $manager->refreshAccessToken('987654-other.apps.googleusercontent.com', 'synthetic-client-secret'); }, 'client_id_mismatch');
    assertSameValue(0, $requests, 'A token from another Client ID was sent to Google or returned for use.');
});

test('legacy token records without Client ID require reauthorization but remain revocable', static function (): void {
    $root = temporaryRoot();
    $now = 1700;
    $sleeps = [];
    $path = $root . '/data/tokens.json';
    $sent = [];
    $manager = tokenManager($path, fakeHttp([new HttpResponse(200, '')], static function (string $url, array $fields) use (&$sent): void { $sent[] = $fields; }), $now, $sleeps);
    saveTestAuthorization($manager, [
        'access_token' => 'synthetic-legacy-access', 'refresh_token' => 'synthetic-legacy-refresh',
        'expires_at' => 9000, 'granted_scopes' => [Config::DRIVE_SCOPE],
    ]);
    $record = json_decode(file_get_contents($path), true);
    unset($record['client_id']);
    file_put_contents($path, json_encode($record));
    chmod($path, 0600);
    assertSameValue('client_id_unknown', $manager->status('123456-example.apps.googleusercontent.com')['reason'], 'Legacy token ownership was not identified.');
    expectOAuth(static function () use ($manager): void { $manager->getValidAccessToken('123456-example.apps.googleusercontent.com', 'synthetic-client-secret'); }, 'client_id_unknown');
    assertSameValue(0, count($sent), 'Legacy tokens were used without a client association.');
    $result = $manager->revoke();
    assertSameValue(true, $result['remote_revoked'], 'A legacy token could not be remotely revoked.');
    assertSameValue('synthetic-legacy-refresh', $sent[0]['token'], 'Legacy revocation used the wrong stored credential.');
});

test('all token operations revalidate paths and reject a replaced symbolic link', static function (): void {
    $root = temporaryRoot();
    $path = $root . '/data/tokens.json';
    $manager = new TokenManager($path, fakeHttp([]));
    mkdir($root . '/external', 0700);
    file_put_contents($root . '/external/tokens.json', '{}');
    chmod($root . '/external/tokens.json', 0600);
    symlink($root . '/external/tokens.json', $path);
    expectOAuth(static function () use ($manager): void { $manager->status(); }, 'unsafe_token_path');
    expectOAuth(static function () use ($manager): void { $manager->refreshAccessToken('123456-example.apps.googleusercontent.com', 'synthetic-client-secret'); }, 'unsafe_token_path');
    expectOAuth(static function () use ($manager): void { $manager->revoke(); }, 'unsafe_token_path');
});

test('refresh and revocation reject a symbolic-link lock file', static function (): void {
    $root = temporaryRoot();
    $path = $root . '/data/tokens.json';
    $manager = new TokenManager($path, fakeHttp([]));
    mkdir($root . '/external', 0700);
    file_put_contents($root . '/external/lock', '');
    chmod($root . '/external/lock', 0600);
    symlink($root . '/external/lock', $path . '.lock');
    expectOAuth(static function () use ($manager): void { $manager->refreshAccessToken('123456-example.apps.googleusercontent.com', 'synthetic-client-secret'); }, 'unsafe_token_path');
    expectOAuth(static function () use ($manager): void { $manager->revoke(); }, 'unsafe_token_path');
    unlink($path . '.lock');
    file_put_contents($path . '.lock', '');
    chmod($path . '.lock', 0644);
    expectOAuth(static function () use ($manager): void { $manager->refreshAccessToken('123456-example.apps.googleusercontent.com', 'synthetic-client-secret'); }, 'unsafe_token_permissions');
    assertSameValue(0644, fileperms($path . '.lock') & 0777, 'An unsafe existing lock permission was changed.');
});

test('expired tokens refresh automatically and preserve an omitted refresh token', static function (): void {
    $root = temporaryRoot();
    $now = 2000;
    $sleeps = [];
    $path = $root . '/data/tokens.json';
    $pollFields = [];
    $manager = tokenManager($path, fakeHttp([tokenResponse(['access_token' => 'synthetic-refreshed-access', 'refresh_token' => null])], static function (string $url, array $fields) use (&$pollFields): void { $pollFields = $fields; }), $now, $sleeps);
    saveTestAuthorization($manager, [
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
    saveTestAuthorization($manager, [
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
    saveTestAuthorization($manager, [
        'access_token' => 'synthetic-old-access', 'refresh_token' => 'synthetic-old-refresh',
        'expires_at' => 9000, 'granted_scopes' => [Config::DRIVE_SCOPE], 'scope_confirmed' => true,
    ]);
    expectOAuth(static function () use ($manager): void { $manager->refreshAccessToken('123456-example.apps.googleusercontent.com', 'synthetic-client-secret'); }, 'invalid_grant');
    $status = $manager->status('123456-example.apps.googleusercontent.com');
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
    saveTestAuthorization($manager, [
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
    saveTestAuthorization($manager, [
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
        saveTestAuthorization($manager, [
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
    saveTestAuthorization($manager, [
        'access_token' => 'synthetic-private-access', 'refresh_token' => 'synthetic-private-refresh',
        'expires_at' => 9000, 'granted_scopes' => [Config::DRIVE_SCOPE],
    ]);
    $error = expectOAuth(static function () use ($manager): void { $manager->refreshAccessToken('123456-example.apps.googleusercontent.com', 'synthetic-client-secret'); }, 'invalid_grant');
    assertTrue(strpos($error->getMessage(), 'private synthetic') === false, 'Response details leaked.');
    assertTrue(strpos($error->getMessage(), 'synthetic-private-refresh') === false, 'Refresh token leaked.');
});

cleanTemporaryRoots();
fwrite(STDOUT, "\n" . $passed . ' passed; ' . $failed . " failed\n");
exit($failed === 0 ? 0 : 1);
