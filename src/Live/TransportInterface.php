<?php

declare(strict_types=1);

namespace Lyn\Live;

/**
 * Pluggable scale-out backend transport for `Lyn\Live\Live`.
 *
 * Implement this interface (or use the built-in `RedisTransport` / `MercureTransport`)
 * to offload high-concurrency realtime fan-out and event storage from the primary SQL database.
 */
interface TransportInterface
{
    /**
     * Publishes an event on `$channel` and returns a monotonically increasing cursor ID.
     */
    public function publish(string $channel, string $event, mixed $payload = null, ?int $now = null): int;

    /**
     * Returns the current highest event cursor ID (0 if none).
     */
    public function latestCursor(): int;

    /**
     * Fetches events for `$channels` with `id > $afterId`.
     *
     * @param list<string> $channels
     * @return array{cursor: int, events: list<array{id: int, channel: string, event: string, payload: mixed, createdAt: int}>}
     */
    public function since(array $channels, int $afterId = 0, int $limit = 50): array;

    /**
     * Optional browser SSE/WebSocket push hub connection metadata for the authorized `$channels`.
     *
     * @param list<string> $channels
     * @return array{hub: string, token?: string, hubUrl?: string}|null
     */
    public function hubConnectionFor(array $channels, int $ttlSeconds = 300): ?array;

    /**
     * Prunes events older than `$olderThanSeconds` and returns the number removed.
     */
    public function prune(int $olderThanSeconds = 3600, ?int $now = null): int;
}
