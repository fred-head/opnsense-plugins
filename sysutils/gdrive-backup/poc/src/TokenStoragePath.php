<?php

namespace GDriveBackup\OAuth;

/** Shared path, ownership and permission checks for token, temporary and lock files. */
final class TokenStoragePath
{
    public static function prepare(string $path, string $projectRoot): string
    {
        if ($path === '' || strpos($path, "\0") !== false || strpos($path, '\\') !== false) {
            throw new OAuthException('OAUTH_TOKEN_FILE must be an absolute path or data/tokens.json.');
        }

        $root = realpath($projectRoot);
        if ($root === false || !is_dir($root)) {
            throw new OAuthException('Cannot resolve the PoC directory for token storage.');
        }

        if ($path[0] !== DIRECTORY_SEPARATOR) {
            if (preg_match('#(^|/)\.\.?(/|$)#', $path) || !preg_match('#^data/tokens\.json$#D', $path)) {
                throw new OAuthException('Relative token paths must be exactly data/tokens.json. For another location, use an absolute path outside the repository.');
            }
            $path = $root . DIRECTORY_SEPARATOR . $path;
        } else {
            $parts = explode(DIRECTORY_SEPARATOR, $path);
            foreach ($parts as $part) {
                if ($part === '.' || $part === '..') {
                    throw new OAuthException('OAUTH_TOKEN_FILE cannot contain dot or parent-directory components.');
                }
            }
            $path = DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, array_values(array_filter($parts, static function (string $part): bool { return $part !== ''; })));
        }

        if (basename($path) !== 'tokens.json') {
            throw new OAuthException('The token file must be named tokens.json to prevent accidental replacement of unrelated files.');
        }

        $directory = dirname($path);
        self::rejectRepositoryPath($path, $root);
        self::rejectSymlinkComponents($directory);
        self::createPrivateDirectories($directory);
        self::validatePrivateDirectory($directory, $root);

        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new OAuthException('OAUTH_TOKEN_FILE points to a symbolic link. Choose a regular local file.');
        }
        if (file_exists($path)) {
            self::validatePrivateFile($path, 'token file', $root);
        }

        return $path;
    }

    public static function validatePrivateFile(string $path, string $description, string $projectRoot): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path)) {
            throw new OAuthException('The ' . $description . ' must be a regular file, not a symbolic link or other filesystem object.', 'unsafe_token_path');
        }
        $permissions = fileperms($path);
        $owner = fileowner($path);
        $uid = self::currentUid($projectRoot);
        if ($permissions === false || ($permissions & 0077) !== 0 || $owner === false || $owner !== $uid) {
            throw new OAuthException('The ' . $description . ' must be owned by the PHP user and accessible only by that user (mode 0600).', 'unsafe_token_permissions');
        }
    }

    private static function rejectRepositoryPath(string $path, string $projectRoot): void
    {
        $repositoryRoot = self::findRepositoryRoot($projectRoot);
        $insideProject = self::isWithin($path, $projectRoot);
        if ($insideProject && dirname($path) !== $projectRoot . DIRECTORY_SEPARATOR . 'data') {
            throw new OAuthException('Token storage inside the PoC is allowed only in its ignored data directory. Use data/tokens.json or an absolute path outside the repository.');
        }
        if ($repositoryRoot !== null && self::isWithin($path, $repositoryRoot)
            && dirname($path) !== $projectRoot . DIRECTORY_SEPARATOR . 'data') {
            throw new OAuthException('Token storage inside the Git repository is allowed only in the PoC ignored data directory. Use an absolute path outside the repository.');
        }
    }

    private static function findRepositoryRoot(string $projectRoot): ?string
    {
        $directory = $projectRoot;
        while (true) {
            if (file_exists($directory . DIRECTORY_SEPARATOR . '.git')) {
                $root = realpath($directory);
                return $root === false ? null : $root;
            }
            $parent = dirname($directory);
            if ($parent === $directory) {
                return null;
            }
            $directory = $parent;
        }
    }

    private static function isWithin(string $path, string $directory): bool
    {
        return $path === $directory || strpos($path, rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) === 0;
    }

    private static function rejectSymlinkComponents(string $directory): void
    {
        $current = DIRECTORY_SEPARATOR;
        foreach (array_values(array_filter(explode(DIRECTORY_SEPARATOR, $directory), static function (string $part): bool { return $part !== ''; })) as $part) {
            $current = rtrim($current, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $part;
            clearstatcache(true, $current);
            if (is_link($current)) {
                throw new OAuthException('Token storage cannot use a directory path containing symbolic links. Choose a direct local directory.', 'unsafe_token_path');
            }
        }
    }

    private static function createPrivateDirectories(string $directory): void
    {
        $current = DIRECTORY_SEPARATOR;
        foreach (array_values(array_filter(explode(DIRECTORY_SEPARATOR, $directory), static function (string $part): bool { return $part !== ''; })) as $part) {
            $current = rtrim($current, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $part;
            clearstatcache(true, $current);
            if (is_link($current)) {
                throw new OAuthException('Token storage cannot use a symbolic-link directory. Choose a direct local directory.', 'unsafe_token_path');
            }
            if (!file_exists($current)) {
                if (!@mkdir($current, 0700) && !is_dir($current)) {
                    throw new OAuthException('Cannot create a private token directory. Check OAUTH_TOKEN_FILE and parent permissions.');
                }
                if (!@chmod($current, 0700)) {
                    throw new OAuthException('Cannot restrict a newly created token directory to owner-only permissions.');
                }
            } elseif (!is_dir($current)) {
                throw new OAuthException('A token directory path component is not a directory.');
            }
        }
    }

    private static function validatePrivateDirectory(string $directory, string $projectRoot): void
    {
        clearstatcache(true, $directory);
        $permissions = fileperms($directory);
        $owner = fileowner($directory);
        $uid = self::currentUid($projectRoot);
        if ($permissions === false || ($permissions & 0700) !== 0700 || ($permissions & 0077) !== 0
            || $owner === false || $owner !== $uid || !is_writable($directory)) {
            throw new OAuthException('The existing token directory must be owned by the PHP user and accessible only by that user (mode 0700). Its permissions were not changed.', 'unsafe_token_permissions');
        }

        $ancestor = dirname($directory);
        while ($ancestor !== $directory) {
            $ancestorPermissions = fileperms($ancestor);
            if ($ancestorPermissions === false) {
                throw new OAuthException('Cannot inspect a parent directory in the token path.');
            }
            if (($ancestorPermissions & 0022) !== 0 && ($ancestorPermissions & 01000) === 0) {
                throw new OAuthException('A parent directory in the token path is writable by other users without sticky-bit protection. Choose a safer location.', 'unsafe_token_permissions');
            }
            $next = dirname($ancestor);
            if ($next === $ancestor) {
                break;
            }
            $ancestor = $next;
        }
    }

    private static function currentUid(string $projectRoot): int
    {
        if (!function_exists('posix_geteuid')) {
            throw new OAuthException('Cannot verify token storage ownership. Enable the PHP POSIX extension and retry.');
        }
        $uid = posix_geteuid();
        if (!is_int($uid) || $uid < 0) {
            throw new OAuthException('Cannot verify token storage ownership. Enable PHP POSIX support or make the PoC directory owner match the PHP user.');
        }
        return $uid;
    }
}
