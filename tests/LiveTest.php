<?php

declare(strict_types=1);

namespace Lyn\Tests;

use InvalidArgumentException;
use Lyn\Auth;
use Lyn\Auth\Session;
use Lyn\Db\Db;
use Lyn\Db\Schema;
use Lyn\Db\Table;
use Lyn\Http\App;
use Lyn\Live\Live;
use Lyn\Project;
use Lyn\Queue\Job;
use Lyn\Queue\Queue;
use Lyn\Runtime\BrowserRuntime;

final class LiveTest
{
    public function run(): void
    {
        Db::reset();
        Live::reset();
        Queue::reset();
        Auth::reset();
        Session::reset();
        Session::useMemory(true);

        $dbFile = sys_get_temp_dir() . '/lyn_live_' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            Db::connect('sqlite:' . $dbFile, wal: true);
            Live::useConnection('default');

            $this->testChannelAuthorization();
            $this->testWatchTableAndCursor();
            $this->testRetentionAndHubTokens();
            $this->testQueueProgressPublishesLive();
            $this->testComponentCompilationSsrAndEndpoint();
        } finally {
            Live::reset();
            Queue::reset();
            Auth::reset();
            Session::reset();
            Db::reset();
            @unlink($dbFile);
            @unlink($dbFile . '-wal');
            @unlink($dbFile . '-shm');
        }
    }

    private function testChannelAuthorization(): void
    {
        // Deny by default
        Assert::same(false, Live::canSubscribe('orders', ['id' => 1]), 'unregistered channel denied');
        Assert::same(false, Live::canSubscribe('', ['id' => 1]), 'empty channel denied');

        // Empty pattern rejected
        try {
            Live::channel('   ', static fn (): bool => true);
            Assert::true(false, 'empty channel pattern must throw');
        } catch (InvalidArgumentException) {
            Assert::true(true);
        }

        // Exact channel guard
        Live::channel('orders', static fn (?array $user): bool => $user !== null);
        Assert::same(false, Live::canSubscribe('orders', null), 'guest denied on orders');
        Assert::same(true, Live::canSubscribe('orders', ['id' => 7]), 'authenticated user allowed on orders');

        // Parameterized channel guard
        Live::channel('order:{id}', static fn (?array $user, string $id): bool => $user !== null && (string) ($user['id'] ?? '') === $id);
        Assert::same(true, Live::canSubscribe('order:42', ['id' => 42]), 'matching user allowed on order:42');
        Assert::same(false, Live::canSubscribe('order:42', ['id' => 99]), 'other user denied on order:42');
        Assert::same(true, Live::hasChannelMatching('order:42'), 'hasChannelMatching matches pattern');
        Assert::same(false, Live::hasChannelMatching('unknown:1'), 'hasChannelMatching false for unregistered');

        // Overwriting an existing pattern replaces the guard
        Live::channel('orders', static fn (): bool => true);
        Assert::same(true, Live::canSubscribe('orders', null), 'updated guard allows guest');
    }

    private function testWatchTableAndCursor(): void
    {
        // Before any publish, latestCursor is 0 and table is not created eagerly
        Assert::same(0, Live::latestCursor(), 'latestCursor 0 before init');
        Assert::same(false, Schema::hasTable(Live::EVENTS_TABLE), 'latestCursor does not create table eagerly');

        Schema::create('orders', static function (Table $t): void {
            $t->id();
            $t->string('title');
            $t->integer('qty')->default(1);
        }, ifNotExists: true);
        Schema::create('audit_logs', static function (Table $t): void {
            $t->id();
            $t->string('msg');
        }, ifNotExists: true);

        // Unwatched table emits zero events
        Db::table('audit_logs')->insert(['msg' => 'ignored']);
        Assert::same(false, Schema::hasTable(Live::EVENTS_TABLE), 'unwatched table incurs zero live writes');

        // Watch 'orders' with custom mapper emitting both table + row channel on insertGetId
        Live::watch('orders', static function (string $table, string $action, array $ctx): array {
            $channels = [$table];
            if (isset($ctx['id'])) {
                $channels[] = 'order:' . $ctx['id'];
            }
            return $channels;
        });
        Assert::same(true, Live::hasWatchers());
        Assert::same(true, Live::isWatching('orders'));
        Assert::same(false, Live::isWatching('audit_logs'));

        $c0 = Live::latestCursor();
        $id = Db::table('orders')->insertGetId(['title' => 'Widget', 'qty' => 2]);
        Db::table('orders')->where('id', $id)->update(['title' => 'Widget Pro']);
        Db::table('orders')->where('id', $id)->increment('qty', 3);
        Db::table('orders')->where('id', $id)->delete();

        $res = Live::since(['orders', 'order:' . $id], $c0);
        Assert::true($res['cursor'] > $c0, 'cursor advanced');
        // insert (orders + order:id) + update + increment + delete = 5 events
        Assert::same(5, count($res['events']), 'all 5 DB mutation events recorded');
        Assert::same('insert', $res['events'][0]['event']);
        Assert::same('order:' . $id, $res['events'][1]['channel']);
        Assert::same('update', $res['events'][2]['event']);
        Assert::same('delete', $res['events'][4]['event']);

        // Prune old events
        $now = time();
        $removed = Live::prune(0, null, $now + 10);
        Assert::same(5, $removed, 'prune removes expired events');
        Assert::same([], Live::since(['orders'], 0)['events']);
    }

    private function testRetentionAndHubTokens(): void
    {
        // Negative retention rejected
        try {
            Live::setRetention(-5);
            Assert::true(false, 'negative retention must throw');
        } catch (InvalidArgumentException) {
            Assert::true(true);
        }

        // Auto-pruning removes expired events during publish when throttle window elapses
        Live::setRetention(30);
        $base = 1_800_000_000;
        Live::publish('metrics', ['v' => 1], 'change', null, $base);
        Live::publish('metrics', ['v' => 2], 'change', null, $base + 100);
        $remaining = Live::since(['metrics'], 0)['events'];
        Assert::same(1, count($remaining), 'auto-prune removed expired event on publish');
        Assert::same(['v' => 2], $remaining[0]['payload']);
        Live::prune(0, null, $base + 500);
        Live::setRetention(3600);

        // Hub token signing & verification
        Assert::same(null, Live::hubConnectionFor(['orders']), 'no hub connection when hub unset');
        Live::useHub('https://live.example.com/', 'super-secret-key');
        Assert::same('https://live.example.com', Live::hubUrl(), 'hubUrl trims trailing slash');

        $token = Live::signToken(['orders', 'job:5'], ttlSeconds: 60, now: $base);
        Assert::same(['orders', 'job:5'], Live::verifyToken($token, now: $base + 30), 'valid token verifies');
        Assert::same(null, Live::verifyToken($token, now: $base + 120), 'expired token rejected');
        Assert::same(null, Live::verifyToken($token . 'tampered', now: $base + 10), 'tampered token rejected');

        $conn = Live::hubConnectionFor(['orders']);
        Assert::same('https://live.example.com', $conn['hub'] ?? null);
        Assert::true(is_string($conn['token'] ?? null) && str_contains($conn['token'], '.'));

        Live::useHub(null);
        Assert::same(null, Live::hubUrl());
    }

    private function testQueueProgressPublishesLive(): void
    {
        Live::channel('job:{id}', static fn (): bool => true);
        $cursorBefore = Live::latestCursor();

        Queue::register('live_export', static function (array $p, Job $job): void {
            $job->progress(50, 'Halfway');
        });
        $jobId = Queue::dispatch('live_export', ['fmt' => 'csv']);
        Assert::same('processed', Queue::workNext());

        $events = Live::since(['job:' . $jobId], $cursorBefore)['events'];
        Assert::same(2, count($events), 'progress(50) + auto-complete(100) published 2 live events');
        Assert::same(50, $events[0]['payload']['progress'] ?? -1);
        Assert::same('running', $events[0]['payload']['status'] ?? null);
        Assert::same(100, $events[1]['payload']['progress'] ?? -1);
        Assert::same('completed', $events[1]['payload']['status'] ?? null);
    }

    private function testComponentCompilationSsrAndEndpoint(): void
    {
        Live::reset();
        $dir = sys_get_temp_dir() . '/lyn_live_app_' . bin2hex(random_bytes(4));
        mkdir($dir . '/ui/Pages', 0775, true);

        try {
            file_put_contents($dir . '/lyn.json', json_encode([
                'sources' => ['ui'],
                'pages' => 'ui/Pages',
                'cache' => '.lyn-cache',
            ], JSON_PRETTY_PRINT));

            file_put_contents($dir . '/ui/Pages/Index.lyn', <<<'LYN'
<?php

namespace LiveApp\Pages;

use Lyn\Db\Db;

#[Server]
function list_orders(): array
{
    return Db::table('orders')->orderBy('id', 'asc')->get();
}

function Index(): mixed
{
    $orders = live('orders', list_orders());
    return (
        <main>
            <h1>Orders ({count($orders)})</h1>
            <ul>
                {array_map(fn($o) => <li>{$o['title']}</li>, $orders)}
            </ul>
        </main>
    );
}
LYN);

            file_put_contents($dir . '/ui/Pages/About.lyn', <<<'LYN'
<?php

namespace LiveApp\Pages;

function About(): mixed
{
    return <p>Just static HTML</p>;
}
LYN);

            file_put_contents($dir . '/ui/Pages/Auto.lyn', <<<'LYN'
<?php

namespace LiveApp\Pages;

use Lyn\Db\Db;
use Lyn\Route;

#[Server]
function get_order_by_id(int $id): ?array
{
    return Db::table('orders')->where('id', $id)->first();
}

#[Route('/auto/{id}')]
function Auto(int $id = 1): mixed
{
    $orders = live(list_orders());
    $single = live(get_order_by_id($id));
    return (
        <section>
            <h1>Total: {count($orders)}</h1>
            <p>Focus: {$single['title'] ?? 'none'}</p>
        </section>
    );
}
LYN);

            Db::table('orders')->insert(['title' => 'First Order', 'qty' => 1]);
            Live::watch('orders');

            $project = Project::fromConfigFile($dir . '/lyn.json');
            Assert::same([], $project->check(), 'live() component compiles with 0 problems');

            $app = new App($project);

            // SSR renders initial data and embeds live subscription metadata + live runtime module
            $page = $app->handle('GET', '/');
            Assert::same(200, $page->status, 'live page renders 200');
            Assert::contains('First Order', $page->body, 'SSR renders initial order');
            Assert::contains('"live":{"orders":{"channel":"orders"', $page->body, 'island state includes live channel');
            Assert::contains('"rpc":"LiveApp\\\\Pages\\\\list_orders"', $page->body, 'island state binds refresh RPC');
            Assert::true(preg_match('/__lyn\.extend\([\'"]live[\'"]/', $page->body) === 1, 'page bundles live runtime module');

            // Static page ships zero live JS
            $static = $app->handle('GET', '/about');
            Assert::same(200, $static->status);
            Assert::same(0, preg_match('/__lyn\.extend\([\'"]live[\'"]/', $static->body), 'static page ships zero live JS');
            Assert::same(['live'], BrowserRuntime::modulesFor('window.__lyn.register("A", { live: true });'));

            // /_lyn/live endpoint security & cursor polling
            $badMethod = $app->handle('POST', Live::PATH . '?channels=orders');
            Assert::same(405, $badMethod->status, '/_lyn/live rejects POST');

            $missing = $app->handle('GET', Live::PATH);
            Assert::same(400, $missing->status, '/_lyn/live requires channels');

            $denied = $app->handle('GET', Live::PATH . '?channels=orders&since=0');
            Assert::same(403, $denied->status, '/_lyn/live denies unregistered channel');

            Live::channel('orders', static fn (): bool => true);
            $c = Live::latestCursor();
            Db::table('orders')->insert(['title' => 'Second Order', 'qty' => 2]);

            $ok = $app->handle('GET', Live::PATH . '?channels=orders&since=' . $c);
            Assert::same(200, $ok->status, '/_lyn/live returns 200 for authorized channel');
            $data = json_decode($ok->body, true);
            Assert::same(1, count($data['events'] ?? []), '1 new event since cursor');
            Assert::same('orders', $data['events'][0]['channel'] ?? null);
            Assert::true(($data['cursor'] ?? 0) > $c, 'returned cursor advanced');

            // Idle poll with matching ETag returns 304 Not Modified (0 body)
            $etag = $ok->headers['ETag'] ?? '';
            Assert::true(str_starts_with($etag, 'W/"live-'), 'ETag header present');
            $notMod = $app->handle('GET', Live::PATH . '?channels=orders&since=' . $data['cursor'], [
                'if-none-match' => $etag,
            ]);
            Assert::same(304, $notMod->status, 'idle poll with matching ETag returns 304');
            Assert::same('', $notMod->body, '304 response has empty body');

            // When hub is configured, /_lyn/live returns hub + signed token for SSE upgrade
            Live::useHub('https://hub.lynphp.com', 'hub-secret');
            $withHub = $app->handle('GET', Live::PATH . '?channels=orders&since=' . $data['cursor']);
            Assert::same(200, $withHub->status);
            $hubData = json_decode($withHub->body, true);
            Assert::same('https://hub.lynphp.com', $hubData['hub'] ?? null, 'hub URL returned for SSE upgrade');
            Assert::same(['orders'], Live::verifyToken((string) ($hubData['token'] ?? '')), 'signed hub token valid');
            Live::useHub(null);

            // Verify auto-registered RPC works for refresh
            $rpc = $app->handle('POST', '/_lyn/rpc', [
                'content-type' => 'application/json',
                'x-lyn-rpc' => '1',
            ], json_encode(['fn' => 'LiveApp\\Pages\\list_orders', 'args' => []]));
            Assert::same(200, $rpc->status, 'auto-registered live refresh RPC returns 200');
            $rpcData = json_decode($rpc->body, true);
            Assert::same(2, count($rpcData['result'] ?? []), 'RPC returns both orders');

            // 1-arg live(list_orders()) + parameterized live(get_order_by_id($id)) with auto-detected channels!
            Live::reset();
            Live::channel('orders', static fn (): bool => true);
            Live::channel('orders:{id}', static fn (): bool => true);
            $insertedId = (int) Db::table('orders')->insertGetId(['title' => 'Auto Tracked', 'qty' => 5]);

            $autoPage = $app->handle('GET', '/auto/' . $insertedId);
            Assert::same(200, $autoPage->status, '1-arg live() page renders 200');
            Assert::contains('Auto Tracked', $autoPage->body, '1-arg live() SSRs focused order');
            Assert::contains('"orders":{"channels":["orders"]', $autoPage->body, '1-arg live(list_orders()) auto-detected orders table');
            Assert::contains('"single":{"channels":["orders:' . $insertedId . '"]', $autoPage->body, '1-arg parameterized live() auto-detected row channel orders:{id}');
            Assert::contains('"rpc":"LiveApp\\\\Pages\\\\get_order_by_id","args":[' . $insertedId . ']', $autoPage->body, 'parameterized live() bound RPC args');

            // Updating that specific row via ->where('id', $insertedId)->update(...) auto-notifies orders:{id}
            // AND never leaks arbitrary WHERE values (like sensitive tokens/titles) into the public event payload!
            $cRow = Live::latestCursor();
            Db::table('orders')->where('id', $insertedId)->where('title', 'Auto Tracked')->update(['title' => 'Auto Updated']);
            $rowPoll = $app->handle('GET', Live::PATH . '?channels=orders:' . $insertedId . '&since=' . $cRow);
            Assert::same(200, $rowPoll->status);
            $rowData = json_decode($rowPoll->body, true);
            Assert::same(1, count($rowData['events'] ?? []), 'row-specific orders:{id} received update event automatically');
            Assert::same('update', $rowData['events'][0]['event'] ?? null);
            Assert::same(false, array_key_exists('where', $rowData['events'][0]['payload'] ?? []), 'WHERE values stripped from public live event payload');

            // Hardening: hub URL scheme check & control-character rejection in channels
            try {
                Live::useHub('file:///etc/passwd', 'sec');
                Assert::true(false, 'non-http hub URL must throw');
            } catch (InvalidArgumentException) {
                Assert::true(true);
            }
            Assert::same(false, Live::canSubscribe("orders\r\nX-Injected: 1", ['id' => 1]), 'CRLF rejected in channel');
            try {
                Live::publish("orders\nfoo");
                Assert::true(false, 'control chars in publish channel must throw');
            } catch (InvalidArgumentException) {
                Assert::true(true);
            }
        } finally {
            self::rmDir($dir);
        }
    }

    private static function rmDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
