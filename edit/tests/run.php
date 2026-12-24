<?php
declare(strict_types=1);

/**
 * WYSite 2.0 Comprehensive Automated Test Suite (Zero External Dependencies).
 * Runs completely isolated in a temporary web root under /tmp/wysite-test-*.
 *
 * Usage: php edit/tests/run.php
 */

define('WYSITE_TEST_HARNESS', true);
require_once dirname(__DIR__) . '/bootstrap.php';

use WYSite\App;
use WYSite\Content\ComponentService;
use WYSite\Controllers\AuthController;
use WYSite\Controllers\EditorController;
use WYSite\Controllers\ImportController;
use WYSite\Controllers\PagesController;
use WYSite\Controllers\ThemesController;
use WYSite\Controllers\WorkspaceController;
use WYSite\Content\TemplateRenderer;
use WYSite\Html\HtmlParser;
use WYSite\Html\HtmlSplicer;
use WYSite\Html\MarkerCodec;
use WYSite\Http\Router;
use WYSite\Import\HttpClient;
use WYSite\Security\AssetPolicy;
use WYSite\Security\InstallGate;
use WYSite\Security\Sanitizer;
use WYSite\Security\SsrfGuard;
use WYSite\Storage\JsonStore;
use WYSite\Storage\Revisions;
use WYSite\Themes\ThemeChecks;
use WYSite\Themes\ThemeManager;

final class TestRunner
{
    public int $passed = 0;
    public int $failed = 0;
    /** @var list<string> */
    public array $failures = [];

    public function test(string $name, callable $fn): void
    {
        try {
            $fn();
            $this->passed++;
            echo "  [PASS] {$name}\n";
        } catch (\Throwable $e) {
            $this->failed++;
            $msg = $name . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
            $this->failures[] = $msg;
            echo "  [FAIL] {$msg}\n";
        }
    }

    public static function assertTrue(bool $cond, string $msg = 'Expected true'): void
    {
        if (!$cond) {
            throw new \RuntimeException($msg);
        }
    }

    public static function assertFalse(bool $cond, string $msg = 'Expected false'): void
    {
        if ($cond) {
            throw new \RuntimeException($msg);
        }
    }

    public static function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected !== $actual) {
            $prefix = $msg !== '' ? ($msg . ' — ') : '';
            throw new \RuntimeException($prefix . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    public static function assertContains(string $needle, string $haystack, string $msg = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            $prefix = $msg !== '' ? ($msg . ' — ') : '';
            throw new \RuntimeException($prefix . 'String did not contain ' . var_export($needle, true));
        }
    }

    public static function assertNotContains(string $needle, string $haystack, string $msg = ''): void
    {
        if (str_contains($haystack, $needle)) {
            $prefix = $msg !== '' ? ($msg . ' — ') : '';
            throw new \RuntimeException($prefix . 'String unexpectedly contained ' . var_export($needle, true));
        }
    }

    public static function assertMatches(string $pattern, string $subject, string $msg = ''): void
    {
        self::assertTrue(preg_match($pattern, $subject) === 1, $msg !== '' ? $msg : 'Expected match for ' . $pattern);
    }

    public static function assertNotMatches(string $pattern, string $subject, string $msg = ''): void
    {
        self::assertTrue(preg_match($pattern, $subject) !== 1, $msg !== '' ? $msg : 'Unexpected match for ' . $pattern);
    }

    public static function assertThrows(callable $fn, string $msg = 'Expected exception'): void
    {
        try {
            $fn();
        } catch (\Throwable) {
            return;
        }
        throw new \RuntimeException($msg);
    }
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isLink() || $item->isFile()) {
            @unlink($item->getPathname());
        } elseif ($item->isDir()) {
            @rmdir($item->getPathname());
        }
    }
    @rmdir($dir);
}

function copyDir(string $src, string $dst): void
{
    @mkdir($dst, 0755, true);
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        $rel = substr($item->getPathname(), strlen($src) + 1);
        $target = $dst . '/' . $rel;
        if ($item->isDir()) {
            @mkdir($target, 0755, true);
        } else {
            @copy($item->getPathname(), $target);
        }
    }
}

/**
 * Provision an isolated temporary WYSite workspace with fresh storage, templates, bundled themes, and plugins.
 * @return array{root: string, app: App}
 */
function makeSandbox(): array
{
    $repoEdit = dirname(__DIR__);
    $root = sys_get_temp_dir() . '/wysite-test-' . bin2hex(random_bytes(5));
    $edit = $root . '/edit';
    @mkdir($edit . '/storage', 0700, true);
    @mkdir($edit . '/templates', 0755, true);
    @mkdir($edit . '/assets', 0755, true);

    @copy($repoEdit . '/storage/config.php', $edit . '/storage/config.php');
    @copy($repoEdit . '/assets/content-compat.css', $edit . '/assets/content-compat.css');
    @file_put_contents($edit . '/index.php', "<?php // test stub\n");
    copyDir($repoEdit . '/themes', $edit . '/themes');
    copyDir($repoEdit . '/plugins', $edit . '/plugins');

    $app = new App($root, $edit, '/edit', '');
    $app->themes()->publishScaffold('editorial');
    return ['root' => $root, 'app' => $app];
}

$t = new TestRunner();
$sandboxes = [];

$newBox = static function () use (&$sandboxes): array {
    $b = makeSandbox();
    $sandboxes[] = $b['root'];
    return $b;
};

echo "=== WYSite 2.0 Automated Test Suite ===\n\n";

// -------------------------------------------------------------------------
// 1. SECURITY SUITE
// -------------------------------------------------------------------------
echo "[1] Security Suite\n";

$t->test('SitePath rejects traversal, dot-prefix edit/, .htaccess, .php, double draft:, and symlink escapes', static function () use ($newBox): void {
    $box = $newBox();
    $paths = $box['app']->paths();

    foreach ([
        '../etc/passwd',
        './edit/index.php',
        'edit/storage/users.local.json',
        '.htaccess',
        'shell.php',
        'nested/evil.phtml',
        'draft:draft:about/index.html',
        "bad\0null.html",
    ] as $bad) {
        TestRunner::assertThrows(static fn() => $paths->resolvePage($bad, false), "Should reject {$bad}");
    }

    // Valid folder URLs & legacy flat HTML
    TestRunner::assertSame('about/index.html', $paths->relativeForSlug('about', 'folder'));
    TestRunner::assertSame('2025/04/my-post/index.html', $paths->relativeForSlug('2025/04/my-post', 'folder'));
    TestRunner::assertSame('about/', $paths->publicUrlForRelative('about/index.html', 'folder'));
    TestRunner::assertSame('legacy.html', $paths->publicUrlForRelative('legacy.html', 'folder'));

    // Symlink escape rejection
    $outside = sys_get_temp_dir() . '/wysite-outside-' . bin2hex(random_bytes(3)) . '.html';
    file_put_contents($outside, '<h1>Secret</h1>');
    @symlink($outside, $box['root'] . '/escape.html');
    try {
        TestRunner::assertThrows(static fn() => $paths->resolvePage('escape.html', true), 'Symlink escape must fail');
    } finally {
        @unlink($outside);
    }
});

$t->test('Sanitizer neutralizes mXSS, script/event XSS, SVG-in-PDF object, CSS script vectors, and WYSITE marker injection', static function (): void {
    $vectors = [
        '<p onclick="alert(1)">Hi</p><script>alert(2)</script>',
        '<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>',
        '<svg><desc><script>alert(1)</script></desc><circle r="5" onload="alert(2)"/></svg>',
        '<a href="javascript:alert(1)">Click</a>',
        '<object type="application/pdf" data="evil.svg"></object>',
        '<p style="background:url(javascript:alert(1));color:red">Text</p>',
        '<style>body { background: expression(alert(1)); } .ok { color: #222; }</style>',
        '<style>.x { background: url(\\6a avascript:alert(1)); }</style>',
        '<style>.x { b: \\3c /style\\3e \\3c script\\3e alert(1)\\3c /script\\3e }</style>',
        '<svg><style><img src=x onerror=alert(1)></style></svg>',
        '<math><mtext><table><mglyph><style><img src=x onerror=alert(1)></style></mglyph></table></mtext></math>',
        '<math><annotation-xml encoding="text/html"><style><img src=x onerror=alert(1)></style></annotation-xml></math>',
        '<iframe src="javascript:alert(1)"></iframe><iframe src="assets/evil.svg"></iframe>',
        '<iframe src="https://example.org/" srcdoc="<script>alert(1)</script>"><img src=x onerror=alert(1)></iframe>',
        '<!-- WYSITE:META title="Injected" --><p>Safe</p>',
    ];

    foreach ($vectors as $v) {
        $clean = Sanitizer::html($v);
        // Must stabilize on second pass (mXSS invariant)
        TestRunner::assertSame($clean, Sanitizer::html($clean), 'Sanitizer must be idempotent for: ' . $v);
        TestRunner::assertNotContains('onerror', strtolower($clean), 'onerror leaked');
        TestRunner::assertNotContains('onclick', strtolower($clean), 'onclick leaked');
        TestRunner::assertNotContains('onload', strtolower($clean), 'onload leaked');
        TestRunner::assertNotContains('<script', strtolower($clean), '<script leaked');
        TestRunner::assertNotContains('javascript:', strtolower($clean), 'javascript: leaked');
        TestRunner::assertNotContains('evil.svg', strtolower($clean), 'non-PDF object leaked');
        TestRunner::assertNotContains('srcdoc', strtolower($clean), 'srcdoc leaked');
        TestRunner::assertNotContains('evil.svg', strtolower($clean), 'same-site SVG frame leaked');
        TestRunner::assertNotContains('expression(', strtolower($clean), 'CSS expression leaked');
        TestRunner::assertNotContains('WYSITE:META', $clean, 'WYSITE marker comment injection leaked');
    }

    // Legitimate PDF <object> and base64 srcset survive
    $goodPdf = Sanitizer::html('<object type="application/pdf" data="assets/doc.pdf" width="600" height="400"></object>');
    TestRunner::assertContains('assets/doc.pdf', $goodPdf);
    $goodSrcset = Sanitizer::html('<img src="a.jpg" srcset="data:image/gif;base64,R0lGODlhAQABAAAAACw= 1x, a-2x.jpg 2x" alt="ok">');
    TestRunner::assertContains('a-2x.jpg 2x', $goodSrcset);

    // Fidelity: non-executable content survives (protocol-relative links, external inline backgrounds,
    // iframes from common embed providers).
    $fidelity = Sanitizer::html('<a href="//example.org/x">ext</a><div style="background-image:url(https://cdn.example.com/bg.jpg)">c</div>'
        . '<iframe src="https://calendar.google.com/calendar/embed?src=x"></iframe>');
    TestRunner::assertContains('href="//example.org/x"', $fidelity);
    TestRunner::assertContains('url(https://cdn.example.com/bg.jpg)', $fidelity);
    TestRunner::assertContains('calendar.google.com/calendar/embed', $fidelity);
    // WordPress's block CSS carries an SVG as a data: URL ("<svg …>" inside a CSS string): the <style> stays whole.
    $wpBlockCss = '.wp-block-image.is-style-circle-mask img{-webkit-mask-image:url(\'data:image/svg+xml;utf8,<svg viewBox="0 0 100 100" xmlns="http://www.w3.org/2000/svg"><circle cx="50" cy="50" r="50"/></svg>\')}';
    $wpDoc = Sanitizer::document('<!DOCTYPE html><html><head><style id="wp-block-image-inline-css">' . $wpBlockCss . '</style></head><body><p>x</p></body></html>');
    TestRunner::assertContains('<style id="wp-block-image-inline-css">' . $wpBlockCss . '</style>', $wpDoc, 'a stylesheet with an SVG data: URL is kept byte for byte');
    TestRunner::assertSame($wpBlockCss, Sanitizer::css($wpBlockCss, ['*']), 'a downloaded stylesheet keeps its SVG data: URL');
    TestRunner::assertSame('.f{src:url(data:font/woff2;base64,d09GMgAB)}', Sanitizer::css('.f{src:url(data:font/woff2;base64,d09GMgAB)}', ['*']), '…and an embedded font');
    TestRunner::assertSame('.x{background:none}', Sanitizer::css('.x{background:url(data:text/html;base64,PHNjcmlwdD4=)}', ['*']), 'other data: URLs still go');
    TestRunner::assertSame($fidelity, Sanitizer::html($fidelity), 'Fidelity output must be stable');

    // 1.x fidelity rules: styling and structure are never removed. <style> (byte-for-byte, external url() and
    // @import included), stylesheet links, iframes from any external host (unaltered: no sandbox injected),
    // external objects, SVG links/markers/filters and MathML all survive in fragments.
    $style = "<style>@import url(https://fonts.example.net/f.css);\n.hero > h1 { background: url(https://cdn.example.net/a.jpg) no-repeat; color: #123; }</style>";
    TestRunner::assertSame($style, Sanitizer::html($style), '<style> must survive byte-for-byte');
    $rich = '<link rel="stylesheet" href="https://cdn.example.net/x.css">'
        . '<iframe src="https://www.example-calendar.net/embed?id=1" width="400" height="300" title="Cal"></iframe>'
        . '<iframe src="about.html"></iframe>'
        . '<object data="https://media.example.net/clip.mp4" type="video/mp4"></object>'
        . '<svg viewBox="0 0 10 10"><defs><marker id="m"><path d="M0 0L1 1"/></marker><filter id="f"><feGaussianBlur stdDeviation="2"/></filter></defs>'
        . '<a href="https://example.org/"><rect width="5" height="5" filter="url(#f)"/></a></svg>'
        . '<math><mfrac><mi>a</mi><mn>2</mn></mfrac></math>'
        . '<meta itemprop="name" content="Thing"><title>T</title>';
    $richClean = Sanitizer::html($rich);
    foreach (['<link rel="stylesheet" href="https://cdn.example.net/x.css">', 'www.example-calendar.net/embed?id=1', 'src="about.html"',
        'media.example.net/clip.mp4', '<marker id="m">', '<fegaussianblur', '<a href="https://example.org/">', '<mfrac>', 'itemprop="name"'] as $kept) {
        TestRunner::assertContains($kept, $richClean === '' ? '' : (str_contains($kept, '<fe') ? strtolower($richClean) : $richClean), 'Fragment must keep ' . $kept);
    }
    TestRunner::assertNotContains('sandbox', $richClean, 'Sanitizer must not add attributes to author iframes');
    TestRunner::assertSame($richClean, Sanitizer::html($richClean), 'Rich fidelity output must be stable');

    // Absolute URLs to this site's own host are same-origin: only pages may be framed, only PDFs embedded.
    Sanitizer::setSiteHosts(['church.example']);
    $own = Sanitizer::html('<iframe src="https://church.example/assets/x.svg"></iframe><iframe src="https://church.example/events/"></iframe>'
        . '<object data="//church.example/a.svg"></object><object data="https://church.example/a.pdf"></object>');
    TestRunner::assertNotContains('x.svg', $own);
    TestRunner::assertNotContains('a.svg', $own);
    TestRunner::assertContains('church.example/events/', $own);
    TestRunner::assertContains('church.example/a.pdf', $own);
    Sanitizer::setSiteHosts([]);

    // A WYSITE marker can't be forged in a fragment; ordinary comments are dropped (1.x behaviour).
    TestRunner::assertSame('<p>a</p>', Sanitizer::html('<!-- WYSITE:BEGIN x --><p>a</p><!-- note -->'));

    // Allowlisted plugin script survives in full document sanitization while rogue script is stripped
    $doc = '<!doctype html><html><head><script src="/evil.js"></script></head><body><p>Hi</p><script src="../assets/plugins/gallery/gallery.js" data-wysite-asset="gallery" defer></script></body></html>';
    $cleanDoc = Sanitizer::document($doc, ['allowed_plugin_ids' => ['gallery']]);
    TestRunner::assertNotContains('/evil.js', $cleanDoc);
    TestRunner::assertContains('assets/plugins/gallery/gallery.js', $cleanDoc);
});

$t->test('ComponentService CSS validator blocks CSS Nesting escape (:root:has(&)) and @import', static function () use ($newBox): void {
    $box = $newBox();
    $comp = $box['app']->components();

    TestRunner::assertThrows(
        static fn() => $comp->saveScopedCss('wy-c-abc123', '.wy-c-abc123 { :root:has(&) { display: none; } }'),
        'Must reject CSS Nesting :root escape'
    );
    TestRunner::assertThrows(
        static fn() => $comp->saveScopedCss('wy-c-abc123', '@import url("https://evil.test/x.css"); .wy-c-abc123 { color: red; }'),
        'Must reject @import'
    );
    $id = $comp->saveScopedCss('wy-c-abc123', ".wy-c-abc123 { padding: 16px; }\n.wy-c-abc123 h2 { color: #0f766e; }");
    TestRunner::assertSame('wy-c-abc123', $id);
    TestRunner::assertTrue(is_file($box['root'] . '/assets/wysite-components.css'));
});

$t->test('ThemeManager CSS variable sanitizer strips rule breakout and url()', static function (): void {
    TestRunner::assertSame('#0f766e', ThemeManager::sanitizeCssVarValue('#0f766e'));
    $injected = ThemeManager::sanitizeCssVarValue('#fff; } body { background: red;');
    TestRunner::assertNotContains(';', $injected);
    TestRunner::assertNotContains('}', $injected);
    TestRunner::assertSame('', ThemeManager::sanitizeCssVarValue('url(https://evil.test/x.png)'));
    TestRunner::assertSame('', ThemeManager::sanitizeCssVarValue('expression(alert(1))'));
});

