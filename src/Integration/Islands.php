<?php

declare(strict_types=1);

namespace Lyn\Integration;

use Closure;
use Lyn\Project;
use Lyn\Runtime\ComponentRegistry;
use Lyn\Runtime\Html;
use Lyn\Runtime\RawHtml;

/**
 * Puts Lyn components into pages rendered by something else (Blade, Twig, plain PHP templates):
 * render() components where they go, then add scripts() at the end of the body, or let inject() do it.
 *
 * One instance serves one request at a time; call reset() at the start of each request (long-running
 * servers such as Octane or RoadRunner reuse the process).
 */
final class Islands
{
    private bool $booted = false;
    private bool $scriptsEmitted = false;

    /**
     * @param string $rpcPath where the browser sends server function calls
     * @param string $runtimeUrl where the browser loads runtime/lyn.js from (null: inline it)
     * @param (Closure(): ?string)|null $nonce the Content-Security-Policy nonce for script tags, if any
     */
    private ?string $hmrUrl = null;

    public function __construct(
        private readonly Project $project,
        private readonly string $rpcPath = '/_lyn/rpc',
        private readonly ?string $runtimeUrl = '/_lyn/lyn.js',
        private readonly ?Closure $nonce = null,
    ) {
    }

    public function project(): Project
    {
        return $this->project;
    }

    /** @param string $idPrefix island ids start with it ('pe-'); give each page render its own to keep them unique */
    public function reset(string $idPrefix = 'pe-'): void
    {
        $this->booted = false;
        $this->scriptsEmitted = false;
        ComponentRegistry::resetRenderSession($idPrefix);
    }

    /** The Content-Security-Policy nonce for this request, if one is configured. */
    public function nonce(): ?string
    {
        $nonce = $this->nonce !== null ? ($this->nonce)() : null;
        return $nonce === '' ? null : $nonce;
    }

    /** Turns on hot reloading (development only): the browser polls this URL for source changes. */
    public function hmr(?string $url): self
    {
        $this->hmrUrl = $url;
        return $this;
    }

    public function hmrUrl(): ?string
    {
        return $this->hmrUrl;
    }

    public function rpcPath(): string
    {
        return $this->rpcPath;
    }

    /**
     * Renders a component. $component is its fully qualified name, or a short name only one component has.
     */
    public function render(string $component, array $props = [], mixed $children = null): RawHtml
    {
        $this->boot();
        return ComponentRegistry::render($this->project->resolveComponentName($component), $props, $children);
    }

    /** Whether interactive components were rendered and their scripts are not on the page yet. */
    public function needsScripts(): bool
    {
        return !$this->scriptsEmitted && ComponentRegistry::collectScripts() !== '';
    }

    /**
     * The script tags for the interactive components rendered so far ('' if there are none): the runtime,
     * then the components. Put it before </body>, after every component. With $always, the runtime is
     * included even without interactive components (pages navigating in the browser need it).
     */
    public function scripts(?string $nonce = null, bool $always = false): string
    {
        $componentJs = ComponentRegistry::collectScripts();
        $this->scriptsEmitted = true;
        if ($componentJs === '' && !$always) {
            return '';
        }

        $nonce ??= $this->nonce();
        $nonceAttr = $nonce !== null && $nonce !== '' ? ' nonce="' . Html::escape($nonce) . '"' : '';

        if ($this->runtimeUrl === null) {
            $runtime = '<script data-lyn-runtime' . $nonceAttr . ">\n" . self::safeInline(self::runtimeSource()) . "\n</script>";
        } else {
            $separator = str_contains($this->runtimeUrl, '?') ? '&' : '?';
            $runtime = '<script data-lyn-runtime src="' . Html::escape($this->runtimeUrl . $separator . 'v=' . self::runtimeVersion($this->project->cacheDir())) . '"' . $nonceAttr . '></script>';
        }

        $config = 'window.__lyn && (window.__lyn.rpcUrl = ' . json_encode($this->rpcPath, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ");\n";
        if ($this->hmrUrl !== null) {
            $config .= 'window.__lyn && window.__lyn.hot(' . json_encode($this->hmrUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ");\n";
        }
        return $runtime . "\n<script data-lyn-components" . $nonceAttr . ">\n" . $config . self::safeInline($componentJs) . "\n</script>\n";
    }

    /**
     * Adds scripts() to an HTML document before </body> if components need them and they're not there yet.
     */
    public function inject(string $html): string
    {
        if (!$this->needsScripts()) {
            return $html;
        }
        $scripts = $this->scripts();
        $pos = strripos($html, '</body>');
        return $pos === false ? $html . $scripts : substr($html, 0, $pos) . $scripts . substr($html, $pos);
    }

    public static function runtimeSource(): string
    {
        return (string) file_get_contents(self::runtimePath());
    }

    public static function runtimePath(): string
    {
        return dirname(__DIR__, 2) . '/runtime/lyn.js';
    }

    /**
     * Changes with the runtime's contents, for cache busting (?v=...).
     *
     * Pages ask for it on every request, and PHP-FPM forgets static variables between requests, so with a
     * $cacheDir the hash is kept in a small PHP file there (served from opcache) and only recomputed when the
     * runtime file's size or modification time changes.
     */
    public static function runtimeVersion(?string $cacheDir = null): string
    {
        static $version = null;
        if ($version !== null) {
            return $version;
        }
        $path = self::runtimePath();
        if ($cacheDir === null) {
            return $version = substr(hash_file('xxh128', $path), 0, 12);
        }

        $stamp = @filemtime($path) . ':' . @filesize($path);
        $file = $cacheDir . '/runtime-version.php';
        $cached = @include $file;
        if (is_array($cached) && ($cached['stamp'] ?? null) === $stamp && is_string($cached['version'] ?? null)) {
            return $version = $cached['version'];
        }

        $version = substr(hash_file('xxh128', $path), 0, 12);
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

    /** Brings the project up to date once per request (reset() starts a new one). */
    public function boot(): void
    {
        if (!$this->booted) {
            $this->project->boot();
            $this->booted = true;
        }
    }

    /** Never let script text end the <script> element early. */
    private static function safeInline(string $js): string
    {
        return str_ireplace(['</script', '<!--'], ['<\/script', '<\!--'], $js);
    }
}
