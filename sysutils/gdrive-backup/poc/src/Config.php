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
        self::validateClientId($clientId);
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

        $tokenFile = TokenStoragePath::prepare(self::tokenPathFromValues($projectRoot, $values), $projectRoot);
        return new self($clientId, $clientSecret, $tokenFile);
    }

    public static function tokenPath(string $projectRoot): string
    {
        return TokenStoragePath::prepare(self::tokenPathFromValues($projectRoot, self::environmentValues($projectRoot)), $projectRoot);
    }

    /** Read only the configured client ID, allowing status to work without a secret or cURL. */
    public static function configuredClientId(string $projectRoot): ?string
    {
        $clientId = self::value('GOOGLE_OAUTH_CLIENT_ID', self::environmentValues($projectRoot));
        if ($clientId === '') {
            return null;
        }
        self::validateClientId($clientId);
        return $clientId;
    }

    public static function validateClientId(string $clientId): void
    {
        if (!preg_match('/^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/D', $clientId)) {
            throw new OAuthException(
                'GOOGLE_OAUTH_CLIENT_ID is not a valid Google OAuth client ID. Check Google Auth Platform > Clients.'
            );
        }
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