$t->test('SsrfGuard blocks private IPv4, loopback, CGNAT, IPv4-mapped IPv6, NAT64, file://, and credentials', static function (): void {
    SsrfGuard::allowTestLoopbackPorts([]);
    foreach ([
        'file:///etc/passwd',
        'ftp://example.com/a',
        'http://user:pass@93.184.216.34/',
        'http://127.0.0.1/',
        'http://localhost/',
        'http://169.254.169.254/latest/meta-data/',
        'http://10.0.0.5/',
        'http://192.168.1.1/',
        'http://172.16.0.1/',
        'http://100.64.0.1/',
        'http://[::1]/',
        'http://[::ffff:7f00:1]/',
        'http://[64:ff9b::127.0.0.1]/',
    ] as $badUrl) {
        TestRunner::assertThrows(static fn() => SsrfGuard::pinUrl($badUrl), "SsrfGuard must block {$badUrl}");
    }
    TestRunner::assertTrue(SsrfGuard::isPublicIp('93.184.216.34'));
    TestRunner::assertFalse(SsrfGuard::isPublicIp('100.64.1.2'));
    TestRunner::assertFalse(SsrfGuard::isPublicIp('::ffff:127.0.0.1'));
});

$t->test('AssetPolicy blocks PHP extensions, neutralizes multi-extensions, and sanitizes SVG XXE/scripts', static function (): void {
    TestRunner::assertFalse(AssetPolicy::isAllowedExtension('php'));
    TestRunner::assertFalse(AssetPolicy::isAllowedExtension('phtml'));
    TestRunner::assertTrue(AssetPolicy::isAllowedExtension('webp'));
    TestRunner::assertTrue(AssetPolicy::isAllowedExtension('mp3'));

    $safe1 = AssetPolicy::safeFilename('shell.php.png', 'png');
    TestRunner::assertNotContains('.php', $safe1);
    TestRunner::assertTrue(str_ends_with($safe1, '.png'), "Expected .png suffix, got {$safe1}");
    $safe2 = AssetPolicy::safeFilename('evil.php', 'txt');
    TestRunner::assertNotContains('.php', $safe2);
    TestRunner::assertTrue(str_ends_with($safe2, '.txt'), "Expected .txt suffix, got {$safe2}");

    $badSvg = '<!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script><circle r="10"/></svg>';
    $cleanSvg = AssetPolicy::sanitizeSvg($badSvg);
    TestRunner::assertNotContains('ENTITY', $cleanSvg);
    TestRunner::assertNotContains('<script', strtolower($cleanSvg));
    TestRunner::assertNotContains('onload', strtolower($cleanSvg));
    TestRunner::assertContains('<circle', $cleanSvg);
});

$t->test('Router declarative audit verifies CSRF on EVERY POST route and admin auth on sensitive routes', static function () use ($newBox): void {
    $box = $newBox();
    $router = new Router();
    AuthController::register($router, $box['app']);
    PagesController::register($router, $box['app']);
    EditorController::register($router, $box['app']);
    ImportController::register($router, $box['app']);
    ThemesController::register($router, $box['app']);
    WorkspaceController::register($router, $box['app']);
    \WYSite\Controllers\LocksController::register($router, $box['app']);
    \WYSite\Controllers\AreasController::register($router, $box['app']);
    \WYSite\Controllers\TwoStepController::register($router, $box['app']);

    $routes = $router->routes();
    TestRunner::assertTrue(count($routes) >= 45, 'Expected >= 45 routes');

    foreach ($routes as $name => $r) {
        if (in_array('POST', $r['methods'], true)) {
            TestRunner::assertTrue($r['csrf'] === true, "POST route {$name} MUST require CSRF");
        }
        if (str_starts_with($name, 'import') || str_starts_with($name, 'adopt') || str_starts_with($name, 'tools-') || str_starts_with($name, 'job-') || str_starts_with($name, 'locks-') || in_array($name, ['settings-save-areas', 'settings-user-provider-unlink'], true)) {
            TestRunner::assertSame('admin', $r['auth'], "Route {$name} MUST require admin");
        }
    }
    TestRunner::assertSame('lazy', $routes['session-status']['session'], 'session-status MUST be lazy session');
});

$t->test('Auth Argon2id, dual-bucket rate limit, last-admin protection, and InstallGate lifecycle', static function () use ($newBox): void {
    $box = $newBox();
    $auth = $box['app']->auth();
    $auth->createUser('admin', 'Str0ngPassphrase!', true, firstOnly: true);
    TestRunner::assertThrows(static fn() => $auth->createUser('second', 'Str0ngPassphrase!', true, firstOnly: true));
    $auth->createUser('editor', 'Ed1torPassphrase!', false);

    TestRunner::assertTrue($auth->verifyPassword('admin', 'Str0ngPassphrase!'));
    TestRunner::assertFalse($auth->verifyPassword('admin', 'wrong'));

    // Cannot demote or delete the sole admin
    TestRunner::assertThrows(static fn() => $auth->setRole('admin', false), 'Cannot demote sole admin');
    TestRunner::assertThrows(static fn() => $auth->deleteUser('admin'), 'Cannot delete sole admin');

    // Rate limiting after 8 failed attempts (USER_BUCKET_MAX = 8)
    for ($i = 0; $i < 8; $i++) {
        $r = $auth->attemptLogin('editor', 'bad-password', '198.51.100.10');
        TestRunner::assertFalse($r['ok']);
    }
    $blocked = $auth->attemptLogin('editor', 'Ed1torPassphrase!', '198.51.100.10');
    TestRunner::assertFalse($blocked['ok'], '9th attempt should be rate-limited');

    // InstallGate open window vs expired file token
    $gate = new InstallGate(new JsonStore($box['app']->fs()), $box['root'] . '/edit/storage', $box['root'] . '/edit/index.php', 1800);
    $now = time();
    $open = $gate->status($now, $now - 60);
    TestRunner::assertSame('window', $open['mode']);
    TestRunner::assertFalse($open['requires_token']);

    $closed = $gate->status($now, $now - 3600);
    TestRunner::assertSame('file', $closed['mode']);
    TestRunner::assertTrue($closed['requires_token']);
    $failVerify = $gate->verify('wrong-token', '198.51.100.20', $now, $now - 3600);
    TestRunner::assertFalse($failVerify['ok']);
    $tokData = (new JsonStore($box['app']->fs()))->read($box['root'] . '/edit/storage/install-token.local.json', []);
    $okVerify = $gate->verify((string) ($tokData['token'] ?? ''), '198.51.100.20', $now, $now - 3600);
    TestRunner::assertTrue($okVerify['ok']);
});

$t->test('Auth: resets, role changes and re-created names end older sessions; a damaged account file fails closed', static function () use ($newBox): void {
    $box = $newBox();
    $auth = $box['app']->auth();
    $file = $box['root'] . '/edit/storage/users.local.json';
    $gen = static fn(string $u): string => (string) (json_decode((string) file_get_contents($file), true)[$u]['session_gen'] ?? '');
    $auth->createUser('admin', 'Str0ngPassphrase!', true, firstOnly: true);
    $auth->createUser('ed', 'Ed1torPassphrase!', false);
    $g0 = $gen('ed');
    TestRunner::assertTrue(strlen($g0) === 32, 'New accounts get a session generation');
    $auth->updatePassword('ed', 'An0therPassphrase!');
    $g1 = $gen('ed');
    TestRunner::assertTrue($g1 !== $g0, 'A password reset rotates the generation');
    $auth->setRole('ed', false);
    TestRunner::assertSame($g1, $gen('ed'), 'An unchanged role keeps sessions');
    $auth->setRole('ed', true);
    TestRunner::assertTrue($gen('ed') !== $g1, 'A role change rotates the generation');
    $g2 = $gen('ed');
    $auth->deleteUser('ed');
    $auth->createUser('ed', 'Ed1torPassphrase!', false);
    TestRunner::assertTrue($gen('ed') !== $g2, 'A re-created name never matches an old session');

    file_put_contents($file, '{"admin": {"password_hash": "trunc');
    $broken = new \WYSite\Security\Auth(new JsonStore($box['app']->fs()), $box['root'] . '/edit/storage', [], '/edit', '/');
    TestRunner::assertThrows(static fn() => $broken->hasUsers(), 'A damaged account file is not "no accounts"');
    TestRunner::assertThrows(static fn() => $broken->createUser('intruder', 'Str0ngPassphrase!', true, firstOnly: true));
    TestRunner::assertSame('{"admin": {"password_hash": "trunc', (string) file_get_contents($file), 'Setup never overwrites a damaged account file');
});

// -------------------------------------------------------------------------
// 2. HTML ENGINE, NAVIGATION PROPAGATION & CONTENT SUITE
// -------------------------------------------------------------------------
echo "\n[2] HTML Engine, Navigation Propagation & Content Suite\n";

$t->test('HtmlSplicer preserves doctype, unquoted attributes, and untouched sections byte-for-byte', static function (): void {
    $orig = "<!DOCTYPE html>\n<html lang=en>\n<head><title>Keep</title></head>\n<body>\n<header><a href=https://example.org/>Logo</a></header>\n<main><section id=s1><h2>Old</h2><p>Body</p></section><section id=s2><p>Untouched</p></section></main>\n</body></html>";
    $spliced = HtmlSplicer::spliceByDomPath($orig, 'html>body>main>section:nth-of-type(1)', '<h2>New</h2><p>Updated</p>', false);
    TestRunner::assertTrue(is_string($spliced));
    TestRunner::assertContains('<a href=https://example.org/>Logo</a>', $spliced);
    TestRunner::assertContains('<section id=s2><p>Untouched</p></section>', $spliced);
    TestRunner::assertContains('<h2>New</h2><p>Updated</p>', $spliced);
});

$t->test('TemplateRenderer does NOT re-interpolate literal {{SITE_NAME}} inside page content', static function () use ($newBox): void {
    $box = $newBox();
    $box['app']->settings()->save(['site_name' => 'St. John Parish'], true);
    $tpl = '<!doctype html><html><head><title>{{TITLE}} — {{SITE_NAME}}</title></head><body><main>{{PAGE_CONTENT_BLOCKS}}</main></body></html>';
    $out = $box['app']->renderer()->render($tpl, [
        'relative_path' => 'docs/index.html',
        'kind' => 'page',
        'title' => 'Template Docs',
        'content_blocks' => [
            ['name' => 'page-content', 'type' => 'page', 'label' => 'Content', 'content' => '<p>Use the literal token {{SITE_NAME}} in templates.</p>'],
        ],
    ]);
    TestRunner::assertContains('<title>Template Docs — St. John Parish</title>', $out);
    TestRunner::assertContains('Use the literal token {{SITE_NAME}} in templates.', $out);
});

$t->test('Folder URLs, standalone in-place byte-splice editing, and nav propagation across ALL adopted pages', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $app->settings()->save(['site_name' => 'Cascade Parish', 'public_url' => 'https://cascade.example'], true);

    // 1. Create adopted pages in folder URLs
    $home = $app->pages()->createPage(['title' => 'Home', 'kind' => 'home', 'body' => '<p>Welcome home.</p>']);
    $about = $app->pages()->createPage(['title' => 'About Us', 'slug' => 'about', 'kind' => 'page', 'body' => '<p>About text.</p>', 'add_to_menu' => true]);
    $post = $app->pages()->createPage(['title' => 'Spring Gathering', 'kind' => 'blog-post', 'date' => '2025-04-12', 'hashtags' => '#news #events', 'body' => '<p>Join us in April.</p>']);
    TestRunner::assertSame('index.html', $home['path']);
    TestRunner::assertSame('about/index.html', $about['path']);
    TestRunner::assertSame('spring-gathering/index.html', $post['path']);

    // 2. Create a hand-written standalone HTML file (NO WYSITE markers!) and an exclude_template="1" page
    $legacyHtml = "<!doctype html>\n<html lang=\"en\"><head><title>Legacy Hand-Coded</title></head><body><nav><a href=\"./\">Legacy Nav</a></nav><main><div class=\"hero\"><h1>Original Hero</h1><p>Keep me exact.</p></div></main></body></html>";
    file_put_contents($box['root'] . '/legacy.html', $legacyHtml);

    $excl = $app->pages()->createPage(['title' => 'Custom Landing', 'slug' => 'landing', 'kind' => 'page', 'body' => '<p>Special layout</p>']);
    $app->pages()->saveMetadata($excl['key'], ['title' => 'Custom Landing', 'exclude_template' => true], true);
    $exclBefore = (string) file_get_contents($box['root'] . '/landing/index.html');

    // 3. Edit standalone legacy.html directly in place via saveSelection (NO adoption!)
    $legacyPage = $app->pages()->readPage('legacy.html');
    TestRunner::assertSame('standalone', $legacyPage['mode']);
    $selRes = $app->pages()->saveSelection([
        'path' => 'legacy.html',
        'scope' => 'page',
        'domPath' => 'html>body>main>div:nth-of-type(1)>h1:nth-of-type(1)',
        'html' => 'Edited In Place Hero',
        'baseHash' => $legacyPage['hash'],
        'outer' => false,
    ], true);
    TestRunner::assertTrue($selRes['ok']);
    $legacyAfterEdit = (string) file_get_contents($box['root'] . '/legacy.html');
    TestRunner::assertContains('<h1>Edited In Place Hero</h1>', $legacyAfterEdit);
    TestRunner::assertContains('<p>Keep me exact.</p>', $legacyAfterEdit);
    TestRunner::assertSame('standalone', $app->pages()->readPage('legacy.html')['mode']);

    // 4. Edit main-menu on ONE adopted page (about/index.html) -> MUST propagate to ALL adopted pages with per-page aria-current & relative URLs, while leaving standalone & exclude_template pages BYTE-IDENTICAL!
    $aboutRead = $app->pages()->readPage('about/index.html');
    $newMenu = '<a href="./">Home</a> <a href="about/">About Us</a> <a href="blog/">News</a> <a href="contact/">Contact</a>';
    $navRes = $app->pages()->saveBlock('about/index.html', 'main-menu', $newMenu, $aboutRead['hash'], true);
    TestRunner::assertTrue((int) ($navRes['menu_propagated'] ?? 0) >= 3, 'Editing main-menu must propagate to all adopted pages');

    $homeHtml = (string) file_get_contents($box['root'] . '/index.html');
    $aboutHtml = (string) file_get_contents($box['root'] . '/about/index.html');
    $postHtml = (string) file_get_contents($box['root'] . '/spring-gathering/index.html');

    TestRunner::assertContains('Contact', $homeHtml, 'Home must get propagated nav');
    TestRunner::assertContains('href="about/"', $homeHtml, 'Home links stay base-relative');
    TestRunner::assertContains('aria-current="page"', $homeHtml);

    TestRunner::assertContains('<base href="../">', $aboutHtml, 'Subfolder page carries <base href="../">');
    TestRunner::assertContains('href="contact/"', $aboutHtml, 'Subfolder page gets propagated Contact link');
    TestRunner::assertContains('href="about/" aria-current="page"', $aboutHtml, 'About gets aria-current="page"');
    TestRunner::assertContains('href="contact/"', $postHtml, 'Blog post gets propagated nav');

    // Standalone legacy.html and exclude_template landing/index.html MUST be untouched!
    TestRunner::assertSame($legacyAfterEdit, (string) file_get_contents($box['root'] . '/legacy.html'), 'Standalone page must NOT be touched by nav propagation');
    TestRunner::assertSame($exclBefore, (string) file_get_contents($box['root'] . '/landing/index.html'), 'exclude_template page must NOT be touched by nav propagation');
});

$t->test('Shared-template section edits refuse to overwrite {{TOKENS}} or content blocks (no cross-page title/content leaks)', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $app->pages()->createPage(['title' => 'About Us', 'slug' => 'about', 'kind' => 'page', 'body' => '<p>About text.</p>']);
    $app->pages()->createPage(['title' => 'Contact', 'slug' => 'contact', 'kind' => 'page', 'body' => '<p>Call 555-0100.</p>']);
    $tplPath = $app->pages()->activeTemplatePath('page');
    $tplBefore = (string) file_get_contents($tplPath);
    $tplDom = HtmlParser::parseDocument($tplBefore);
    $pathOf = static function (string $tag) use ($tplDom): string {
        $el = $tplDom->getElementsByTagName($tag)->item(0);
        TestRunner::assertTrue($el instanceof \DOMElement, 'template has <' . $tag . '>');
        return implode(' > ', array_map(static fn(array $s): string => $s['tag'] . ':' . $s['index'], HtmlParser::domPath($el)));
    };

    // Editing the rendered <h1>{{TITLE}}</h1> or <main>{{PAGE_CONTENT_BLOCK}}</main> as "shared theme"
    // used to stamp this page's title/content onto every adopted page of the kind.
    foreach (['h1' => 'About Us EDITED', 'main' => '<p>Whole main</p>'] as $tag => $html) {
        TestRunner::assertThrows(static fn() => $app->pages()->saveSelection([
            'path' => 'about/index.html',
            'scope' => 'template',
            'domPath' => $pathOf($tag),
            'tag' => $tag,
            'html' => $html,
        ], true), 'Template edit of <' . $tag . '> must be refused');
    }
    TestRunner::assertSame($tplBefore, (string) file_get_contents($tplPath), 'Template must be unchanged');
    $contact = (string) file_get_contents($box['root'] . '/contact/index.html');
    TestRunner::assertContains('<h1>Contact</h1>', $contact);
    TestRunner::assertContains('Call 555-0100.', $contact);
});

