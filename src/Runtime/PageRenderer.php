<?php

declare(strict_types=1);

namespace Lyn\Runtime;

final class PageRenderer
{
    public static function renderDocument(
        RawHtml|string $body,
        string $title = 'Lyn App',
        string $runtimePath = '/lyn.js',
        ?string $compiledBundlePath = null,
        bool $inlineRuntime = false,
        string $headExtra = '',
        string $rpcPath = '/_lyn/rpc',
    ): string {
        $bodyHtml = $body instanceof RawHtml ? $body->html : $body;
        $componentJs = ComponentRegistry::collectScripts();

        $scripts = '';
        if ($inlineRuntime) {
            $runtimeFile = dirname(__DIR__, 2) . '/runtime/lyn.js';
            $runtimeCode = is_file($runtimeFile) ? file_get_contents($runtimeFile) : '';
            $scripts .= "<script data-lyn-runtime>\n{$runtimeCode}\n</script>\n";
        } else {
            $scripts .= '<script data-lyn-runtime src="' . Html::escape($runtimePath) . "\"></script>\n";
        }

        if ($compiledBundlePath !== null) {
            $scripts .= '<script src="' . Html::escape($compiledBundlePath) . "\"></script>\n";
        } elseif ($componentJs !== '') {
            // Never let script text close the <script> element early
            $safeJs = str_ireplace(['</script', '<!--'], ['<\/script', '<\!--'], $componentJs);
            $scripts .= "<script data-lyn-components>\n{$safeJs}\n</script>\n";
        }

        $safeTitle = Html::escape($title);
        $rpcMeta = '<meta name="lyn-rpc" content="' . Html::escape($rpcPath) . '">';

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{$safeTitle}</title>
    {$rpcMeta}
    {$headExtra}
</head>
<body>
{$bodyHtml}
{$scripts}</body>
</html>
HTML;
    }
}
