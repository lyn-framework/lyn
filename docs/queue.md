# Durable Job Queue & Progress Tracking

Lyn includes a zero-dependency, database-backed durable job queue (`Lyn\Queue\Queue`) with atomic claiming, priority ordering, delayed scheduling, deduplication, crash-safe worker leases, exponential backoff retries, dead-letter storage, and opt-in progress tracking.

## Quickstart

Register a handler in your bootstrap file and dispatch jobs from any page, endpoint, or server function:

```php
use Lyn\Queue\Job;
use Lyn\Queue\Queue;

Queue::register('export_csv', function (array $payload, Job $job): void {
    $job->progress(25, 'Querying rows...');
    // ... heavy work ...
    $job->progress(80, 'Writing CSV...', ['url' => '/downloads/report.csv']);
}); // auto-marks completed (100%) on return
```

Dispatch a job from anywhere:

```php
$jobId = dispatch('export_csv', ['report' => 'monthly']);

// Delayed + prioritized + deduplicated
$jobId = Queue::dispatch(
    job: 'send_invoice',
    payload: ['invoice_id' => 42],
    queue: 'emails',
    delaySeconds: 60,
    maxAttempts: 5,
    uniqueKey: 'invoice:42',
    priority: 10,
);
```

You can also dispatch invokable or `handle(array $payload, Job $job)` job classes without registering closures.

## Displaying Job Progress in `.lyn`

Calling `$job->progress(int $percent, ?string $message = null, mixed $result = null)` writes to `_lyn_job_progress` **only when called** — normal jobs that don't report progress incur zero extra queries.

Query live status from a `#[Server]` function with `job_progress($jobId)`:

```php
#[Server]
function get_export_progress(int $jobId): ?array
{
    return job_progress($jobId);
}
```

Or pair it with [`live()`](/docs/live) for automatic realtime UI updates (see `Live::channel('job:{id}', ...)`):

```php
function ExportStatus(int $jobId): mixed
{
    $status = live("job:{$jobId}", job_progress($jobId));
    $pct = $status['progress'] ?? 0;

    return (
        <div>
            <progress value={$pct} max={100} />
            <span>{$pct}% — {$status['message'] ?? $status['status'] ?? 'pending'}</span>
        </div>
    );
}
```

## Running Workers via CLI

```bash
# Process jobs across priority-ordered queues
vendor/bin/lyn queue:work --queue high,default,emails

# Drain ready jobs once and exit (useful for cron)
vendor/bin/lyn queue:work --stop-when-empty

# Inspect counts and dead-lettered jobs
vendor/bin/lyn queue:status
vendor/bin/lyn queue:failed
vendor/bin/lyn queue:retry --all
```

## Lyn Studio Integration

In dev mode (`lyn serve`), open **Lyn Studio (`/_lyn/studio`) → Database → Queue & Jobs** to view Pending, Delayed, Reserved, and Failed counts, watch live progress bars, drain ready jobs, and retry or forget failed jobs with one click.

## Performance & SQLite Isolation

- **Zero overhead when unused**: `Queue` and `Job` are autoloaded lazily and never touch HTTP requests unless called.
- **Dedicated SQLite file (optional)**: Under heavy write traffic, point the queue at its own SQLite database to avoid lock contention with your main app DB:

```php
Db::register('sqlite:' . __DIR__ . '/storage/queue.sqlite', name: 'queue', wal: true);
Queue::useConnection('queue');
```
