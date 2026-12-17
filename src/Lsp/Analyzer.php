<?php

declare(strict_types=1);

namespace Lyn\Lsp;

use Lyn\Compiler\CompileError;
use Lyn\Lyn;
use Lyn\Project;
use Lyn\Runtime\BrowserFunctions;
use Throwable;

/**
 * Pure-PHP static analysis engine powering the Lyn Language Server (`lyn lsp`).
 *
 * Provides live compiler diagnostics, context-aware completions (components, props, JSX events,
 * Lyn reactive helpers, server functions, and ~80 browser-compiled PHP functions), rich Markdown
 * hover cards, cross-file go-to-definition, and document symbol outlines for `.lyn` files.
 */
final class Analyzer
{
    /** @var array<string, Project> project root => isolated LSP-cache Project */
    private array $projects = [];

    /** @var array<string, array{signature: string, doc: string, snippet?: string, kind: int}> */
    private const BUILTINS = [
        'state' => [
            'signature' => 'state(mixed $initial): mixed',
            'doc' => 'Declares reactive component state. Updating the variable triggers fine-grained browser DOM updates.',
            'snippet' => 'state(${1:0})',
            'kind' => 3, // Function
        ],
        'context' => [
            'signature' => 'context(string $key, mixed $default = null): mixed',
            'doc' => 'Shared reactive state synced across sibling and nested islands on the same page.',
            'snippet' => "context('\${1:key}', \${2:null})",
            'kind' => 3,
        ],
        'live' => [
            'signature' => 'live(mixed $queryOrChannel, mixed $initial = null): mixed',
            'doc' => 'Subscribes a component to realtime database or channel updates. Pass `live(list_items())` to auto-track queried tables, or `live("job:{$id}", job_progress($id))`.',
            'snippet' => 'live(${1:list_items()})',
            'kind' => 3,
        ],
        'call' => [
            'signature' => '[$data, $status, $error, $loading, $run, $progress, $errorData, $code] = call(string|callable $target, ...)',
            'doc' => "Wraps an external HTTP fetch, file upload, browser Promise API, or server action with reactive state, latest-wins race protection, and `AbortController` cleanup.\n\nOptions: `initial:`, `method:`, `headers:`, `body:`, `credentials:`, `lazy:`.",
            'snippet' => '[\$${1:data}, \$${2:status}, \$${3:error}, \$${4:loading}, \$${5:run}] = call(${6:\'/api/items\'}, initial: [])',
            'kind' => 3,
        ],
        'navigate' => [
            'signature' => 'navigate(string $url, bool $replace = false, bool $reload = false, bool $shallow = false, ?string $title = null): void',
            'doc' => 'Navigates to another route (SPA swap by default). Use `shallow: true` to update query/URL state without refetching HTML.',
            'snippet' => "navigate('\${1:/}', shallow: \${2:false})",
            'kind' => 3,
        ],
        'validate' => [
            'signature' => 'validate(array $data, array $rules, array $messages = []): array',
            'doc' => 'Validates input against pipe-delimited rules (`required`, `email`, `integer`, `numeric`, `min:`, `max:`, `in:`, `regex:`, etc.) and returns sanitized fields or throws `ValidationError`.',
            'snippet' => "validate(\$data, ['\${1:field}' => '\${2:required}'])",
            'kind' => 3,
        ],
        'dispatch' => [
            'signature' => 'dispatch(string $handler, array $payload = [], string $queue = \'default\', int $delay = 0, int $maxAttempts = 3): int',
            'doc' => 'Enqueues a durable background job on `Lyn\\Queue\\Queue` and returns the job ID.',
            'snippet' => "dispatch('\${1:job_name}', [\${2}])",
            'kind' => 3,
        ],
        'job_progress' => [
            'signature' => 'job_progress(int $jobId): ?array',
            'doc' => 'Returns the live progress payload (`status`, `progress`, `step`, `result`, `error`) for a queued job.',
            'snippet' => 'job_progress(${1:$jobId})',
            'kind' => 3,
        ],
        'z_index' => [
            'signature' => 'z_index(string $layer, int $offset = 0): int',
            'doc' => 'Returns the managed z-index value for a named UI layer (`base`, `dropdown`, `sticky`, `overlay`, `modal`, `popover`, `toast`, `tooltip`).',
            'snippet' => "z_index('\${1|modal,drawer,popover,toast,tooltip,dropdown,overlay|}')",
            'kind' => 3,
        ],
        'z_index_next' => [
            'signature' => 'z_index_next(string $layer): int',
            'doc' => 'Allocates the next stacked z-index above active instances in `$layer` (pair with `z_index_release()`).',
            'snippet' => "z_index_next('\${1:modal}')",
            'kind' => 3,
        ],
        'z_index_release' => [
            'signature' => 'z_index_release(string $layer, int $value): void',
            'doc' => 'Releases a z-index slot previously allocated by `z_index_next()`.',
            'snippet' => "z_index_release('\${1:modal}', \${2:\$z})",
            'kind' => 3,
        ],
        'is_allowed' => [
            'signature' => 'is_allowed(string $permission): bool',
            'doc' => 'Checks whether the current user holds the granular Permission Object `$permission` (works in PHP SSR and reactive browser JS).',
            'snippet' => "is_allowed('\${1:tasks.create}')",
            'kind' => 3,
        ],
        'isAllowed' => [
            'signature' => 'isAllowed(string $permission): bool',
            'doc' => 'CamelCase alias for `is_allowed()`: checks whether the current user holds the granular Permission Object `$permission`.',
            'snippet' => "isAllowed('\${1:tasks.create}')",
            'kind' => 3,
        ],
    ];

