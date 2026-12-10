<?php

declare(strict_types=1);

namespace Lyn\Ui;

use Closure;
use Lyn\Lyn;
use RuntimeException;

/**
 * Online Component Explorer for GitHub-hosted Lyn UI libraries (default: `lyn-framework/components`).
 *
 * Standard per-component folder convention:
 *
 *     components/<Name>/
 *       component/<Name>.lyn    # installable component source
 *       demo/Demo.lyn           # interactive usage example
 *       docs/README.md          # props, usage & guidelines
 *       faq/FAQ.md              # frequently asked questions
 *
 * Discovery order:
 *  1. `registry.json` at the repo root (supports `file`, `demo`, `docs`, `faq` paths)
 *  2. Automatic fallback to GitHub git-tree API grouping `components/<Name>/{component,demo,docs,faq}/`
 *
 * Security: strictly validates owner/repo, branch, and relative file paths (no traversal, HTTPS GitHub only),
 * rewrites the PHP namespace to match the target project, and compiles with Lyn::compileSource() before writing.
 */
final class RemoteRegistry
{
    public const DEFAULT_REPO = 'lyn-framework/components';
    public const DEFAULT_BRANCH = 'main';
    private const CACHE_TTL = 300; // 5 minutes

    /**
     * Optional injectable HTTP GET fetcher for tests:
     * fn(string $url): array{status: int, body: string}
     */
    private static ?Closure $fetcher = null;

