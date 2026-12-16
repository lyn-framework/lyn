<?php

declare(strict_types=1);

namespace Lyn\Auth;

/**
 * Where Auth keeps revoked tokens: a small key/value store whose entries expire.
 *
 * Auth stores two kinds of entry: `jti:<token id>` (value 1) for one revoked token, and `sub:<user id>` (a Unix
 * time in microseconds) for "every token of this user issued before then". The default, FileTokenRevocations, works for the PHP
 * workers of one host; for several hosts, implement this over a store they share, e.g. Redis:
 *
 *     Auth::useRevocationStore(new class ($redis) implements TokenRevocations {
 *         public function __construct(private \Redis $redis) {}
 *         public function put(string $key, int $value, int $until): void
 *         {
 *             $this->redis->set("lyn:revoked:$key", $value, ['exat' => $until]);
 *         }
 *         public function get(string $key): ?int
 *         {
 *             $v = $this->redis->get("lyn:revoked:$key");
 *             return $v === false ? null : (int) $v;
 *         }
 *     });
 */
interface TokenRevocations
{
    /** Remembers $value under $key until the Unix time $until, replacing any value there. */
    public function put(string $key, int $value, int $until): void;

    /** The value put under $key, or null if there is none or it has expired. */
    public function get(string $key): ?int;
}
