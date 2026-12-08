<?php
declare(strict_types=1);

// CLI helper: DOM paths (tag:index/...) of every element in pre-order, as the
// server computes them with HtmlParser::domPath().
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__, 2) . '/bootstrap.php';

use WYSite\Html\HtmlParser;

$dom = HtmlParser::parseDocument((string) file_get_contents($argv[1] ?? ''));
$out = [];
$walk = static function (DOMNode $node) use (&$walk, &$out): void {
    foreach ($node->childNodes as $child) {
        if ($child instanceof DOMElement) {
            $out[] = implode('/', array_map(static fn(array $s): string => $s['tag'] . ':' . $s['index'], HtmlParser::domPath($child)));
            $walk($child);
        }
    }
};
$walk($dom);
echo json_encode($out);