$t->test('Editors may edit adopted content and create posts without changing shared layout or navigation', static function () use ($newBox): void {
    $box = $newBox();
    $pages = $box['app']->pages();
    $page = $pages->createPage(['title' => 'Article', 'kind' => 'blog-post', 'add_to_menu' => true], false);
    $key = $page['key'];
    TestRunner::assertNotContains('Article', $box['app']->navigation()->currentMenuHtml());
    $pages->saveTitle($key, 'Edited title', $page['hash'], false);
    $edited = $pages->saveMetadata($key, ['kind' => 'page', 'exclude_template' => true, 'visibility' => 'unlisted'], false);
    TestRunner::assertSame('Edited title', $edited['title']);
    TestRunner::assertSame('blog-post', $edited['kind']);
    TestRunner::assertSame('adopted', $edited['mode']);
    TestRunner::assertFalse($edited['is_unlisted']);
    TestRunner::assertThrows(static fn() => $pages->saveBlock($key, 'main-menu', '<p>Change</p>', null, false));
    TestRunner::assertThrows(static fn() => $pages->saveSelection(['path' => $key, 'scope' => 'nav'], false));
    TestRunner::assertThrows(static fn() => $pages->createPage(['title' => 'Reserved', 'slug' => 'assets/internal.html'], false));
    $pages->detachFromTheme($key);
    TestRunner::assertThrows(static fn() => $pages->saveTitle($key, 'Standalone', null, false));
    TestRunner::assertThrows(static fn() => $pages->saveMetadata($key, ['title' => 'Standalone'], false));
});

$t->test('Editor preview: title is an inline field, token elements are read-only fields, fixed theme markup keeps tids (all users)', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $app->pages()->createPage(['title' => 'About Us', 'slug' => 'about', 'kind' => 'page', 'body' => '<p>About text.</p>', 'excerpt' => 'Who we are']);
    foreach ([['username' => 'admin', 'is_admin' => true], ['username' => 'ed', 'is_admin' => false]] as $user) {
        $out = $app->preview()->renderLiveEditor('about/index.html', $user);
        $html = (string) ($out['html'] ?? $out[0] ?? '');
        TestRunner::assertContains('<h1 data-wysite-field="title">About Us</h1>', $html, 'title field for ' . $user['username']);
        TestRunner::assertMatches('/<footer class="site-footer" data-wysite-field="footer">/', $html);
        TestRunner::assertMatches('/<main class="site-main" data-wysite-field="mixed">/', $html);
        TestRunner::assertMatches('/<section class="wysite-page-block" data-wysite-field="content"/', $html);
        TestRunner::assertMatches('/<header class="site-header" data-wysite-field="mixed">/', $html);
        TestRunner::assertMatches('/<header class="page-header" data-wysite-field="heading">/', $html, 'title wrapper is read-only');
        // No element carrying a token or block in the template gets a tid.
        TestRunner::assertNotMatches('/<h1 data-wysite-tid=/', $html);
        TestRunner::assertNotMatches('/<footer[^>]*data-wysite-tid=/', $html);
    }

    // Inline title save: only the title changes; other details stay; stale hash is a conflict.
    $page = $app->pages()->readPage('about/index.html');
    TestRunner::assertThrows(static fn() => $app->pages()->saveTitle('about/index.html', 'X', 'stale'), 'stale hash must conflict');
    TestRunner::assertThrows(static fn() => $app->pages()->saveTitle('about/index.html', "  \n ", $page['hash']), 'empty title refused');
    $res = $app->pages()->saveTitle('about/index.html', "  About   the Church ", $page['hash']);
    TestRunner::assertSame('About the Church', $res['title']);
    $after = $app->pages()->readPage('about/index.html');
    TestRunner::assertSame($res['hash'], $after['hash']);
    TestRunner::assertSame('Who we are', $after['excerpt'], 'excerpt kept');
    TestRunner::assertContains('<h1>About the Church</h1>', $after['html']);
    TestRunner::assertContains('About text.', $after['html']);

    // A page-scoped splice of theme chrome on an adopted page would vanish on rebuild: refused.
    TestRunner::assertThrows(static fn() => $app->pages()->saveSelection([
        'path' => 'about/index.html',
        'scope' => 'page',
        'domPath' => 'html:1 > body:1 > footer:1',
        'html' => '<p>Mine</p>',
        'baseHash' => $after['hash'],
    ], false), 'chrome splice on adopted page must be refused');
    TestRunner::assertSame($after['hash'], $app->pages()->readPage('about/index.html')['hash'], 'page unchanged');
});

$t->test('Drafts, scheduled publishing, metadata immediate re-render, move redirect, optional adopt/detach, and safe demo deploy', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $app->settings()->save(['site_name' => 'Demo Co', 'public_url' => 'https://demo.example'], true);

    // Draft with add_to_menu=true MUST NOT appear in shared menu or public folder
    $draft = $app->pages()->createPage([
        'title' => 'Secret Plan',
        'slug' => 'secret-plan',
        'kind' => 'blog-post',
        'is_draft' => true,
        'publish_at' => '2020-01-01 00:00',
        'add_to_menu' => true,
        'body' => '<p>Top secret draft.</p>',
    ]);
    TestRunner::assertTrue(str_starts_with($draft['key'], 'draft:'));
    TestRunner::assertFalse(is_file($box['root'] . '/secret-plan/index.html'));
    TestRunner::assertNotContains('Secret Plan', $app->navigation()->currentMenuHtml());

    // Scheduled publish publishes due draft cleanly
    $pubList = $app->pages()->publishDueDrafts();
    TestRunner::assertSame(1, count($pubList));
    TestRunner::assertTrue(is_file($box['root'] . '/secret-plan/index.html'));

    // saveMetadata immediately updates <title> and <h1> on disk
    $app->pages()->saveMetadata('secret-plan/index.html', ['title' => 'Public Roadmap', 'kind' => 'blog-post', 'hashtags' => '#roadmap'], true);
    $html = (string) file_get_contents($box['root'] . '/secret-plan/index.html');
    TestRunner::assertContains('<title>Public Roadmap', $html);
    TestRunner::assertContains('<h1>Public Roadmap</h1>', $html);

    // Blog archive, tag page, RSS 2.0 XML, and sitemap.xml
    TestRunner::assertTrue(is_file($box['root'] . '/blog/index.html'), 'blog/index.html missing');
    TestRunner::assertTrue(is_file($box['root'] . '/roadmap/index.html'), 'roadmap/index.html missing');
    TestRunner::assertTrue(is_file($box['root'] . '/blog/feed.xml'), 'blog/feed.xml missing');
    TestRunner::assertTrue(is_file($box['root'] . '/roadmap/feed.xml'), 'roadmap/feed.xml missing');
    TestRunner::assertTrue(is_file($box['root'] . '/sitemap.xml'), 'sitemap.xml missing');
    $rssDom = new \DOMDocument();
    TestRunner::assertTrue($rssDom->loadXML((string) file_get_contents($box['root'] . '/blog/feed.xml')), 'RSS 2.0 must be valid XML');

    // Unlisted page excluded from sitemap & RSS
    $unlisted = $app->pages()->createPage(['title' => 'Private Portfolio', 'slug' => 'portfolio', 'visibility' => 'unlisted', 'body' => '<p>Unlisted</p>']);
    $app->blog()->rebuildAll();
    TestRunner::assertNotContains('portfolio', (string) file_get_contents($box['root'] . '/sitemap.xml'));
    TestRunner::assertContains('noindex', (string) file_get_contents($box['root'] . '/portfolio/index.html'));

    // Move page leaves redirect stub
    $moved = $app->pages()->movePage('portfolio/index.html', 'showcase');
    TestRunner::assertSame('showcase/index.html', $moved['path']);
    TestRunner::assertTrue(MarkerCodec::redirectTarget((string) file_get_contents($box['root'] . '/portfolio/index.html')) !== null);

    // Optional adopt-in-place, adopt-into-theme, detach
    file_put_contents($box['root'] . '/raw.html', '<!doctype html><html><head><title>Raw</title></head><body><main><p>Raw text</p></main></body></html>');
    $app->pages()->adoptPageInPlace('raw.html');
    TestRunner::assertSame('standalone_marked', $app->pages()->readPage('raw.html')['mode']);
    $app->pages()->adoptPageIntoTheme('raw.html');
    TestRunner::assertSame('adopted', $app->pages()->readPage('raw.html')['mode']);
    $app->pages()->detachFromTheme('raw.html');
    TestRunner::assertSame('standalone_marked', $app->pages()->readPage('raw.html')['mode']);

    // Safe demo deploy NEVER overwrites existing index.html
    file_put_contents($box['root'] . '/index.html', '<!doctype html><html><head><title>Existing Home</title></head><body><main><p>Do not overwrite me</p></main></body></html>');
    $demo = $app->pages()->deployDemoSite();
    TestRunner::assertContains('Do not overwrite me', (string) file_get_contents($box['root'] . '/index.html'));
    TestRunner::assertTrue(in_array('index.html', $demo['skipped'], true));
    $deleted = $app->pages()->deleteDemoContent();
    TestRunner::assertTrue($deleted >= 1);
    TestRunner::assertContains('Do not overwrite me', (string) file_get_contents($box['root'] . '/index.html'));
});

$t->test('Site Health form fixes: comment forms and search boxes go byte-exactly, with only their own wrappers', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $root = $box['root'];
    $head = "<!DOCTYPE html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><title>T</title></head>\n<body>\n";
    $respond = "<div id=\"respond\" class=\"comment-respond\">\n\t\t<h3 id=\"reply-title\" class=\"comment-reply-title\">Leave a Reply</h3>"
        . "<form action=\"https://old.example/wp-comments-post.php\" method=\"post\" id=\"commentform\" class=\"comment-form\"><p class=\"comment-notes\">Your email address will not be published.</p>"
        . "<textarea name=\"comment\"></textarea><input type=\"submit\" value=\"Post Comment\"></form>\t</div><!-- #respond -->\n";
    $search = "<form role=\"search\" method=\"get\" class=\"search-form\" action=\"./\"><input type=\"search\" name=\"s\"><button type=\"submit\">Search</button></form>";
    $sidebar = "<aside id=\"secondary\" class=\"widget-area\">\n\t<section id=\"search-2\" class=\"widget widget_search\">\n" . $search . "\n</section><section id=\"block-3\" class=\"widget\"><h2>Location</h2><p>195 East Windsor Road</p></section>\n</aside>\n";
    $files = [
        // No comments yet: the whole comments area goes (with WordPress's closing label comment and its line).
        'a-post' => $head . "<main id=\"main\">\n<article><p>Body text.</p></article>\n\n<div id=\"comments\" class=\"comments-area\">\n\n\t\t" . $respond . "\t\n</div><!-- #comments -->\n</main>\n" . $sidebar . "</body></html>\n",
        // Real comments: only the reply block goes.
        'with-comments' => $head . "<main>\n<div id=\"comments\" class=\"comments-area\">\n<h2 class=\"comments-title\">One reply</h2>\n<ol class=\"comment-list\"><li>Thank you!</li></ol>\n" . $respond . "</div>\n</main>\n</body></html>\n",
        // An emptied box that isn't the form's own wrapper (a grid cell) stays; an editable region keeps its markers.
        'grid' => $head . "<div class=\"row\"><div class=\"col\">" . $search . "</div><div class=\"col\">Hours</div></div>\n"
            . "<div class=\"entry-content\">\n<!-- WYSITE:BEGIN name=\"page-content\" type=\"page\" label=\"Page Content\" -->\n" . $search . "\n<!-- WYSITE:END name=\"page-content\" -->\n</div>\n</body></html>\n",
    ];
    foreach ($files as $dir => $html) {
        mkdir($root . '/' . $dir);
        file_put_contents($root . '/' . $dir . '/index.html', $html);
    }
    $report = $app->siteReport();

    $r = $report->applyFix('remove-comment-forms');
    TestRunner::assertSame(2, $r['fixed'], 'two comment forms removed');
    TestRunner::assertSame(0, $r['skipped']);
    TestRunner::assertTrue($r['backup_id'] !== '', 'a backup is taken first');
    TestRunner::assertSame(
        $head . "<main id=\"main\">\n<article><p>Body text.</p></article>\n\n</main>\n" . $sidebar . "</body></html>\n",
        (string) file_get_contents($root . '/a-post/index.html'),
        'the empty comments area went with its reply block; every other byte is as it was'
    );
    TestRunner::assertSame(
        $head . "<main>\n<div id=\"comments\" class=\"comments-area\">\n<h2 class=\"comments-title\">One reply</h2>\n<ol class=\"comment-list\"><li>Thank you!</li></ol>\n</div>\n</main>\n</body></html>\n",
        (string) file_get_contents($root . '/with-comments/index.html'),
        'existing comments stay; only "Leave a Reply" and its form go'
    );

    $r = $report->applyFix('remove-search-forms');
    TestRunner::assertSame(3, $r['fixed'], 'three search boxes removed');
    TestRunner::assertSame(
        $head . "<main id=\"main\">\n<article><p>Body text.</p></article>\n\n</main>\n<aside id=\"secondary\" class=\"widget-area\">\n\t<section id=\"block-3\" class=\"widget\"><h2>Location</h2><p>195 East Windsor Road</p></section>\n</aside>\n</body></html>\n",
        (string) file_get_contents($root . '/a-post/index.html'),
        'the search widget went whole; the sidebar and its other widgets stay'
    );
    TestRunner::assertSame(
        $head . "<div class=\"row\"><div class=\"col\"></div><div class=\"col\">Hours</div></div>\n"
            . "<div class=\"entry-content\">\n<!-- WYSITE:BEGIN name=\"page-content\" type=\"page\" label=\"Page Content\" -->\n<!-- WYSITE:END name=\"page-content\" -->\n</div>\n</body></html>\n",
        (string) file_get_contents($root . '/grid/index.html'),
        'a grid cell and an editable region keep their boxes and markers'
    );
    TestRunner::assertSame(0, $report->applyFix('remove-search-forms')['fixed'], 'running it again changes nothing');

    // Never cuts out an editable region, nor <body>.
    $html = (string) file_get_contents($root . '/grid/index.html');
    $dom = \WYSite\Html\HtmlParser::parseDocument($html);
    $res = \WYSite\Html\ElementRemoval::remove($html, $dom, [
        \WYSite\Html\RegionSelector::queryOne($dom, '.entry-content'),
        $dom->getElementsByTagName('body')->item(0),
    ]);
    TestRunner::assertSame(['html' => $html, 'removed' => 0, 'skipped' => 2], $res);

    foreach ([['nonsense', ''], ['replace-search-forms', ''], ['retarget-forms', 'not-a-url']] as [$fix, $param]) {
        $threw = false;
        try {
            $report->applyFix($fix, $param);
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        TestRunner::assertTrue($threw, "applyFix('{$fix}', '{$param}') must be refused");
    }
});

$t->test('SearchReplace ($0.99 literal & regex \~), Revisions diff/restore, and Backups ZIP create/restore', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $p = $app->pages()->createPage(['title' => 'Pricing', 'slug' => 'pricing', 'body' => '<p>Special price: OLDPRICE and tilde ~item~.</p>']);

    // Literal $0.99 must NOT expand $0
    $r1 = $app->searchReplace()->run(['find' => 'OLDPRICE', 'replace' => '$0.99', 'apply' => true]);
    TestRunner::assertSame(1, $r1['total_matches']);
    TestRunner::assertContains('Special price: $0.99', (string) file_get_contents($box['root'] . '/pricing/index.html'));

    // Regex with \~ delimiter inside pattern
    $r2 = $app->searchReplace()->run(['find' => '\~item\~', 'replace' => 'widget', 'regex' => true, 'apply' => true]);
    TestRunner::assertSame(1, $r2['total_matches']);
    TestRunner::assertContains('and tilde widget.', (string) file_get_contents($box['root'] . '/pricing/index.html'));

    // Revisions snapshot (created on single-page saveBlock), diff, restore
    $app->pages()->saveBlock('pricing/index.html', 'page-content', '<p>Revised pricing: $0.99 widget.</p>', null, true);
    $revs = $app->revisions()->listFor('pricing/index.html');
    TestRunner::assertTrue(count($revs) >= 1, 'Expected revision snapshot');
    $oldHtml = $app->revisions()->read('pricing/index.html', $revs[0]['id']);
    $diff = Revisions::diffLines($oldHtml, (string) file_get_contents($box['root'] . '/pricing/index.html'));
    TestRunner::assertTrue(count($diff) > 0);

    // Backups create & restore
    $bkId = $app->backups()->create('test-snap');
    $app->pages()->saveBlock('pricing/index.html', 'page-content', '<p>Completely changed!</p>', null, true);
    TestRunner::assertContains('Completely changed!', (string) file_get_contents($box['root'] . '/pricing/index.html'));
    $restored = $app->backups()->restore($bkId);
    TestRunner::assertTrue($restored >= 1);
    TestRunner::assertContains('Revised pricing: $0.99 widget.', (string) file_get_contents($box['root'] . '/pricing/index.html'));
});

