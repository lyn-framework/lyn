<?php

declare(strict_types=1);

namespace Lyn\Compiler;

use Lyn\Compiler\Ast\JsxAttributeNode;
use Lyn\Compiler\Ast\JsxChildNode;
use Lyn\Compiler\Ast\JsxElementNode;
use Lyn\Compiler\Ast\JsxExprNode;
use Lyn\Compiler\Ast\JsxTextNode;

/**
 * Finds JSX in PHP source and parses it into JsxElementNode trees.
 *
 * Every JSX element is replaced in the returned template by a comment placeholder (/*__PE_JSX_{id}__*\/),
 * so the template stays tokenizable PHP. All offsets reported (node offsets, CompileError offsets) are
 * byte offsets in the original .lyn source.
 */
final class JsxParser
{
    private const EXPR_START_TOKENS = [
        '' => true,
        '<?php' => true,
        'return' => true,
        'echo' => true,
        'print' => true,
        'yield' => true,
        'throw' => true,
        'and' => true,
        'or' => true,
        'xor' => true,
        'match' => true,
        '=>' => true,
        '??' => true,
        '&&' => true,
        '||' => true,
        '=' => true,
        '(' => true,
        '[' => true,
        '{' => true,
        ',' => true,
        ';' => true,
        '?' => true,
        ':' => true,
        '!' => true,
        '.' => true,
    ];

    /** Offset of $code[0] in the .lyn source, for the call currently running. */
    private int $base = 0;

    /**
     * Scans a PHP+JSX code fragment, extracting top-level JSX nodes in this scope
     * and replacing them with /*__PE_JSX_{id}__* / placeholders.
     *
     * @return array{template: string, nodes: array<int, JsxElementNode>, placeholders: array<int, array{0: int, 1: int, 2: int, 3: int}>}
     */
    public function extractJsxFromPhp(string $code, int $baseOffset = 0): array
    {
        $savedBase = $this->base;
        $this->base = $baseOffset;
        try {
            return $this->extract($code);
        } finally {
            $this->base = $savedBase;
        }
    }