    /** @var array<string, array{signature: string, doc: string, snippet: string}> */
    private const PAGE_METHODS = [
        'title' => [
            'signature' => 'Page::title(string $title): void',
            'doc' => 'Sets `<title>` during SSR and updates `document.title` reactively whenever referenced state changes.',
            'snippet' => "title('\${1:Page Title}')",
        ],
        'head' => [
            'signature' => 'Page::head(string $html): void',
            'doc' => 'Injects raw `<meta>`, `<link>`, or `<style>` tags into `<head>` during SSR and updates/removes them reactively.',
            'snippet' => "head('<meta name=\"\${1:description}\" content=\"\${2}\">')",
        ],
        'path' => [
            'signature' => 'Page::path(): string',
            'doc' => 'Returns the current URL pathname (SSR + reactive on SPA navigation).',
            'snippet' => 'path()',
        ],
        'redirect' => [
            'signature' => 'Page::redirect(string $url, int $status = 302): never',
            'doc' => 'Redirects during SSR (HTTP 302/301) or reactively in the browser via `navigate($url, replace: true)`.',
            'snippet' => "redirect('\${1:/login}')",
        ],
    ];

    /** @var list<string> */
    private const HTML_TAGS = [
        'div', 'section', 'article', 'main', 'header', 'footer', 'nav', 'aside',
        'h1', 'h2', 'h3', 'h4', 'p', 'span', 'a', 'button', 'form', 'input',
        'textarea', 'select', 'option', 'label', 'table', 'thead', 'tbody',
        'tr', 'th', 'td', 'ul', 'ol', 'li', 'img', 'pre', 'code', 'strong', 'em',
    ];

    /** @var list<string> */
    private const JSX_EVENTS = [
        'onClick', 'onInput', 'onChange', 'onSubmit', 'onKeyDown', 'onKeyUp',
        'onFocus', 'onBlur', 'onMouseEnter', 'onMouseLeave', 'onMount',
    ];

    public function __construct(
        private readonly bool $enablePhpLint = false,
    ) {
    }

    /**
     * Converts a `file://` URI into a filesystem path (or returns null for non-file URIs).
     */
    public static function uriToPath(string $uri): ?string
    {
        if (!str_starts_with($uri, 'file://')) {
            return null;
        }
        $path = rawurldecode(substr($uri, 7));
        // Windows `/C:/...` -> `C:/...`
        if (preg_match('#^/[A-Za-z]:/#', $path) === 1) {
            $path = substr($path, 1);
        }
        return $path;
    }