// -------------------------------------------------------------------------
// 3. UNLIMITED IMPORTERS, OPTIONAL ADOPTION, THEMES & PLUGINS SUITE
// -------------------------------------------------------------------------
echo "\n[3] Importers, Optional Adoption, Themes & Plugins Suite\n";

$t->test('SiteCrawler mirrors unlimited pages into folder URLs, deduplicates redirects, collapses WP -WxH images, and skips on re-run', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $base = 'http://127.0.0.1:18999';
    SsrfGuard::allowTestLoopbackPorts([18999]);

    $hits = [];
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

    HttpClient::setTestTransport(static function (string $url) use ($base, &$hits, $png): array {
        $hits[$url] = ($hits[$url] ?? 0) + 1;
        return match ($url) {
            $base . '/robots.txt' => ['status' => 404, 'headers' => [], 'body' => ''],
            $base . '/sitemap.xml', $base . '/sitemap_index.xml', $base . '/wp-sitemap.xml' => ['status' => 404, 'headers' => [], 'body' => ''],
            $base . '/' => [
                'status' => 200,
                'headers' => ['content-type' => 'text/html; charset=utf-8'],
                'body' => '<!doctype html><html lang="en"><head><title>Parish Home — St. John</title><link rel="stylesheet" href="/css/main.css"><script src="/js/app.js"></script></head><body><header><nav><a href="/">Home</a><a href="/about/">About</a><a href="/?p=42">Sermon</a><a href="/legacy.html">Legacy</a></nav></header><main><h1>Welcome</h1><img src="/uploads/icon-300x200.png" srcset="/uploads/icon-300x200.png 300w, /uploads/icon-1024x683.png 1024w, /uploads/icon.png 1600w" alt="Icon"></main><footer><p>Copyright St. John</p></footer></body></html>',
            ],
            $base . '/about/' => [
                'status' => 200,
                'headers' => ['content-type' => 'text/html; charset=utf-8'],
                'body' => '<!doctype html><html lang="en"><head><title>About — St. John</title><link rel="stylesheet" href="/css/main.css"></head><body><header><nav><a href="/">Home</a><a href="/about/">About</a></nav></header><main><h1>About Our Parish</h1><p>Founded in 1995.</p>'
                    . '<img src="/uploads/plan-300x209.png" srcset="/uploads/plan-300x209.png 300w, /uploads/plan.png 400w" alt="plan"><img src="/uploads/donate.gif" alt="donate"><img src="/uploads/lion.png" alt="lion">'
                    . '</main><footer><p>Copyright St. John</p></footer></body></html>',
            ],
            $base . '/?p=42' => [
                'status' => 301,
                'headers' => ['location' => '/2024/05/sermon/'],
                'body' => '',
            ],
            $base . '/2024/05/sermon/' => [
                'status' => 200,
                'headers' => ['content-type' => 'text/html; charset=utf-8'],
                'body' => '<!doctype html><html lang="en"><head><title>Pascha Sermon — St. John</title><link rel="stylesheet" href="/css/main.css"></head><body><header><nav><a href="/">Home</a><a href="/about/">About</a></nav></header><main><article><h1>Pascha Sermon</h1><p>Christ is Risen!</p></article></main><footer><p>Copyright St. John</p></footer></body></html>',
            ],
            $base . '/legacy.html' => [
                'status' => 200,
                'headers' => ['content-type' => 'text/html; charset=utf-8'],
                'body' => '<!doctype html><html lang="en"><head><title>Legacy Page — St. John</title></head><body><main><h1>Legacy</h1><p>Still at .html</p></main></body></html>',
            ],
            $base . '/css/main.css' => [
                'status' => 200,
                'headers' => ['content-type' => 'text/css'],
                'body' => 'body { font-family: Georgia, serif; color: #222; background: #fff; } nav a { color: #0f766e; }',
            ],
            $base . '/js/app.js' => [
                'status' => 200,
                'headers' => ['content-type' => 'application/javascript'],
                'body' => 'console.log("ok");',
            ],
            $base . '/uploads/icon.png', $base . '/uploads/icon-1024x683.png', $base . '/uploads/icon-300x200.png' => [
                'status' => 200,
                'headers' => ['content-type' => 'image/png'],
                'body' => $png,
            ],
            $base . '/uploads/plan.png', $base . '/uploads/plan-300x209.png', $base . '/uploads/lion.png' => ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => $png . $url],
            $base . '/uploads/donate.gif' => ['status' => 200, 'headers' => ['content-type' => 'image/gif'], 'body' => "GIF89a\x01\x00\x01\x00\x00\x00\x00;"],
            default => ['status' => 404, 'headers' => [], 'body' => 'Not found'],
        };
    });

    try {
        $job = $app->jobs()->create('crawl', 'Test Mirror', [
            'url' => $base . '/',
            'overwrite' => false,
            'keep_scripts' => false,
            'max_pages' => 0,
        ], 'admin');
        $done = $app->jobs()->runToCompletion($job['id']);
        TestRunner::assertSame('completed', $done['status'], 'Crawl job failed: ' . ($done['error'] ?? ''));

        // Pages placed cleanly in folder URLs AND legacy.html preserved!
        TestRunner::assertTrue(is_file($box['root'] . '/index.html'), 'index.html missing');
        TestRunner::assertTrue(is_file($box['root'] . '/about/index.html'), 'about/index.html missing');
        TestRunner::assertTrue(is_file($box['root'] . '/2024/05/sermon/index.html'), '2024/05/sermon/index.html missing');
        TestRunner::assertTrue(is_file($box['root'] . '/legacy.html'), 'legacy.html missing');

        // Each image keeps its own file (the largest size of its srcset), however many images a page has.
        preg_match_all('/<img\b[^>]*\balt="(plan|donate|lion)"[^>]*>/', (string) file_get_contents($box['root'] . '/about/index.html'), $imgs, PREG_SET_ORDER);
        TestRunner::assertSame(3, count($imgs), 'three images on the about page');
        foreach ($imgs as [$tag, $alt]) {
            preg_match('/\bsrc="([^"]*)"/', $tag, $srcM);
            TestRunner::assertTrue(str_contains($srcM[1] ?? '', $alt === 'plan' ? 'plan.png' : ($alt === 'donate' ? 'donate.gif' : 'lion.png')), "img alt=\"{$alt}\" shows its own file, not another image's: " . ($srcM[1] ?? ''));
        }

        // ZERO junk index-p-* files created!
        TestRunner::assertSame([], glob($box['root'] . '/index-p-*') ?: [], 'Must NOT create index-p-* junk files');

        // Scripts stripped when keep_scripts=false, CSS mirrored & localized
        $homeHtml = (string) file_get_contents($box['root'] . '/index.html');
        TestRunner::assertNotContains('app.js', $homeHtml);
        TestRunner::assertContains('assets/imported/', $homeHtml);

        // WP -300x200/-1024x683 variants collapsed to 1 downloaded file!
        $iconFiles = glob($box['root'] . '/assets/imported/*/uploads/icon*') ?: [];
        TestRunner::assertSame(1, count($iconFiles), 'WP -WxH variants should collapse to 1 file, got: ' . implode(', ', $iconFiles));

        // Optional StructureAnalyzer + AdoptionService (only adopt about/index.html, leave legacy.html standalone!)
        $map = $app->adoption()->analyzeStandalonePages();
        TestRunner::assertTrue($map['pages_total'] >= 4, 'Expected >= 4 analyzed standalone pages');
        $adoptJob = $app->jobs()->create('adopt', 'Selective Adopt', [
            'paths' => ['about/index.html'],
            'mode' => 'theme',
            'theme_id' => 'editorial',
            'clean_markup' => true,
            'apply_identity' => true,
        ], 'admin');
        $adoptDone = $app->jobs()->runToCompletion($adoptJob['id']);
        TestRunner::assertSame('completed', $adoptDone['status']);
        TestRunner::assertSame('adopted', $app->pages()->readPage('about/index.html')['mode']);
        TestRunner::assertSame('standalone', $app->pages()->readPage('legacy.html')['mode']);

        // ThemeCopier builds a valid self-contained theme from mock site (blog-post synthesized if absent)
        $copied = $app->themeCopier()->copyFromUrl($base . '/', 'Parish Look');
        TestRunner::assertTrue(is_dir($box['root'] . '/edit/themes/' . $copied['theme_id']), 'copied theme dir missing');
        TestRunner::assertTrue(is_file($box['root'] . '/edit/themes/' . $copied['theme_id'] . '/page.html'), 'copied page.html missing');
        $blogPostTpl = $app->themes()->loadTemplate($copied['theme_id'], 'blog-post');
        TestRunner::assertContains('{{BLOG_POST_CONTENT}}', $blogPostTpl, 'synthesized blog-post template must contain BLOG_POST_CONTENT');
    } finally {
        HttpClient::setTestTransport(null);
    }
});

$t->test('WordPressApiImporter detects WP, imports posts/pages/tags/featured images & RSS podcast enclosures, stripping PowerPress', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $base = 'http://127.0.0.1:18998';
    SsrfGuard::allowTestLoopbackPorts([18998]);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');

    HttpClient::setTestTransport(static function (string $url) use ($base, $png): array {
        if ($url === $base . '/wp-json/') {
            return ['status' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => json_encode(['name' => 'St. John Podcast', 'description' => 'Sermons & Parish News', 'namespaces' => ['wp/v2']])];
        }
        if (preg_match('#/wp-json/wp/v2/posts\?per_page=1(?:&|$)#', $url)) {
            return ['status' => 200, 'headers' => ['content-type' => 'application/json', 'x-wp-total' => '1', 'x-wp-totalpages' => '1'], 'body' => '[{"id":10}]'];
        }
        if (preg_match('#/wp-json/wp/v2/pages\?per_page=1(?:&|$)#', $url)) {
            return ['status' => 200, 'headers' => ['content-type' => 'application/json', 'x-wp-total' => '1', 'x-wp-totalpages' => '1'], 'body' => '[{"id":2}]'];
        }
        if (str_contains($url, '/wp-json/wp/v2/posts?')) {
            return [
                'status' => 200,
                'headers' => ['content-type' => 'application/json', 'x-wp-total' => '1', 'x-wp-totalpages' => '1'],
                'body' => json_encode([[
                    'id' => 10,
                    'slug' => 'homily-sunday',
                    'link' => $base . '/2025/03/homily-sunday/',
                    'date' => '2025-03-09T10:00:00',
                    'title' => ['rendered' => 'Sunday Homily'],
                    'content' => ['rendered' => '<p>Listen to today\'s homily.</p><p class="powerpress_links">Podcast: Play in new window | Download</p>'],
                    'excerpt' => ['rendered' => '<p>Listen to today\'s homily. Podcast: Play in new window | Download</p>'],
                    '_embedded' => [
                        'author' => [['name' => 'Fr. Reader']],
                        'wp:featuredmedia' => [['source_url' => $base . '/wp-content/uploads/cover.png']],
                        'wp:term' => [[['taxonomy' => 'category', 'name' => 'Homilies']]],
                    ],
                ]]),
            ];
        }
        if (str_contains($url, '/wp-json/wp/v2/pages?')) {
            return [
                'status' => 200,
                'headers' => ['content-type' => 'application/json', 'x-wp-total' => '1', 'x-wp-totalpages' => '1'],
                'body' => json_encode([[
                    'id' => 2,
                    'slug' => 'schedule',
                    'link' => $base . '/schedule/',
                    'date' => '2025-01-01T09:00:00',
                    'title' => ['rendered' => 'Service Schedule'],
                    'content' => ['rendered' => '<p>Vespers at 6pm.</p>'],
                    'excerpt' => ['rendered' => ''],
                ]]),
            ];
        }
        if (str_starts_with($url, $base . '/feed/')) {
            $rss = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Feed</title><item><title>Sunday Homily</title><link>' . $base . '/2025/03/homily-sunday/</link><enclosure url="' . $base . '/audio/homily.mp3" length="128" type="audio/mpeg"/></item></channel></rss>';
            return ['status' => 200, 'headers' => ['content-type' => 'application/rss+xml'], 'body' => $rss];
        }
        if ($url === $base . '/audio/homily.mp3') {
            return ['status' => 200, 'headers' => ['content-type' => 'audio/mpeg'], 'body' => 'ID3MOCKMP3BYTES'];
        }
        if ($url === $base . '/wp-content/uploads/cover.png') {
            return ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => $png];
        }
        return ['status' => 404, 'headers' => [], 'body' => ''];
    });

    try {
        $det = $app->wpApiImporter()->detect($base);
        TestRunner::assertTrue($det['is_wordpress']);
        TestRunner::assertSame('St. John Podcast', $det['site_name']);
        TestRunner::assertSame(1, $det['posts_count']);

        $job = $app->jobs()->create('wp-api', 'WP Import', [
            'url' => $base,
            'overwrite' => false,
            'import_enclosures' => true,
        ], 'admin');
        $done = $app->jobs()->runToCompletion($job['id']);
        TestRunner::assertSame('completed', $done['status'], 'WP import failed: ' . ($done['error'] ?? ''));

        $postPath = $box['root'] . '/2025/03/homily-sunday/index.html';
        TestRunner::assertTrue(is_file($postPath), 'WP post must keep /2025/03/homily-sunday/index.html URL');
        TestRunner::assertTrue(is_file($box['root'] . '/schedule/index.html'), 'WP page must keep /schedule/index.html URL');
        TestRunner::assertTrue(is_file($box['root'] . '/assets/media/podcast/homily.mp3'), 'Podcast enclosure must consolidate into assets/media/podcast/');

        $postHtml = (string) file_get_contents($postPath);
        TestRunner::assertContains('<audio controls', $postHtml);
        TestRunner::assertNotContains('Play in new window', $postHtml, 'PowerPress boilerplate must be stripped from body and excerpt');
    } finally {
        HttpClient::setTestTransport(null);
    }
});

$t->test('WxrImporter streams XML, skips FeedWordPress syndicated posts, resolves _thumbnail_id, and creates drafts/posts', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $wxr = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:dc="http://purl.org/dc/elements/1.1/">
<channel>
  <title>WXR Site</title>
  <link>https://wxr.example</link>
  <item>
    <title>Real Post</title>
    <link>https://wxr.example/2024/11/real-post/</link>
    <dc:creator>editor</dc:creator>
    <content:encoded><![CDATA[First paragraph.

Second paragraph.]]></content:encoded>
    <wp:post_id>101</wp:post_id>
    <wp:post_date>2024-11-15 12:00:00</wp:post_date>
    <wp:post_name>real-post</wp:post_name>
    <wp:status>publish</wp:status>
    <wp:post_type>post</wp:post_type>
    <category domain="post_tag" nicename="faith">Faith</category>
  </item>
  <item>
    <title>Draft Note</title>
    <link>https://wxr.example/draft-note/</link>
    <content:encoded><![CDATA[<p>Work in progress.</p>]]></content:encoded>
    <wp:post_id>102</wp:post_id>
    <wp:post_name>draft-note</wp:post_name>
    <wp:status>draft</wp:status>
    <wp:post_type>post</wp:post_type>
  </item>
  <item>
    <title>Syndicated External Post</title>
    <link>https://wxr.example/syndicated/</link>
    <content:encoded><![CDATA[<p>Should be skipped</p>]]></content:encoded>
    <wp:post_id>103</wp:post_id>
    <wp:post_name>syndicated</wp:post_name>
    <wp:status>publish</wp:status>
    <wp:post_type>post</wp:post_type>
    <wp:postmeta><wp:meta_key>syndication_source</wp:meta_key><wp:meta_value>https://other.org</wp:meta_value></wp:postmeta>
  </item>
</channel>
</rss>
XML;
    $tmpXml = sys_get_temp_dir() . '/wysite-wxr-' . bin2hex(random_bytes(4)) . '.xml';
    file_put_contents($tmpXml, $wxr);
    try {
        $prep = $app->wxrImporter()->prepareFromXmlFile($tmpXml, true);
        TestRunner::assertSame(2, $prep['total_items'], 'Syndicated post should be skipped');
        $job = $app->jobs()->create('wxr', 'WXR Test', [
            'items_file' => $prep['items_file'],
            'mirror_media' => false,
            'overwrite' => false,
        ], 'admin');
        $done = $app->jobs()->runToCompletion($job['id']);
        TestRunner::assertSame('completed', $done['status']);
        TestRunner::assertTrue(is_file($box['root'] . '/2024/11/real-post/index.html'));
        TestRunner::assertContains('<p>First paragraph.</p>', (string) file_get_contents($box['root'] . '/2024/11/real-post/index.html'));
        TestRunner::assertTrue(is_file($box['root'] . '/edit/storage/drafts/draft-note/index.html'));
        TestRunner::assertFalse(is_file($box['root'] . '/syndicated/index.html'));
    } finally {
        @unlink($tmpXml);
    }
});