    /**
     * Lists components available in a GitHub repository, including linked demo, docs, and faq files.
     *
     * @return array{
     *     repo: string,
     *     branch: string,
     *     source: string,
     *     empty: bool,
     *     cached: bool,
     *     items: list<array{
     *         name: string,
     *         version: string,
     *         description: string,
     *         category: string,
     *         author: string,
     *         tags: list<string>,
     *         file: string,
     *         demo: ?string,
     *         docs: ?string,
     *         faq: ?string,
     *         kind: string
     *     }>
     * }
     */
    public static function list(
        string $repo = self::DEFAULT_REPO,
        string $branch = self::DEFAULT_BRANCH,
        ?string $cacheDir = null,
        bool $refresh = false,
    ): array {
        $repo = self::validateRepo($repo);
        $branch = self::validateBranch($branch);

        $cacheFile = $cacheDir !== null
            ? rtrim($cacheDir, '/\\') . DIRECTORY_SEPARATOR . 'remote-ui-' . hash('sha256', "{$repo}@{$branch}") . '.json'
            : null;

        if (!$refresh && $cacheFile !== null && is_file($cacheFile)) {
            $age = time() - (int) @filemtime($cacheFile);
            if ($age >= 0 && $age < self::CACHE_TTL) {
                $decoded = json_decode((string) @file_get_contents($cacheFile), true);
                if (is_array($decoded) && isset($decoded['items'])) {
                    $decoded['cached'] = true;
                    return $decoded;
                }
            }
        }

        // 1. Try registry.json at repo root
        $regUrl = "https://raw.githubusercontent.com/{$repo}/{$branch}/registry.json";
        $regResp = self::fetch($regUrl);
        if ($regResp['status'] === 200) {
            $data = json_decode($regResp['body'], true);
            if (is_array($data)) {
                $rawItems = isset($data['components']) && is_array($data['components']) ? $data['components'] : (array_is_list($data) ? $data : []);
                $items = [];
                foreach ($rawItems as $entry) {
                    if (!is_array($entry) || empty($entry['file']) || !is_string($entry['file'])) {
                        continue;
                    }
                    $file = ltrim($entry['file'], '/');
                    if (!self::isAllowedComponentFile($file)) {
                        continue;
                    }
                    $demo = isset($entry['demo']) && is_string($entry['demo']) && self::isAllowedAssetFile(ltrim($entry['demo'], '/'))
                        ? ltrim($entry['demo'], '/') : null;
                    $docs = isset($entry['docs']) && is_string($entry['docs']) && self::isAllowedAssetFile(ltrim($entry['docs'], '/'))
                        ? ltrim($entry['docs'], '/') : null;
                    $faq = isset($entry['faq']) && is_string($entry['faq']) && self::isAllowedAssetFile(ltrim($entry['faq'], '/'))
                        ? ltrim($entry['faq'], '/') : null;
                    $image = isset($entry['image']) && is_string($entry['image']) && self::isAllowedImageFile(ltrim($entry['image'], '/'))
                        ? ltrim($entry['image'], '/') : null;
                    $contrib = is_array($entry['contributor'] ?? null) ? $entry['contributor'] : [];
                    $author = (string) ($contrib['name'] ?? $entry['author'] ?? explode('/', $repo)[0]);
                    $rawWebsite = (string) ($contrib['website'] ?? $entry['website'] ?? '');
                    $website = self::sanitizeHttpUrl($rawWebsite);
                    $contributedAt = (string) ($contrib['date'] ?? $entry['contributedAt'] ?? $entry['date'] ?? '');

                    $items[] = [
                        'name' => (string) ($entry['name'] ?? basename($file, str_ends_with($file, '.lyn-ui.json') ? '.lyn-ui.json' : '.lyn')),
                        'version' => (string) ($entry['version'] ?? '1.0.0'),
                        'description' => (string) ($entry['description'] ?? ''),
                        'category' => (string) ($entry['category'] ?? 'General'),
                        'author' => $author,
                        'website' => $website,
                        'contributedAt' => $contributedAt,
                        'tags' => array_values(array_map('strval', is_array($entry['tags'] ?? null) ? $entry['tags'] : [])),
                        'file' => $file,
                        'demo' => $demo,
                        'docs' => $docs,
                        'faq' => $faq,
                        'image' => $image,
                        'imageUrl' => $image !== null ? "https://raw.githubusercontent.com/{$repo}/{$branch}/{$image}" : null,
                        'kind' => str_ends_with($file, '.lyn-ui.json') ? 'bundle' : 'lyn',
                    ];
                }
                $result = self::finalizeResult($repo, $branch, 'registry.json', $items);
                self::writeCache($cacheFile, $result);
                return $result;
            }
        }

        // 2. Fallback: GitHub Git Tree API — groups `components/<Name>/{component,demo,docs,faq}/...`
        $treeUrl = "https://api.github.com/repos/{$repo}/git/trees/{$branch}?recursive=1";
        $treeResp = self::fetch($treeUrl);
        if ($treeResp['status'] === 404 || $treeResp['status'] === 409) {
            $result = self::finalizeResult($repo, $branch, 'github', []);
            self::writeCache($cacheFile, $result);
            return $result;
        }
        if ($treeResp['status'] !== 200) {
            throw new RuntimeException("Could not query GitHub repository {$repo} (HTTP {$treeResp['status']})");
        }

        $treeData = json_decode($treeResp['body'], true);
        $blobs = [];
        foreach (($treeData['tree'] ?? []) as $node) {
            if (is_array($node) && ($node['type'] ?? '') === 'blob' && is_string($node['path'] ?? null)) {
                $blobs[] = $node['path'];
            }
        }

        // Group structured component directories:
        //   components/<Category>/<Name>/{component,demo,docs,faq}/...
        //   components/<Name>/{component,demo,docs,faq}/...
        $grouped = [];
        $standalone = [];
        foreach ($blobs as $path) {
            if (preg_match('#^components/([A-Za-z0-9_-]+)/([A-Za-z0-9_-]+)/(component|demo|docs|faq|preview)/(.+)$#', $path, $m) === 1) {
                $category = ucwords(str_replace(['-', '_'], ' ', $m[1]));
                $compName = $m[2];
                $section = $m[3];
                $key = "{$category}/{$compName}";
                $grouped[$key] ??= ['name' => $compName, 'category' => $category, 'file' => null, 'demo' => null, 'docs' => null, 'faq' => null, 'image' => null];
                if ($section === 'component' && self::isAllowedComponentFile($path) && $grouped[$key]['file'] === null) {
                    $grouped[$key]['file'] = $path;
                } elseif ($section === 'demo' && self::isAllowedAssetFile($path) && $grouped[$key]['demo'] === null) {
                    $grouped[$key]['demo'] = $path;
                } elseif ($section === 'docs' && self::isAllowedAssetFile($path) && $grouped[$key]['docs'] === null) {
                    $grouped[$key]['docs'] = $path;
                } elseif ($section === 'faq' && self::isAllowedAssetFile($path) && $grouped[$key]['faq'] === null) {
                    $grouped[$key]['faq'] = $path;
                } elseif ($section === 'preview' && self::isAllowedImageFile($path) && $grouped[$key]['image'] === null) {
                    $grouped[$key]['image'] = $path;
                }
                continue;
            }
            if (preg_match('#^(?:components/)?([A-Za-z0-9_-]+)/(component|demo|docs|faq|preview)/(.+)$#', $path, $m) === 1) {
                $compName = $m[1];
                $section = $m[2];
                $grouped[$compName] ??= ['name' => $compName, 'category' => 'Components', 'file' => null, 'demo' => null, 'docs' => null, 'faq' => null, 'image' => null];
                if ($section === 'component' && self::isAllowedComponentFile($path) && $grouped[$compName]['file'] === null) {
                    $grouped[$compName]['file'] = $path;
                } elseif ($section === 'demo' && self::isAllowedAssetFile($path) && $grouped[$compName]['demo'] === null) {
                    $grouped[$compName]['demo'] = $path;
                } elseif ($section === 'docs' && self::isAllowedAssetFile($path) && $grouped[$compName]['docs'] === null) {
                    $grouped[$compName]['docs'] = $path;
                } elseif ($section === 'faq' && self::isAllowedAssetFile($path) && $grouped[$compName]['faq'] === null) {
                    $grouped[$compName]['faq'] = $path;
                } elseif ($section === 'preview' && self::isAllowedImageFile($path) && $grouped[$compName]['image'] === null) {
                    $grouped[$compName]['image'] = $path;
                }
                continue;
            }
            if (self::isAllowedComponentFile($path)) {
                $standalone[] = $path;
            }
        }

        $items = [];
        foreach ($grouped as $g) {
            if ($g['file'] === null) {
                continue;
            }
            $isBundle = str_ends_with($g['file'], '.lyn-ui.json');
            $tags = [strtolower($g['category']), $isBundle ? 'bundle' : 'lyn'];
            if ($g['demo'] !== null) {
                $tags[] = 'demo';
            }
            if ($g['docs'] !== null) {
                $tags[] = 'docs';
            }
            if ($g['faq'] !== null) {
                $tags[] = 'faq';
            }
            $owner = explode('/', $repo)[0];
            $items[] = [
                'name' => $g['name'],
                'version' => '1.0.0',
                'description' => "Component package from {$repo}",
                'category' => $g['category'],
                'author' => $owner,
                'website' => "https://github.com/{$owner}",
                'contributedAt' => '',
                'tags' => array_values(array_unique($tags)),
                'file' => $g['file'],
                'demo' => $g['demo'],
                'docs' => $g['docs'],
                'faq' => $g['faq'],
                'image' => $g['image'],
                'imageUrl' => $g['image'] !== null ? "https://raw.githubusercontent.com/{$repo}/{$branch}/{$g['image']}" : null,
                'kind' => $isBundle ? 'bundle' : 'lyn',
            ];
        }

        foreach ($standalone as $file) {
            $isBundle = str_ends_with($file, '.lyn-ui.json');
            $baseName = basename($file, $isBundle ? '.lyn-ui.json' : '.lyn');
            $dir = dirname($file);
            $category = ($dir === '.' || $dir === '') ? 'General' : ucfirst(basename($dir));
            $items[] = [
                'name' => $baseName,
                'version' => '1.0.0',
                'description' => "Component from {$repo} ({$file})",
                'category' => $category,
                'author' => explode('/', $repo)[0],
                'tags' => [strtolower($category), $isBundle ? 'bundle' : 'lyn'],
                'file' => $file,
                'demo' => null,
                'docs' => null,
                'faq' => null,
                'kind' => $isBundle ? 'bundle' : 'lyn',
            ];
        }

        $result = self::finalizeResult($repo, $branch, 'github-tree', $items);
        self::writeCache($cacheFile, $result);
        return $result;
    }

