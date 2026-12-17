<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use RuntimeException;

/**
 * Folders in the system's temp folder that no other account can write to.
 *
 * On Linux /tmp is shared by every account of the machine, and a name that can be guessed can be taken first: another
 * user who makes the folder Lyn is about to use decides what is in it. Compiled code there would run as this user, and
 * revoked tokens, rate limits and locks could be removed. So Lyn's folders are inside one per account, made with mode
 * 0700, and one that is a link, belongs to someone else or can be changed by others is refused, not used.
 *
 * @internal
 */
final class PrivateDir
{
    /** @var array<string, string> name => folder checked earlier in this process */
    private static array $checked = [];

    /** The folder $name of this account, made if needed: /tmp/lyn-501/compiled. */
    public static function temp(string $name): string
    {
        if (isset(self::$checked[$name]) && is_dir(self::$checked[$name])) {
            return self::$checked[$name];
        }
        $root = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'lyn-' . (self::user() ?? 'user');
        self::ensure($root);
        return self::$checked[$name] = self::ensure($root . DIRECTORY_SEPARATOR . $name);
    }

    /**
     * Makes $dir with mode 0700 when it isn't there, and checks that only this account can change it.
     *
     * @throws RuntimeException when it can't be made, or someone else could have put things in it
     */
    public static function ensure(string $dir): string
    {
        if (!file_exists($dir) && !is_link($dir)) {
            @mkdir($dir, 0700);
        }
        if (!self::isPrivate($dir)) {
            throw new RuntimeException("{$dir} can't be used: it is not a folder that belongs to this user and that only "
                . 'this user can write to. Another account may have made it; remove it, or set TMPDIR (sys_temp_dir in '
                . 'php.ini) to a folder of your own');
        }
        return $dir;
    }

    /** Whether $dir is a folder of this account's (not a link) that no other account can write to. */
    public static function isPrivate(string $dir): bool
    {
        clearstatcache(true, $dir);
        if (is_link($dir) || !is_dir($dir)) {
            return false;
        }
        $user = self::user();
        if ($user === null) {
            return true; // Windows: the temp folder is the user's own already, and files have no owner or mode here
        }
        return fileowner($dir) === $user && ((int) fileperms($dir) & 0022) === 0;
    }

    /** The id of the account this process runs as, or null where there is none (Windows). */
    private static function user(): ?int
    {
        static $user = false;
        if ($user !== false) {
            return $user;
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            return $user = null;
        }
        if (function_exists('posix_geteuid')) {
            return $user = posix_geteuid();
        }
        // Without ext-posix: whoever owns a file made now
        $file = tmpfile();
        $owner = $file !== false ? (fstat($file)['uid'] ?? null) : null;
        if ($owner === null) {
            throw new RuntimeException("Can't tell which user PHP runs as: install ext-posix, or make the temp folder writable");
        }
        return $user = $owner;
    }
}