$t->test('All 4 bundled themes pass ThemeChecks (selectors, responsive CSS, WCAG AA contrast)', static function () use ($newBox): void {
    $box = $newBox();
    $themes = $box['app']->themes()->listThemes();
    foreach (['editorial', 'atelier', 'nocturne', 'heritage'] as $id) {
        TestRunner::assertTrue(isset($themes[$id]), "Bundled theme {$id} missing");
        $dir = $box['app']->themes()->themeDir($id);
        $css = (string) file_get_contents($dir . '/site.css');
        $tpls = [
            'page' => (string) file_get_contents($dir . '/page.html'),
            'blog-post' => (string) file_get_contents($dir . '/blog-post.html'),
            'blog-index' => (string) file_get_contents($dir . '/blog-index.html'),
        ];
        $res = ThemeChecks::validate($css, $tpls);
        TestRunner::assertTrue($res['ok'], "Bundled theme {$id} failed checks: " . implode('; ', $res['issues']));
    }
});

$t->test('Zero-DB PluginManager & Masonry Gallery plugin: enable, render embed, inject assets, protect media', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];

    // Create a sample PNG in assets/uploads
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    @mkdir($box['root'] . '/assets/uploads', 0755, true);
    file_put_contents($box['root'] . '/assets/uploads/photo1.png', $png);

    // Enable gallery plugin
    $app->plugins()->enable('gallery');
    TestRunner::assertTrue(is_file($box['root'] . '/assets/plugins/gallery/gallery.css'));
    TestRunner::assertTrue(is_file($box['root'] . '/assets/plugins/gallery/gallery.js'));

    // Save a gallery JSON via PluginContext
    $ctx = $app->plugins()->contextFor('gallery');
    $ctx->writeJson('galleries/portfolio.json', [
        'id' => 'portfolio',
        'title' => 'Portfolio',
        'columns_desktop' => 3,
        'columns_tablet' => 2,
        'columns_mobile' => 1,
        'viewer_enabled' => true,
        'items' => [['id' => 'g1', 'src' => 'assets/uploads/photo1.png', 'large' => 'assets/uploads/photo1.png', 'variants' => [], 'alt' => 'Sample', 'caption' => 'First']],
    ]);

    // Embed inside a page -> write filter renders gallery HTML & injects gallery.css + gallery.js automatically!
    $page = $app->pages()->createPage([
        'title' => 'Gallery Page',
        'slug' => 'gallery-demo',
        'body' => '<div class="wysite-embed" data-wysite-embed="gallery" data-embed-id="portfolio"></div>',
    ]);
    $html = (string) file_get_contents($box['root'] . '/gallery-demo/index.html');
    TestRunner::assertContains('class="wysite-gallery', $html, 'Gallery HTML must be rendered');
    TestRunner::assertContains('assets/plugins/gallery/gallery.css', $html, 'Gallery CSS must be auto-injected');
    TestRunner::assertContains('assets/plugins/gallery/gallery.js', $html, 'Gallery JS must be auto-injected');

    // MediaService recognizes plugin reference so photo1.png is NOT marked unused!
    $media = $app->media()->listMedia(true);
    $found = null;
    foreach ($media as $m) {
        if ($m['path'] === 'assets/uploads/photo1.png') {
            $found = $m;
            break;
        }
    }
    TestRunner::assertTrue($found !== null && $found['used_by'] !== [], 'Gallery photo must be protected as used media');
});

$t->test('Updater: check, version/App.php guards, apply then rollback restores files and removes added ones', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $edit = $box['root'] . '/edit';
    $zipPath = $box['root'] . '/release.zip';

    // Builds a release zip; $files maps archive path => contents.
    $mkZip = static function (array $files) use ($zipPath): string {
        @unlink($zipPath);
        $z = new ZipArchive();
        $z->open($zipPath, ZipArchive::CREATE);
        foreach ($files as $name => $body) {
            $z->addFromString($name, $body);
        }
        $z->close();
        return $zipPath;
    };
    $release = static fn(string $version): string => json_encode(['version' => $version, 'build' => 'b' . $version]);

    // Config keys choose the update source; the default repository is the real one.
    TestRunner::assertSame('ehewlett3/WYSiteIWYG', $app->updater()->source()['repository']);
    TestRunner::assertSame('main', $app->updater()->source()['branch']);
    // Owner overrides live in config.local.php (never shipped), so updates can still replace config.php.
    file_put_contents($edit . '/storage/config.local.php', "<?php return ['update_repository' => 'acme/site', 'update_branch' => 'next'];\n");
    $custom = new \WYSite\Tools\Updater($app->fs(), $app->paths(), $app->http(), $edit . '/storage');
    TestRunner::assertSame(['repository' => 'acme/site', 'branch' => 'next'], $custom->source());
    @unlink($edit . '/storage/config.local.php');

    // check: update available, then up to date
    SsrfGuard::allowTestLoopbackPorts([]);
    $manifest = ['version' => '2.1.0', 'build' => 'newbuild', 'date' => '2027-01-01T00:00:00Z', 'sha256' => str_repeat('a', 64)];
    HttpClient::setTestTransport(static function (string $url) use (&$manifest): array {
        return ['status' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => json_encode($manifest)];
    });
    try {
        $latest = $app->updater()->checkLatest();
        TestRunner::assertTrue($latest['update_available'], 'different build means update available');
        TestRunner::assertTrue($latest['compatible']);
        TestRunner::assertContains('/main/dist/wysite.zip', $latest['zip_url']);
        $manifest['build'] = (string) $app->updater()->installedInfo()['build'];
        TestRunner::assertFalse($app->updater()->checkLatest()['update_available'], 'same build means up to date');
        $manifest['version'] = '1.9.0';
        TestRunner::assertFalse($app->updater()->checkLatest()['compatible'], '1.x manifest is incompatible');
    } finally {
        HttpClient::setTestTransport(null);
    }

    // guards: nothing may change on refusal
    file_put_contents($edit . '/src-probe.txt', 'old');
    $refused = static function (string $zip, string $needle) use ($app): void {
        try {
            $app->updater()->applyZip($zip);
            TestRunner::assertTrue(false, 'applyZip should have refused');
        } catch (RuntimeException $e) {
            TestRunner::assertContains($needle, $e->getMessage());
        }
    };
    $refused($mkZip(['edit/src/App.php' => '<?php', 'edit/src/release.json' => $release('1.9.0'), 'edit/src-probe.txt' => 'new']), 'major version');
    $refused($mkZip(['edit/index.php' => '<?php', 'edit/src/release.json' => $release('2.1.0'), 'edit/src-probe.txt' => 'new']), 'edit/src/App.php');
    TestRunner::assertSame('old', file_get_contents($edit . '/src-probe.txt'));
    TestRunner::assertFalse(is_dir($edit . '/storage/updates/backups') && glob($edit . '/storage/updates/backups/*.zip') !== [], 'refusals leave no backup');

    // apply, then rollback
    $files = [
        'edit/src/App.php' => '<?php // new',
        'edit/src-probe.txt' => 'new',
        'edit/added-by-update.txt' => 'added',
        'edit/storage/users.local.json' => 'must not be touched',
    ];
    $files['edit/src/release.json'] = json_encode([
        'version' => '2.1.0', 'build' => 'b2.1.0',
        'files' => array_map(static fn(string $body): string => hash('sha256', $body), $files),
    ]);
    $refused($mkZip(['edit/src-probe.txt' => 'changed'] + $files), 'checksum mismatch');
    $refused($mkZip(array_diff_key($files, ['edit/src-probe.txt' => true])), 'missing files');
    TestRunner::assertSame('old', file_get_contents($edit . '/src-probe.txt'));
    $good = $mkZip($files);
    TestRunner::assertFalse($app->updater()->hasRollback());
    $sha = hash_file('sha256', $good);
    $res = $app->updater()->applyZip($good, $sha);
    TestRunner::assertSame(4, $res['replaced']);
    TestRunner::assertSame('new', file_get_contents($edit . '/src-probe.txt'));
    TestRunner::assertTrue(is_file($edit . '/added-by-update.txt'));
    TestRunner::assertFalse(is_file($edit . '/storage/users.local.json'));
    TestRunner::assertTrue($app->updater()->hasRollback());

    $app->updater()->rollback();
    TestRunner::assertSame('old', file_get_contents($edit . '/src-probe.txt'), 'rollback restores old contents');
    TestRunner::assertFalse(is_file($edit . '/added-by-update.txt'), 'rollback removes files the update added');
    TestRunner::assertFalse($app->updater()->hasRollback(), 'a used archive is consumed');

    // checksum mismatch is refused; only the newest 3 archives are kept
    try {
        $app->updater()->applyZip($good, str_repeat('0', 64));
        TestRunner::assertTrue(false, 'bad checksum should be refused');
    } catch (RuntimeException $e) {
        TestRunner::assertContains('checksum', $e->getMessage());
    }
    for ($i = 0; $i < 5; $i++) {
        usleep(1100000);
        $app->updater()->applyZip($good);
    }
    TestRunner::assertSame(3, count(glob($edit . '/storage/updates/backups/*.zip') ?: []));
});

$t->test('Settings updater routes are POST + admin + CSRF', static function () use ($newBox): void {
    $box = $newBox();
    $router = new Router();
    WorkspaceController::register($router, $box['app']);
    foreach (['settings-update-check', 'settings-update-apply', 'settings-update-rollback'] as $name) {
        $def = $router->routes()[$name];
        TestRunner::assertSame(['POST'], $def['methods'], $name);
        TestRunner::assertSame('admin', $def['auth'], $name);
        TestRunner::assertTrue($def['csrf'], $name);
    }
});

// -------------------------------------------------------------------------
// 5. MOVED-PAGE 301s & RESUMABLE FOLDER CONVERSION
// -------------------------------------------------------------------------
echo "\n[5] Moved-page 301s & Convert to Folder URLs\n";

$t->test('Moved-page rules: folder and flat stubs, subfolders, chains collapse, loops/missing targets dropped, unsafe paths skipped', static function (): void {
    $stubs = [
        'old/index.html' => 'mid/index.html',          // chain old -> mid -> new
        'mid/index.html' => 'new/index.html',
        'legacy.html' => 'about/index.html',           // flat stub
        'docs/old.html' => 'docs/guide/index.html',    // subfolder
        'loop-a/index.html' => 'loop-b/index.html',    // loop
        'loop-b/index.html' => 'loop-a/index.html',
        'gone/index.html' => 'deleted/index.html',     // destination missing
        'bad name/index.html' => 'new/index.html',     // whitespace: skipped
        'q"uote.html' => 'new/index.html',             // quote: skipped
        'ünï/index.html' => 'new/index.html',          // non-ASCII: skipped (keeps meta-refresh)
        'up/index.html' => '../etc/index.html',        // hostile destination
    ];
    $real = array_fill_keys(['new/index.html', 'about/index.html', 'docs/guide/index.html'], true);
    $map = \WYSite\Tools\MovedPages::resolve($stubs, $real);
    TestRunner::assertSame('new/index.html', $map['old/index.html'], 'chain collapses A->C');
    TestRunner::assertSame('new/index.html', $map['mid/index.html']);
    TestRunner::assertFalse(isset($map['loop-a/index.html']) || isset($map['loop-b/index.html']), 'loops get no rule');
    TestRunner::assertFalse(isset($map['gone/index.html']), 'missing final target dropped');

    $rules = \WYSite\Tools\RootHtaccess::movedPagesRules($map);
    TestRunner::assertContains('RewriteRule ^old(?:/(?:index\.html)?)?$ %1new/ [R=301,L]', $rules);
    TestRunner::assertContains('RewriteRule ^mid(?:/(?:index\.html)?)?$ %1new/ [R=301,L]', $rules);
    TestRunner::assertContains('RewriteRule ^legacy\.html$ %1about/ [R=301,L]', $rules);
    TestRunner::assertContains('RewriteRule ^docs/old\.html$ %1docs/guide/ [R=301,L]', $rules);
    TestRunner::assertContains("RewriteCond %{REQUEST_URI} ^(.*/)docs/old\\.html$\n  RewriteRule ^docs/old\\.html$ %1docs/guide/", $rules, 'each rule captures the site URL base first');
    foreach (['loop-', 'gone', 'bad', 'uote', 'ünï', 'etc', '"', ' /'] as $absent) {
        TestRunner::assertNotContains($absent, $rules, 'must not emit ' . $absent);
    }
    TestRunner::assertSame('', \WYSite\Tools\RootHtaccess::movedPagesRules([]));
});

$t->test('Moved pages: stubs on disk become 301s; a new page at an old address, a deleted target and a removed stub re-sync the block', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $ht = $box['root'] . '/.htaccess';
    $block = static fn(): string => is_file($ht) ? (string) file_get_contents($ht) : '';

    $app->pages()->createPage(['title' => 'Portfolio', 'slug' => 'portfolio']);
    TestRunner::assertFalse(is_file($ht), 'no stubs means no .htaccess is created');

    $app->pages()->movePage('portfolio/index.html', 'showcase');
    TestRunner::assertContains('# BEGIN WYSite moved-pages', $block());
    TestRunner::assertContains('RewriteRule ^portfolio(?:/(?:index\.html)?)?$ %1showcase/ [R=301,L]', $block());

    // Chain showcase -> gallery: the old address now points straight at the final page
    $app->pages()->movePage('showcase/index.html', 'gallery');
    TestRunner::assertContains('RewriteRule ^portfolio(?:/(?:index\.html)?)?$ %1gallery/ [R=301,L]', $block());
    TestRunner::assertContains('RewriteRule ^showcase(?:/(?:index\.html)?)?$ %1gallery/ [R=301,L]', $block());

    // Never shadow a real page: a page created at an old address loses its rule at once
    $app->pages()->createPage(['title' => 'Portfolio again', 'slug' => 'portfolio']);
    TestRunner::assertNotContains('^portfolio', $block());
    TestRunner::assertContains('^showcase(?:/(?:index\.html)?)?$ %1gallery/', $block());
    TestRunner::assertTrue(MarkerCodec::redirectTarget((string) file_get_contents($box['root'] . '/portfolio/index.html')) === null);

    // Moving a page back onto its own old stub address is allowed, and the loop leaves no rule
    $app->pages()->movePage('gallery/index.html', 'showcase');
    TestRunner::assertNotContains('^showcase', $block());
    TestRunner::assertContains('^gallery(?:/(?:index\.html)?)?$ %1showcase/', $block());

    // Destination deleted: its rules are dropped; deleting a stub drops its own rule
    $app->pages()->deletePage('showcase/index.html');
    TestRunner::assertNotContains('RewriteRule', $block());
    TestRunner::assertNotContains('# BEGIN WYSite moved-pages', $block());

    // Other blocks and owner rules survive
    file_put_contents($ht, "# BEGIN WordPress\nRewriteRule . /index.php [L]\n# END WordPress\n");
    $app->pages()->createPage(['title' => 'Team', 'slug' => 'team']);
    $app->pages()->movePage('team/index.html', 'people');
    TestRunner::assertContains('# BEGIN WordPress', $block());
    TestRunner::assertContains('^team(?:/(?:index\.html)?)?$ %1people/', $block());
    $app->pages()->deletePage('team/index.html');
    TestRunner::assertContains('# BEGIN WordPress', $block());
    TestRunner::assertNotContains('moved-pages', $block());
});

$t->test('Moved pages: batch() defers to one sync; crawl-style stubs written without hooks are picked up by sync()', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $ht = $box['root'] . '/.htaccess';
    $app->pages()->createPage(['title' => 'One', 'slug' => 'one']);
    $app->pages()->createPage(['title' => 'Two', 'slug' => 'two']);
    $app->movedPages()->batch(static function () use ($app, $ht): void {
        $app->pages()->movePage('one/index.html', 'uno');
        $app->pages()->movePage('two/index.html', 'dos');
        TestRunner::assertFalse(is_file($ht), 'nothing written inside the batch');
    });
    TestRunner::assertContains('^one(?:', (string) file_get_contents($ht));
    TestRunner::assertContains('^two(?:', (string) file_get_contents($ht));

    // A stub written straight to disk (as the crawler does), then an explicit sync
    $app->fs()->atomicWrite($box['root'] . '/wp-old.html', \WYSite\Content\PageService::redirectStubHtml('wp-old.html', 'uno/index.html', 'uno/'));
    TestRunner::assertTrue($app->movedPages()->sync());
    TestRunner::assertContains('RewriteRule ^wp-old\.html$ %1uno/ [R=301,L]', (string) file_get_contents($ht));
});

