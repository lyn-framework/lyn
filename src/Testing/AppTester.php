<?php

declare(strict_types=1);

namespace Lyn\Testing;

use Lyn\Auth;
use Lyn\Http\App;
use Lyn\Http\UploadedFile;

/**
 * Zero-dependency integration & E2E test harness for Lyn applications.
 *
 *     $t = AppTester::fromConfig(__DIR__ . '/lyn.json')->actingAs($manager);
 *     $t->get('/')->assertOk()->assertSee('ShiftGrid');
 *     $t->rpc('App\\Actions\\save_item', ['Hello'])->assertRpcOk();
 *     $t->upload('/api/upload', ['file' => UploadedFile::fake('a.png', $bytes, 'image/png')])->assertOk();
 *     $t->browser('/')->clickText('Coverage')->assertUrlContains('view=coverage')->run();
 */
final class AppTester
{
    /** @var array<string, string> */
    private array $defaultHeaders = [];

    public function __construct(
        public readonly App $app,
    ) {
    }

    public static function fromConfig(string $lynJsonPath): self
    {
        return new self(App::fromConfig($lynJsonPath));
    }

    public static function fromApp(App $app): self
    {
        return new self($app);
    }

    /**
     * Authenticates subsequent requests as `$user` via Lyn's propagated user hook.
     *
     * @param array<string, mixed> $user
     */
    public function actingAs(array $user): self
    {
        Auth::setPropagatedUser($user);
        return $this;
    }

    public function guest(): self
    {
        Auth::clearPropagatedUser();
        return $this;
    }

    public function withHeader(string $name, string $value): self
    {
        $this->defaultHeaders[strtolower($name)] = $value;
        return $this;
    }

    /** @param array<string, string> $headers */
    public function withHeaders(array $headers): self
    {
        foreach ($headers as $k => $v) {
            $this->defaultHeaders[strtolower($k)] = $v;
        }
        return $this;
    }

    /** @param array<string, string> $headers */
    public function get(string $uri, array $headers = []): TestResponse
    {
        return new TestResponse($this->app->handle('GET', $uri, $this->mergeHeaders($headers)));
    }

    /** @param array<string, string> $headers */
    public function post(string $uri, string $body = '', array $headers = []): TestResponse
    {
        return new TestResponse($this->app->handle('POST', $uri, $this->mergeHeaders($headers), $body));
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    public function postJson(string $uri, array $payload = [], array $headers = []): TestResponse
    {
        $headers['content-type'] = 'application/json';
        $headers['accept'] = 'application/json';
        return $this->post($uri, json_encode($payload, JSON_THROW_ON_ERROR), $headers);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    public function putJson(string $uri, array $payload = [], array $headers = []): TestResponse
    {
        $headers['content-type'] = 'application/json';
        return new TestResponse($this->app->handle('PUT', $uri, $this->mergeHeaders($headers), json_encode($payload, JSON_THROW_ON_ERROR)));
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    public function patchJson(string $uri, array $payload = [], array $headers = []): TestResponse
    {
        $headers['content-type'] = 'application/json';
        return new TestResponse($this->app->handle('PATCH', $uri, $this->mergeHeaders($headers), json_encode($payload, JSON_THROW_ON_ERROR)));
    }

    /** @param array<string, string> $headers */
    public function delete(string $uri, array $headers = []): TestResponse
    {
        return new TestResponse($this->app->handle('DELETE', $uri, $this->mergeHeaders($headers)));
    }

    /**
     * Dispatches a genuine RFC 7578 `multipart/form-data` upload request.
     *
     * @param array<string, UploadedFile|list<UploadedFile>> $files
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     */
    public function upload(string $uri, array $files, array $fields = [], array $headers = []): TestResponse
    {
        $boundary = '----LynTestBoundary' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $k => $v) {
            $body .= "--{$boundary}\r\n"
                . "Content-Disposition: form-data; name=\"{$k}\"\r\n\r\n"
                . "{$v}\r\n";
        }
        foreach ($files as $field => $entry) {
            $list = $entry instanceof UploadedFile ? [$entry] : $entry;
            $fieldName = is_array($entry) && !str_ends_with($field, '[]') ? $field . '[]' : $field;
            foreach ($list as $file) {
                $body .= "--{$boundary}\r\n"
                    . "Content-Disposition: form-data; name=\"{$fieldName}\"; filename=\"{$file->name}\"\r\n"
                    . "Content-Type: {$file->mimeType}\r\n\r\n"
                    . $file->contents() . "\r\n";
            }
        }
        $body .= "--{$boundary}--\r\n";
        $headers['content-type'] = "multipart/form-data; boundary={$boundary}";
        return $this->post($uri, $body, $headers);
    }

    /**
     * Calls a Lyn server function over `POST /_lyn/rpc` with the required CSRF header.
     *
     * @param list<mixed> $args
     * @param array<string, string> $headers
     */
    public function rpc(string $fn, array $args = [], array $headers = []): TestResponse
    {
        $headers['content-type'] = 'application/json';
        $headers['x-lyn-rpc'] = '1';
        return $this->post('/_lyn/rpc', json_encode(['fn' => $fn, 'args' => $args], JSON_THROW_ON_ERROR), $headers);
    }

    /**
     * Queries `GET /_lyn/live` for the given channels (JSON or SSE stream mode).
     *
     * @param list<string> $channels
     */
    public function live(array $channels, int $since = 0, bool $stream = false): TestResponse
    {
        $qs = 'channels=' . rawurlencode(implode(',', $channels)) . '&since=' . $since . ($stream ? '&stream=1' : '');
        return $this->get('/_lyn/live?' . $qs);
    }

    /**
     * Starts a fluent headless browser hydration & interaction session for `$uri`.
     *
     * @param list<string> $extraUris Additional pages to pre-render for SPA navigation
     */
    public function browser(string $uri, array $extraUris = []): BrowserSession
    {
        return new BrowserSession($this->app, $uri, $extraUris);
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function mergeHeaders(array $headers): array
    {
        $merged = $this->defaultHeaders;
        foreach ($headers as $k => $v) {
            $merged[strtolower($k)] = $v;
        }
        return $merged;
    }
}