    /**
     * Computes sorted unique categories and tags across all discovered items.
     *
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function finalizeResult(string $repo, string $branch, string $source, array $items): array
    {
        $categories = [];
        $tags = [];
        foreach ($items as $it) {
            $cat = (string) ($it['category'] ?? 'General');
            if ($cat !== '') {
                $categories[$cat] = true;
            }
            foreach (($it['tags'] ?? []) as $t) {
                $t = strtolower(trim((string) $t));
                if ($t !== '') {
                    $tags[$t] = true;
                }
            }
        }
        $catList = array_keys($categories);
        sort($catList);
        $tagList = array_keys($tags);
        sort($tagList);

        return [
            'repo' => $repo,
            'branch' => $branch,
            'source' => $source,
            'empty' => $items === [],
            'cached' => false,
            'categories' => $catList,
            'tags' => $tagList,
            'items' => $items,
        ];
    }

    /**
     * Fetches the raw source of a remote component, demo, docs, or faq file for previewing.
     *
     * @return array{file: string, kind: string, source: string, bundle: ?array<string, mixed>}
     */
    public static function preview(string $file, string $repo = self::DEFAULT_REPO, string $branch = self::DEFAULT_BRANCH): array
    {
        $repo = self::validateRepo($repo);
        $branch = self::validateBranch($branch);
        $file = ltrim($file, '/');
        if (!self::isAllowedAssetFile($file)) {
            throw new RuntimeException("Invalid remote component file path: '{$file}'");
        }

        $url = "https://raw.githubusercontent.com/{$repo}/{$branch}/{$file}";
        $resp = self::fetch($url);
        if ($resp['status'] >= 500) {
            // Fallback to GitHub Contents API when raw.githubusercontent.com CDN returns a transient 5xx
            $apiUrl = "https://api.github.com/repos/{$repo}/contents/{$file}?ref=" . rawurlencode($branch);
            $apiResp = self::fetch($apiUrl);
            if ($apiResp['status'] === 200) {
                $decoded = json_decode($apiResp['body'], true);
                if (is_array($decoded) && isset($decoded['content']) && is_string($decoded['content'])) {
                    $raw = base64_decode($decoded['content'], true);
                    if ($raw !== false) {
                        $resp = ['status' => 200, 'body' => $raw];
                    }
                }
            }
        }
        if ($resp['status'] !== 200) {
            throw new RuntimeException("Could not fetch {$file} from {$repo} (HTTP {$resp['status']})");
        }

        if (str_ends_with($file, '.lyn-ui.json')) {
            $bundle = json_decode($resp['body'], true);
            $src = is_array($bundle) && is_string($bundle['source'] ?? null) ? $bundle['source'] : $resp['body'];
            return ['file' => $file, 'kind' => 'bundle', 'source' => $src, 'bundle' => is_array($bundle) ? $bundle : null];
        }

        $kind = str_ends_with($file, '.md') ? 'markdown' : 'lyn';
        return ['file' => $file, 'kind' => $kind, 'source' => $resp['body'], 'bundle' => null];
    }