    /**
     * @return array{template: string, nodes: array<int, JsxElementNode>, placeholders: array<int, array{0: int, 1: int, 2: int, 3: int}>}
     */
    private function extract(string $code): array
    {
        $nodes = [];
        $placeholders = [];
        $out = '';
        $len = strlen($code);
        $i = 0;
        $lastToken = '';

        while ($i < $len) {
            $ch = $code[$i];

            // Whitespace
            if (ctype_space($ch)) {
                $start = $i;
                while ($i < $len && ctype_space($code[$i])) {
                    $i++;
                }
                $out .= substr($code, $start, $i - $start);
                continue;
            }

            // Line comments // or #
            if (($ch === '/' && $i + 1 < $len && $code[$i + 1] === '/') || $ch === '#') {
                // Keep #[Attribute] intact
                if ($ch === '#' && $i + 1 < $len && $code[$i + 1] === '[') {
                    $out .= '#[';
                    $i += 2;
                    $lastToken = '[';
                    continue;
                }
                $start = $i;
                while ($i < $len && $code[$i] !== "\n") {
                    // A closing PHP tag also ends a line comment
                    if ($code[$i] === '?' && $i + 1 < $len && $code[$i + 1] === '>') {
                        break;
                    }
                    $i++;
                }
                $out .= substr($code, $start, $i - $start);
                continue;
            }

            // Block comments /* ... */
            if ($ch === '/' && $i + 1 < $len && $code[$i + 1] === '*') {
                $end = strpos($code, '*/', $i + 2);
                $end = $end === false ? $len : $end + 2;
                $out .= substr($code, $i, $end - $i);
                $i = $end;
                continue;
            }

            // PHP open tag (a short echo tag, <?=, needs nothing special: its '=' starts an expression)
            if ($ch === '<' && substr($code, $i, 5) === '<?php') {
                $out .= '<?php';
                $i += 5;
                $lastToken = '<?php';
                continue;
            }

            // Heredoc / Nowdoc <<<
            if ($ch === '<' && substr($code, $i, 3) === '<<<') {
                $endPos = $this->consumeHeredoc($code, $i);
                $out .= substr($code, $i, $endPos - $i);
                $i = $endPos;
                $lastToken = 'STRING';
                continue;
            }

            // Single-quoted string
            if ($ch === "'") {
                $endPos = $this->consumeSingleQuotedString($code, $i);
                $out .= substr($code, $i, $endPos - $i);
                $i = $endPos;
                $lastToken = 'STRING';
                continue;
            }

            // Double-quoted string
            if ($ch === '"') {
                $endPos = $this->consumeDoubleQuotedString($code, $i);
                $out .= substr($code, $i, $endPos - $i);
                $i = $endPos;
                $lastToken = 'STRING';
                continue;
            }

            // JSX start check
            if ($ch === '<' && isset(self::EXPR_START_TOKENS[$lastToken]) && $this->looksLikeJsxStart($code, $i)) {
                $srcStart = $this->base + $i;
                $node = $this->parseJsxElement($code, $i);
                $id = count($nodes);
                $nodes[$id] = $node;
                $placeholder = "/*__PE_JSX_{$id}__*/";
                $tStart = strlen($out);
                $out .= $placeholder;
                $placeholders[] = [$tStart, $srcStart, strlen($out), $this->base + $i];
                $lastToken = 'EXPR';
                continue;
            }

            // Multi-char operators
            $two = $i + 1 < $len ? substr($code, $i, 2) : '';
            if (in_array($two, ['=>', '??', '&&', '||', '==', '!=', '<=', '>=', '::', '->', '++', '--', '+=', '-=', '.='], true)) {
                $out .= $two;
                $i += 2;
                $lastToken = $two;
                continue;
            }

            // Identifiers / keywords
            if (ctype_alpha($ch) || $ch === '_' || $ch === '\\') {
                $start = $i;
                while ($i < $len && (ctype_alnum($code[$i]) || $code[$i] === '_' || $code[$i] === '\\')) {
                    $i++;
                }
                $word = substr($code, $start, $i - $start);
                $out .= $word;
                $lastToken = strtolower($word);
                continue;
            }

            // Variables
            if ($ch === '$') {
                $start = $i;
                $i++;
                while ($i < $len && (ctype_alnum($code[$i]) || $code[$i] === '_')) {
                    $i++;
                }
                $out .= substr($code, $start, $i - $start);
                $lastToken = 'VAR';
                continue;
            }

            // Numbers
            if (ctype_digit($ch)) {
                $start = $i;
                while ($i < $len && (ctype_alnum($code[$i]) || $code[$i] === '_' || $code[$i] === '.')) {
                    $i++;
                }
                $out .= substr($code, $start, $i - $start);
                $lastToken = 'NUM';
                continue;
            }

            $out .= $ch;
            $i++;
            $lastToken = $ch;
        }

        return ['template' => $out, 'nodes' => $nodes, 'placeholders' => $placeholders];
    }

    private function looksLikeJsxStart(string $code, int $pos): bool
    {
        $len = strlen($code);
        if ($pos + 1 >= $len) {
            return false;
        }

        $next = $code[$pos + 1];
        if ($next === '>') {
            return true; // Fragment <>
        }

        if (!ctype_alpha($next) && $next !== '_') {
            return false;
        }

        $p = $pos + 2;
        while ($p < $len && (ctype_alnum($code[$p]) || $code[$p] === '_' || $code[$p] === '-')) {
            $p++;
        }

        if ($p >= $len) {
            return false;
        }

        $after = $code[$p];
        return ctype_space($after) || $after === '>' || $after === '/';
    }

    private function error(string $message, int $localOffset): CompileError
    {
        return new CompileError($message, $this->base + $localOffset);
    }

