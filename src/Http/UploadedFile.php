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
            name: self::safeName((string) ($entry['name'] ?? 'upload.bin')),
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
            name: self::safeName($name),
            tmpPath: '',
            mimeType: $mimeType !== '' ? $mimeType : 'application/octet-stream',
            size: strlen($contents),
            error: UPLOAD_ERR_OK,
            rawBytes: $contents,
        );
    }

    /**
     * An upload read from a raw multipart body (PUT, App::handle), whose type is read from its bytes, as for
     * $_FILES: the Content-Type a client sends with a part is whatever it chose to write.
     */
    public static function fromBytes(string $name, string $contents, string $declaredMime = 'application/octet-stream'): self
    {
        $mime = $declaredMime;
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            $detected = $finfo !== false ? @finfo_buffer($finfo, $contents) : false;
            if (is_string($detected) && $detected !== '') {
                $mime = $detected;
            }
        }
        return self::fake($name, $contents, $mime);
    }

    /**
     * The client's file name made safe to show and to build a path from: the last part after any / or \\, with
     * control characters (NUL, CR, LF...) and leading dots and spaces removed, at most 200 bytes of whole UTF-8
     * characters ('upload.bin' when nothing is left). fromPhpFile(), fromBytes() and fake() name files this way.
     */
    public static function safeName(string $name): string
    {
        $base = (string) preg_replace('#^.*[/\\\\]#s', '', $name);
        $base = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $base);
        $base = ltrim(trim($base), '. ');
        if (strlen($base) > 200) {
            $base = function_exists('mb_strcut') ? mb_strcut($base, 0, 200, 'UTF-8') : substr($base, 0, 200);
        }
        return $base === '' ? 'upload.bin' : $base;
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

    /**
     * Why an upload PHP refused is missing. Too large for PHP (php.ini's upload_max_filesize, or the form's
     * MAX_FILE_SIZE) reads as too large, with the limit that applied: PHP drops such a file before Lyn sees it.
     */
    private static function errorMessage(int $error, int $maxBytes): string
    {
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            $ini = (string) ini_get('upload_max_filesize');
            $limit = self::iniBytes($ini);
            $max = $maxBytes > 0 && ($limit === 0 || $maxBytes < $limit) ? round($maxBytes / 1_048_576, 2) . ' MB' : null;
            return $max !== null
                ? "File exceeds maximum allowed size of {$max}."
                : "File exceeds the server's maximum upload size ({$ini}, upload_max_filesize in php.ini).";
        }
        return match ($error) {
            UPLOAD_ERR_PARTIAL => 'The file was only partly uploaded. Please try again.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'The server could not save the uploaded file.',
            default => 'The uploaded file is invalid or incomplete.',
        };
    }

    /** php.ini's shorthand (2M, 512K, 1G) in bytes; 0 for none. */
    private static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || !preg_match('/^(\d+)\s*([kmg]?)$/i', $value, $m)) {
            return 0;
        }
        return (int) $m[1] * match (strtolower($m[2])) { 'k' => 1024, 'm' => 1_048_576, 'g' => 1_073_741_824, default => 1 };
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
            throw new ValidationError([$field => [self::errorMessage($this->error, $maxBytes)]]);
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
                // An SVG is a document that can run scripts, not a picture: 'image/*' doesn't let it in,
                // only 'image/svg+xml' named on its own
                if (str_ends_with($pattern, '/*') && $this->mimeType !== 'image/svg+xml') {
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
     * The extension comes from the file's type (see safeExtension()), not from the name the client sent.
     */
    public function store(string $directory = 'uploads', ?string $disk = null): string
    {
        $ext = $this->safeExtension();
        $random = bin2hex(random_bytes(12));
        $dir = trim($directory, '/');
        $path = ($dir !== '' ? $dir . '/' : '') . $random . ($ext !== '' ? '.' . $ext : '');
        return $this->storeAs($path, $disk);
    }

    /**
     * The extension to save this file with. A type Lyn knows (images, PDF, audio, video, text, office files)
     * gives its own extension, keeping the client's when it is another name for it ('jpeg' for image/jpeg).
     * Otherwise the client's extension, unless a web server could run it or a browser would open it as a page
     * on your site ('php', 'phtml', 'phar', 'html', 'svg', '.htaccess'...): then 'bin'. A name such as
     * 'shell.php' sent as image/png, or a GIF with PHP inside named 'x.phtml', is saved as .png or .gif.
     */
    public function safeExtension(): string
    {
        $client = $this->extension();
        $known = self::EXTENSIONS[strtolower(trim(explode(';', $this->mimeType)[0]))] ?? null;
        if ($known !== null) {
            return in_array($client, $known, true) ? $client : $known[0];
        }
        if ($client === '' || self::isDangerousExtension($client) || preg_match('/^[a-z0-9]{1,10}$/', $client) !== 1) {
            return 'bin';
        }
        return $client;
    }

    /** Extensions a web server may run, or a browser open as a page of the site that serves them. */
    public static function isDangerousExtension(string $extension): bool
    {
        $ext = strtolower(ltrim($extension, '.'));
        return in_array($ext, self::DANGEROUS_EXTENSIONS, true) || preg_match('/^(php\d*|pht.*|phar)$/', $ext) === 1;
    }

    private const DANGEROUS_EXTENSIONS = [
        'php', 'phtml', 'phar', 'pht', 'phps', 'php3', 'php4', 'php5', 'php6', 'php7', 'php8', 'inc',
        'htaccess', 'htpasswd', 'user.ini', 'ini', 'shtml', 'shtm', 'stm', 'cgi', 'pl', 'py', 'rb', 'sh', 'asp',
        'aspx', 'ashx', 'asmx', 'cer', 'jsp', 'jspx', 'cfm', 'html', 'htm', 'xhtml', 'xht', 'mht', 'mhtml',
        'svg', 'svgz', 'xml', 'xsl', 'xslt', 'js', 'mjs', 'swf', 'hta', 'exe', 'dll', 'bat', 'cmd', 'com',
    ];

    /** Detected type => the extensions it is saved with, the usual one first. */
    private const EXTENSIONS = [
        'image/png' => ['png'], 'image/jpeg' => ['jpg', 'jpeg', 'jpe'], 'image/gif' => ['gif'],
        'image/webp' => ['webp'], 'image/avif' => ['avif'], 'image/heic' => ['heic'], 'image/heif' => ['heif'],
        'image/bmp' => ['bmp'], 'image/x-ms-bmp' => ['bmp'], 'image/tiff' => ['tif', 'tiff'],
        'image/vnd.microsoft.icon' => ['ico'], 'image/x-icon' => ['ico'],
        'application/pdf' => ['pdf'], 'application/zip' => ['zip'], 'application/gzip' => ['gz'],
        'application/x-gzip' => ['gz'], 'application/json' => ['json'],
        'text/plain' => ['txt', 'log', 'md', 'csv'], 'text/csv' => ['csv'], 'text/markdown' => ['md'],
        'audio/mpeg' => ['mp3'], 'audio/wav' => ['wav'], 'audio/x-wav' => ['wav'], 'audio/ogg' => ['ogg'],
        'audio/flac' => ['flac'], 'audio/mp4' => ['m4a'], 'audio/webm' => ['weba'],
        'video/mp4' => ['mp4', 'm4v'], 'video/webm' => ['webm'], 'video/quicktime' => ['mov'],
        'video/ogg' => ['ogv'], 'video/x-msvideo' => ['avi'],
        'application/msword' => ['doc'], 'application/vnd.ms-excel' => ['xls'],
        'application/vnd.ms-powerpoint' => ['ppt'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['pptx'],
        'application/vnd.oasis.opendocument.text' => ['odt'],
        'application/vnd.oasis.opendocument.spreadsheet' => ['ods'],
        'font/woff' => ['woff'], 'font/woff2' => ['woff2'], 'font/ttf' => ['ttf'], 'font/otf' => ['otf'],
    ];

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
