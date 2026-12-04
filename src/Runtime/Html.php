<?php

declare(strict_types=1);

namespace Lyn\Runtime;

use Stringable;

final class Html
{
    private const VOID_TAGS = [
        'area' => true,
        'base' => true,
        'br' => true,
        'col' => true,
        'embed' => true,
        'hr' => true,
        'img' => true,
        'input' => true,
        'link' => true,
        'meta' => true,
        'param' => true,
        'source' => true,
        'track' => true,
        'wbr' => true,
    ];

    private const BOOLEAN_ATTRS = [
        'disabled' => true,
        'checked' => true,
        'selected' => true,
        'readonly' => true,
        'required' => true,
        'multiple' => true,
        'hidden' => true,
        'open' => true,
        'autofocus' => true,
        'novalidate' => true,
    ];

    public static function escape(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return '';
        }

        if ($value instanceof RawHtml) {
            return $value->html;
        }

        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function text(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return '';
        }

        if ($value instanceof RawHtml) {
            return $value->html;
        }

        if (is_array($value)) {
            return implode('', array_map(static fn (mixed $item): string => self::text($item), $value));
        }

        if (is_scalar($value) || $value instanceof Stringable) {
            return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        return '';
    }

    public static function element(string $tag, array $attrs = [], mixed ...$children): RawHtml
    {
        $attrString = self::renderAttributes($attrs);
        $lowerTag = strtolower($tag);

        if (isset(self::VOID_TAGS[$lowerTag])) {
            return new RawHtml("<{$tag}{$attrString}>");
        }

        if ($lowerTag === 'style') {
            $css = implode('', array_map(static function (mixed $c): string {
                if ($c instanceof RawHtml) {
                    return $c->html;
                }
                return is_scalar($c) || $c instanceof Stringable ? (string) $c : '';
            }, $children));
            $css = str_ireplace('</style', '<\/style', $css);
            return new RawHtml("<{$tag}{$attrString}>{$css}</{$tag}>");
        }

        $inner = self::renderChildren($children);
        return new RawHtml("<{$tag}{$attrString}>{$inner}</{$tag}>");
    }

    public static function fragment(mixed ...$children): RawHtml
    {
        return new RawHtml(self::renderChildren($children));
    }

    public static function renderChildren(array $children): string
    {
        $out = '';
        foreach ($children as $child) {
            if ($child === null || is_bool($child)) {
                continue;
            }
            if (is_array($child)) {
                $out .= self::renderChildren($child);
                continue;
            }
            if ($child instanceof RawHtml) {
                $out .= $child->html;
                continue;
            }
            $out .= self::text($child);
        }

        return $out;
    }

    public static function renderAttributes(array $attrs): string
    {
        $parts = [];
        foreach ($attrs as $name => $value) {
            if ($value === null || $value === false) {
                continue;
            }

            $attrName = self::normalizeAttrName((string) $name);

            if ($attrName === 'style' && is_array($value)) {
                $styleChunks = [];
                foreach ($value as $prop => $propVal) {
                    if ($propVal === null || $propVal === false) {
                        continue;
                    }
                    $styleChunks[] = $prop . ':' . $propVal;
                }
                $value = implode(';', $styleChunks);
            } elseif ($attrName === 'class' && is_array($value)) {
                $classes = [];
                foreach ($value as $k => $v) {
                    if (is_int($k)) {
                        if ($v) {
                            $classes[] = (string) $v;
                        }
                    } elseif ($v) {
                        $classes[] = (string) $k;
                    }
                }
                $value = implode(' ', $classes);
            }

            if ($value === true || (isset(self::BOOLEAN_ATTRS[strtolower($attrName)]) && $value)) {
                if (isset(self::BOOLEAN_ATTRS[strtolower($attrName)]) || $value === true) {
                    $parts[] = $attrName;
                    continue;
                }
            }

            $parts[] = $attrName . '="' . htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }

        return $parts === [] ? '' : ' ' . implode(' ', $parts);
    }

    private static function normalizeAttrName(string $name): string
    {
        return match ($name) {
            'className' => 'class',
            'htmlFor' => 'for',
            default => $name,
        };
    }

    public static function isVoidTag(string $tag): bool
    {
        return isset(self::VOID_TAGS[strtolower($tag)]);
    }
}
