# File Uploads, Progress & Cloud Storage

Lyn provides first-class `multipart/form-data` uploads, live `0–100%` browser upload progress via `call()`, and zero-dependency `LocalDisk` + AWS SigV4 `S3Disk` storage (AWS S3, Cloudflare R2, MinIO, DigitalOcean Spaces).

## Reactive Browser Upload with Progress (Zero JS)

Add a 6th destructured slot (`$progress`, integer `0..100`) to `call()`. Passing a `File`, `Blob`, or `FormData` to `$upload(...)` streams real upload progress automatically:

```php
function AvatarUploader(): mixed
{
    [$uploaded, $status, $error, $loading, $upload, $progress] = call(
        '/api/upload',
        method: 'POST',
        lazy: true,
    );

    return (
        <div>
            <input
                type="file"
                accept="image/*"
                onChange={(e) => {
                    if (e.target.files[0]) {
                        $upload(e.target.files[0]);
                    }
                }}
            />
            {$loading ? <progress value={$progress} max="100">{$progress}%</progress> : null}
            {$error !== null ? <p class="error">{$error}</p> : null}
            {$uploaded !== null ? <img src={$uploaded['url']} alt="Avatar" /> : null}
        </div>
    );
}
```

## Multipart `#[Route]` Endpoint

Type-hint `UploadedFile $file` (matching the form field name) or `Request $req`:

```php
use Lyn\Http\UploadedFile;
use Lyn\Route;
use Lyn\Storage\Storage;

#[Route('/api/upload', method: 'POST')]
function upload_avatar(UploadedFile $file, string $caption = ''): array
{
    $file->validate(
        maxBytes: 5_000_000,
        allowedMimes: ['image/*'],
        allowedExtensions: ['png', 'jpg', 'jpeg', 'webp'],
    );
    $path = $file->store('avatars');
    return ['path' => $path, 'url' => Storage::url($path), 'caption' => $caption];
}
```

For multi-file inputs (`photos[]`), inject `Request $req` and call `$req->files('photos')`.

## Local & S3 / R2 / MinIO Storage

```php
use Lyn\Storage\LocalDisk;
use Lyn\Storage\S3Disk;
use Lyn\Storage\Storage;

Storage::configure([
    'local' => new LocalDisk(__DIR__ . '/storage', '/storage', signingKey: env('APP_KEY')),
    's3' => new S3Disk(
        bucket: env('S3_BUCKET'),
        region: env('S3_REGION', 'auto'),
        accessKey: env('S3_ACCESS_KEY'),
        secretKey: env('S3_SECRET_KEY'),
        endpoint: env('S3_ENDPOINT'), // Cloudflare R2 / MinIO / AWS
        publicUrl: env('S3_PUBLIC_URL'),
    ),
], default: 'local');

// Put, get, delete, list, and presigned temporary URLs (GET download or PUT direct upload):
Storage::put('invoices/2026.pdf', $pdfBytes, ['Content-Type' => 'application/pdf'], disk: 's3');
$downloadUrl = Storage::temporaryUrl('invoices/2026.pdf', ttlSeconds: 900, method: 'GET', disk: 's3');
$directPutUrl = Storage::temporaryUrl('uploads/raw.mp4', ttlSeconds: 300, method: 'PUT', disk: 's3');
```
