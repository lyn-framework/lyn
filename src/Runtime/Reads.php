<?php

declare(strict_types=1);

namespace Lyn\Runtime;

/**
 * What browser code reads of a server-side value, so the page gets just that and not, say, every column of every
 * row when a handler reads $row['id']: true (all of it) or ['keys' => [key => what], 'each' => what], what it reads
 * under those keys, and under every key (an array it loops over, or reads with a key known only in the browser).
 * [] is nothing but its being there.
 *
 * The compiler works it out for each place browser code is bound to the page (see Compiler\Captures); a page is sent
 * what the places it rendered read.
 */
final class Reads
{
    /**
     * @param array<string, mixed>|true $what
     * @param list<int|string|null> $steps the keys read from the value, null for any key
     * @param bool $whole whether all of what is there is read
     * @return array<string, mixed>|true
     */
    public static function add(array|bool $what, array $steps, bool $whole): array|bool
    {
        if ($what === true) {
            return true;
        }
        if ($steps === []) {
            return $whole ? true : $what;
        }
        $step = array_shift($steps);
        if ($step === null) {
            $what['each'] = self::add($what['each'] ?? [], $steps, $whole);
        } else {
            $what['keys'][$step] = self::add($what['keys'][$step] ?? [], $steps, $whole);
        }
        return $what;
    }

    /**
     * What is read under every key is read under each named key too: $rows[0]['name'] and a loop reading
     * $row['id'] need both from row 0. A key whose reads come to all of it becomes true.
     *
     * @param array<string, mixed>|true $what
     * @return array<string, mixed>|true
     */
    public static function spread(array|bool $what): array|bool
    {
        if ($what === true) {
            return true;
        }
        if (isset($what['each'])) {
            $what['each'] = self::spread($what['each']);
            if ($what['each'] === true) {
                return true; // all of every item is all of it
            }
            foreach ($what['keys'] ?? [] as $key => $sub) {
                $what['keys'][$key] = self::merge($sub, $what['each']);
            }
        }
        foreach ($what['keys'] ?? [] as $key => $sub) {
            $what['keys'][$key] = self::spread($sub);
        }
        return $what;
    }

    /**
     * @param array<string, mixed>|true $a
     * @param array<string, mixed>|true $b
     * @return array<string, mixed>|true
     */
    public static function merge(array|bool $a, array|bool $b): array|bool
    {
        if ($a === true || $b === true) {
            return true;
        }
        foreach ($b['keys'] ?? [] as $key => $sub) {
            $a['keys'][$key] = isset($a['keys'][$key]) ? self::merge($a['keys'][$key], $sub) : $sub;
        }
        if (isset($b['each'])) {
            $a['each'] = isset($a['each']) ? self::merge($a['each'], $b['each']) : $b['each'];
        }
        return $a;
    }

    /**
     * The part of $value that $what names (spread(), not true), as the browser would see it: an object as its JSON,
     * a list with all its keys when every key is read, an array that was a map still a map.
     *
     * @param array<string, mixed> $what
     */
    public static function project(mixed $value, array $what): mixed
    {
        if ($value instanceof \JsonSerializable) {
            $value = $value->jsonSerialize(); // what the browser gets of it
        }
        $object = $value instanceof \stdClass;
        if (!$object && !is_array($value)) {
            // A string read by offset ($s[0]) is sent as it is; a value nothing reads isn't sent
            return $what === [] ? null : $value;
        }
        $items = (array) $value;
        $keys = $what['keys'] ?? [];
        $each = $what['each'] ?? null;
        $out = [];
        foreach ($items as $k => $item) { // in its own order, as the whole value would be
            $sub = $keys[$k] ?? $each;
            if ($sub !== null) {
                $out[$k] = $sub === true ? $item : self::project($item, $sub);
            }
        }
        // A map stays a map (a JSON object) even when what is left of it looks like a list
        return $object || (array_is_list($out) && !array_is_list($items)) ? (object) $out : $out;
    }
}
