<?php

declare(strict_types=1);

namespace Lyn\Laravel\Console;

use Illuminate\Console\Command;
use Lyn\Dev\Hmr;
use Lyn\Dev\HmrBinary;
use Lyn\Laravel\LynServiceProvider;
use Lyn\Project;

/**
 * php artisan lyn:serve: `php artisan serve` with hot reloads pushed to the browser. The lyn-hmr binary takes
 * the port, streams each saved .lyn file, Blade view or stylesheet to open pages, and passes every other
 * request to Laravel. With --upstream it goes in front of a server already running (Valet, nginx, Sail).
 */
final class ServeCommand extends Command
{
    protected $signature = 'lyn:serve
        {--host=127.0.0.1 : The address the browser connects to}
        {--port=8000 : The port the browser connects to}
        {--upstream= : A server already running the app (host:port or URL), instead of starting php artisan serve}';

    protected $description = 'Serve the application with hot reloads pushed to the browser';

    public function handle(Project $project): int
    {
        $host = (string) $this->option('host');
        $port = (string) $this->option('port');
        $upstream = $this->option('upstream');
        $upstream = is_string($upstream) && $upstream !== '' ? $upstream : null;

        if (!LynServiceProvider::hmrEnabled()) {
            $this->components->warn('Hot reloading is off here: set LYN_HMR=true, or APP_ENV=local with APP_DEBUG=true.');
        }

        $binary = HmrBinary::find();
        if ($binary === null) {
            $this->components->warn('No lyn-hmr binary for this machine, so pages poll for changes. Install it with: php vendor/bin/lyn hmr install');
            if ($upstream !== null) {
                return self::FAILURE;
            }
            return $this->call('serve', ['--host' => $host, '--port' => $port]);
        }

        $server = [];
        if ($upstream === null) {
            $internal = HmrBinary::freePort();
            $upstream = "127.0.0.1:{$internal}";
            $server = [PHP_BINARY, $this->laravel->basePath('artisan'), 'serve', '--host=127.0.0.1', "--port={$internal}"];
        }
        $hmr = new Hmr($project, $this->laravel->publicPath(), [$this->laravel->resourcePath('views')]);

        $this->components->info("Server running on [http://{$host}:{$port}], hot reloads pushed to the browser.");
        $this->line('  <fg=gray>Press Ctrl+C to stop the server</>');
        $this->newLine();

        return HmrBinary::run(HmrBinary::command($binary, $hmr, "{$host}:{$port}", $upstream, $server));
    }
}
