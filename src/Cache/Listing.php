<?php

declare(strict_types=1);

namespace Lyn\Cache;

/** A store that can say what it keeps: Lyn Studio lists the keys. */
interface Listing
{
    /**
     * Some of what the store keeps, at most $limit: keys, sizes and times, not the values.
     *
     * @return list<array{key: string, bytes: int, expiresAt: ?int}>
     */
    public function entries(int $limit): array;
}
