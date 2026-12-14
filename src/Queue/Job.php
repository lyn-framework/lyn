<?php

declare(strict_types=1);

namespace Lyn\Queue;

/**
 * Immutable snapshot of a durable queued job from `_lyn_jobs`.
 */
final readonly class Job
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public int $id,
        public string $queue,
        public string $name,
        public array $payload,
        public int $attempts,
        public int $maxAttempts,
        public int $priority,
        public int $availableAt,
        public ?int $reservedAt,
        public ?string $reservedBy,
        public ?string $uniqueKey,
        public ?string $lastError,
        public int $createdAt,
        public string $connection = 'default',
    ) {
    }

    /**
     * Reports progress (0–100) for this job so UIs can poll `job_progress($jobId)` or `Queue::progress($jobId)`.
     * Only writes to `_lyn_job_progress` when called — zero overhead for jobs that don't report progress.
     */
    public function progress(int $percent, ?string $message = null, mixed $result = null): void
    {
        Queue::reportProgress(
            jobId: $this->id,
            percent: $percent,
            message: $message,
            result: $result,
            queue: $this->queue,
            name: $this->name,
            connection: $this->connection,
        );
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row, string $connection = 'default'): self
    {
        $decoded = json_decode((string) ($row['payload'] ?? '{}'), true);
        return new self(
            id: (int) $row['id'],
            queue: (string) $row['queue'],
            name: (string) $row['name'],
            payload: is_array($decoded) ? $decoded : [],
            attempts: (int) $row['attempts'],
            maxAttempts: (int) $row['max_attempts'],
            priority: (int) ($row['priority'] ?? 0),
            availableAt: (int) $row['available_at'],
            reservedAt: isset($row['reserved_at']) && $row['reserved_at'] !== null ? (int) $row['reserved_at'] : null,
            reservedBy: isset($row['reserved_by']) && $row['reserved_by'] !== null ? (string) $row['reserved_by'] : null,
            uniqueKey: isset($row['unique_key']) && $row['unique_key'] !== null ? (string) $row['unique_key'] : null,
            lastError: isset($row['last_error']) && $row['last_error'] !== null ? (string) $row['last_error'] : null,
            createdAt: (int) $row['created_at'],
            connection: $connection,
        );
    }
}