    /**
     * Converts a filesystem path into a canonical `file://` URI.
     */
    public static function pathToUri(string $path): string
    {
        $norm = str_replace('\\', '/', $path);
        if (preg_match('#^[A-Za-z]:/#', $norm) === 1) {
            $norm = '/' . $norm;
        }
        $segments = array_map(
            static fn (string $s): string => rawurlencode($s),
            explode('/', $norm),
        );
        // Preserve Windows drive colon `C:`
        if (isset($segments[1]) && preg_match('/^[A-Za-z]%3A$/', $segments[1]) === 1) {
            $segments[1] = substr($segments[1], 0, 1) . ':';
        }
        return 'file://' . implode('/', $segments);
    }

    /**
     * Converts a UTF-8 byte offset in `$text` to an LSP `{line, character}` (UTF-16 code units).
     *
     * @return array{line: int, character: int}
     */
    public static function offsetToPosition(string $text, int $byteOffset): array
    {
        $clamped = max(0, min($byteOffset, strlen($text)));
        $prefix = substr($text, 0, $clamped);
        $line = substr_count($prefix, "\n");
        $lastNl = strrpos($prefix, "\n");
        $lineSlice = $lastNl === false ? $prefix : substr($prefix, $lastNl + 1);
        $utf16 = (int) (strlen((string) mb_convert_encoding($lineSlice, 'UTF-16LE', 'UTF-8')) / 2);
        return ['line' => $line, 'character' => $utf16];
    }

    /**
     * Converts an LSP `{line, character}` (UTF-16) into a UTF-8 byte offset in `$text`.
     */
    public static function positionToOffset(string $text, int $line, int $character): int
    {
        $lines = explode("\n", $text);
        $line = max(0, min($line, count($lines) - 1));
        $offset = 0;
        for ($i = 0; $i < $line; $i++) {
            $offset += strlen($lines[$i]) + 1;
        }
        $lineStr = $lines[$line];
        $utf16 = (string) mb_convert_encoding($lineStr, 'UTF-16LE', 'UTF-8');
        $charClamped = max(0, min($character, (int) (strlen($utf16) / 2)));
        $prefixUtf8 = (string) mb_convert_encoding(substr($utf16, 0, $charClamped * 2), 'UTF-8', 'UTF-16LE');
        return $offset + strlen($prefixUtf8);
    }

    /**
     * Compiles `$text` (against its enclosing Lyn project if found) and returns LSP Diagnostics.
     *
     * @return list<array<string, mixed>>
     */
    public function diagnostics(string $uri, string $text): array
    {
        $path = self::uriToPath($uri);
        $project = $path !== null ? $this->locateProject($path) : null;

        try {
            $compiled = $project !== null && $path !== null
                ? $project->compileFile($path, $text)
                : Lyn::compileSource($text, $path ?? 'memory.lyn');

            if ($this->enablePhpLint) {
                [$lintErr, $lintLine] = $this->phpLint($compiled->phpCode);
                if ($lintErr !== null) {
                    $lineIdx = max(0, ($lintLine ?? 1) - 1);
                    return [[
                        'range' => [
                            'start' => ['line' => $lineIdx, 'character' => 0],
                            'end' => ['line' => $lineIdx, 'character' => 120],
                        ],
                        'severity' => 1,
                        'source' => 'lyn',
                        'message' => 'PHP syntax: ' . $lintErr,
                    ]];
                }
            }
            return [];
        } catch (CompileError $e) {
            $start = $e->offset !== null ? self::offsetToPosition($text, $e->offset) : ['line' => 0, 'character' => 0];
            $end = $e->offset !== null
                ? self::offsetToPosition($text, min(strlen($text), $e->offset + max(1, $this->tokenLengthAt($text, $e->offset))))
                : ['line' => 0, 'character' => 1];
            return [[
                'range' => ['start' => $start, 'end' => $end],
                'severity' => 1,
                'source' => 'lyn',
                'message' => $e->reason,
            ]];
        } catch (Throwable $e) {
            return [[
                'range' => [
                    'start' => ['line' => 0, 'character' => 0],
                    'end' => ['line' => 0, 'character' => 1],
                ],
                'severity' => 1,
                'source' => 'lyn',
                'message' => $e->getMessage(),
            ]];
        }
    }