$t->test('Convert to folder URLs runs as a resumable job: N pages over many ticks, one nav/blog/301 pass, url_style becomes folder', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $root = $box['root'];
    $app->settings()->save(['url_style' => 'flat'], false);
    $n = 6;
    for ($i = 1; $i <= $n; $i++) {
        $app->pages()->createPage(['title' => "Legacy {$i}", 'slug' => "legacy-{$i}"]);
        TestRunner::assertTrue(is_file($root . "/legacy-{$i}.html"), 'flat page created');
    }
    $app->pages()->createPage(['title' => 'Post One', 'slug' => 'post-one', 'kind' => 'blog-post', 'date' => '2024-01-02']);
    $n++;
    // A page that already has its folder twin must be skipped, not clobbered
    mkdir($root . '/legacy-2', 0755, true);
    file_put_contents($root . '/legacy-2/index.html', '<!doctype html><title>Twin</title><p>twin</p>');
    $app->navigation()->syncMenu('<ul class="main-menu"><li><a href="legacy-1.html">Legacy 1</a></li><li><a href="legacy-3.html">Legacy 3</a></li></ul>');

    $job = $app->jobs()->create('convert-folders', 'Convert to folder URLs', [], 'tester');
    $ticks = 0;
    do {
        $view = $app->jobs()->tick($job['id'], 0.0001); // tiny deadline: one page per tick
        $ticks++;
        if ($ticks === 1) {
            TestRunner::assertSame('running', $view['status']);
            TestRunner::assertSame('flat', (string) $app->settings()->get('url_style', ''), 'url_style only changes at the end');
            TestRunner::assertFalse(is_file($root . '/.htaccess'), 'no 301 block until the end');
        }
    } while (in_array($view['status'], ['queued', 'running'], true) && $ticks < 50);

    TestRunner::assertSame('completed', $view['status'], (string) $view['error']);
    TestRunner::assertTrue($ticks >= 4, "expected the work to span several ticks, got {$ticks}");
    TestRunner::assertSame($n - 1, $view['stats']['moved']);
    TestRunner::assertSame(1, $view['stats']['skipped']);
    TestRunner::assertSame('folder', (string) $app->settings()->get('url_style', ''));

    foreach ([1, 3, 4, 5, 6] as $i) {
        TestRunner::assertTrue(is_file($root . "/legacy-{$i}/index.html"), "legacy-{$i}/index.html");
        TestRunner::assertTrue(MarkerCodec::redirectTarget((string) file_get_contents($root . "/legacy-{$i}.html")) !== null, 'stub left behind');
    }
    TestRunner::assertContains('twin', (string) file_get_contents($root . '/legacy-2/index.html'));
    TestRunner::assertTrue(MarkerCodec::redirectTarget((string) file_get_contents($root . '/legacy-2.html')) === null, 'skipped page untouched');

    $ht = (string) file_get_contents($root . '/.htaccess');
    TestRunner::assertContains('RewriteRule ^legacy-1\.html$ %1legacy-1/ [R=301,L]', $ht);
    TestRunner::assertContains('RewriteRule ^post-one\.html$ %1post-one/ [R=301,L]', $ht);
    TestRunner::assertNotContains('legacy-2', $ht);

    $menu = $app->navigation()->currentMenuHtml();
    TestRunner::assertContains('href="legacy-1/"', $menu);
    TestRunner::assertContains('href="legacy-3/"', $menu);
    TestRunner::assertNotContains('legacy-1.html', $menu);
    $blog = (string) file_get_contents($root . '/blog/index.html');
    TestRunner::assertContains('post-one/', $blog);
    TestRunner::assertNotContains('post-one.html', $blog);
});

// -------------------------------------------------------------------------
// 4. RESUMABLE BULK JOBS (rebuild-all, search-replace, security-rescan, apply-theme)
// -------------------------------------------------------------------------
echo "\n[4] Resumable Bulk Jobs Suite\n";

/** Create $n pages in a sandbox site; every body carries "foo foo" for search & replace. */
$makeManyPages = static function (App $app, int $n): void {
    for ($i = 1; $i <= $n; $i++) {
        $app->pages()->createPage(['title' => 'Page ' . $i, 'slug' => 'page-' . $i, 'body' => '<p>Item ' . $i . ': foo and foo again.</p>']);
    }
};

/** Tick a job with a tiny deadline until it ends; returns the final view and how many ticks it took. */
$tickToEnd = static function (App $app, string $id, float $seconds = 0.01): array {
    $ticks = 0;
    do {
        $view = $app->jobs()->tick($id, $seconds);
        $ticks++;
    } while (in_array($view['status'], ['queued', 'running'], true) && $ticks < 5000);
    return [$view, $ticks];
};

/** Raw HTML of every page file under the sandbox root, keyed by path (excluding edit/). */
$snapshotPages = static function (string $root): array {
    $out = [];
    foreach (glob($root . '/page-*/index.html') ?: [] as $f) {
        $out[basename(dirname($f))] = (string) file_get_contents($f);
    }
    ksort($out);
    return $out;
};

$t->test('rebuild-all job re-renders 36 pages across many ticks and matches the synchronous rebuild', static function () use ($newBox, $makeManyPages, $tickToEnd, $snapshotPages): void {
    $box = $newBox();
    $app = $box['app'];
    $makeManyPages($app, 36);
    $app->settings()->save(['site_name' => 'Rebuilt Name'], true);
    TestRunner::assertNotContains('Rebuilt Name', $snapshotPages($box['root'])['page-7'], 'Pages must be stale before the rebuild');

    $job = $app->jobs()->create('rebuild-all', 'test', ['backup' => 0], 'tester');
    [$view, $ticks] = $tickToEnd($app, $job['id'], 0.0001);
    TestRunner::assertSame('completed', $view['status'], (string) $view['error']);
    TestRunner::assertTrue($ticks >= 3, 'Expected several ticks, got ' . $ticks);
    TestRunner::assertSame(36, $view['stats']['updated']);
    TestRunner::assertContains('Rebuilt 36 adopted page(s)', $view['summary']);
    $afterJob = $snapshotPages($box['root']);
    TestRunner::assertContains('Rebuilt Name', $afterJob['page-7']);
    TestRunner::assertContains('Rebuilt Name', $afterJob['page-36']);

    // Same end state as the old single-shot method
    $app->pages()->rebuildAdoptedPages();
    TestRunner::assertSame($snapshotPages($box['root']), $afterJob, 'Job output must equal synchronous rebuild output');
});

$t->test('a second settings-save restarts the running rebuild job instead of running two; the save itself is immediate', static function () use ($newBox, $makeManyPages, $tickToEnd, $snapshotPages): void {
    $box = $newBox();
    $app = $box['app'];
    $makeManyPages($app, 32);
    $router = new Router();
    WorkspaceController::register($router, $app);
    $handler = $router->routes()['settings-save-site']['handler'];
    $user = ['username' => 'tester', 'is_admin' => true, 'role' => 'admin'];
    $save = static fn(string $name): \WYSite\Http\Response => $handler(
        new \WYSite\Http\Request('POST', ['action' => 'settings-save-site'], ['site_name' => $name, 'permalink_pattern' => '{slug}'], []),
        $user
    );

    $r1 = $save('First Name');
    TestRunner::assertSame('First Name', $app->settings()->get('site_name'), 'Settings must be saved before any rebuild tick');
    TestRunner::assertNotContains('First Name', $snapshotPages($box['root'])['page-5'], 'No page may be re-rendered inside the save request');
    TestRunner::assertTrue(preg_match('/job=([0-9a-f-]+)/', (string) ($r1->headers['Location'] ?? ''), $m1) === 1, 'Redirect must carry the job id');
    $first = $m1[1];
    $app->jobs()->tick($first, 0.001);
    TestRunner::assertSame('running', $app->jobs()->status($first)['status']);

    $r2 = $save('Second Name');
    TestRunner::assertTrue(preg_match('/job=([0-9a-f-]+)/', (string) ($r2->headers['Location'] ?? ''), $m2) === 1);
    $second = $m2[1];
    TestRunner::assertTrue($first !== $second);
    TestRunner::assertSame('cancelled', $app->jobs()->status($first)['status'], 'The older rebuild must be cancelled');
    $active = array_filter($app->jobs()->listRecent(), static fn(array $j): bool => $j['type'] === 'rebuild-all' && in_array($j['status'], ['queued', 'running'], true));
    TestRunner::assertSame(1, count($active), 'Exactly one rebuild job may be active');

    [$view] = $tickToEnd($app, $second);
    TestRunner::assertSame('completed', $view['status']);
    $pages = $snapshotPages($box['root']);
    foreach (['page-1', 'page-17', 'page-32'] as $k) {
        TestRunner::assertContains('Second Name', $pages[$k], $k . ' must carry the latest settings');
        TestRunner::assertNotContains('First Name', $pages[$k]);
    }
});

$t->test('search-replace job: one backup, totals accumulate across ticks, summary in log, same result as a dry-run preview', static function () use ($newBox, $makeManyPages, $tickToEnd, $snapshotPages): void {
    $box = $newBox();
    $app = $box['app'];
    $makeManyPages($app, 34);
    file_put_contents($box['root'] . '/legacy.html', '<!doctype html><html><head><title>Legacy</title></head><body><p>foo here</p><a href="/x" title="foo">l</a></body></html>');

    $opts = ['find' => 'foo', 'replace' => 'bar$0', 'scope' => 'all'];
    $preview = $app->searchReplace()->run($opts);
    TestRunner::assertSame(34 * 2 + 2, $preview['total_matches']);
    TestRunner::assertSame(35, $preview['pages_affected']);
    TestRunner::assertSame('', $preview['backup_id'], 'A preview must not take a backup');
    TestRunner::assertFalse($preview['truncated']);

    // A deadline-bounded preview reports that it stopped early
    $partial = $app->searchReplace()->run($opts, microtime(true) - 1.0);
    TestRunner::assertTrue($partial['truncated']);
    TestRunner::assertSame(1, $partial['pages_scanned'], 'A past deadline still scans one page so it makes progress');

    $backupsBefore = count($app->backups()->list());
    $job = $app->jobs()->create('search-replace', 'test', $opts, 'tester');
    [$view, $ticks] = $tickToEnd($app, $job['id'], 0.0001);
    TestRunner::assertSame('completed', $view['status'], (string) $view['error']);
    TestRunner::assertTrue($ticks >= 3, 'Expected several ticks, got ' . $ticks);
    TestRunner::assertSame(count($app->backups()->list()), $backupsBefore + 1, 'Exactly one backup for the whole job');
    TestRunner::assertSame($preview['total_matches'], $view['stats']['total_matches']);
    TestRunner::assertSame($preview['pages_affected'], $view['stats']['pages_affected']);
    TestRunner::assertContains('Replaced 70 occurrence(s) across 35 page(s). Backup: ', $view['summary']);
    TestRunner::assertContains('Replaced 70 occurrence(s)', implode("\n", $view['log']));

    $pages = $snapshotPages($box['root']);
    TestRunner::assertContains('bar$0 and bar$0 again.', $pages['page-20']);
    $legacy = (string) file_get_contents($box['root'] . '/legacy.html');
    TestRunner::assertContains('bar$0 here', $legacy);
    TestRunner::assertContains('title="bar$0"', $legacy);
    TestRunner::assertSame(0, $app->searchReplace()->run(['find' => 'foo'])['total_matches'], 'Nothing left to replace');
});

$t->test('search-replace route: apply starts a job (bad regex rejected up front), preview stays synchronous', static function () use ($newBox, $makeManyPages): void {
    $box = $newBox();
    $app = $box['app'];
    $makeManyPages($app, 3);
    copyDir(dirname(__DIR__) . '/views', $box['root'] . '/edit/views'); // the preview renders the tools page
    $router = new Router();
    WorkspaceController::register($router, $app);
    $handler = $router->routes()['tools-search-replace']['handler'];
    $user = ['username' => 'tester', 'is_admin' => true, 'role' => 'admin'];
    $post = static fn(array $p): \WYSite\Http\Response => $handler(new \WYSite\Http\Request('POST', ['action' => 'tools-search-replace'], $p, []), $user);

    $before = count($app->jobs()->listRecent());
    $bad = $post(['find' => '(unclosed', 'regex' => '1', 'apply' => '1']);
    TestRunner::assertSame($before, count($app->jobs()->listRecent()), 'An invalid regex must not queue a job');
    TestRunner::assertNotContains('job=', (string) ($bad->headers['Location'] ?? ''));

    $ok = $post(['find' => 'foo', 'replace' => 'baz', 'apply' => '1']);
    TestRunner::assertContains('action=tools&job=', (string) ($ok->headers['Location'] ?? ''));
    TestRunner::assertSame($before + 1, count($app->jobs()->listRecent()));
    TestRunner::assertContains('foo and foo', (string) file_get_contents($box['root'] . '/page-1/index.html'), 'Nothing may change inside the request');

    $preview = $post(['find' => 'foo', 'replace' => 'baz', 'apply' => '0']);
    TestRunner::assertSame(200, $preview->status);
    TestRunner::assertContains('Found <strong>6</strong>', $preview->body);
});

$t->test('security-rescan job cleans 40 pages across ticks and ends identical to the synchronous scan', static function () use ($newBox, $tickToEnd): void {
    $box = $newBox();
    $app = $box['app'];
    for ($i = 1; $i <= 40; $i++) {
        $app->pages()->createPage(['title' => 'Sec ' . $i, 'slug' => 'sec-' . $i, 'body' => '<p>Safe ' . $i . '</p>']);
    }
    $dirty = 0;
    for ($i = 1; $i <= 40; $i += 3) {
        $f = $box['root'] . '/sec-' . $i . '/index.html';
        $raw = (string) file_get_contents($f);
        $injected = str_replace('<p>Safe', '<p onclick="alert(1)">Safe<script>alert(2)</script>', $raw);
        TestRunner::assertTrue($injected !== $raw, 'Injection must change page ' . $i);
        file_put_contents($f, $injected);
        $dirty++;
    }

    $dry = $app->securityRescan()->run(false, []);
    TestRunner::assertSame($dirty, count($dry['findings']));
    TestRunner::assertFalse($dry['truncated']);
    TestRunner::assertTrue($app->securityRescan()->run(false, [], microtime(true) - 1.0)['truncated'], 'A bounded dry-run reports early stop');

    // A dry-run job changes nothing
    $dryJob = $app->jobs()->create('security-rescan', 'dry', ['apply' => false], 'tester');
    [$dryView] = $tickToEnd($app, $dryJob['id']);
    TestRunner::assertSame($dirty, $dryView['stats']['findings_total']);
    TestRunner::assertSame(0, $dryView['stats']['fixed']);
    TestRunner::assertContains('onclick', (string) file_get_contents($box['root'] . '/sec-1/index.html'));

    $job = $app->jobs()->create('security-rescan', 'apply', ['apply' => true], 'tester');
    [$view, $ticks] = $tickToEnd($app, $job['id'], 0.0001);
    TestRunner::assertSame('completed', $view['status'], (string) $view['error']);
    TestRunner::assertTrue($ticks >= 3, 'Expected several ticks, got ' . $ticks);
    TestRunner::assertSame($dirty, $view['stats']['fixed']);
    TestRunner::assertSame($dry['scanned'], $view['stats']['scanned']);
    TestRunner::assertContains(sprintf('%d finding(s), %d fixed', $dirty, $dirty), $view['summary']);
    TestRunner::assertNotContains('onclick', (string) file_get_contents($box['root'] . '/sec-1/index.html'));
    TestRunner::assertNotContains('<script>alert', (string) file_get_contents($box['root'] . '/sec-37/index.html'));
    TestRunner::assertSame([], $app->securityRescan()->run(false, [])['findings'], 'Site is clean afterwards');
});

$t->test('tools-rescan-apply starts a job; tools-rebuild restarts rather than duplicates', static function () use ($newBox): void {
    $box = $newBox();
    $app = $box['app'];
    $router = new Router();
    WorkspaceController::register($router, $app);
    $user = ['username' => 'tester', 'is_admin' => true, 'role' => 'admin'];
    $call = static fn(string $route): \WYSite\Http\Response => $router->routes()[$route]['handler'](new \WYSite\Http\Request('POST', ['action' => $route], [], []), $user);

    $r = $call('tools-rescan-apply');
    TestRunner::assertContains('action=tools&job=', (string) ($r->headers['Location'] ?? ''));
    $types = array_column($app->jobs()->listRecent(), 'type');
    TestRunner::assertSame(['security-rescan'], $types);

    $call('tools-rebuild');
    $call('tools-rebuild');
    $rebuilds = array_values(array_filter($app->jobs()->listRecent(), static fn(array $j): bool => $j['type'] === 'rebuild-all'));
    TestRunner::assertSame(2, count($rebuilds));
    $statuses = array_column($rebuilds, 'status');
    sort($statuses);
    TestRunner::assertSame(['cancelled', 'queued'], $statuses);
});

