<?php

declare(strict_types=1);

namespace Lyn\Dev;

use FilesystemIterator;
use Lyn\Http\Response;
use Lyn\Integration\Islands;
use Lyn\Project;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Hot reloading for development. The browser asks GET /_lyn/hmr for a fingerprint of the sources about twice
 * a second; when the .lyn fingerprint changes it fetches the page again and swaps it in, keeping each
 * island's state, the page's context values and the scroll position. When only stylesheets change, it reloads
 * them alone. Polling (rather than a socket) works with PHP's single-threaded built-in server.
 *
 * Never enable it in production: the fingerprint costs a directory scan per request.
 */
final class Hmr
{
    public const PATH = '/_lyn/hmr';

    /** Directories with many files that never hold sources or the stylesheets worth watching. */
    private const SKIP_DIRS = ['node_modules', 'vendor', '.git', 'storage'];

    private const MAX_FILES = 5000;

    /**
     * @param Project|string $source the project, or a single .lyn file
     * @param string|null $publicDir where the stylesheets the pages link to live
     * @param list<string> $templateDirs other templates whose changes reload the page (Blade views)
     */
    public function __construct(
        private readonly Project|string $source,
        private readonly ?string $publicDir = null,
        private readonly array $templateDirs = [],
    ) {
    }

    /** @return array{code: string, css: string} */
    public function fingerprint(): array
    {
        $code = [];
        if ($this->source instanceof Project) {
            foreach (array_keys($this->source->sources()) as $root) {
                is_dir($root) ? $this->scan($root, ['lyn'], $code) : $this->stat($root, $code);
            }
        } else {
            $this->stat($this->source, $code);
        }
        foreach ($this->templateDirs as $dir) {
            if (is_dir($dir)) {
                $this->scan($dir, ['php'], $code);
            }
        }
        $this->stat(Islands::runtimePath(), $code);

        $css = [];
        if ($this->publicDir !== null && is_dir($this->publicDir)) {
            $this->scan($this->publicDir, ['css'], $css);
        }

        return ['code' => self::hash($code), 'css' => self::hash($css)];
    }

    public function response(): Response
    {
        return new Response(200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], (string) json_encode($this->fingerprint()));
    }

    /**
     * @param list<string> $extensions
     * @param list<string> $out
     */
    private function scan(string $dir, array $extensions, array &$out): void
    {
        $iterator = new RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $f): bool => !$f->isDir() || !in_array($f->getFilename(), self::SKIP_DIRS, true),
            ),
        );
        foreach ($iterator as $file) {
            if (count($out) >= self::MAX_FILES) {
                return;
            }
            /** @var \SplFileInfo $file */
            if ($file->isFile() && in_array(strtolower($file->getExtension()), $extensions, true)) {
                $out[] = $file->getPathname() . ':' . $file->getMTime() . ':' . $file->getSize();
            }
        }
    }

    /** @param list<string> $out */
    private function stat(string $path, array &$out): void
    {
        clearstatcache(true, $path);
        $out[] = is_file($path) ? $path . ':' . filemtime($path) . ':' . filesize($path) : $path . ':missing';
    }

    /** @param list<string> $entries */
    private static function hash(array $entries): string
    {
        sort($entries);
        return substr(hash('xxh128', implode("\n", $entries)), 0, 16);
    }
}
