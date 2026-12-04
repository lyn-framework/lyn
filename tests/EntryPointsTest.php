<?php

declare(strict_types=1);

namespace Lyn\Tests;

use Lyn\Autoloader;
use Lyn\Compiler\CompileError;
use Lyn\Lyn;
use Lyn\Page;
use Lyn\Project;
use Lyn\Route;
use Lyn\Runtime\BrowserFunctions;
use Lyn\Runtime\BrowserRuntime;
use Lyn\Runtime\Loader;

/**
 * The framework's entry points used without the CLI or Http\App: Lyn::compileFile/renderPage/serveRpc/build
 * and their errors, the Page API outside and inside a render, #[Route], the autoloader, and the runtime's files.
 */
final class EntryPointsTest
{
    /** @var list<string> */
    private array $dirs = [];

    public function run(): void
    {
        try {
            $this->testCompileFile();
            $this->testProjectEntryPoints();
            $this->testServeRpcFile();
            $this->testBuildErrors();
            $this->testPage();
            $this->testSmallPieces();
            $this->testBrowserFunctions();
            $this->testRuntimeVersion();
        } finally {
            Loader::use(null);
            foreach ($this->dirs as $dir) {
                @chmod($dir, 0777);
                self::rmdir($dir);
            }
        }
    }

    private function testCompileFile(): void
    {
        $dir = $this->tempDir();
        Assert::throws(fn () => Lyn::compileFile("{$dir}/missing.lyn"), "Lyn source file not found: {$dir}/missing.lyn");

        file_put_contents("{$dir}/Ok.lyn", "<?php\nnamespace EpC;\nfunction Ok(): mixed { return <p>ok</p>; }\n");
        file_put_contents("{$dir}/file", '');
        Assert::throws(fn () => Lyn::compileFile("{$dir}/Ok.lyn", "{$dir}/file/cache"), "Cannot create the Lyn cache directory {$dir}/file/cache");

        $compiled = Lyn::compileFile("{$dir}/Ok.lyn", "{$dir}/cache");
        Assert::true(str_starts_with($compiled, "{$dir}/cache/Ok.") && is_file($compiled), 'compiled into the cache');
        Assert::same($compiled, Lyn::compileFile("{$dir}/Ok.lyn", "{$dir}/cache"), 'and found there again');

        if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
            return; // file permissions don't stop this process
        }
        // A file that can't be read
        file_put_contents("{$dir}/Locked.lyn", "<?php\nfunction EpLocked(): mixed { return <p>x</p>; }\n");
        chmod("{$dir}/Locked.lyn", 0);
        self::quietly(fn () => Assert::throws(fn () => Lyn::compileFile("{$dir}/Locked.lyn", "{$dir}/cache"), "Unable to read {$dir}/Locked.lyn"));
        chmod("{$dir}/Locked.lyn", 0644);

