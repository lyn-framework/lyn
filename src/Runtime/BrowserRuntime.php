<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use InvalidArgumentException;

/**
 * The browser runtime's files, and which of them a page needs.
 *
 *  - runtime/lyn.js is the core every page with islands loads: one file, the same for every page and app,
 *    so browsers cache it once.
 *  - Parts are files of their own, loaded after it with ?part=: nav (navigation on 'spa' pages) and hmr (hot
 *    reloading, development only; it uses nav).
 *  - Modules come inline, in front of the components that use them: blocks (markup built in the browser),
 *    context and server (server function calls). So do the PHP functions those components call
 *    (BrowserFunctions).
 */
final class BrowserRuntime
{
    public const PARTS = ['nav', 'hmr'];
    public const MODULES = ['blocks', 'context', 'server'];

    /** @var array<string, string> module => a pattern compiled component code matches when it needs it */
    private const USES = [
        'blocks' => '/__pe\.(?:h|frag)\(|^  blocks: \{$/m',
        'context' => '/^  context: \{/m',
        'server' => '/__lyn\.callServer\(/',
    ];

    public static function dir(): string
    {
        return dirname(__DIR__, 2) . '/runtime';
    }

    /** The core, a part or a module. */
    public static function path(string $name = 'lyn'): string
    {
        if ($name !== 'lyn' && !in_array($name, self::PARTS, true) && !in_array($name, self::MODULES, true)) {
            throw new InvalidArgumentException("There is no runtime file '{$name}'");
        }
        return self::dir() . '/' . $name . '.js';
    }

    /** The core (null) or a part, as served. */
    public static function source(?string $part = null): string
    {
        return (string) file_get_contents(self::path($part ?? 'lyn'));
    }

    /** Whether ?part= names a part (null: the core). */
    public static function isPart(?string $part): bool
    {
        return $part === null || in_array($part, self::PARTS, true);
    }

    /**
     * The parts a page loads after the core: hmr needs nav.
     *
     * @return list<string>
     */
    public static function parts(bool $spa, bool $hot): array
    {
        return $hot ? ['nav', 'hmr'] : ($spa ? ['nav'] : []);
    }

    /** @return list<string> every file of the runtime, PHP functions included (what its version covers) */
    public static function files(): array
    {
        $files = [self::path()];
        foreach ([...self::PARTS, ...self::MODULES] as $name) {
            $files[] = self::path($name);
        }
        $files[] = BrowserFunctions::path();
        return $files;
    }

    /** @return list<string> the modules $componentJs uses */
    public static function modulesFor(string $componentJs): array
    {
        $used = [];
        foreach (self::USES as $module => $pattern) {
            if (preg_match($pattern, $componentJs)) {
                $used[] = $module;
            }
        }
        return $used;
    }

    /** $componentJs with what it needs from the runtime in front: its modules, then its PHP functions. */
    public static function withComponents(string $componentJs): string
    {
        if ($componentJs === '') {
            return '';
        }
        $code = [];
        foreach (self::modulesFor($componentJs) as $module) {
            $code[] = rtrim(self::module($module));
        }
        $functions = BrowserFunctions::for($componentJs);
        if ($functions !== '') {
            $code[] = $functions;
        }
        $code[] = $componentJs;
        return implode("\n\n", $code);
    }

    /** A module without its comment header (the page carries it on every load). */
    private static function module(string $name): string
    {
        return (string) preg_replace('~\A/\*.*?\*/\s*~s', '', (string) file_get_contents(self::path($name)));
    }

    /**
     * Changes with any runtime file, for cache busting (?v=...) and to tell an open page a new deploy changed
     * the runtime (navigating then loads pages in full).
     *
     * Pages ask for it on every request, and PHP-FPM forgets static variables between requests, so with a
     * $cacheDir the hash is kept in a small PHP file there (served from opcache) and only recomputed when a
     * runtime file's size or modification time changes.
     */
    public static function version(?string $cacheDir = null): string
    {
        static $version = null;
        if ($version !== null) {
            return $version;
        }
        $hash = static function (): string {
            $ctx = hash_init('xxh128');
            foreach (self::files() as $file) {
                hash_update_file($ctx, $file);
            }
            return substr(hash_final($ctx), 0, 12);
        };
        if ($cacheDir === null) {
            return $version = $hash();
        }

        $stamp = '';
        foreach (self::files() as $file) {
            $stamp .= @filemtime($file) . ':' . @filesize($file) . ';';
        }
        $file = $cacheDir . '/runtime-version.php';
        $cached = @include $file;
        if (is_array($cached) && ($cached['stamp'] ?? null) === $stamp && is_string($cached['version'] ?? null)) {
            return $version = $cached['version'];
        }

        $version = $hash();
        if (is_dir($cacheDir) && is_writable($cacheDir)) {
            $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
            $code = "<?php\n\n// Generated by Lyn. Do not edit.\nreturn " . var_export(['stamp' => $stamp, 'version' => $version], true) . ";\n";
            if (@file_put_contents($tmp, $code) !== false && @rename($tmp, $file)) {
                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($file, true);
                }
            } else {
                @unlink($tmp);
            }
        }
        return $version;
    }
}
