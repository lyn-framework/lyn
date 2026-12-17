<?php

declare(strict_types=1);

namespace Lyn\Compiler;

use Lyn\Runtime\Reads;

/**
 * The server-side values a piece of browser code reads, which the server sends with the page.
 *
 * Each comes with the path it is read on: the conditions that read no state (if (!$admin) return ...) it sits
 * behind, and which way they have to go. The server decides those when it renders (ComponentContext::decide()), so
 * the browser code of a branch it ruled out never runs on that page, and the values only that branch reads aren't
 * sent. Conditions that read state don't count: the browser can go either way.
 */
final class Captures
{
    /**
     * @var array<string, array{path: array<int, bool>, reads: array<string, array<string, mixed>|true>, decisions: array<int, true>}>
     *      by path: what is read of each value there, and the decisions the browser code asks for there
     */
    private array $paths = [];

    private string $quiet = '@';

    /** @param array<int, array{expr: string}> $decisions ComponentDefinition::$decisions */
    public function __construct(private readonly array $decisions)
    {
    }

    /**
     * @param array<int, bool> $path decision => the way it goes, outermost first
     * @param list<int|string|null> $steps
     */
    public function read(array $path, string $name, array $steps, bool $whole): void
    {
        $at = &$this->at($path);
        $at['reads'][$name] = Reads::add($at['reads'][$name] ?? [], $steps, $whole);
    }

    /** @param array<int, bool> $path */
    public function decision(array $path, int $id): void
    {
        $at = &$this->at($path);
        $at['decisions'][$id] = true;
    }

    public function merge(self $other): void
    {
        foreach ($other->paths as $from) {
            $at = &$this->at($from['path']);
            foreach ($from['reads'] as $name => $what) {
                $at['reads'][$name] = isset($at['reads'][$name]) ? Reads::merge($at['reads'][$name], $what) : $what;
            }
            $at['decisions'] += $from['decisions'];
            unset($at);
        }
    }

    public function isEmpty(): bool
    {
        return $this->paths === [];
    }

    /** @return list<array{path: array<int, bool>, names: list<string>, decisions: list<int>}> */
    public function paths(): array
    {
        return array_values(array_map(static fn (array $at): array => [
            'path' => $at['path'],
            'names' => array_map(strval(...), array_keys($at['reads'])),
            'decisions' => array_keys($at['decisions']),
        ], $this->paths));
    }

    /** The name the browser knows a decision by, among the component's props (not one a PHP variable can have). */
    public static function decisionProp(int $id): string
    {
        return "if:{$id}";
    }

    /**
     * The captures as the last arguments of a ComponentContext method, in PHP: ', [values], [reads], [on a path...]'
     * (see ComponentContext::capture()).
     *
     * @param bool $safe the code runs where some of the variables may not exist: they are null
     * @param bool $early it runs before the ifs whose decisions it needs, so a variable a condition reads that
     *        isn't there yet is a warning. Elsewhere conditions are quiet: `$open && $rows[0]['ok']` may not get to
     *        $rows[0] until the browser opens it
     */
    public function argument(bool $safe = false, bool $early = false): string
    {
        $this->quiet = $early ? '' : '@';
        $base = ['[]', '[]'];
        $branches = [];
        $paths = $this->paths;
        ksort($paths);
        foreach ($paths as $at) {
            $values = [];
            $reads = [];
            foreach (array_keys($at['decisions']) as $id) {
                $values[self::decisionProp($id)] = $this->decisionCode($id);
            }
            ksort($at['reads']);
            foreach ($at['reads'] as $name => $what) {
                $name = (string) $name;
                $what = Reads::spread($what);
                $values[$name] = "\${$name}" . ($safe ? ' ?? null' : '');
                if ($what !== true) {
                    $reads[$name] = $what;
                }
            }
            $pairs = [];
            foreach ($values as $name => $code) {
                $pairs[] = var_export((string) $name, true) . " => {$code}";
            }
            $group = ['[' . implode(', ', $pairs) . ']', self::phpLiteral($reads)];
            if ($at['path'] === []) {
                $base = $group;
                continue;
            }
            $open = [];
            foreach ($at['path'] as $id => $way) {
                $open[] = ($way ? '' : '!') . $this->decisionCode($id);
            }
            $branches[] = implode(' && ', $open) . ' ? ' . self::group($group) . ' : null';
        }
        $args = $branches === [] ? $base : [...$base, '[' . implode(', ', $branches) . ']'];
        while ($args !== [] && $args[count($args) - 1] === '[]') {
            array_pop($args);
        }
        return $args === [] ? '' : ', ' . implode(', ', $args);
    }

    /** @param array{0: string, 1: string} $group */
    private static function group(array $group): string
    {
        return $group[1] === '[]' ? "[{$group[0]}]" : "[{$group[0]}, {$group[1]}]";
    }

    /**
     * A decision where the values are captured. The if itself records it (FileCompiler rewrites its condition); one the
     * server never got to, because an if on state went another way, is decided here: the browser may get there.
     */
    private function decisionCode(int $id): string
    {
        return "(\$__pe->decisions[{$id}] ?? \$__pe->decide({$id}, {$this->quiet}({$this->decisions[$id]['expr']})))";
    }

    public static function phpLiteral(mixed $value): string
    {
        if (!is_array($value)) {
            return var_export($value, true);
        }
        $parts = [];
        foreach ($value as $k => $v) {
            $parts[] = var_export($k, true) . ' => ' . self::phpLiteral($v);
        }
        return '[' . implode(', ', $parts) . ']';
    }

    /**
     * @param array<int, bool> $path
     * @return array{path: array<int, bool>, reads: array<string, array<string, mixed>|true>, decisions: array<int, true>}
     */
    private function &at(array $path): array
    {
        // The order of the conditions doesn't change which values are open, but it does which is decided first
        $key = implode(',', array_map(static fn (int $id, bool $way): string => sprintf('%04d%s', $id, $way ? '+' : '-'), array_keys($path), $path));
        if (!isset($this->paths[$key])) {
            $this->paths[$key] = ['path' => $path, 'reads' => [], 'decisions' => []];
        }
        return $this->paths[$key];
    }
}