        // A cache folder that can't be written
        mkdir("{$dir}/readonly");
        chmod("{$dir}/readonly", 0555);
        self::quietly(fn () => Assert::throws(fn () => Lyn::compileFile("{$dir}/Ok.lyn", "{$dir}/readonly"), "Cannot write the compiled file {$dir}/readonly/Ok."));
        Assert::same([], glob("{$dir}/readonly/*") ?: [], 'nothing is left behind');
        chmod("{$dir}/readonly", 0755);
    }

    /** renderPage(), serveRpc() and build() given a Project. */
    private function testProjectEntryPoints(): void
    {
        $dir = $this->tempDir();
        self::write($dir, [
            'ui/App.lyn' => <<<'PHP'
                <?php
                namespace EpL\Ui;
                function greet(string $name): string { return "Hello {$name}"; }
                function App(string $name = 'you'): mixed { $s = state(''); return <div><h1>Hi {$name}</h1><button onClick={() => $s = greet($name)}>{$s}</button></div>; }
                PHP,
        ]);
        $project = new Project(["{$dir}/ui" => 'EpL\Ui'], "{$dir}/cache", $dir);

        $html = Lyn::renderPage($project, 'App', ['name' => 'Ada'], title: 'Entry');
        Assert::contains('<title>Entry</title>', $html);
        Assert::contains('<h1>Hi Ada</h1>', $html, 'the root component by its short name, with props');

        Assert::same('{"ok":false,"error":"Server functions must be called with POST"}', self::serveRpc($project), 'a GET is refused');

        $artifacts = Lyn::build($project, "{$dir}/dist", 'App', title: 'Built');
        Assert::same(['EpL\Ui\greet'], $artifacts['serverFunctions']);
        Assert::contains('<h1>Hi you</h1>', (string) file_get_contents($artifacts['html']));
        Assert::contains('EpL\\\\Ui\\\\App', (string) file_get_contents($artifacts['js']));

        // A project with a problem is not built
        $broken = $this->tempDir();
        self::write($broken, ['ui/App.lyn' => "<?php\nnamespace EpX\\Ui;\nfunction App(): mixed { return <div>; }\n"]);
        try {
            Lyn::build(new Project(["{$broken}/ui" => 'EpX\Ui'], "{$broken}/cache", $broken), "{$broken}/dist");
            Assert::true(false, 'a broken project fails to build');
        } catch (CompileError $e) {
            Assert::contains('ui/App.lyn:3:', $e->getMessage());
        }
        Assert::true(!is_file("{$broken}/dist/index.html"), 'and writes no page');
    }

    private function testServeRpcFile(): void
    {
        $dir = $this->tempDir();
        file_put_contents("{$dir}/rpc.lyn", "<?php\nnamespace EpR;\nfunction ping(): string { return 'pong'; }\nfunction Pinger(): mixed { \$r = state(''); return <button onClick={() => \$r = ping()}>{\$r}</button>; }\n");
        Assert::same('{"ok":false,"error":"Server functions must be called with POST"}', self::serveRpc("{$dir}/rpc.lyn"));
        Assert::true(\Lyn\Runtime\ServerRegistry::has('EpR\ping'), 'the file is loaded, registering its server functions');
    }

    private function testBuildErrors(): void
    {
        $dir = $this->tempDir();
        file_put_contents("{$dir}/file", '');
        Assert::throws(fn () => Lyn::build("{$dir}/app.lyn", "{$dir}/file/dist"), "Cannot create the output directory {$dir}/file/dist");

        self::quietly(fn () => Assert::throws(fn () => Lyn::build("{$dir}/missing.lyn", "{$dir}/dist"), "Unable to read {$dir}/missing.lyn"));

        file_put_contents("{$dir}/broken.lyn", "<?php\nfunction EpBroken(): mixed { return <div>; }\n");
        Assert::throws(fn () => Lyn::build("{$dir}/broken.lyn", "{$dir}/dist"), "{$dir}/broken.lyn:2:");

        // The runtime can't be copied: lyn.js is taken by a folder
        file_put_contents("{$dir}/app.lyn", "<?php\nnamespace EpB;\nfunction App(): mixed { return <p>built</p>; }\n");
        mkdir("{$dir}/dist/lyn.js", 0777, true);
        self::quietly(fn () => Assert::throws(fn () => Lyn::build("{$dir}/app.lyn", "{$dir}/dist", 'EpB\App'), "Cannot copy the Lyn runtime to {$dir}/dist/lyn.js"));
    }

    private function testPage(): void
    {
        Assert::throws(fn () => Page::status(99), 'Invalid HTTP status 99');
        Assert::throws(fn () => Page::status(600), 'Invalid HTTP status 600');
        Assert::throws(fn () => Page::url('Index'), 'Page::url() works while a page renders');

        $dir = $this->tempDir();
        self::write($dir, [
            'ui/Pages/Index.lyn' => "<?php\nnamespace EpP\\Ui\\Pages;\nfunction Index(): mixed { return <h1>home</h1>; }\n",
            'ui/Pages/Shop/Item.lyn' => "<?php\nnamespace EpP\\Ui\\Pages\\Shop;\nfunction Item(int \$id = 0): mixed { return <p>{\$id}</p>; }\n",
            'ui/Pages/Blog/Item.lyn' => "<?php\nnamespace EpP\\Ui\\Pages\\Blog;\nfunction Item(): mixed { return <p>post</p>; }\n",
            'ui/Account/Profile.lyn' => "<?php\nnamespace EpP\\Ui\\Account;\nuse Lyn\\Route;\n#[Route('/u/{id}')]\nfunction Profile(int \$id): mixed { return <p>{\$id}</p>; }\n",
        ]);
        $project = new Project(["{$dir}/ui" => 'EpP\Ui'], "{$dir}/cache", $dir);
        $project->refresh();

        // Outside a component (no namespace to look in first): full names, or a short name only one page has
        Page::begin($project->routes(), '/');
        try {
            Assert::same('/', Page::url('\EpP\Ui\Pages\Index'));
            Assert::same('/u/7', Page::url('Profile', ['id' => 7]));
            Assert::same('/u/7', Page::url('profile', ['id' => 7]), 'names are case-insensitive, like PHP functions');
            Assert::same('/shop/item?id=2', Page::url('EpP\Ui\Pages\Shop\Item', ['id' => 2]));
            Assert::throws(fn () => Page::url('Item'), 'Several pages are named Item: EpP\Ui\Pages\Blog\Item, EpP\Ui\Pages\Shop\Item. Use the full name');
            Assert::throws(fn () => Page::url('Nowhere'), "<Nowhere> is not a page: put it in the pages folder or give it #[Route('/path')]");
            Assert::throws(fn () => Page::url('Pages\Index'), '<Pages\Index> is not a page', 'a partial name is not looked up by its last part');
            Page::status(201);
        } finally {
            $end = Page::end();
        }
        Assert::same(201, $end['status']);
        Assert::throws(fn () => Page::url('Profile', ['id' => 1]), 'works while a page renders', 'end() forgets the routes');
    }

    private function testSmallPieces(): void
    {
        $route = new Route('/blog/{slug}');
        Assert::same(['/blog/{slug}', 'GET'], [$route->path, $route->method], 'GET by default');
        Assert::same('POST', (new Route('/api', method: 'POST'))->method);

        $before = count(spl_autoload_functions());
        Autoloader::register();
        Assert::same($before, count(spl_autoload_functions()), 'registering twice adds no second autoloader');

        Assert::throws(fn () => BrowserRuntime::path('evil'), "There is no runtime file 'evil'");
        Assert::same(BrowserRuntime::dir() . '/nav.js', BrowserRuntime::path('nav'));
    }

    private function testBrowserFunctions(): void
    {
        $all = BrowserFunctions::all();
        Assert::true(str_starts_with($all, '__pe.php.extend(('), 'every function, in one extend()');
        foreach (['strlen', 'array_map', 'number_format'] as $name) {
            Assert::true(in_array($name, BrowserFunctions::names(), true), "{$name} is defined");
            Assert::matches('/[{,\s]' . $name . '\s*[:(]/', $all, "{$name} is in it");
        }

        // trim() needs rtrim() and ltrim(): each is sent once
        $code = BrowserFunctions::for('__pe.php.trim(a) + __pe.php.rtrim(b)');
        Assert::same(1, preg_match_all('/[{,\s]rtrim\s*[:(]/', $code), 'rtrim once: ' . $code);
        Assert::matches('/[{,\s]ltrim\s*[:(]/', $code);
        Assert::notContains('strlen', $code, 'and nothing else');

        // A runtime build without (a readable) php.json
        $dir = $this->tempDir();
        file_put_contents("{$dir}/php.json", '{"functions": {}}');
        $parsed = new \ReflectionProperty(BrowserFunctions::class, 'parsed');
        $previous = getenv('LYN_RUNTIME_DIR');
        putenv("LYN_RUNTIME_DIR={$dir}");
        $parsed->setValue(null, null);
        try {
            Assert::throws(fn () => BrowserFunctions::for('__pe.php.strlen(x)'), 'runtime/dist/php.json is missing or broken: run `npm run build`');
        } finally {
            putenv($previous === false ? 'LYN_RUNTIME_DIR' : "LYN_RUNTIME_DIR={$previous}");
            $parsed->setValue(null, null); // read again from the real build
        }
        Assert::contains('strlen', BrowserFunctions::for('__pe.php.strlen(x)'));
    }

    /** The runtime's version, with and without a cache folder to keep it in. */
    private function testRuntimeVersion(): void
    {
        $version = BrowserRuntime::version();
        Assert::matches('/^[0-9a-f]{12}$/', $version);

        // Computed and written to the cache folder...
        $first = $this->tempDir();
        Assert::same($version, BrowserRuntime::version($first));
        $file = "{$first}/runtime-version.php";
        Assert::true(is_file($file), 'kept in the cache folder');
        $kept = include $file;
        Assert::same($version, $kept['version']);

        // ...read from it in a process that hasn't computed it (another folder here)...
        $second = $this->tempDir();
        $stamp = $kept['stamp'];
        file_put_contents("{$second}/runtime-version.php", "<?php\nreturn " . var_export(['stamp' => $stamp, 'version' => 'from-file000'], true) . ";\n");
        Assert::same('from-file000', BrowserRuntime::version($second), 'the kept version is used while the runtime files are unchanged');

        // ...recomputed when the runtime changed (another stamp), and when it can't be written, still returned
        $third = $this->tempDir();
        mkdir("{$third}/runtime-version.php");
        Assert::same($version, BrowserRuntime::version($third), 'a cache folder it cannot write to');
        Assert::same(['runtime-version.php'], array_values(array_diff(scandir($third) ?: [], ['.', '..'])), 'no temporary file is left behind');
    }

    private static function serveRpc(string|Project $source): string
    {
        ob_start();
        try {
            // header() warns under phpdbg (the coverage report), where output has already been sent
            self::quietly(fn () => Lyn::serveRpc($source));
        } finally {
            $out = (string) ob_get_clean();
        }
        return $out;
    }

    /** Runs $fn with PHP's warnings (an unreadable file, a failed copy) silenced: the code under test reports them. */
    private static function quietly(callable $fn): void
    {
        set_error_handler(static fn (): bool => true);
        try {
            $fn();
        } finally {
            restore_error_handler();
        }
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/lyn_entry_' . bin2hex(random_bytes(5));
        mkdir($dir);
        $dir = (string) realpath($dir);
        $this->dirs[] = $dir;
        return $dir;
    }

    /** @param array<string, string> $files */
    private static function write(string $dir, array $files): void
    {
        foreach ($files as $name => $content) {
            if (!is_dir(dirname("{$dir}/{$name}"))) {
                mkdir(dirname("{$dir}/{$name}"), 0777, true);
            }
            file_put_contents("{$dir}/{$name}", $content);
        }
    }

    private static function rmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
