<?php

namespace GDriveBackup\OAuth;

final class Config
{
    public const DRIVE_SCOPE = 'https://www.googleapis.com/auth/drive.file';

    /** @var string */
    public $clientId;

    /** @var string */
    public $clientSecret;

    /** @var string */
    public $tokenFile;

    private function __construct(string $clientId, string $clientSecret, string $tokenFile)
    {
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->tokenFile = $tokenFile;
    }

    public static function fromEnvironment(string $projectRoot): self
    {
        $values = self::environmentValues($projectRoot);
        $clientId = self::value('GOOGLE_OAUTH_CLIENT_ID', $values);
        $clientSecret = self::value('GOOGLE_OAUTH_CLIENT_SECRET', $values);

        if ($clientId === '') {
            throw new OAuthException(
                'Missing GOOGLE_OAUTH_CLIENT_ID. Copy .env.example to .env and enter the device client ID.'
            );
        }
        if (!preg_match('/^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/D', $clientId)) {
            throw new OAuthException(
                'GOOGLE_OAUTH_CLIENT_ID is not a valid Google OAuth client ID. Check Google Auth Platform > Clients.'
            );
        }
        if ($clientSecret === '') {
            throw new OAuthException(
                'Missing GOOGLE_OAUTH_CLIENT_SECRET. Set it in .env; do not pass it as a command-line argument.'
            );
        }
        if (strlen($clientSecret) > 2048 || preg_match('/[\r\n\x00]/', $clientSecret)) {
            throw new OAuthException('GOOGLE_OAUTH_CLIENT_SECRET has an invalid format.');
        }
        if (!extension_loaded('curl')) {
            throw new OAuthException('PHP cURL is required. Install or enable the PHP cURL extension.');
        }
        if (!extension_loaded('json')) {
            throw new OAuthException('PHP JSON support is required. Install or enable the PHP JSON extension.');
        }

        $tokenFile = self::tokenPathFromValues($projectRoot, $values);
        self::validateTokenPath($tokenFile);
        return new self($clientId, $clientSecret, $tokenFile);
    }

    public static function tokenPath(string $projectRoot): string
    {
        return self::tokenPathFromValues($projectRoot, self::environmentValues($projectRoot));
    }

    private static function tokenPathFromValues(string $projectRoot, array $values): string
    {
        $path = self::value('OAUTH_TOKEN_FILE', $values);
        if ($path === '') {
            $path = 'data/tokens.json';
        }
        if ($path[0] !== DIRECTORY_SEPARATOR) {
            $path = rtrim($projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
        }
        return $path;
    }

    private static function validateTokenPath(string $path): void
    {
        if ($path === '' || strpos($path, "\0") !== false || basename($path) === '' || basename($path) === '.' || basename($path) === '..') {
            throw new OAuthException('OAUTH_TOKEN_FILE must name a regular file path.');
        }
        if (basename($path) === '.env' || basename($path) === '.env.example') {
            throw new OAuthException('OAUTH_TOKEN_FILE must not overwrite local OAuth configuration. Use data/tokens.json.');
        }
        if (is_link($path)) {
            throw new OAuthException('OAUTH_TOKEN_FILE points to a symbolic link. Choose a regular local file.');
        }
        if (file_exists($path) && !is_file($path)) {
            throw new OAuthException('OAUTH_TOKEN_FILE exists but is not a regular file.');
        }
        if (is_file($path)) {
            $permissions = fileperms($path);
            if ($permissions === false || ($permissions & 0077) !== 0) {
                throw new OAuthException('The existing token file is accessible by other users. Run: chmod 600 ' . basename($path));
            }
        }

        $directory = dirname($path);
        if (is_link($directory)) {
            throw new OAuthException('The OAUTH_TOKEN_FILE directory is a symbolic link. Choose a regular local directory.');
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new OAuthException('Cannot create the token directory. Check OAUTH_TOKEN_FILE and parent permissions.');
        }
        if (!@chmod($directory, 0700)) {
            throw new OAuthException('Cannot restrict token directory permissions to owner-only.');
        }
        if (!is_writable($directory)) {
            throw new OAuthException('The token directory is not writable. Check OAUTH_TOKEN_FILE and directory permissions.');
        }
    }

    private static function value(string $name, array $values): string
    {
        $environmentValue = getenv($name);
        if ($environmentValue !== false && $environmentValue !== '') {
            return trim($environmentValue);
        }
        return isset($values[$name]) ? trim($values[$name]) : '';
    }

    private static function environmentValues(string $projectRoot): array
    {
        $path = rtrim($projectRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.env';
        if (!is_file($path)) {
            return [];
        }

        $permissions = fileperms($path);
        if ($permissions === false) {
            throw new OAuthException('Cannot inspect .env permissions. Check the file and its parent directory.');
        }
        if (($permissions & 0077) !== 0) {
            throw new OAuthException('The .env file is accessible by other users. Run: chmod 600 .env');
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new OAuthException('Cannot read .env. Check its owner and permissions.');
        }

        $values = [];
        foreach ($lines as $lineNumber => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (!preg_match('/^([A-Z_][A-Z0-9_]*)\s*=\s*(.*)$/D', $line, $match)) {
                throw new OAuthException('Invalid .env syntax on line ' . ($lineNumber + 1) . '. Use KEY=value.');
            }

            $value = trim($match[2]);
            if ($value !== '' && ($value[0] === "'" || $value[0] === '"')) {
                $quote = $value[0];
                if (strlen($value) < 2 || substr($value, -1) !== $quote) {
                    throw new OAuthException('Invalid quoted value in .env on line ' . ($lineNumber + 1) . '.');
                }
                $value = substr($value, 1, -1);
            } elseif (($comment = strpos($value, ' #')) !== false) {
                $value = rtrim(substr($value, 0, $comment));
            }

            $values[$match[1]] = $value;
        }

        return $values;
    }
}
