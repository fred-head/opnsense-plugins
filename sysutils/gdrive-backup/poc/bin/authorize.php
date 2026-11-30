<?php

use GDriveBackup\OAuth\AuthorizationCommand;
use GDriveBackup\OAuth\GoogleDeviceAuth;

require_once __DIR__ . '/_bootstrap.php';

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
    $flow = new GoogleDeviceAuth(poc_http());
    $exitCode = AuthorizationCommand::run(
        $config,
        $flow,
        poc_token_manager($config),
        static function (string $message): void { fwrite(STDOUT, $message); },
        static function (string $message): void { fwrite(STDERR, $message); },
        static function () use (&$cancelled): bool { return $cancelled; }
    );
    exit($exitCode);
} catch (\Throwable $error) {
    exit(poc_report_error($error));
}
