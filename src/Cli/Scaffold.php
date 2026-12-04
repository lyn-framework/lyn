<?php

declare(strict_types=1);

namespace Lyn\Cli;

use RuntimeException;

/**
 * Creates component files that follow the project's folder and namespace layout.
 */
final class Scaffold
{
    /**
     * @param string $name component name, optionally in folders: "Cart/LineItem" or "Cart\LineItem"
     * @param string $dir the source directory to create it in
     * @param string|null $namespace the namespace that directory maps to (null: none)
     * @return string the created file's path
     */
    public static function component(string $name, string $dir, ?string $namespace, bool $interactive): string
    {
        $parts = array_values(array_filter(preg_split('~[/\\\\]+~', trim($name)) ?: [], static fn (string $p): bool => $p !== ''));
        if ($parts === []) {
            throw new RuntimeException('Give the component a name, for example Cart/LineItem');
        }
        foreach ($parts as $part) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $part)) {
                throw new RuntimeException("'{$part}' is not a valid name: use letters, digits and underscores");
            }
        }
        $component = array_pop($parts);
        if (!ctype_upper($component[0])) {
            throw new RuntimeException("Component names start with a capital letter: {$component}");
        }

        $folder = rtrim($dir, '/\\') . ($parts === [] ? '' : '/' . implode('/', $parts));
        $path = "{$folder}/{$component}.lyn";
        if (file_exists($path)) {
            throw new RuntimeException("{$path} already exists");
        }

        $ns = trim(implode('\\', array_filter([$namespace === null ? '' : trim($namespace, '\\'), ...$parts])), '\\');
        $class = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $component));
        $header = "<?php\n\n" . ($ns !== '' ? "namespace {$ns};\n\n" : '');

        $body = $interactive
            ? <<<PHP
                function {$component}(int \$initial = 0): mixed
                {
                    \$count = state(\$initial);

                    return (
                        <div class="{$class}">
                            <p>Count: {\$count}</p>
                            <button type="button" onClick={() => \$count++}>Add one</button>
                        </div>
                    );
                }

                PHP
            : <<<PHP
                function {$component}(mixed \$children = null): mixed
                {
                    return <div class="{$class}">{\$children}</div>;
                }

                PHP;

        if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new RuntimeException("Cannot create {$folder}");
        }
        file_put_contents($path, $header . $body);
        return $path;
    }
}
