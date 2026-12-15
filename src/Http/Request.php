<?php

declare(strict_types=1);

namespace Lyn\Http;

use JsonException;

/**
 * Immutable HTTP request object passed through middleware and available to handlers.
 */
final class Request
{
    public readonly string $method;
    public readonly string $path;

    /** @var array<string, string> lowercase header names */
    public readonly array $headers;

    /** @var array<string, mixed> */
    private array $attributes;

    /** @var array<string, list<UploadedFile>> */
    public readonly array $files;

    /** @var array<string, mixed> */
    public readonly array $form;

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     * @param array<string, mixed> $attributes
     * @param array<string, UploadedFile|list<UploadedFile>> $files
     * @param array<string, mixed> $form
     */
    public function __construct(
        string $method,
        public readonly string $uri,
        public readonly array $query = [],
        array $headers = [],
        public readonly string $body = '',
        public readonly array $cookies = [],
        public readonly string $ip = '127.0.0.1',
        array $attributes = [],
        array $files = [],
        array $form = [],
    ) {
        $this->method = strtoupper($method);
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        $this->path = $path === '' ? '/' : $path;
        $normalized = [];
        foreach ($headers as $k => $v) {
            $normalized[strtolower($k)] = $v;
        }
        $this->headers = $normalized;
        $this->attributes = $attributes;

        $normFiles = [];
        foreach ($files as $k => $v) {
            if ($v instanceof UploadedFile) {
                $normFiles[(string) $k] = [$v];
            } elseif (is_array($v)) {
                $list = array_values(array_filter($v, static fn ($item): bool => $item instanceof UploadedFile));
                if ($list !== []) {
                    $normFiles[(string) $k] = $list;
                }
            }
        }
        $parsedForm = $form;

        // Parse raw multipart/form-data body when files weren't explicitly provided (tests, App::handle, PUT)
        $ct = (string) ($this->headers['content-type'] ?? '');
        if ($normFiles === [] && $parsedForm === [] && $this->body !== '' && stripos($ct, 'multipart/form-data') !== false) {
            [$parsedForm, $normFiles] = self::parseMultipart($ct, $this->body);
        } elseif ($parsedForm === [] && $this->body !== '' && stripos($ct, 'application/x-www-form-urlencoded') !== false) {
            parse_str($this->body, $parsedForm);
        }

        $this->files = $normFiles;
        $this->form = $parsedForm;
    }

