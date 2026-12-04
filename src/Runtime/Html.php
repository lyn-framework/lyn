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
        $lowerTag = strtolower($tag);
        unset($attrs['key']); // key={...} identifies list rows in the browser; it is not an attribute
        // html={...}: trusted HTML as the element's content, not escaped
        if (array_key_exists('html', $attrs)) {
            $html = $attrs['html'];
            $children = [$html instanceof RawHtml ? $html : new RawHtml($html === null || $html === false ? '' : (string) $html)];
            unset($attrs['html']);
        }
        // value={...} works on <textarea> and <select> as in the browser: the text, or the option to select
        if ($lowerTag === 'textarea' && array_key_exists('value', $attrs)) {
            $children = [$attrs['value'] === null || $attrs['value'] === false ? '' : $attrs['value']];
            unset($attrs['value']);
        }
        if ($lowerTag === 'select' && array_key_exists('value', $attrs)) {
            $selected = $attrs['value'];
            unset($attrs['value']);
            $inner = self::selectOptions(self::renderChildren($children), $selected);
            return new RawHtml('<' . $tag . self::renderAttributes($attrs) . ">{$inner}</{$tag}>");
        }
        $attrString = self::renderAttributes($attrs);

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

    /** Marks the options whose value is $selected (one of them, for an array) and unmarks the others. */
    private static function selectOptions(string $html, mixed $selected): string
    {
        $wanted = array_map(
            static fn (mixed $v): string => is_bool($v) ? ($v ? '1' : '') : (string) $v,
            is_array($selected) ? array_values($selected) : [$selected ?? ''],
        );
        $found = false;
        return (string) preg_replace_callback('~<option\b([^>]*)>(.*?)(?=</option>|<option\b|</select>|</optgroup>|$)~is', static function (array $m) use ($wanted, &$found, $selected): string {
            $attrs = (string) preg_replace('~\sselected(?:="[^"]*")?(?=[\s>/]|$)~i', '', $m[1]);
            $value = preg_match('~\svalue="([^"]*)"~i', $attrs, $v)
                ? html_entity_decode($v[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')
                : trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (in_array($value, $wanted, true) && (!$found || is_array($selected))) {
                $found = true;
                $attrs .= ' selected';
            }
            return "<option{$attrs}>{$m[2]}";
        }, $html);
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
