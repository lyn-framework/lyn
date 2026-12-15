<?php

declare(strict_types=1);

namespace Lyn\Http;

use Lyn\Storage\Storage;
use Lyn\Validation\ValidationError;
use RuntimeException;

/**
 * Immutable value object representing a file uploaded via `multipart/form-data`.
 */
final readonly class UploadedFile
{
    public function __construct(
        public string $name,
        public string $tmpPath,
        public string $mimeType,
        public int $size,
        public int $error = UPLOAD_ERR_OK,
        private ?string $rawBytes = null,
    ) {
    }

    /**
     * Builds an UploadedFile from a single normalized `$_FILES` entry.
     *
     * @param array<string, mixed> $entry
     */
    public static function fromPhpFile(array $entry): self
    {
        $tmp = (string) ($entry['tmp_name'] ?? '');
        $declaredMime = (string) ($entry['type'] ?? 'application/octet-stream');
        $mime = $declaredMime !== '' ? $declaredMime : 'application/octet-stream';
        if ($tmp !== '' && is_file($tmp) && function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = @finfo_file($finfo, $tmp);
                if (is_string($detected) && $detected !== '') {
                    $mime = $detected;
                }
            }
        }
        return new self(
            name: basename((string) ($entry['name'] ?? 'upload.bin')),
            tmpPath: $tmp,
            mimeType: $mime,
            size: (int) ($entry['size'] ?? ($tmp !== '' && is_file($tmp) ? (int) filesize($tmp) : 0)),
            error: (int) ($entry['error'] ?? UPLOAD_ERR_OK),
        );
    }

    /**
     * Creates an in-memory fake UploadedFile for tests or parsed raw multipart requests.
     */
    public static function fake(
        string $name,
        string $contents,
        string $mimeType = 'application/octet-stream',
    ): self {
        return new self(
            name: basename($name),
            tmpPath: '',
            mimeType: $mimeType !== '' ? $mimeType : 'application/octet-stream',
            size: strlen($contents),
            error: UPLOAD_ERR_OK,
            rawBytes: $contents,
        );
    }

    public function isValid(): bool
    {
        if ($this->error !== UPLOAD_ERR_OK) {
            return false;
        }
        if ($this->rawBytes !== null) {
            return true;
        }
        return $this->tmpPath !== '' && is_file($this->tmpPath);
    }

    public function extension(): string
    {
        return strtolower(pathinfo($this->name, PATHINFO_EXTENSION));
    }

    public function contents(): string
    {
        if (!$this->isValid()) {
            throw new RuntimeException('Cannot read invalid uploaded file (error code ' . $this->error . ')');
        }
        if ($this->rawBytes !== null) {
            return $this->rawBytes;
        }
        $data = @file_get_contents($this->tmpPath);
        if (!is_string($data)) {
            throw new RuntimeException("Failed to read uploaded file '{$this->name}'");
        }
        return $data;
    }

    public function hash(string $algo = 'sha256'): string
    {
        return hash($algo, $this->contents());
    }

    /**
     * Validates upload integrity, size limit, MIME types, and file extensions.
     *
     * @param list<string> $allowedMimes Supports exact (`image/png`) or wildcard (`image/*`) patterns
     * @param list<string> $allowedExtensions Case-insensitive extensions without leading dot (e.g. `['png', 'jpg']`)
     * @throws ValidationError
     */
    public function validate(
        int $maxBytes = 10_485_760,
        array $allowedMimes = [],
        array $allowedExtensions = [],
        string $field = 'file',
    ): self {
        if (!$this->isValid()) {
            throw new ValidationError([$field => ['The uploaded file is invalid or incomplete.']]);
        }
        if ($maxBytes > 0 && $this->size > $maxBytes) {
            $mb = round($maxBytes / 1_048_576, 2);
            throw new ValidationError([$field => ["File exceeds maximum allowed size of {$mb} MB."]]);
        }
        if ($allowedMimes !== []) {
            $matched = false;
            foreach ($allowedMimes as $pattern) {
                if ($pattern === $this->mimeType) {
                    $matched = true;
                    break;
                }
                if (str_ends_with($pattern, '/*')) {
                    $prefix = substr($pattern, 0, -1);
                    if (str_starts_with($this->mimeType, $prefix)) {
                        $matched = true;
                        break;
                    }
                }
            }
            if (!$matched) {
                throw new ValidationError([$field => ["Unsupported file type '{$this->mimeType}'."]]);
            }
        }
        if ($allowedExtensions !== []) {
            $ext = $this->extension();
            $norm = array_map(static fn (string $e): string => strtolower(ltrim($e, '.')), $allowedExtensions);
            if ($ext === '' || !in_array($ext, $norm, true)) {
                throw new ValidationError([$field => ["File extension '.{$ext}' is not allowed."]]);
            }
        }
        return $this;
    }

    /**
     * Moves or writes the uploaded file directly to a local filesystem path.
     */
    public function moveTo(string $destination): string
    {
        if (!$this->isValid()) {
            throw new RuntimeException('Cannot move invalid uploaded file');
        }
        $dir = dirname($destination);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Could not create upload directory '{$dir}'");
        }
        if ($this->rawBytes !== null) {
            if (@file_put_contents($destination, $this->rawBytes) === false) {
                throw new RuntimeException("Failed to write uploaded file to '{$destination}'");
            }
            return $destination;
        }
        if (is_uploaded_file($this->tmpPath)) {
            if (!@move_uploaded_file($this->tmpPath, $destination)) {
                throw new RuntimeException("Failed to move uploaded file to '{$destination}'");
            }
            return $destination;
        }
        if (!@rename($this->tmpPath, $destination) && !@copy($this->tmpPath, $destination)) {
            throw new RuntimeException("Failed to move uploaded file to '{$destination}'");
        }
        return $destination;
    }

    /**
     * Stores the file under `$directory` on the given Storage disk with a random collision-free name.
     */
    public function store(string $directory = 'uploads', ?string $disk = null): string
    {
        $ext = $this->extension();
        $random = bin2hex(random_bytes(12));
        $dir = trim($directory, '/');
        $path = ($dir !== '' ? $dir . '/' : '') . $random . ($ext !== '' ? '.' . $ext : '');
        return $this->storeAs($path, $disk);
    }

    /**
     * Stores the file at an explicit relative `$path` on the given Storage disk.
     */
    public function storeAs(string $path, ?string $disk = null): string
    {
        Storage::disk($disk)->put($path, $this->contents(), ['Content-Type' => $this->mimeType]);
        return ltrim($path, '/');
    }

    /** @return array{name: string, mimeType: string, size: int, extension: string, valid: bool} */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'mimeType' => $this->mimeType,
            'size' => $this->size,
            'extension' => $this->extension(),
            'valid' => $this->isValid(),
        ];
    }
}
