<?php
declare(strict_types=1);

use WYSiteIWYG\ExternalSiteImporter;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\crawl_fixture_site;
use function WYSiteIWYG\Tests\fake_wordpress;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\start_fixture_server;
use function WYSiteIWYG\Tests\stop_fixture_server;
use function WYSiteIWYG\Tests\test;

require_once __DIR__ . '/fixtures/fake_wordpress.php';
require_once __DIR__ . '/fixtures/wp_server_control.php';

test('IMP-8: batched downloads give the same files as sequential ones, through the test transport', function (): void {
    $sequentialSite = fake_wordpress(['posts' => 14, 'pages' => 4]);
    $sequential = crawl_fixture_site($sequentialSite['url'], false, $sequentialSite['transport']);
    $batchedSite = fake_wordpress(['posts' => 14, 'pages' => 4]);
    $batched = crawl_fixture_site($batchedSite['url'], true, $batchedSite['transport']);

    assert_true(count($sequential['files']) > 20, 'the fixture imported');
    assert_same($sequential['files'], $batched['files'], 'same files, same bytes');
    $a = $sequentialSite['log']->getArrayCopy();
    $b = $batchedSite['log']->getArrayCopy();
    sort($a);
    sort($b);
    assert_same($a, $b, 'the same URLs were requested, none twice or extra');

    // Batching fetches the next pages together, so several pages are requested
    // before the first post image is.
    assert_true($batchedSite['log']->getArrayCopy() !== $sequentialSite['log']->getArrayCopy(), 'the batched run really fetched ahead (a different request order)');
});

test('IMP-8: downloadAssetBatch takes its own transport and reports failures per URL', function (): void {
    $site = make_site();
    $importer = new ExternalSiteImporter($site['root'], $site['edit']);
    $seen = [];
    $results = $importer->downloadAssetBatch(['https://example.com/a.png', 'https://example.com/b.png', 'https://example.com/missing.png'], static function (string $url, array $headers) use (&$seen): array {
        $seen[] = $url;
        return str_contains($url, 'missing') ? ['status' => 404, 'headers' => [], 'body' => ''] : ['status' => 200, 'headers' => ['Content-Type' => 'image/png'], 'body' => 'PNG:' . basename($url)];
    });
    assert_same(3, count($seen));
    assert_same('PNG:a.png', file_get_contents($results['https://example.com/a.png']['asset']['path']));
    assert_same('image/png', $results['https://example.com/b.png']['asset']['content_type']);
    assert_contains('404', $results['https://example.com/missing.png']['error']);
    foreach ($results as $entry) {
        if (isset($entry['asset'])) {
            @unlink($entry['asset']['path']);
        }
    }
});

test('IMP-8: the test-only loopback seam is narrow', function (): void {
    assert_same([], \WYSiteIWYG\ssrf_test_loopback_ports(), 'off by default');
    $refused = static function (string $url): bool {
        try {
            \WYSiteIWYG\assert_public_url($url);
            return false;
        } catch (RuntimeException) {
            return true;
        }
    };
    assert_true($refused('http://127.0.0.1:8123/x'), 'loopback refused without the seam');
    \WYSiteIWYG\ssrf_test_loopback_ports([8123]);
    try {
        assert_true(!$refused('http://127.0.0.1:8123/x'), 'the listed port on 127.0.0.1 passes');
        assert_true($refused('http://127.0.0.1:8124/x'), 'another port stays refused');
        assert_true($refused('http://127.0.0.2:8123/x'), 'another loopback address stays refused');
        assert_true($refused('http://localhost:8123/x'), 'names stay refused');
        assert_true($refused('http://10.0.0.1:8123/x'), 'private ranges stay refused');
    } finally {
        \WYSiteIWYG\ssrf_test_loopback_ports([]);
    }
});

test('IMP-8: curl_multi downloads from a real server, redirects are re-checked per hop', function (): void {
    if (!function_exists('curl_multi_init')) {
        return;
    }
    $server = start_fixture_server(['posts' => 8, 'pages' => 3], 0);
    if ($server === null) {
        return; // no loopback sockets here
    }
    try {
        $sequential = crawl_fixture_site($server['url'], false);
        $parallel = crawl_fixture_site($server['url'], true);
        assert_same(14, count($parallel['result']['saved']), 'the fixture pages imported over HTTP');
        assert_same([], $parallel['result']['assets_failed'], 'every asset arrived');
        assert_same([], $parallel['result']['failed']);
        assert_same($sequential['files'], $parallel['files'], 'same files over real connections');

        $site = make_site();
        $importer = new ExternalSiteImporter($site['root'], $site['edit']);
        $results = $importer->downloadAssetBatch([
            $server['url'] . 'wp-content/uploads/2020/01/logo.png',
            $server['url'] . '__redirect-private/x.png',
            $server['url'] . 'wp-content/uploads/2020/01/nope.png',
        ]);
        assert_same('LOGO', file_get_contents($results[$server['url'] . 'wp-content/uploads/2020/01/logo.png']['asset']['path']));
        assert_contains('private or reserved', $results[$server['url'] . '__redirect-private/x.png']['error'], 'a redirect into a private address is refused');
        assert_contains('404', $results[$server['url'] . 'wp-content/uploads/2020/01/nope.png']['error']);
        @unlink($results[$server['url'] . 'wp-content/uploads/2020/01/logo.png']['asset']['path']);
    } finally {
        stop_fixture_server($server);
    }
});
