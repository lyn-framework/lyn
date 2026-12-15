<?php

declare(strict_types=1);

namespace Lyn\Compiler;

/**
 * Where compiled browser code came from. The browser compiler marks the code it writes with the .lyn position of
 * each statement and binding (mark()); strip() takes the marks out, and debugCode() turns them into a source map,
 * so DevTools shows the .lyn file and stops on its lines.
 *
 * A mark is "\x01" offset "@" path "\x02", or "\x01debugger\x02" for a `debugger;` statement (kept only in the
 * code for debugging). Control characters never occur in generated code otherwise: strings are written with
 * json_encode, which escapes them.
 */
final class SourceMap
{
    private const BASE64 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

    /** The mark of a position: $offset bytes into the .lyn file at $path. */
    public static function mark(int $offset, string $path): string
    {
        return "\x01{$offset}@{$path}\x02";
    }

    /** The mark of a `debugger;` statement. */
    public static function debugger(): string
    {
        return "\x01debugger\x02";
    }

    /** The code without its marks (and without `debugger;` statements). */
    public static function strip(string $js): string
    {
        return (string) preg_replace('/[ \t]*\x01debugger\x02\n?|\x01[^\x02]*\x02/', '', $js);
    }

    /**
     * The code to run while debugging: without its marks, with `debugger;` statements, named $url in DevTools,
     * and with an inline source map to the .lyn files the marks name.
     *
     * The map carries the source text of the declarations (components, functions) the code came from, and blanks
     * the rest of each file: server functions and other components stay off the page, even while debugging
     * (lyn serve, or debug on in a deployed app by mistake), and lines and columns are unchanged.
     *
     * @param string $url the name DevTools gives the compiled code (lyn:///ui/Page.lyn.Page.js)
     * @param callable(string): array{0: string, 1: string, 2?: list<array{0: int, 1: int}>} $source a marked path =>
     *        [its URL, its source text, and the byte ranges [start, end) of its declarations]; without them, the
     *        whole text goes with the map
     */
    public static function debugCode(string $js, string $url, callable $source): string
    {
        $js = str_replace(self::debugger(), 'debugger;', $js);
        $sources = [];
        $mappings = [];
        $prev = [0, 0, 0]; // source index, line, column of the last segment
        $out = [];
        foreach (explode("\n", $js) as $line) {
            $segments = [];
            $prevCol = 0;
            $clean = '';
            $parts = preg_split('/\x01([^\x02]*)\x02/', $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$line];
            foreach ($parts as $i => $part) {
                if ($i % 2 === 0) {
                    $clean .= $part;
                    continue;
                }
                [$offset, $path] = explode('@', $part, 2) + [1 => ''];
                if (!isset($sources[$path])) {
                    $found = $source($path);
                    $sources[$path] = [count($sources), $found[1], $found[0], $found[2] ?? null, []];
                }
                $sources[$path][4][] = (int) $offset;
                [$index, $text] = $sources[$path];
                [$srcLine, $srcCol] = self::lineColumn($text, (int) $offset);
                $col = self::utf16Length($clean);
                $segments[] = self::vlq($col - $prevCol) . self::vlq($index - $prev[0]) . self::vlq($srcLine - $prev[1]) . self::vlq($srcCol - $prev[2]);
                $prevCol = $col;
                $prev = [$index, $srcLine, $srcCol];
            }
            $out[] = $clean;
            $mappings[] = implode(',', $segments);
        }
        $map = [
            'version' => 3,
            'file' => $url,
            'sources' => array_values(array_map(static fn (array $s): string => $s[2], $sources)),
            'sourcesContent' => array_values(array_map(static fn (array $s): string => $s[3] === null ? $s[1] : self::onlyUsed($s[1], $s[3], $s[4]), $sources)),
            'names' => [],
            'mappings' => implode(';', $mappings),
        ];
        $json = json_encode($map, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return implode("\n", $out) . "\n//# sourceURL={$url}\n//# sourceMappingURL=data:application/json;charset=utf-8;base64," . base64_encode((string) $json);
    }

    /**
     * $text with only the ranges some offset falls in: every other character is a space, and line ends stay, so
     * what is left keeps its lines and columns.
     *
     * @param list<array{0: int, 1: int}> $ranges
     * @param list<int> $offsets
     */
    private static function onlyUsed(string $text, array $ranges, array $offsets): string
    {
        $keep = [];
        foreach ($ranges as [$start, $end]) {
            foreach ($offsets as $offset) {
                if ($offset >= $start && $offset < $end) {
                    $keep[] = [$start, $end];
                    break;
                }
            }
        }
        usort($keep, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $out = '';
        $at = 0;
        foreach ($keep as [$start, $end]) {
            if ($start < $at) {
                $start = $at; // ranges inside each other
            }
            $out .= self::blank(substr($text, $at, max(0, $start - $at))) . substr($text, $start, max(0, $end - $start));
            $at = max($at, $end);
        }
        return $out . self::blank(substr($text, $at));
    }

    /** $text as spaces, keeping its line ends (a character a space; one JavaScript counts as two, two). */
    private static function blank(string $text): string
    {
        $blank = preg_replace_callback('/[^\r\n]/u', static fn (array $m): string => strlen($m[0]) === 4 ? '  ' : ' ', $text);
        return $blank ?? (string) preg_replace('/[^\r\n]/', ' ', $text); // not UTF-8: a byte a space
    }

    /**
     * The file:// URL of an absolute path, as source maps name the files on disk, so that debuggers (DevTools,
     * VS Code) find them there; null for a path that isn't absolute.
     */
    public static function fileUrl(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        if (preg_match('#^[A-Za-z]:/#', $path) === 1) {
            $path = '/' . $path; // C:/app/ui/Page.lyn => file:///C:/app/ui/Page.lyn
        } elseif (!str_starts_with($path, '/')) {
            return null;
        }
        $segments = array_map(static fn (string $s): string => preg_match('#^[A-Za-z]:$#', $s) === 1 ? $s : rawurlencode($s), explode('/', $path));
        return 'file://' . implode('/', $segments);
    }

    /** @return array{0: int, 1: int} 0-based line and column (in UTF-16 units, as DevTools counts) of $offset */
    private static function lineColumn(string $text, int $offset): array
    {
        $before = substr($text, 0, max(0, $offset));
        $line = substr_count($before, "\n");
        $start = strrpos($before, "\n");
        $lineText = $start === false ? $before : substr($before, $start + 1);
        return [$line, self::utf16Length($lineText)];
    }

    /** The length of $text in UTF-16 units, as JavaScript and DevTools count columns. */
    private static function utf16Length(string $text): int
    {
        return preg_match('/[\x80-\xff]/', $text) === 1 ? strlen((string) mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) >> 1 : strlen($text);
    }

    /** A number in base64 VLQ, as source maps write them. */
    private static function vlq(int $n): string
    {
        $v = $n < 0 ? ((-$n) << 1) | 1 : $n << 1;
        $out = '';
        do {
            $digit = $v & 31;
            $v >>= 5;
            if ($v > 0) {
                $digit |= 32;
            }
            $out .= self::BASE64[$digit];
        } while ($v > 0);
        return $out;
    }
}
