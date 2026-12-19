<?php

declare(strict_types=1);

namespace Lyn\Cache;

/**
 * Where a Cache keeps its values: text under a key, for a number of seconds.
 *
 * Implement it to keep them somewhere else, and pass an object of it to Cache::useStore(). A store that can't be
 * reached throws; Cache decides what that means for the caller (see Cache::get()).
 */
interface Store
{
    /** The text under $key, or null when there is none or its time is over. */
    public function get(string $key): ?string;

    /** Keeps $value for $seconds, or until it is forgotten when $seconds is null. */
    public function put(string $key, string $value, ?int $seconds): void;

    /** Deletes what is under $key. */
    public function forget(string $key): void;

    /** Deletes everything this store keeps, and nothing else that lives in the same place. */
    public function flush(): void;

    /**
     * Adds $by to the whole number under $key, in one step: two processes that add at once both count. A value that
     * is there keeps its time; a new one starts at 0 and gets $seconds.
     *
     * @throws \UnexpectedValueException when the value isn't a whole number
     */
    public function increment(string $key, int $by, ?int $seconds): int;
}
