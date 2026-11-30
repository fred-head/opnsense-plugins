<?php

use GDriveBackup\OAuth\Config;
use GDriveBackup\OAuth\HttpClient;
use GDriveBackup\OAuth\OAuthException;
use GDriveBackup\OAuth\TokenManager;

require_once __DIR__ . '/../src/OAuthException.php';
require_once __DIR__ . '/../src/TokenStoragePath.php';
require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/HttpClient.php';
require_once __DIR__ . '/../src/GoogleDeviceAuth.php';
require_once __DIR__ . '/../src/TokenManager.php';
require_once __DIR__ . '/../src/AuthorizationCommand.php';

function poc_root(): string
{
    return dirname(__DIR__);
}

function poc_config(): Config
{
    return Config::fromEnvironment(poc_root());
}

function poc_http(): HttpClient
{
    return new HttpClient();
}

function poc_token_manager(?Config $config = null): TokenManager
{
    $path = $config !== null ? $config->tokenFile : Config::tokenPath(poc_root());
    return new TokenManager($path, poc_http());
}

function poc_report_error(\Throwable $error): int
{
    if ($error instanceof OAuthException) {
        fwrite(STDERR, "[ERROR] " . $error->getMessage() . "\n");
    } else {
        fwrite(STDERR, "[ERROR] The command failed unexpectedly. No sensitive details were printed.\n");
    }
    return 1;
}

function poc_format_time(int $timestamp): string
{
    return gmdate('Y-m-d H:i:s', $timestamp) . ' UTC';
}