    /**
     * Downloads, compiles/verifies, rewrites namespace, and installs a remote component into $destDir.
     */
    public static function install(
        string $file,
        string $destDir,
        string $namespace = 'App\\Ui\\Components',
        string $repo = self::DEFAULT_REPO,
        string $branch = self::DEFAULT_BRANCH,
        bool $overwrite = false,
    ): string {
        $file = ltrim($file, '/');
        if (!self::isAllowedComponentFile($file)) {
            throw new RuntimeException("Only .lyn or .lyn-ui.json component files can be installed: '{$file}'");
        }
        $preview = self::preview($file, $repo, $branch);

        if ($preview['kind'] === 'bundle') {
            $rawJson = $preview['bundle'] !== null ? json_encode($preview['bundle'], JSON_THROW_ON_ERROR) : $preview['source'];
            return UiKit::install($rawJson, $destDir, $namespace, $overwrite);
        }

        $name = ucfirst(preg_replace('/[^A-Za-z0-9_]/', '', basename($file, '.lyn')) ?? '');
        if ($name === '' || !ctype_alpha($name[0])) {
            throw new RuntimeException("Invalid component filename: '{$file}'");
        }

        $ns = trim($namespace, '\\');
        $source = $preview['source'];
        if (preg_match('/^\s*namespace\s+[^;]+;/m', $source) === 1) {
            $rewritten = (string) preg_replace('/^\s*namespace\s+[^;]+;/m', "namespace {$ns};", $source, 1);
        } else {
            $rewritten = (string) preg_replace('/^<\?php\s*/', "<?php\n\nnamespace {$ns};\n\n", $source, 1);
        }

        // Verify the remote component compiles cleanly before writing to disk
        Lyn::compileSource($rewritten, "{$name}.lyn");

        if (!is_dir($destDir)) {
            mkdir($destDir, 0775, true);
        }
        $path = rtrim($destDir, '/\\') . DIRECTORY_SEPARATOR . $name . '.lyn';
        if (is_file($path) && !$overwrite) {
            throw new RuntimeException("Component already exists: {$path} (pass force to overwrite)");
        }
        file_put_contents($path, $rewritten);
        return $path;
    }