    private function parseJsxElement(string $code, int &$i): JsxElementNode
    {
        $len = strlen($code);
        // Callers have checked looksLikeJsxStart(): '<' then '>' or a letter
        $start = $i;
        $i++;

        // Fragment <>...</>
        if ($i < $len && $code[$i] === '>') {
            $i++;
            $children = $this->parseJsxChildren($code, $i, '', $start);
            return new JsxElementNode('', true, false, [], $children, $this->base + $start);
        }

        // Tag name
        $tagStart = $i;
        while ($i < $len && (ctype_alnum($code[$i]) || $code[$i] === '_' || $code[$i] === '-')) {
            $i++;
        }
        $tag = substr($code, $tagStart, $i - $tagStart);

        $attributes = $this->parseJsxAttributes($code, $i, $tag);
        $isComponent = ctype_upper($tag[0]);

        // Self-closing />
        if ($i + 1 < $len && $code[$i] === '/' && $code[$i + 1] === '>') {
            $i += 2;
            return new JsxElementNode($tag, false, $isComponent, $attributes, [], $this->base + $start);
        }

        if ($i >= $len || $code[$i] !== '>') {
            throw $this->error("Expected '>' to end the opening tag <{$tag}>", min($i, $len));
        }
        $i++;

        $children = $this->parseJsxChildren($code, $i, $tag, $start);
        if (!$isComponent && $children !== []) {
            foreach ($attributes as $attr) {
                if ($attr->name === 'html') {
                    throw $this->error("<{$tag} html={...}> sets the element's content, so it can't also have children", $attr->offset - $this->base);
                }
            }
        }

        return new JsxElementNode($tag, false, $isComponent, $attributes, $children, $this->base + $start);
    }

