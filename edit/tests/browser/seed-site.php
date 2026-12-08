<?php
declare(strict_types=1);

/**
 * CLI helper for run.mjs: installs a freshly copied WYSite into <site root> without the install form
 * (the same steps as AuthController 'install-submit'), then writes the fixture pages the browser checks use.
 *
 *   php seed-site.php <site root>
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = rtrim((string) ($argv[1] ?? ''), '/');
if ($root === '' || !is_file($root . '/edit/bootstrap.php')) {
    fwrite(STDERR, "Usage: php seed-site.php <site root holding a copy of edit/>\n");
    exit(1);
}
require_once $root . '/edit/bootstrap.php';

use WYSite\App;

const ADMIN_USER = 'testadmin';
const ADMIN_PASSWORD = 'disposable-test-password';

/** 1x1 red PNG: enough for naturalWidth > 0. */
const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

function put(string $root, string $path, string $contents): void
{
    @mkdir(dirname($root . '/' . $path), 0775, true);
    file_put_contents($root . '/' . $path, $contents);
}

$app = new App($root, $root . '/edit', '/edit', '');
$app->auth()->createUser(ADMIN_USER, ADMIN_PASSWORD, true);
$app->settings()->save(['site_name' => 'Browser Test Site'], true);
$app->themes()->publishScaffold($app->themes()->activeThemeId());

// Theme-adopted pages (shared templates, shared main menu).
$home = $app->pages()->createPage(['title' => 'Home', 'kind' => 'home', 'body' => '<p>Welcome home.</p>']);
$about = $app->pages()->createPage(['title' => 'About Us', 'slug' => 'about', 'kind' => 'page', 'body' => '<p>About text.</p><img id="pic" src="img/x.png" alt="">', 'add_to_menu' => true]);
$contact = $app->pages()->createPage(['title' => 'Contact', 'slug' => 'contact', 'kind' => 'page', 'body' => '<p>Call 555-0100.</p>', 'add_to_menu' => true]);

// Shared assets for the hand-made and imported-style pages.
put($root, 'css/x.css', ".x-title { color: rgb(1, 2, 3); }\n");
put($root, 'css/imported.css', ".imp-title { color: rgb(4, 5, 6); }\n");
put($root, 'docs/css/docs.css', ".docs-note { color: rgb(7, 8, 9); }\n");
put($root, 'img/x.png',(string) base64_decode(PNG));
put($root, 'docs/img/x.png', (string) base64_decode(PNG));

// Imported-style page: lives in a folder but carries its own <base href="../">, so its URLs are site-relative.
put($root, 'imported/index.html', <<<'HTML'
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Imported</title>
<base href="../">
<link rel="stylesheet" href="css/imported.css">
</head><body><main><h1 class="imp-title">Imported page</h1><img id="pic" src="img/x.png" alt="x"></main></body></html>
HTML);

// Hand-made page in a subfolder with no <base>: img/x.png is docs/img/x.png, ../css/x.css is /css/x.css.
put($root, 'docs/guide.html', <<<'HTML'
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Guide</title>
<link rel="stylesheet" href="../css/x.css">
<link rel="stylesheet" href="css/docs.css">
</head><body><main><h1 class="x-title">Guide</h1><p class="docs-note">Note</p><img id="pic" src="img/x.png" alt="x"></main></body></html>
HTML);

// Standalone page for the in-place round-trip: odd whitespace and attributes outside the edited section must survive.
put($root, 'plain.html', "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n<title>Plain</title>\n<style>body{font-family:serif}  .a{color:#123}</style>\n</head>\n<body class=\"p\"   data-keep='1'>\n<header id=\"top\"><h1>Plain site</h1></header>\n\n<section id=\"one\" class=\"a\">\n  <h2>First</h2>\n  <p>First section text.</p>\n</section>\n\n<section id=\"two\" class=\"b\">\n  <h2>Second</h2>\n  <p>Second section text.</p>\n</section>\n<footer id=\"bottom\"><p>Footer &copy; text</p></footer>\n</body>\n</html>\n");

// Standalone page with a styled card, for the Arrange checks (duplicate, move, copy/paste with its look).
put($root, 'cards.html', <<<'HTML'
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>Cards</title>
<style>
  #features .grid > .card { padding: 24px; background-color: rgb(240, 200, 100); border-radius: 12px; }
  #features .card h3 { color: rgb(200, 0, 0); letter-spacing: 2px; }
</style>
</head><body>
<section id="features"><div class="grid"><div class="card" id="c1"><h3>One</h3><label for="f1">Name</label> <input id="f1"></div></div></section>
<section id="other"><p>Other section</p></section>
</body></html>
HTML);

echo json_encode([
    'home' => $home['path'],
    'about' => $about['path'],
    'contact' => $contact['path'],
    'user' => ADMIN_USER,
    'password' => ADMIN_PASSWORD,
], JSON_UNESCAPED_SLASHES), "\n";