    /** @param (callable(string $url): array{status: int, body: string})|null $fetcher */
    public static function setFetcher(?callable $fetcher): void
    {
        self::$fetcher = $fetcher !== null ? Closure::fromCallable($fetcher) : null;
    }

    public static function reset(): void
    {
        self::$fetcher = null;
    }

    private static function validateRepo(string $repo): string
    {
        $repo = trim($repo);
        if (preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo) !== 1) {
            throw new RuntimeException("Invalid GitHub repository format '{$repo}' (expected owner/repo)");
        }
        return $repo;
    }

    private static function validateBranch(string $branch): string
    {
        $branch = trim($branch);
        if ($branch === '' || str_contains($branch, '..') || preg_match('#^[A-Za-z0-9_./-]+$#', $branch) !== 1) {
            throw new RuntimeException("Invalid branch name: '{$branch}'");
        }
        return $branch;
    }

    private static function isAllowedComponentFile(string $file): bool
    {
        if ($file === '' || str_starts_with($file, '/') || str_contains($file, '..') || str_contains($file, '\\')) {
            return false;
        }
        return str_ends_with($file, '.lyn') || str_ends_with($file, '.lyn-ui.json');
    }

    private static function isAllowedAssetFile(string $file): bool
    {
        if ($file === '' || str_starts_with($file, '/') || str_contains($file, '..') || str_contains($file, '\\')) {
            return false;
        }
        return str_ends_with($file, '.lyn') || str_ends_with($file, '.lyn-ui.json') || str_ends_with($file, '.md');
    }

    private static function isAllowedImageFile(string $file): bool
    {
        if ($file === '' || str_starts_with($file, '/') || str_contains($file, '..') || str_contains($file, '\\')) {
            return false;
        }
        return (bool) preg_match('/\.(svg|png|jpe?g|webp)$/i', $file);
    }

    private static function sanitizeHttpUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        if (filter_var($url, FILTER_VALIDATE_URL) === false || preg_match('#^https?://#i', $url) !== 1) {
            return null;
        }
        return $url;
    }

    /** @return array{status: int, body: string} */
    private static function fetch(string $url): array
    {
        if (self::$fetcher !== null) {
            return (self::$fetcher)($url);
        }
        $last = ['status' => 503, 'body' => ''];
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $ctx = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => "User-Agent: lyn-studio\r\nAccept: application/vnd.github+json\r\n",
                    'timeout' => 8,
                    'ignore_errors' => true,
                ],
            ]);
            $fp = @fopen($url, 'rb', false, $ctx);
            if ($fp === false) {
                if ($attempt < 3) {
                    usleep(150000 * $attempt);
                    continue;
                }
                throw new RuntimeException("Failed to fetch {$url}");
            }
            try {
                $body = (string) stream_get_contents($fp);
                $meta = stream_get_meta_data($fp);
            } finally {
                fclose($fp);
            }
            $status = 200;
            foreach (($meta['wrapper_data'] ?? []) as $line) {
                if (is_string($line) && preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m) === 1) {
                    $status = (int) $m[1];
                }
            }
            $last = ['status' => $status, 'body' => $body];
            if (!in_array($status, [502, 503, 504], true)) {
                return $last;
            }
            if ($attempt < 3) {
                usleep(150000 * $attempt);
            }
        }
        return $last;
    }

    /** @param array<string, mixed> $result */
    private static function writeCache(?string $cacheFile, array $result): void
    {
        if ($cacheFile === null) {
            return;
        }
        $dir = dirname($cacheFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($cacheFile, json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
}