    /**
     * @return JsxAttributeNode[]
     */
    private function parseJsxAttributes(string $code, int &$i, string $tag): array
    {
        $len = strlen($code);
        $attrs = [];
        $seen = [];

        while ($i < $len) {
            while ($i < $len && ctype_space($code[$i])) {
                $i++;
            }

            if ($i >= $len || $code[$i] === '>' || ($code[$i] === '/' && $i + 1 < $len && $code[$i + 1] === '>')) {
                break;
            }

            if ($code[$i] === '{') {
                $peek = ltrim(substr($code, $i + 1, 8));
                if (str_starts_with($peek, '...')) {
                    throw $this->error("Spread attributes ({...}) are not supported on <{$tag}>; pass each attribute explicitly", $i);
                }
                throw $this->error("Unexpected '{' in the attributes of <{$tag}>; an attribute needs a name, as in name={...}", $i);
            }

            $nameStart = $i;
            while ($i < $len && (ctype_alnum($code[$i]) || $code[$i] === '_' || $code[$i] === '-' || $code[$i] === ':' || $code[$i] === '.')) {
                $i++;
            }
            $name = substr($code, $nameStart, $i - $nameStart);
            if ($name === '') {
                throw $this->error("Unexpected character '{$code[$i]}' in the attributes of <{$tag}>", $i);
            }
            if (isset($seen[$name])) {
                throw $this->error("Attribute '{$name}' appears twice on <{$tag}>", $nameStart);
            }
            $seen[$name] = true;

            while ($i < $len && ctype_space($code[$i])) {
                $i++;
            }

            if ($i >= $len || $code[$i] !== '=') {
                $attrs[] = new JsxAttributeNode($name, JsxAttributeNode::KIND_BOOL, 'true', null, $this->base + $nameStart);
                continue;
            }

            $i++; // skip '='
            while ($i < $len && ctype_space($code[$i])) {
                $i++;
            }

            if ($i >= $len) {
                throw $this->error("Unexpected end of file after '{$name}='", $len);
            }

            if ($code[$i] === '"' || $code[$i] === "'") {
                $quote = $code[$i];
                $quoteStart = $i;
                $i++;
                $valStart = $i;
                while ($i < $len && $code[$i] !== $quote) {
                    $i++;
                }
                if ($i >= $len) {
                    throw $this->error("Unclosed quote in the value of '{$name}' on <{$tag}>", $quoteStart);
                }
                // Like HTML, attribute strings are literal text; entities such as &amp; are decoded.
                $val = html_entity_decode(substr($code, $valStart, $i - $valStart), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $i++; // closing quote
                $attrs[] = new JsxAttributeNode($name, JsxAttributeNode::KIND_STRING, $val, null, $this->base + $nameStart);
            } elseif ($code[$i] === '{') {
                $braceAt = $i;
                $expr = $this->parseBracedExpr($code, $i);
                if ($expr === null) {
                    throw $this->error("Attribute '{$name}' has an empty {} value", $braceAt);
                }
                $attr = new JsxAttributeNode($name, JsxAttributeNode::KIND_EXPR, '', $expr, $this->base + $nameStart);
                // On an element, onclick={...} isn't an event handler (that's onClick): it would render its value as
                // the inline JavaScript of the attribute (browsers read attribute names in any case), where escaping
                // doesn't help. A component's props are its own, so a prop such as online={...} stays allowed.
                if (!ctype_upper($tag[0]) && !$attr->isEventHandler() && preg_match('/^on[a-z]/i', $name)) {
                    $suggest = 'on' . ucfirst(strtolower(substr($name, 2)));
                    throw $this->error(
                        "'{$name}={...}' on <{$tag}> isn't an event handler: write {$suggest}={...} (on plus a capital letter)."
                        . " Written as '{$name}', the value would become inline JavaScript in the page",
                        $nameStart,
                    );
                }
                // An iframe's srcdoc is a whole page that runs as this site: from data, it is script injection
                if (!ctype_upper($tag[0]) && strtolower($name) === 'srcdoc') {
                    throw $this->error(
                        "'srcdoc={...}' on <{$tag}> isn't allowed: the value would run as a page of this site."
                        . ' Write a literal srcdoc="...", or point src= at a page',
                        $nameStart,
                    );
                }
                $attrs[] = $attr;
            } else {
                throw $this->error("The value of '{$name}' must be in quotes or in {...}", $i);
            }
        }

        return $attrs;
    }

    /**
     * @return JsxChildNode[]
     */
    private function parseJsxChildren(string $code, int &$i, string $closingTag, int $openOffset): array
    {
        $len = strlen($code);
        $children = [];
        $textBuf = '';

        $flushText = static function () use (&$textBuf, &$children): void {
            if ($textBuf === '') {
                return;
            }
            $normalized = self::normalizeJsxText($textBuf);
            $textBuf = '';
            if ($normalized !== '') {
                $decoded = html_entity_decode($normalized, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $children[] = new JsxTextNode($decoded);
            }
        };

        $rawText = in_array(strtolower($closingTag), ['style', 'script'], true);

        while ($i < $len) {
            // Closing tag </tag> or </>
            if ($code[$i] === '<' && $i + 1 < $len && $code[$i + 1] === '/') {
                $closeAt = $i;
                $i += 2;
                $closeStart = $i;
                while ($i < $len && (ctype_alnum($code[$i]) || $code[$i] === '_' || $code[$i] === '-')) {
                    $i++;
                }
                $foundClose = substr($code, $closeStart, $i - $closeStart);

                if ($rawText && strcasecmp($foundClose, $closingTag) !== 0) {
                    // Inside <style>/<script>, '</' that is not our closing tag is just text
                    $textBuf .= substr($code, $closeAt, $i - $closeAt);
                    continue;
                }

                $flushText();
                while ($i < $len && ctype_space($code[$i])) {
                    $i++;
                }
                if ($i >= $len || $code[$i] !== '>') {
                    throw $this->error("Expected '>' in closing tag </{$foundClose}>", min($i, $len));
                }
                $i++;

                if ($foundClose !== $closingTag) {
                    $expected = $closingTag === '' ? '</>' : "</{$closingTag}>";
                    $actual = $foundClose === '' ? '</>' : "</{$foundClose}>";
                    $opened = $closingTag === '' ? '<>' : "<{$closingTag}>";
                    throw $this->error("Mismatched JSX closing tag: expected {$expected} to close {$opened}, got {$actual}", $closeAt);
                }

                return $children;
            }

            // Nested JSX element or fragment
            if (!$rawText && $code[$i] === '<' && $this->looksLikeJsxStart($code, $i)) {
                $flushText();
                $children[] = $this->parseJsxElement($code, $i);
                continue;
            }

            // Expression {...}
            if ($code[$i] === '{') {
                $flushText();
                $expr = $this->parseBracedExpr($code, $i);
                if ($expr !== null) {
                    $children[] = $expr;
                }
                continue;
            }

            $textBuf .= $code[$i];
            $i++;
        }

        $opened = $closingTag === '' ? '<>' : "<{$closingTag}>";
        $expected = $closingTag === '' ? '</>' : "</{$closingTag}>";
        throw $this->error("{$opened} is never closed; expected {$expected}", $openOffset);
    }

    /**
     * Parses {...}. Returns null for an empty expression or one holding only comments, such as {/* note *\/}.
     */
    private function parseBracedExpr(string $code, int &$i): ?JsxExprNode
    {
        $len = strlen($code);
        $open = $i; // callers have checked that $code[$i] is '{'
        $i++;
        $start = $i;
        $depth = 1;
        $lastToken = '';

        while ($i < $len && $depth > 0) {
            $ch = $code[$i];
            if (ctype_space($ch)) {
                $i++;
                continue;
            }
            if ($ch === "'" || $ch === '"') {
                $quoteAt = $i;
                $i = $ch === "'" ? $this->consumeSingleQuotedString($code, $i) : $this->consumeDoubleQuotedString($code, $i);
                if ($i >= $len && $code[$len - 1] !== $ch) {
                    throw $this->error("Unclosed string {$ch}...{$ch} in a JSX expression {...}", $quoteAt);
                }
                $lastToken = 'STRING';
                continue;
            }
            if ($ch === '<' && substr($code, $i, 3) === '<<<') {
                $i = $this->consumeHeredoc($code, $i);
                $lastToken = 'STRING';
                continue;
            }
            // A nested element: skip it whole so its text (an apostrophe in "don't") is not read as PHP
            if ($ch === '<' && isset(self::EXPR_START_TOKENS[$lastToken]) && $this->looksLikeJsxStart($code, $i)) {
                $this->parseJsxElement($code, $i);
                $lastToken = 'EXPR';
                continue;
            }
            if (ctype_alpha($ch) || $ch === '_' || $ch === '\\') {
                $wordStart = $i;
                while ($i < $len && (ctype_alnum($code[$i]) || $code[$i] === '_' || $code[$i] === '\\')) {
                    $i++;
                }
                $lastToken = strtolower(substr($code, $wordStart, $i - $wordStart));
                continue;
            }
            if ($ch === '$' || ctype_digit($ch)) {
                $i++;
                while ($i < $len && (ctype_alnum($code[$i]) || $code[$i] === '_')) {
                    $i++;
                }
                $lastToken = 'VAR';
                continue;
            }
            $two = substr($code, $i, 2);
            if (in_array($two, ['=>', '??', '&&', '||', '==', '!=', '<=', '>=', '::', '->', '++', '--', '+=', '-=', '.='], true)) {
                $i += 2;
                $lastToken = $two;
                continue;
            }
            if ($ch === '/' && $i + 1 < $len && $code[$i + 1] === '/') {
                while ($i < $len && $code[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($ch === '/' && $i + 1 < $len && $code[$i + 1] === '*') {
                $end = strpos($code, '*/', $i + 2);
                $i = $end === false ? $len : $end + 2;
                continue;
            }
            if ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    $raw = substr($code, $start, $i - $start);
                    $i++; // consume closing '}'
                    $leading = strlen($raw) - strlen(ltrim($raw));
                    $trimmed = trim($raw);
                    if ($this->isOnlyComments($trimmed)) {
                        return null;
                    }
                    $extracted = $this->extractJsxFromPhp($trimmed, $this->base + $start + $leading);
                    return new JsxExprNode(
                        $extracted['template'],
                        $trimmed,
                        $extracted['nodes'],
                        $this->base + $start + $leading,
                        $extracted['placeholders'],
                    );
                }
            }
            $lastToken = $ch;
            $i++;
        }

        throw $this->error("Unclosed '{' in JSX", $open);
    }

    private function isOnlyComments(string $code): bool
    {
        if ($code === '') {
            return true;
        }
        $tokens = @token_get_all('<?php ' . $code);
        foreach (array_slice($tokens, 1) as $tok) {
            if (!is_array($tok) || !in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return false;
            }
        }
        return true;
    }

    private static function normalizeJsxText(string $text): string
    {
        if (!str_contains($text, "\n") && !str_contains($text, "\r")) {
            return $text;
        }

        $lines = preg_split('/\r\n|\n|\r/', $text) ?: [];
        $lastIdx = count($lines) - 1;
        $cleaned = [];

        foreach ($lines as $idx => $line) {
            $trimmed = $line;
            if ($idx > 0) {
                $trimmed = ltrim($trimmed, " \t");
            }
            if ($idx < $lastIdx) {
                $trimmed = rtrim($trimmed, " \t");
            }
            if ($trimmed !== '') {
                $cleaned[] = $trimmed;
            }
        }

        return implode(' ', $cleaned);
    }

    private function consumeSingleQuotedString(string $code, int $i): int
    {
        $len = strlen($code);
        $i++; // skip opening '
        while ($i < $len) {
            if ($code[$i] === '\\' && $i + 1 < $len) {
                $i += 2;
                continue;
            }
            if ($code[$i] === "'") {
                return $i + 1;
            }
            $i++;
        }
        return $len;
    }

    private function consumeDoubleQuotedString(string $code, int $i): int
    {
        $len = strlen($code);
        $i++; // skip opening "
        while ($i < $len) {
            if ($code[$i] === '\\' && $i + 1 < $len) {
                $i += 2;
                continue;
            }
            if ($code[$i] === '{' && $i + 1 < $len && $code[$i + 1] === '$') {
                $i += 2;
                $depth = 1;
                while ($i < $len && $depth > 0) {
                    if ($code[$i] === "'") {
                        $i = $this->consumeSingleQuotedString($code, $i);
                        continue;
                    }
                    if ($code[$i] === '"') {
                        $i = $this->consumeDoubleQuotedString($code, $i);
                        continue;
                    }
                    if ($code[$i] === '{') {
                        $depth++;
                    } elseif ($code[$i] === '}') {
                        $depth--;
                    }
                    $i++;
                }
                continue;
            }
            if ($code[$i] === '"') {
                return $i + 1;
            }
            $i++;
        }
        return $len;
    }

    private function consumeHeredoc(string $code, int $i): int
    {
        $len = strlen($code);
        if (!preg_match('/\G<<<[ \t]*([\'"]?)([A-Za-z_][A-Za-z0-9_]*)\1\r?\n/', $code, $m, 0, $i)) {
            return $i + 3;
        }
        $label = $m[2];
        $pos = $i + strlen($m[0]);

        while ($pos < $len) {
            $nl = strpos($code, "\n", $pos);
            $lineEnd = $nl === false ? $len : $nl;
            $line = rtrim(substr($code, $pos, $lineEnd - $pos), "\r");
            $trimmed = ltrim($line, " \t");
            if (preg_match('/^' . preg_quote($label, '/') . '\b/', $trimmed)) {
                // The closing label ends the heredoc; anything after it on the line (;, ), ,) is code.
                $labelEnd = $pos + (strlen($line) - strlen($trimmed)) + strlen($label);
                return $labelEnd;
            }
            if ($nl === false) {
                break;
            }
            $pos = $nl + 1;
        }

        return $len;
    }
}