$t->test('apply-theme records the theme at init; cancel leaves a state that rebuild-all completes, and the log says so', static function () use ($newBox, $makeManyPages, $tickToEnd, $snapshotPages): void {
    $box = $newBox();
    $app = $box['app'];
    $makeManyPages($app, 36);
    TestRunner::assertSame('editorial', $app->themes()->activeThemeId());

    $job = $app->jobs()->create('apply-theme', 'to heritage', ['theme_id' => 'heritage'], 'tester');
    $first = $app->jobs()->tick($job['id'], 0.001);
    TestRunner::assertSame('running', $first['status']);
    TestRunner::assertTrue($first['processed'] < $first['total'], 'Job must still have pages left after the first tiny tick');
    TestRunner::assertSame('heritage', $app->themes()->activeThemeId(), 'Theme must be recorded as soon as its assets are published');

    $cancelled = $app->jobs()->cancel($job['id']);
    TestRunner::assertSame('cancelled', $cancelled['status']);
    $log = implode("\n", $cancelled['log']);
    TestRunner::assertContains('Cancelled part-way', $log);
    TestRunner::assertContains('Rebuild', $log);
    TestRunner::assertSame('heritage', $app->themes()->activeThemeId(), 'Cancel keeps the new theme active (templates and assets are already the new theme\'s)');

    // A later rebuild-all completes the switch: every page equals what a full synchronous apply would render
    $rebuild = $app->jobs()->create('rebuild-all', 'finish', ['backup' => 0], 'tester');
    [$view] = $tickToEnd($app, $rebuild['id']);
    TestRunner::assertSame('completed', $view['status'], (string) $view['error']);
    $afterRebuild = $snapshotPages($box['root']);
    $app->pages()->rebuildAdoptedPages();
    TestRunner::assertSame($snapshotPages($box['root']), $afterRebuild);

    // An uninterrupted job reaches the same state in many ticks; a job cancelled before init says nothing
    $box2 = $newBox();
    $app2 = $box2['app'];
    $makeManyPages($app2, 36);
    $j2 = $app2->jobs()->create('apply-theme', 'to heritage', ['theme_id' => 'heritage'], 'tester');
    [$done, $ticks] = $tickToEnd($app2, $j2['id'], 0.0001);
    TestRunner::assertSame('completed', $done['status'], (string) $done['error']);
    TestRunner::assertTrue($ticks >= 3, 'Expected several ticks, got ' . $ticks);
    TestRunner::assertSame(36, $done['stats']['updated']);
    TestRunner::assertSame('heritage', $app2->themes()->activeThemeId());
    $stylesheet = static fn(string $root): string => (string) file_get_contents($root . '/assets/site.css');
    TestRunner::assertSame($stylesheet($box['root']), $stylesheet($box2['root']), 'Both paths publish the same theme assets');
    TestRunner::assertSame($snapshotPages($box['root']), $snapshotPages($box2['root']), 'Cancel + rebuild-all equals an uninterrupted apply');

    $j3 = $app2->jobs()->create('apply-theme', 'never started', ['theme_id' => 'atelier'], 'tester');
    $c3 = $app2->jobs()->cancel($j3['id']);
    TestRunner::assertNotContains('part-way', implode("\n", $c3['log']));
    TestRunner::assertSame('heritage', $app2->themes()->activeThemeId(), 'A job cancelled before init changes nothing');
});

$t->test('WordPressApiImporter: categories by taxonomy, WP menu, latest-posts home, no empty Blog page, media resumed across ticks, old audio 301s', static function () use ($newBox, $tickToEnd): void {
    $box = $newBox();
    $app = $box['app'];
    $base = 'http://127.0.0.1:18997';
    SsrfGuard::allowTestLoopbackPorts([18997]);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $json = static fn($body, array $headers = []): array => ['status' => 200, 'headers' => ['content-type' => 'application/json'] + $headers, 'body' => json_encode($body)];
    $audioRequests = 0;

    HttpClient::setTestTransport(static function (string $url) use ($base, $png, $json, &$audioRequests): array {
        $api = $base . '/wp-json/wp/v2';
        if ($url === $base . '/wp-json/') {
            return $json(['name' => 'Parish', 'description' => 'An Orthodox parish', 'namespaces' => ['wp/v2'], 'show_on_front' => 'posts', 'page_on_front' => 0, 'page_for_posts' => 0]);
        }
        if (preg_match('#/wp/v2/(posts|pages)\?per_page=1(?:&|$)#', $url)) {
            return $json([['id' => 1]], ['x-wp-total' => '2', 'x-wp-totalpages' => '1']);
        }
        if (str_starts_with($url, $api . '/categories?')) {
            // Ids PHP would renumber in array_merge(): 8 => podcast must not become "the term at position 1".
            return $json([['id' => 4, 'slug' => 'calendar'], ['id' => 8, 'slug' => 'podcast'], ['id' => 1, 'slug' => 'uncategorized']]);
        }
        if (str_starts_with($url, $api . '/tags?')) {
            return $json([['id' => 12, 'slug' => 'feast']]);
        }
        if (str_starts_with($url, $api . '/pages?')) {
            return $json([
                ['id' => 2, 'slug' => 'our-parish', 'link' => $base . '/our-parish/', 'title' => ['rendered' => 'Our Parish'], 'content' => ['rendered' => '<p>Come and see.</p>'], 'excerpt' => ['rendered' => '']],
                ['id' => 3, 'slug' => 'blog', 'link' => $base . '/blog/', 'title' => ['rendered' => 'Blog'], 'content' => ['rendered' => "\n<p>&nbsp;</p>\n"], 'excerpt' => ['rendered' => '']],
            ], ['x-wp-total' => '2', 'x-wp-totalpages' => '1']);
        }
        if (str_starts_with($url, $api . '/posts?')) {
            return $json([
                ['id' => 10, 'slug' => 'homily', 'link' => $base . '/homily/', 'date' => '2025-03-09T10:00:00', 'categories' => [8], 'tags' => [12],
                 'title' => ['rendered' => 'Sunday Homily'], 'content' => ['rendered' => '<p>Listen.</p><p><img src="' . $base . '/wp-content/uploads/icon.png" alt=""></p>'], 'excerpt' => ['rendered' => '']],
                ['id' => 11, 'slug' => 'notice', 'link' => $base . '/notice/', 'date' => '2025-03-01T10:00:00', 'categories' => [1],
                 'title' => ['rendered' => 'Parish Notice'], 'content' => ['rendered' => '<p>Vespers moved.</p>'], 'excerpt' => ['rendered' => '']],
            ], ['x-wp-total' => '2', 'x-wp-totalpages' => '1']);
        }
        if ($url === $base . '/feed/podcast/' || $url === $base . '/feed/') {
            $rss = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>Feed</title><item><title>Sunday Homily</title><link>' . $base . '/homily/</link><enclosure url="' . $base . '/podcast/ep1.m4a" length="9" type="audio/mp4"/></item></channel></rss>';
            return ['status' => 200, 'headers' => ['content-type' => 'application/rss+xml'], 'body' => $rss];
        }
        if ($url === $base . '/') {
            $home = '<!DOCTYPE html><html><body><header><nav id="site-navigation" class="main-navigation"><ul id="top-menu" class="menu">'
                . '<li class="menu-item"><a href="' . $base . '" aria-current="page">Home</a></li>'
                . '<li class="menu-item"><a href="' . $base . '/our-parish/">Our Parish</a></li>'
                . '<li class="menu-item"><a href="https://calendar.example/embed?src=a&amp;ctz=b">Calendar</a></li>'
                . '<li class="menu-item menu-item-has-children"><a href="https://sermons.example/">Homilies<svg aria-hidden="true"><use href="#down"></use></svg></a>'
                . '<ul class="sub-menu"><li><a href="https://sermons.example/">Translating the Tradition</a></li></ul></li>'
                . '</ul></nav></header><main><nav class="navigation pagination"><a href="' . $base . '/page/2/">2</a><a href="' . $base . '/page/3/">3</a></nav></main></body></html>';
            return ['status' => 200, 'headers' => ['content-type' => 'text/html'], 'body' => $home];
        }
        if ($url === $base . '/podcast/ep1.m4a') {
            $audioRequests++;
            usleep(250000); // longer than a tick: the image after it can only come in the next tick
            return ['status' => 200, 'headers' => ['content-type' => 'audio/mp4'], 'body' => 'M4AAUDIO1'];
        }
        if ($url === $base . '/wp-content/uploads/icon.png') {
            return ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => $png];
        }
        return ['status' => 404, 'headers' => [], 'body' => ''];
    });

    try {
        $job = $app->jobs()->create('wp-api', 'WP Import', ['url' => $base, 'overwrite' => false, 'import_enclosures' => true], 'admin');
        [$done] = $tickToEnd($app, $job['id'], 0.1);
        TestRunner::assertSame('completed', $done['status'], 'WP import failed: ' . ($done['error'] ?? ''));
        $log = implode("\n", array_map(static fn($l): string => is_array($l) ? (string) ($l['msg'] ?? json_encode($l)) : (string) $l, (array) ($done['log'] ?? [])));
        $root = $box['root'];

        // Categories and tags by taxonomy: #podcast and #feast on the homily, nothing on the uncategorized notice.
        $homily = (string) file_get_contents($root . '/homily/index.html');
        $notice = (string) file_get_contents($root . '/notice/index.html');
        TestRunner::assertMatches('/hashtags="[^"]*#podcast/', $homily);
        TestRunner::assertMatches('/hashtags="[^"]*#feast/', $homily);
        TestRunner::assertNotContains('#calendar', $homily);
        TestRunner::assertNotMatches('/hashtags="/', $notice, 'an uncategorized post gets no tag (it got #podcast when ids were renumbered)');
        TestRunner::assertTrue(is_file($root . '/podcast/index.html'), '#podcast listing');

        // Media cut off by the tick deadline came in the next tick instead of staying remote.
        TestRunner::assertContains('assets/media/podcast/ep1.m4a', $homily);
        TestRunner::assertNotContains($base . '/podcast/ep1.m4a', $homily);
        TestRunner::assertNotContains($base . '/wp-content/uploads/icon.png', $homily, 'the image after the slow audio was mirrored on a later tick');
        TestRunner::assertSame(1, $audioRequests, 'a finished download is reused, not fetched again');
        TestRunner::assertSame(0, (int) ($done['stats']['media_kept_remote'] ?? -1));

        // The empty WordPress "Blog" page did not block the generated listing and the /feed/ mirror.
        $blog = (string) file_get_contents($root . '/blog/index.html');
        TestRunner::assertContains('generated="tag-index"', $blog);
        TestRunner::assertContains('Sunday Homily', $blog);
        TestRunner::assertTrue(is_file($root . '/feed/index.xml'), '/feed/ mirror');
        TestRunner::assertContains('Skipped WordPress', $log);

        // WordPress showed its latest posts on the front page: so does the home page, so / is never a 403.
        TestRunner::assertTrue((bool) $app->settings()->get('home_shows_posts', false));
        $home = (string) file_get_contents($root . '/index.html');
        TestRunner::assertContains('generated="tag-index"', $home);
        TestRunner::assertContains('Sunday Homily', $home);
        TestRunner::assertContains('An Orthodox parish', $home, 'the tagline is the editable intro');

        // The theme's menu became the shared menu, site links made relative, external ones kept.
        $menu = $app->navigation()->parseMenuItems();
        TestRunner::assertSame(['Home', 'Our Parish', 'Calendar', 'Homilies'], array_column($menu, 'label'));
        TestRunner::assertSame('./', $menu[0]['href']);
        TestRunner::assertSame('our-parish/', $menu[1]['href']);
        TestRunner::assertSame('https://calendar.example/embed?src=a&ctz=b', $menu[2]['href']);
        TestRunner::assertSame('Translating the Tradition', $menu[3]['children'][0]['label'] ?? '');
        TestRunner::assertContains('Our Parish</a>', (string) file_get_contents($root . '/notice/index.html'));

        // Old WordPress addresses: /category/podcast/ redirects to /podcast/, and the old audio URL is a 301.
        $catStub = (string) @file_get_contents($root . '/category/podcast/index.html');
        TestRunner::assertContains('WYSITE:REDIRECT', $catStub);
        $ht = (string) @file_get_contents($root . '/.htaccess');
        TestRunner::assertContains('RewriteRule ^podcast/ep1\\.m4a$ %1assets/media/podcast/ep1.m4a [R=301,L]', $ht);
        TestRunner::assertContains("RewriteCond %{REQUEST_FILENAME} !-f\n  RewriteCond %{REQUEST_URI} ^(.*/)podcast/ep1\\.m4a$", $ht, 'a real file at the old address wins over the 301');
        TestRunner::assertContains('RewriteRule ^category/podcast(?:/(?:index\\.html)?)?$', $ht, 'the category stub is published as a 301');
        TestRunner::assertFalse(is_dir($root . '/edit/storage/tmp-dl') && glob($root . '/edit/storage/tmp-dl/wp-api-*') !== [], 'the items cache is removed');

        // A Home page of the owner's own replaces the generated list and turns the setting off.
        $app->pages()->createPage(['kind' => 'home', 'title' => 'Welcome', 'body' => '<p>Welcome to the parish.</p>']);
        TestRunner::assertFalse((bool) $app->settings()->get('home_shows_posts', true));
        $home = (string) file_get_contents($root . '/index.html');
        TestRunner::assertContains('Welcome to the parish.', $home);
        TestRunner::assertNotContains('generated="tag-index"', $home);
        $app->blog()->rebuildAll();
        TestRunner::assertContains('Welcome to the parish.', (string) file_get_contents($root . '/index.html'), 'a rebuild leaves the owner\'s home page alone');
    } finally {
        HttpClient::setTestTransport(null);
    }
});

