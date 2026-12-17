<?php
// Extract li[data-k] text from raw SSR HTML: php ssr_extract.php file.html
$html = file_get_contents($argv[1]);
$html = substr($html, strpos($html, '<!DOCTYPE'));
$d = new DOMDocument();
@$d->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR);
$x = new DOMXPath($d);
$o = [];
foreach ($x->query('//ul[@id]/li[@data-k]') as $li) {
    $o[$li->parentNode->getAttribute('id') . '.' . $li->getAttribute('data-k')] = $li->textContent;
}
foreach (['csv', 'expr', 'md-src'] as $id) {
    $n = $x->query("//*[@id='$id']")->item(0);
    if ($n) $o[$id] = $n->textContent;
}
echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
