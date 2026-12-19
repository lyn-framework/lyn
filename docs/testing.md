# Testing & Headless Browser E2E Harness

`Lyn\Testing\AppTester` lets you test SSR pages, REST endpoints, multipart file uploads, server function RPCs, `live()` feeds, and real browser hydration/DOM interactions — with zero external test dependencies.

## HTTP, Upload, RPC & Live Tests

```php
use Lyn\Http\UploadedFile;
use Lyn\Testing\AppTester;

$t = AppTester::fromConfig(__DIR__ . '/lyn.json');

$t->get('/')
    ->assertOk()
    ->assertSee('ShiftGrid');

$t->actingAs(['id' => 1, 'name' => 'Elena', 'role' => 'manager']);

$t->rpc('Roster\\Ui\\Actions\\publish_week', ['2026-12-14'])
    ->assertRpcOk();

$t->upload('/api/upload', [
    'file' => UploadedFile::fake('avatar.png', $pngBytes, 'image/png'),
], ['caption' => 'Profile'])->assertOk();

$t->live(['shifts'], since: 0, stream: true)
    ->assertOk()
    ->assertHeader('Content-Type', 'text/event-stream');
```

## Browser Tests

They need `node` in `PATH` and nothing else. The page runs in a small DOM written for Lyn's runtime, not in Chrome: it checks state, text, URLs and errors, not layout or CSS.

`AppTester::browser()` renders SSR HTML, boots Lyn's real browser runtime (`runtime/dist/lyn.js` + extensions) in Node.js, replays user interactions, and asserts DOM state, reactive `Page::title()`, shallow URLs, and zero console errors:

```php
$t->browser('/')
    ->mockFetch('/api/roster/forecast', $forecastJson)
    ->mockFetch('/api/holidays', $holidaysJson)
    ->clickText('Coverage')
    ->assertUrlContains('view=coverage')
    ->clickText('ER')
    ->assertUrlContains('dept=ER')
    ->assertTitle('ER')
    ->type('input[type="search"]', 'Elena')
    ->assertUrlContains('q=Elena')
    ->clickText('+ New Shift')
    ->assertExists('[role="dialog"]')
    ->assertNoErrors()
    ->run();
```