$t->test('WordPress mirror: every address as a folder, theme look kept (scripts, preserved file paths, feeds), markers for editing', static function () use ($newBox, $tickToEnd): void {
    $box = $newBox();
    $app = $box['app'];
    $base = 'http://127.0.0.1:18996';
    SsrfGuard::allowTestLoopbackPorts([18996]);
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
    $json = static fn($body, array $headers = []): array => ['status' => 200, 'headers' => ['content-type' => 'application/json'] + $headers, 'body' => json_encode($body)];
    $html = static fn(string $body): array => ['status' => 200, 'headers' => ['content-type' => 'text/html; charset=UTF-8'], 'body' => $body];
    $requests = [];

    // A Twenty Seventeen-like page: theme CSS and scripts, WordPress noise, header image, menu, sidebar widgets.
    $page = static function (string $bodyClass, string $title, string $main, string $head = '') use ($base): string {
        return '<!DOCTYPE html><html lang="en-US" class="no-js no-svg"><head><meta charset="UTF-8">' . $head
            . '<script>(function(html){html.className = html.className.replace(/\bno-js\b/,\'js\')})(document.documentElement);</script>'
            . '<title>' . $title . ' – Parish</title>'
            . "<link rel='stylesheet' id='theme-css' href='" . $base . "/wp-content/themes/t17/style.css?ver=1' media='all' />"
            . "<script src='" . $base . "/wp-includes/js/jquery/jquery.min.js?ver=3.7.1' id='jquery-core-js'></script>"
            . "<script src='" . $base . "/wp-includes/js/wp-emoji-release.min.js?ver=6' id='wp-emoji-js'></script>"
            . '<script type="speculationrules">{"prefetch":[]}</script>'
            . '<script>(function(url){var s=document.createElement("script");s.src=url;})("//' . substr($base, 7) . '/?wordfence_lh=1&hid=X");</script>'
            . '<link rel="https://api.w.org/" href="' . $base . '/wp-json/" />'
            . '<link rel="EditURI" type="application/rsd+xml" href="' . $base . '/xmlrpc.php?rsd" />'
            . '<link rel="alternate" type="application/rss+xml" title="Parish » Feed" href="' . $base . '/feed/" />'
            . "<link rel='shortlink' href='" . $base . "/?p=10' />"
            . '</head><body class="' . $bodyClass . '"><div id="page" class="site">'
            . '<a class="skip-link screen-reader-text" href="#content">Skip to content</a>'
            . '<header id="masthead"><div class="custom-header-media"><img src="' . $base . '/wp-content/uploads/2022/08/ICXC.png" srcset="' . $base . '/wp-content/uploads/2022/08/ICXC.png 2000w, ' . $base . '/wp-content/uploads/2022/08/ICXC-300x180.png 300w" alt=""></div>'
            . '<nav id="site-navigation" class="main-navigation"><ul id="top-menu" class="menu">'
            . '<li class="menu-item"><a href="' . $base . '">Home</a></li>'
            . '<li class="menu-item"><a href="' . $base . '/contact">Contact</a></li></ul></nav></header>'
            . '<div id="content" class="site-content"><main id="main">' . $main . '</main>'
            . '<aside id="secondary"><section class="widget widget_search"><form role="search" method="get" action="' . $base . '/"><input type="search" name="s"></form></section>'
            . '<section class="widget widget_block"><iframe src="https://www.google.com/maps/embed?pb=!1m18" width="600" height="450"></iframe></section>'
            . "<section class=\"widget widget_archive\"><ul><li><a href='" . $base . "/2025/03/'>March 2025</a></li></ul></section>"
            . '<section class="widget"><a href="' . $base . '/feed/podcast/">Podcast feed</a></section></aside></div>'
            . '<footer id="colophon"><a href="https://wordpress.org/">Proudly powered by WordPress</a></footer></div>'
            . '<svg style="position:absolute;width:0;height:0"><defs><symbol id="icon-bars" viewBox="0 0 27 32"><path d="M27 24v2.5H0V24z"></path></symbol></defs></svg>'
            . '</body></html>';
    };
    $listing = '<article><h2 class="entry-title"><a href="' . $base . '/homily/">Sunday Homily</a></h2></article>'
        . '<nav class="navigation pagination"><a class="page-numbers" href="' . $base . '/page/2/">2</a></nav>';
    $homily = '<article class="post"><header class="entry-header"><div class="entry-meta"><span class="byline"> by <span class="author vcard"><a class="url fn n" href="' . $base . '/author/fr/">Fr. John</a></span></span></div>'
        . '<h1 class="entry-title">Sunday Homily</h1></header><div class="entry-content"><p>Listen.</p>'
        . '<div class="powerpress_player"><audio class="wp-audio-shortcode" preload="none" controls="controls"><source type="audio/mpeg" src="' . $base . '/podcast/ep1.m4a?_=1" /><a href="' . $base . '/podcast/ep1.m4a">' . $base . '/podcast/ep1.m4a</a></audio></div>'
        . '<p><img src="' . $base . '/wp-content/uploads/2025/03/stjohn.png" alt="St John"></p>'
        . '<p><a href="' . $base . '/wp-content/uploads/2025/03/bulletin.pdf">Bulletin</a></p>'
        . '<p><a href="' . $base . '/?p=11">Earlier notice</a></p></div></article>'
        . '<div id="comments"><form action="' . $base . '/wp-comments-post.php" method="post" id="commentform"><textarea name="comment"></textarea></form></div>';

    HttpClient::setTestTransport(static function (string $url) use ($base, $png, $json, $html, $page, $listing, $homily, &$requests): array {
        $requests[] = $url;
        $api = $base . '/wp-json/wp/v2';
        $rss = static fn(string $title): array => ['status' => 200, 'headers' => ['content-type' => 'application/rss+xml; charset=UTF-8'], 'body' => '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><title>' . $title . '</title><item><title>Sunday Homily</title><link>' . $base . '/homily/</link><enclosure url="' . $base . '/podcast/ep1.m4a" length="9" type="audio/mp4"/></item></channel></rss>'];
        return match (true) {
            $url === $base . '/wp-json/' => $json(['name' => 'Parish', 'description' => 'An Orthodox parish', 'namespaces' => ['wp/v2'], 'show_on_front' => 'posts']),
            (bool) preg_match('#/wp/v2/(posts|pages)\?per_page=1(?:&|$)#', $url) => $json([['id' => 1]], ['x-wp-total' => '3']),
            str_starts_with($url, $api . '/categories?') => $json([
                ['id' => 8, 'slug' => 'podcast', 'link' => $base . '/category/podcast/', 'count' => 1],
                ['id' => 1, 'slug' => 'uncategorized', 'link' => $base . '/category/uncategorized/', 'count' => 0],
            ]),
            str_starts_with($url, $api . '/tags?') => $json([['id' => 12, 'slug' => 'feast', 'link' => $base . '/tag/feast/', 'count' => 1]]),
            str_starts_with($url, $api . '/users?') => ['status' => 401, 'headers' => [], 'body' => '{"code":"rest_user_cannot_view"}'],
            str_starts_with($url, $api . '/posts?') => $json([
                ['id' => 10, 'link' => $base . '/homily/', 'date' => '2025-03-09T10:00:00', 'categories' => [8], 'tags' => [12], 'author' => 2, 'type' => 'post',
                 'title' => ['rendered' => 'Sunday &#8220;Homily&#8221;'], 'excerpt' => ['rendered' => '<p>Listen to the homily.</p>']],
                ['id' => 11, 'link' => $base . '/notice/', 'date' => '2024-12-25T10:00:00', 'categories' => [1], 'tags' => [], 'author' => 2, 'type' => 'post',
                 'title' => ['rendered' => 'Parish Notice'], 'excerpt' => ['rendered' => '']],
            ]),
            str_starts_with($url, $api . '/pages?') => $json([
                ['id' => 2, 'link' => $base . '/contact-us/', 'date' => '2020-01-01T00:00:00', 'type' => 'page', 'title' => ['rendered' => 'Contact Us'], 'excerpt' => ['rendered' => '']],
            ]),
            in_array($url, [$base . '/robots.txt', $base . '/wp-sitemap.xml', $base . '/sitemap_index.xml', $base . '/sitemap.xml'], true) => ['status' => 404, 'headers' => [], 'body' => ''],
            $url === $base . '/' => $html($page('home blog', 'Parish', $listing)),
            $url === $base . '/page/2/' => $html($page('home blog paged paged-2', 'Parish – Page 2', $listing)),
            $url === $base . '/homily/' => $html($page('post-template-default single single-post', 'Sunday “Homily”', $homily,
                '<link rel="alternate" type="application/rss+xml" title="Parish » Sunday Homily Comments Feed" href="' . $base . '/homily/feed/" />')),
            $url === $base . '/homily/feed/' => $rss('Comments on: Sunday Homily'),
            $url === $base . '/notice/' => $html($page('single single-post', 'Parish Notice', '<article><div class="entry-content"><p>Vespers moved.</p></div></article>')),
            $url === $base . '/contact-us/' => $html($page('page-template-default page', 'Contact Us', '<article><div class="entry-content"><p>Find us here.</p><iframe src="https://www.google.com/maps/embed?pb=contact"></iframe></div></article>')),
            $url === $base . '/contact' => ['status' => 301, 'headers' => ['location' => $base . '/contact-us/'], 'body' => ''],
            $url === $base . '/2025/03/', $url === $base . '/2025/' => $html($page('archive date', 'March 2025', $listing)),
            $url === $base . '/category/podcast/' => $html($page('archive category category-podcast', 'Podcast', $listing)),
            $url === $base . '/tag/feast/' => $html($page('archive tag tag-feast', 'Feast', $listing)),
            $url === $base . '/author/fr/' => $html($page('archive author author-fr', 'Fr. John', $listing)),
            $url === $base . '/feed/' => $rss('Parish'),
            $url === $base . '/category/podcast/feed/' => $rss('Parish » Podcast'),
            $url === $base . '/feed/podcast/' => $rss('Parish Podcast (PowerPress)'),
            str_starts_with($url, $base . '/wp-content/themes/t17/style.css') => ['status' => 200, 'headers' => ['content-type' => 'text/css'], 'body' => '@font-face{font-family:LF;src:url(fonts/lf.woff2) format("woff2")} body{font-family:LF}'],
            $url === $base . '/wp-content/themes/t17/fonts/lf.woff2' => ['status' => 200, 'headers' => ['content-type' => 'font/woff2'], 'body' => 'wOF2FONT'],
            str_starts_with($url, $base . '/wp-includes/js/jquery/jquery.min.js') => ['status' => 200, 'headers' => ['content-type' => 'application/javascript'], 'body' => 'window.jQuery=1;'],
            $url === $base . '/wp-content/uploads/2025/03/bulletin.pdf' => ['status' => 200, 'headers' => ['content-type' => 'application/pdf'], 'body' => '%PDF-1.4 bulletin'],
            str_starts_with($url, $base . '/wp-content/uploads/') => ['status' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => $png . substr($url, -12)],
            str_starts_with($url, $base . '/podcast/ep1.m4a') => (static function (): array {
                usleep(250000); // longer than a tick: the files after it can only come in the next tick
                return ['status' => 200, 'headers' => ['content-type' => 'audio/mp4'], 'body' => 'M4AAUDIO1'];
            })(),
            default => ['status' => 404, 'headers' => [], 'body' => ''],
        };
    });

    try {
        // One download per file, however many spellings a page uses ("x.m4a?_=1" for the player, "x.m4a" for the link).
        $before = count($requests);
        $app->assetMirror()->preserveSitePaths('127.0.0.1');
        $dl = $app->assetMirror()->mirrorBatch([$base . '/wp-content/uploads/2020/01/a.png?_=1', $base . '/wp-content/uploads/2020/01/a.png', 'https://' . substr($base, 7) . '/wp-content/uploads/2020/01/a.png?ver=2'], '127.0.0.1');
        $app->assetMirror()->preserveSitePaths(null);
        TestRunner::assertSame(1, count($requests) - $before, 'one request for three spellings of one file: ' . json_encode(array_slice($requests, $before)));
        TestRunner::assertSame(1, count(array_unique(array_values($dl['mapped']))), 'all spellings point at the one local file');
        TestRunner::assertSame(3, count(array_intersect_key($dl['mapped'], array_flip([$base . '/wp-content/uploads/2020/01/a.png?_=1', $base . '/wp-content/uploads/2020/01/a.png', 'https://' . substr($base, 7) . '/wp-content/uploads/2020/01/a.png?ver=2']))), 'each spelling is mapped');

        // Left by an earlier "rebuild in a theme" import, whose files are gone: the mirror's finish removes it.
        $app->rootHtaccess()->syncLegacyMedia(['podcast/ep1.m4a' => 'assets/media/podcast/ep1.m4a']);
        $job = $app->jobs()->create('crawl', 'Mirror', ['url' => $base . '/', 'overwrite' => false, 'keep_scripts' => false, 'max_pages' => 0], 'admin');
        [$done] = $tickToEnd($app, $job['id'], 0.1);
        TestRunner::assertSame('completed', $done['status'], 'mirror failed: ' . ($done['error'] ?? ''));
        $root = $box['root'];
        $read = static fn(string $rel): string => (string) @file_get_contents($root . '/' . $rel);

        // Every WordPress address is a folder with its own page, as WordPress served it.
        foreach (['index.html', 'page/2/index.html', 'homily/index.html', 'notice/index.html', 'contact-us/index.html', '2025/03/index.html', '2025/index.html', 'category/podcast/index.html', 'tag/feast/index.html', 'author/fr/index.html'] as $rel) {
            TestRunner::assertTrue(is_file($root . '/' . $rel), $rel . ' missing');
        }
        TestRunner::assertContains('WYSITE:REDIRECT', $read('contact/index.html'), 'the old /contact address redirects to /contact-us/');
        TestRunner::assertSame(0, (int) $done['stats']['pages_failed'], 'a guessed archive WordPress does not have (2024/12/) is not a failure');
        TestRunner::assertSame([], array_values(array_filter($requests, static fn(string $u): bool => str_contains($u, '?p='))), '?p= shortlinks come from the REST API, never fetched');

        // The theme's own files keep their addresses; feeds stay where they were.
        foreach (['wp-content/themes/t17/style.css', 'wp-content/themes/t17/fonts/lf.woff2', 'wp-includes/js/jquery/jquery.min.js', 'wp-content/uploads/2022/08/ICXC.png', 'wp-content/uploads/2025/03/stjohn.png', 'podcast/ep1.m4a'] as $rel) {
            TestRunner::assertTrue(is_file($root . '/' . $rel), $rel . ' not at its original address');
        }
        TestRunner::assertFalse(is_dir($root . '/assets/imported'), 'no same-site file moved under assets/');
        TestRunner::assertContains('<title>Parish</title>', $read('feed/index.xml'));
        TestRunner::assertContains('Parish » Podcast', $read('category/podcast/feed/index.xml'));
        TestRunner::assertContains('Parish Podcast (PowerPress)', $read('feed/podcast/index.xml'), 'a podcast plugin\'s /feed/podcast/ is a feed too');
        TestRunner::assertContains('Comments on: Sunday Homily', $read('homily/feed/index.xml'), 'a feed named only in <head> is mirrored');
        TestRunner::assertContains('href="homily/feed/"', $read('homily/index.html'), '…and its <link> follows it');
        TestRunner::assertContains('DirectoryIndex index.html index.htm index.php index.xml', $read('.htaccess'));
        TestRunner::assertNotContains('BEGIN WYSite legacy-media', $read('.htaccess'), 'an earlier import\'s audio 301s (to files no longer known) are removed');
        TestRunner::assertContains('RewriteCond %{QUERY_STRING} ^p\\=10$', $read('.htaccess'), 'old ?p= links are 301s');
        TestRunner::assertContains('RewriteCond %{QUERY_STRING} ^page_id\\=2$', $read('.htaccess'), '…and ?page_id= links to pages');
        TestRunner::assertContains('RewriteCond %{QUERY_STRING} ^p\\=2$', $read('.htaccess'), '…and ?p= links to pages (WordPress answers both)');

        // The look: theme scripts kept locally, WordPress noise gone, only the page's own scripts may run.
        $home = $read('index.html');
        TestRunner::assertContains('src="wp-includes/js/jquery/jquery.min.js', $home);
        TestRunner::assertContains('html.className.replace', $home);
        $homeWithoutMeta = (string) preg_replace('/<!-- WYSITE:META.*?-->/s', '', $home); // META keeps source="<old URL>"
        foreach (['wp-emoji', 'speculationrules', 'wordfence', 'api.w.org', 'xmlrpc.php', $base] as $gone) {
            TestRunner::assertNotContains($gone, $homeWithoutMeta, $gone . ' left in the page');
        }
        TestRunner::assertContains('source="' . $base . '/"', $home, 'the page records where it came from');
        TestRunner::assertMatches('/<head>\s*<meta charset="UTF-8">/', $home, 'charset first in <head>');
        TestRunner::assertMatches('/Content-Security-Policy" content="script-src \'self\' \'sha256-/', html_entity_decode($home, ENT_QUOTES));
        TestRunner::assertContains('srcset="wp-content/uploads/2022/08/ICXC.png 2000w, wp-content/uploads/2022/08/ICXC-300x180.png 300w"', $home, 'every image size kept at its own address (the browser picks the same file as on the original)');
        TestRunner::assertTrue(is_file($root . '/wp-content/uploads/2022/08/ICXC-300x180.png'), 'the 300px size mirrored');
        TestRunner::assertContains('maps/embed?pb=!1m18', $home, 'embedded map kept');
        TestRunner::assertContains('href="homily/"', $home);
        TestRunner::assertContains('href="page/2/"', $home);
        TestRunner::assertContains("href=\"2025/03/\"", $home);
        TestRunner::assertContains('href="contact/"', $home);
        TestRunner::assertContains('href="feed/"', $home);
        TestRunner::assertMatches('/rel="shortlink" href="homily\/"/', $home);
        TestRunner::assertMatches('/<form[^>]*action="\.\/"/', $home);

        // Links inside a post: ?p= to its permalink, a bare "#id" kept on this page despite <base href="../">.
        $post = $read('homily/index.html');
        TestRunner::assertContains('<base href="../">', $post);
        TestRunner::assertContains('href="homily/#content"', $post);
        TestRunner::assertContains('href="notice/"', $post, '?p=11 points straight at the permalink');
        TestRunner::assertContains('src="podcast/ep1.m4a"', $post);
        TestRunner::assertContains('href="wp-content/uploads/2025/03/bulletin.pdf"', $post, 'the file cut off behind the slow audio came on a later tick');
        TestRunner::assertContains('src="wp-content/uploads/2025/03/stjohn.png"', $post);
        TestRunner::assertContains('action="' . $base . '/wp-comments-post.php"', $post, 'a form posting to a server script keeps its address');
        TestRunner::assertSame(1, count(array_filter($requests, static fn(string $u): bool => str_contains($u, 'ep1.m4a'))), 'a finished download is reused');

        // Markers: each page says what it is; a post's body is an editable region; the look stays its own.
        TestRunner::assertMatches('/WYSITE:META title="Sunday “Homily”" kind="blog-post" date="2025-03-09" excerpt="Listen to the homily\." hashtags="#podcast #feast" exclude_template="1" author="Fr\. John"/', $post);
        TestRunner::assertMatches('/<div class="entry-content">\s*<!-- WYSITE:BEGIN name="blog-post-content" type="blog-post"/', $post);
        TestRunner::assertMatches('/kind="page"/', $read('contact-us/index.html'));
        TestRunner::assertContains('name="page-content"', $read('contact-us/index.html'));
        TestRunner::assertMatches('/title="Home" kind="home" exclude_template="1" wp_archive="home"/', $home);
        TestRunner::assertContains('wp_archive="home-paged"', $read('page/2/index.html'));
        TestRunner::assertMatches('/title="March 2025" kind="blog" exclude_template="1" wp_archive="date"/', $read('2025/03/index.html'));
        TestRunner::assertSame('standalone_marked', $app->pages()->readPage('homily/index.html')['mode']);
        TestRunner::assertSame(['Sunday “Homily”', 'Parish Notice'], array_column($app->pageIndex()->listedBlogPosts(), 'title'));

        // Nothing generated over or beside the mirrored listings, now or on a later rebuild.
        TestRunner::assertSame('mirror', $app->settings()->get('blog_listings'));
        $feedBefore = $read('feed/index.xml');
        $app->blog()->rebuildAll();
        TestRunner::assertFalse(is_file($root . '/blog/index.html'), 'no generated /blog/');
        TestRunner::assertFalse(is_file($root . '/podcast/index.html'), 'no generated #podcast page');
        TestRunner::assertSame($feedBefore, $read('feed/index.xml'), 'the mirrored feed is left alone');
        TestRunner::assertContains('wp_archive="home"', $read('index.html'));
        TestRunner::assertSame(['Home', 'Contact'], array_column($app->navigation()->parseMenuItems(), 'label'), 'WordPress menu kept for adoption later');

        // Editing a post's body changes only that region; theme chrome and its scripts stay, CSP re-hashed.
        $app->pages()->saveBlock('homily/index.html', 'blog-post-content', '<p>Listen again.</p>', null, true);
        $edited = $read('homily/index.html');
        TestRunner::assertContains('<p>Listen again.</p>', $edited);
        TestRunner::assertContains('id="site-navigation"', $edited);
        TestRunner::assertContains('wp-includes/js/jquery/jquery.min.js', $edited);
        TestRunner::assertContains('html.className.replace', $edited);
        TestRunner::assertSame([], glob($root . '/edit/storage/tmp-dl/wp-mirror-*') ?: [], 'REST metadata file removed');
    } finally {
        HttpClient::setTestTransport(null);
    }
});

// Feature suites (each file uses $t and $newBox).
foreach ([
    'adoption-guard',
    'locks',
    'two-step',
    'shared-blocks',
    'import-retirement',
    'tick',
    'calendar',
    'member-areas',
    'area-themes',
    'member-area-themes',
    'latest-posts',
] as $suite) {
    require __DIR__ . '/suites/' . $suite . '.php';
}

// Cleanup all temporary sandboxes
foreach ($sandboxes as $dir) {
    rrmdir($dir);
}

echo "\n=== Summary: {$t->passed} passed, {$t->failed} failed ===\n";
if ($t->failed > 0) {
    foreach ($t->failures as $f) {
        echo "  - {$f}\n";
    }
    exit(1);
}
exit(0);