    /**
     * Builds a Request from PHP globals ($_SERVER, $_GET, $_COOKIE, php://input).
     */
    public static function fromGlobals(int $maxBodyBytes = 1048576): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?? ''), $query);

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            } elseif ($key === 'CONTENT_TYPE') {
                $headers['content-type'] = $value;
            } elseif ($key === 'CONTENT_LENGTH') {
                $headers['content-length'] = $value;
            }
        }

        $body = '';
        $stream = fopen('php://input', 'rb');
        if ($stream !== false) {
            $body = (string) stream_get_contents($stream, $maxBodyBytes + 1);
            fclose($stream);
        }

        $cookies = [];
        foreach ($_COOKIE as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $cookies[$k] = $v;
            }
        }

        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $files = self::normalizePhpFiles($_FILES);
        $form = $_POST;

        return new self($method, $uri, $query, $headers, $body, $cookies, $ip, [], $files, $form);
    }

    /**
     * Normalizes PHP's `$_FILES` superglobal (both single and multi-file `name="photos[]"`) into UploadedFile lists.
     *
     * @param array<string, mixed> $rawFiles
     * @return array<string, list<UploadedFile>>
     */
    public static function normalizePhpFiles(array $rawFiles): array
    {
        $out = [];
        foreach ($rawFiles as $field => $entry) {
            if (!is_array($entry) || !isset($entry['name'])) {
                continue;
            }
            if (is_array($entry['name'])) {
                $count = count($entry['name']);
                for ($i = 0; $i < $count; $i++) {
                    $err = (int) ($entry['error'][$i] ?? UPLOAD_ERR_NO_FILE);
                    if ($err === UPLOAD_ERR_NO_FILE) {
                        continue;
                    }
                    $out[(string) $field][] = UploadedFile::fromPhpFile([
                        'name' => $entry['name'][$i] ?? '',
                        'tmp_name' => $entry['tmp_name'][$i] ?? '',
                        'type' => $entry['type'][$i] ?? '',
                        'size' => $entry['size'][$i] ?? 0,
                        'error' => $err,
                    ]);
                }
            } else {
                $err = (int) ($entry['error'] ?? UPLOAD_ERR_NO_FILE);
                if ($err === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                $out[(string) $field] = [UploadedFile::fromPhpFile($entry)];
            }
        }
        return $out;
    }

    /**
     * Parses a raw RFC 7578 `multipart/form-data` HTTP body into `[$fields, $files]`.
     *
     * @return array{0: array<string, mixed>, 1: array<string, list<UploadedFile>>}
     */
    public static function parseMultipart(string $contentType, string $body): array
    {
        if (preg_match('/boundary=(?:"([^"]+)"|([^\s;]+))/i', $contentType, $bm) !== 1) {
            return [[], []];
        }
        $boundary = ($bm[1] !== '' ? $bm[1] : $bm[2]);
        $delimiter = '--' . $boundary;
        $parts = explode($delimiter, $body);
        array_shift($parts); // preamble before first boundary

        $fields = [];
        $files = [];
        foreach ($parts as $part) {
            if ($part === '' || str_starts_with($part, '--')) {
                continue;
            }
            $part = ltrim($part, "\r\n");
            $split = strpos($part, "\r\n\r\n");
            $sepLen = 4;
            if ($split === false) {
                $split = strpos($part, "\n\n");
                $sepLen = 2;
            }
            if ($split === false) {
                continue;
            }
            $rawHeaders = substr($part, 0, $split);
            $content = substr($part, $split + $sepLen);
            // Strip trailing CRLF or LF belonging to the next boundary
            if (str_ends_with($content, "\r\n")) {
                $content = substr($content, 0, -2);
            } elseif (str_ends_with($content, "\n")) {
                $content = substr($content, 0, -1);
            }

            $disp = '';
            $partMime = 'application/octet-stream';
            foreach (preg_split('/\r?\n/', $rawHeaders) ?: [] as $hLine) {
                if (stripos($hLine, 'Content-Disposition:') === 0) {
                    $disp = trim(substr($hLine, 20));
                } elseif (stripos($hLine, 'Content-Type:') === 0) {
                    $partMime = trim(substr($hLine, 13));
                }
            }
            if (preg_match('/\bname="([^"]+)"/', $disp, $nm) !== 1) {
                continue;
            }
            $fieldName = $nm[1];
            $isList = str_ends_with($fieldName, '[]');
            $cleanName = $isList ? substr($fieldName, 0, -2) : $fieldName;

            if (preg_match('/\bfilename="([^"]*)"/', $disp, $fm) === 1) {
                if ($fm[1] === '' && $content === '') {
                    continue;
                }
                $files[$cleanName][] = UploadedFile::fake($fm[1] !== '' ? $fm[1] : 'upload.bin', $content, $partMime);
            } elseif ($isList) {
                $fields[$cleanName][] = $content;
            } else {
                $fields[$cleanName] = $content;
            }
        }
        return [$fields, $files];
    }

    /** Returns the first uploaded file for `$key`, or `null`. */
    public function file(string $key): ?UploadedFile
    {
        return $this->files[$key][0] ?? null;
    }

    /**
     * Returns all uploaded files for `$key` (supports multi-file `photos[]` inputs).
     *
     * @return list<UploadedFile>
     */
    public function files(string $key): array
    {
        return $this->files[$key] ?? [];
    }

    public function hasFile(string $key): bool
    {
        return isset($this->files[$key][0]) && $this->files[$key][0]->isValid();
    }

    /** @return array<string, list<UploadedFile>> */
    public function allFiles(): array
    {
        return $this->files;
    }

    /** Looks up an input field from form/multipart data, JSON body, or query string. */
    public function input(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->form)) {
            return $this->form[$key];
        }
        $json = $this->json();
        if (is_array($json) && array_key_exists($key, $json)) {
            return $json[$key];
        }
        if (array_key_exists($key, $this->query)) {
            return $this->query[$key];
        }
        return $default;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization');
        if ($auth !== null && preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m) === 1) {
            return trim($m[1]);
        }
        return null;
    }

    public function expectsJson(): bool
    {
        $accept = strtolower((string) $this->header('accept', ''));
        $ct = strtolower((string) $this->header('content-type', ''));
        return str_contains($accept, 'application/json')
            || str_contains($ct, 'application/json')
            || $this->header('x-lyn-rpc') === '1';
    }

    /**
     * Decodes the JSON request body (returns null if empty or invalid).
     *
     * @return array<string, mixed>|null
     */
    public function json(): ?array
    {
        if (trim($this->body) === '') {
            return null;
        }
        try {
            $decoded = json_decode($this->body, true, 64, JSON_THROW_ON_ERROR);
            return is_array($decoded) ? $decoded : null;
        } catch (JsonException) {
            return null;
        }
    }

    public function withAttribute(string $key, mixed $value): self
    {
        $clone = clone $this;
        $clone->attributes[$key] = $value;
        return $clone;
    }

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }
}