    /**
     * Context-aware completions at `$line:$character`.
     *
     * @return list<array<string, mixed>>
     */
    public function completions(string $uri, string $text, int $line, int $character): array
    {
        $offset = self::positionToOffset($text, $line, $character);
        $before = substr($text, 0, $offset);
        $path = self::uriToPath($uri);
        $project = $path !== null ? $this->locateProject($path) : null;

        // 1. Page:: static methods
        if (preg_match('/\bPage::[A-Za-z_]*$/', $before) === 1) {
            $items = [];
            foreach (self::PAGE_METHODS as $name => $info) {
                $items[] = [
                    'label' => $name,
                    'kind' => 2, // Method
                    'detail' => $info['signature'],
                    'documentation' => ['kind' => 'markdown', 'value' => $info['doc']],
                    'insertText' => $info['snippet'],
                    'insertTextFormat' => 2, // Snippet
                ];
            }
            return $items;
        }

        // 2. JSX tag name right after `<`
        if (preg_match('/<([A-Za-z0-9_\\\\]*)$/', $before) === 1) {
            $items = [];
            foreach ($this->collectComponents($project, $text) as $comp) {
                $short = self::shortName($comp['fqn']);
                $items[] = [
                    'label' => $short,
                    'kind' => 7, // Class/Component
                    'detail' => 'Lyn Component · ' . $comp['fqn'],
                    'insertText' => $short . ' $1/>',
                    'insertTextFormat' => 2,
                ];
            }
            foreach (self::HTML_TAGS as $tag) {
                $items[] = [
                    'label' => $tag,
                    'kind' => 10, // Property/Tag
                    'detail' => 'HTML element',
                    'insertText' => $tag,
                ];
            }
            return $items;
        }

        // 3. Inside an open JSX tag (`<Comp ...` or `<div ...`) -> attributes, props, events
        if (preg_match('/<([A-Za-z_][A-Za-z0-9_\\\\]*)\s+[^<>]*$/', $before, $tagMatch) === 1
            && !str_ends_with(rtrim($before), '{')
        ) {
            $tag = $tagMatch[1];
            $items = [];
            // If PascalCase component, suggest its declared parameters
            if (preg_match('/^[A-Z]/', self::shortName($tag)) === 1 && $project !== null && $path !== null) {
                $sym = $project->lookup($path, $text, $tag);
                if (is_array($sym) && isset($sym['params']) && is_array($sym['params'])) {
                    foreach ($sym['params'] as $p) {
                        $pName = (string) ($p['name'] ?? '');
                        if ($pName === '' || $pName === 'children') {
                            continue;
                        }
                        $type = (string) ($p['type'] ?? 'mixed');
                        $items[] = [
                            'label' => $pName,
                            'kind' => 5, // Field
                            'detail' => "{$type} \${$pName}" . (!empty($p['optional']) ? ' (optional)' : ''),
                            'insertText' => $pName . '={${1}}',
                            'insertTextFormat' => 2,
                        ];
                    }
                }
            }
            foreach (['class', 'id', 'style', 'key', 'href', 'type', 'value', 'placeholder', 'disabled', 'role'] as $attr) {
                $items[] = [
                    'label' => $attr,
                    'kind' => 10,
                    'detail' => 'JSX attribute',
                    'insertText' => $attr . '="${1}"',
                    'insertTextFormat' => 2,
                ];
            }
            foreach (self::JSX_EVENTS as $ev) {
                $items[] = [
                    'label' => $ev,
                    'kind' => 23, // Event
                    'detail' => 'Lyn event handler',
                    'insertText' => $ev . '={() => { ${1} }}',
                    'insertTextFormat' => 2,
                ];
            }
            return $items;
        }

        // 4. General PHP / JSX expression completions
        $items = [];
        foreach (self::BUILTINS as $name => $info) {
            $items[] = [
                'label' => $name,
                'kind' => $info['kind'],
                'detail' => $info['signature'],
                'documentation' => ['kind' => 'markdown', 'value' => $info['doc']],
                'insertText' => $info['snippet'] ?? $name,
                'insertTextFormat' => isset($info['snippet']) ? 2 : 1,
            ];
        }
        $items[] = [
            'label' => 'Page',
            'kind' => 7,
            'detail' => 'Lyn\\Page — reactive title(), head(), path(), redirect()',
            'insertText' => 'Page::',
        ];

        // Server functions & helpers from project
        foreach ($this->collectServerFunctions($project, $text) as $fn) {
            $short = self::shortName($fn['fqn']);
            $items[] = [
                'label' => $short,
                'kind' => 3,
                'detail' => 'Server function · ' . $fn['fqn'],
                'insertText' => $short . '(${1})',
                'insertTextFormat' => 2,
            ];
        }

        // Local variables declared in current file
        if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)\s*=/', $text, $vm)) {
            $seen = [];
            foreach ($vm[1] as $varName) {
                if (isset($seen[$varName])) {
                    continue;
                }
                $seen[$varName] = true;
                $items[] = [
                    'label' => '$' . $varName,
                    'kind' => 6, // Variable
                    'detail' => 'Local variable',
                ];
            }
        }

        // Browser-compiled PHP functions
        foreach (BrowserFunctions::names() as $phpFn) {
            $items[] = [
                'label' => $phpFn,
                'kind' => 3,
                'detail' => 'PHP function (compiled to JS in markup)',
                'insertText' => $phpFn . '(${1})',
                'insertTextFormat' => 2,
            ];
        }

        return $items;
    }

    /**
     * Returns an LSP Hover object `{contents, range}` for the symbol under `$line:$character`.
     *
     * @return array<string, mixed>|null
     */
    public function hover(string $uri, string $text, int $line, int $character): ?array
    {
        $offset = self::positionToOffset($text, $line, $character);
        $word = $this->wordAt($text, $offset);
        if ($word === null) {
            return null;
        }
        $name = $word['text'];
        $range = [
            'start' => self::offsetToPosition($text, $word['start']),
            'end' => self::offsetToPosition($text, $word['end']),
        ];

        // Check `Page::<method>`
        $before = substr($text, 0, $word['start']);
        if (str_ends_with($before, 'Page::') && isset(self::PAGE_METHODS[$name])) {
            $info = self::PAGE_METHODS[$name];
            return [
                'range' => $range,
                'contents' => [
                    'kind' => 'markdown',
                    'value' => "```php\n{$info['signature']}\n```\n\n{$info['doc']}",
                ],
            ];
        }

        // Check Lyn builtins
        if (isset(self::BUILTINS[$name])) {
            $info = self::BUILTINS[$name];
            return [
                'range' => $range,
                'contents' => [
                    'kind' => 'markdown',
                    'value' => "```php\n{$info['signature']}\n```\n\n{$info['doc']}",
                ],
            ];
        }

        // Check project symbol via Project::lookup
        $path = self::uriToPath($uri);
        $project = $path !== null ? $this->locateProject($path) : null;
        if ($project !== null && $path !== null) {
            $sym = $project->lookup($path, $text, $name);
            if (is_array($sym)) {
                $sig = self::formatSignature((string) $sym['fqn'], $sym['params'] ?? []);
                $kindLabel = ($sym['kind'] ?? '') === 'component' ? 'Lyn Component' : 'Lyn Function / Server Action';
                $loc = isset($sym['path'], $sym['line']) ? basename((string) $sym['path']) . ':' . $sym['line'] : '';
                $md = "```php\n{$sig}\n```\n\n**{$kindLabel}**" . ($loc !== '' ? " · `{$loc}`" : '');
                return [
                    'range' => $range,
                    'contents' => ['kind' => 'markdown', 'value' => $md],
                ];
            }
        }

        // Check browser-compiled PHP builtins
        if (in_array($name, BrowserFunctions::names(), true)) {
            return [
                'range' => $range,
                'contents' => [
                    'kind' => 'markdown',
                    'value' => "```php\n{$name}(...)\n```\n\nSupported in both PHP (SSR) and Lyn's browser runtime (auto-bundled only when used).",
                ],
            ];
        }

        return null;
    }

    /**
     * Resolves go-to-definition for `<Component />` tags and function calls across `.lyn` files.
     *
     * @return array<string, mixed>|null
     */
    public function definition(string $uri, string $text, int $line, int $character): ?array
    {
        $offset = self::positionToOffset($text, $line, $character);
        $word = $this->wordAt($text, $offset);
        if ($word === null) {
            return null;
        }
        $path = self::uriToPath($uri);
        $project = $path !== null ? $this->locateProject($path) : null;
        if ($project !== null && $path !== null) {
            $sym = $project->lookup($path, $text, $word['text']);
            if (is_array($sym) && isset($sym['path'], $sym['line'])) {
                $targetLine = max(0, ((int) $sym['line']) - 1);
                return [
                    'uri' => self::pathToUri((string) $sym['path']),
                    'range' => [
                        'start' => ['line' => $targetLine, 'character' => 0],
                        'end' => ['line' => $targetLine, 'character' => 0],
                    ],
                ];
            }
        }

        // Fallback: search for local function declaration in the same file
        $short = self::shortName($word['text']);
        if (preg_match('/\bfunction\s+' . preg_quote($short, '/') . '\s*\(/', $text, $m, PREG_OFFSET_CAPTURE) === 1) {
            $pos = self::offsetToPosition($text, (int) $m[0][1]);
            return [
                'uri' => $uri,
                'range' => ['start' => $pos, 'end' => $pos],
            ];
        }

        return null;
    }

    /**
     * Extracts document symbols (components, functions, endpoints) for the editor outline view.
     *
     * @return list<array<string, mixed>>
     */
    public function documentSymbols(string $text): array
    {
        $symbols = [];
        $pattern = '/(?:#\[Route\(([^)]+)\)\]\s*)?\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(([^)]*)\)/';
        if (preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[2] as $i => [$name, $nameOffset]) {
                $routeAttr = trim((string) ($matches[1][$i][0] ?? ''));
                $params = trim((string) ($matches[3][$i][0] ?? ''));
                $isComp = preg_match('/^[A-Z]/', $name) === 1;
                $start = self::offsetToPosition($text, (int) $matches[0][$i][1]);
                $end = self::offsetToPosition($text, (int) $nameOffset + strlen($name));
                $detail = $routeAttr !== ''
                    ? "Route({$routeAttr})"
                    : ($isComp ? "Component({$params})" : "({$params})");
                $symbols[] = [
                    'name' => $name,
                    'detail' => $detail,
                    'kind' => $isComp ? 5 : 12, // Class for component, Function for function
                    'range' => ['start' => $start, 'end' => $end],
                    'selectionRange' => ['start' => self::offsetToPosition($text, (int) $nameOffset), 'end' => $end],
                ];
            }
        }
        return $symbols;
    }

    private function locateProject(string $filePath): ?Project
    {
        if (!file_exists($filePath) && !is_dir(dirname($filePath))) {
            return null;
        }
        $probeTarget = file_exists($filePath) ? $filePath : dirname($filePath);
        $probe = Project::locate($probeTarget, true);
        if ($probe === null) {
            return null;
        }
        $base = $probe->basePath();
        if (!isset($this->projects[$base])) {
            $cache = \Lyn\Runtime\PrivateDir::temp('lsp') . '/' . substr(sha1($probe->cacheDir()), 0, 12);
            $this->projects[$base] = Project::locate($probeTarget, true, $cache) ?? $probe;
        }
        return $this->projects[$base];
    }

    /**
     * @return list<array{fqn: string}>
     */
    private function collectComponents(?Project $project, string $text): array
    {
        $seen = [];
        $out = [];
        if ($project !== null) {
            try {
                foreach ($project->components() as $fqn => $_meta) {
                    $seen[$fqn] = true;
                    $out[] = ['fqn' => $fqn];
                }
            } catch (Throwable) {
                // ignore broken project scan during edits
            }
        }
        if (preg_match_all('/\bfunction\s+([A-Z][A-Za-z0-9_]*)\s*\(/', $text, $m)) {
            foreach ($m[1] as $name) {
                if (!isset($seen[$name])) {
                    $out[] = ['fqn' => $name];
                }
            }
        }
        return $out;
    }

    /**
     * @return list<array{fqn: string}>
     */
    private function collectServerFunctions(?Project $project, string $text): array
    {
        $seen = [];
        $out = [];
        if ($project !== null) {
            try {
                foreach ($project->serverFunctions() as $fqn => $_meta) {
                    $seen[$fqn] = true;
                    $out[] = ['fqn' => $fqn];
                }
            } catch (Throwable) {
                // ignore broken project scan during edits
            }
        }
        if (preg_match_all('/\bfunction\s+([a-z_][A-Za-z0-9_]*)\s*\(/', $text, $m)) {
            foreach ($m[1] as $name) {
                if (!isset($seen[$name])) {
                    $out[] = ['fqn' => $name];
                }
            }
        }
        return $out;
    }

    /** @return array{text: string, start: int, end: int}|null */
    private function wordAt(string $text, int $offset): ?array
    {
        $len = strlen($text);
        $pos = max(0, min($offset, $len));
        $isWord = static fn (string $c): bool => preg_match('/[A-Za-z0-9_\\\\]/', $c) === 1;

        $start = $pos;
        while ($start > 0 && $isWord($text[$start - 1])) {
            $start--;
        }
        $end = $pos;
        while ($end < $len && $isWord($text[$end])) {
            $end++;
        }
        if ($end <= $start) {
            return null;
        }
        return [
            'text' => substr($text, $start, $end - $start),
            'start' => $start,
            'end' => $end,
        ];
    }

    private function tokenLengthAt(string $text, int $offset): int
    {
        $slice = substr($text, $offset, 64);
        if (preg_match('/^(?:\$?[A-Za-z_][A-Za-z0-9_]*|<\/?[A-Za-z][\w.-]*)/', $slice, $m) === 1) {
            return strlen($m[0]);
        }
        return 1;
    }

    /**
     * @return array{0: ?string, 1: ?int}
     */
    private function phpLint(string $php): array
    {
        $proc = proc_open([PhpCli::binary(), '-l'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return [null, null];
        }
        fwrite($pipes[0], $php);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($proc) === 0) {
            return [null, null];
        }
        return [trim($out), preg_match('/on line (\d+)/', $out, $m) === 1 ? (int) $m[1] : null];
    }

    /** @param list<array<string, mixed>> $params */
    private static function formatSignature(string $fqn, array $params): string
    {
        $parts = [];
        foreach ($params as $p) {
            $s = '';
            if (!empty($p['type'])) {
                $s .= $p['type'] . ' ';
            }
            if (!empty($p['byRef'])) {
                $s .= '&';
            }
            if (!empty($p['variadic'])) {
                $s .= '...';
            }
            $s .= '$' . ($p['name'] ?? 'arg');
            if (!empty($p['optional']) && empty($p['variadic'])) {
                $s .= ' = ...';
            }
            $parts[] = $s;
        }
        return 'function ' . self::shortName($fqn) . '(' . implode(', ', $parts) . ')';
    }

    private static function shortName(string $fqn): string
    {
        $pos = strrpos($fqn, '\\');
        return $pos === false ? $fqn : substr($fqn, $pos + 1);
    }
}
