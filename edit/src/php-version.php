<?php
// The first thing edit/index.php, edit/public.php, edit/tick.php and edit/cli.php load.
// WYSite needs PHP 8.2. On an older PHP the code fails part-way through a request (or does not even parse), and
// the browser shows a blank "HTTP ERROR 500", so this says why instead. Keep this file, and the lines before its
// require in those three files, readable by old PHP versions (CI runs the entry points on PHP 7.4 and 8.1).

if (PHP_VERSION_ID < 80200) {
    $wysitePhpMessage = 'WYSite needs PHP 8.2 or newer (8.4 is recommended), but this site runs PHP ' . PHP_VERSION . '.'
        . ' Choose a newer PHP version for this site in your hosting control panel'
        . ' (Virtualmin: Server Configuration > PHP Options; cPanel: MultiPHP Manager), then try again.';
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $wysitePhpMessage . PHP_EOL);
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>WYSite needs PHP 8.2</title></head>'
        . '<body style="font:16px/1.5 system-ui,sans-serif;max-width:40rem;margin:3rem auto;padding:0 1rem">'
        . '<h1>WYSite needs PHP 8.2 or newer</h1><p>' . htmlspecialchars($wysitePhpMessage, ENT_QUOTES, 'UTF-8') . '</p></body></html>';
    exit;
}
