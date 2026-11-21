<?php
declare(strict_types=1);

use WYSiteIWYG\ExternalSiteImporter;
use WYSiteIWYG\WxrImporter;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_not_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\fake_wordpress;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

require_once __DIR__ . '/fixtures/fake_wordpress.php';

test('IMP-6: sized image variants in post bodies resolve to the one mirrored original', function (): void {
    $site = make_site();
    $wp = fake_wordpress(['posts' => 2, 'pages' => 1]);
    $base = 'https://example.com/wp-content/uploads/2023/05/';
    $body = '<p>Look</p><img src="' . $base . 'photo-1-1024x683.jpg" srcset="' . $base . 'photo-1-300x200.jpg 300w, ' . $base . 'photo-1-1024x683.jpg 1024w" alt="x">'
        . '<p><a href="' . $base . 'photo-1-scaled.jpg">big</a></p>';
    $xml = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/"><channel>'
        . '<item><title>Pic</title><link>https://example.com/2023/05/pic/</link><content:encoded><![CDATA[' . $body . ']]></content:encoded><wp:post_name>pic</wp:post_name><wp:status>publish</wp:status><wp:post_type>post</wp:post_type><wp:post_date_gmt>2023-05-02 10:00:00</wp:post_date_gmt></item>'
        . '<item><title>photo</title><link>https://example.com/photo/</link><wp:status>inherit</wp:status><wp:post_type>attachment</wp:post_type><wp:attachment_url>' . $base . 'photo-1.jpg</wp:attachment_url></item>'
        . '</channel></rss>';
    $file = $site['root'] . '/export.xml';
    file_put_contents($file, $xml);

    $imported = (new WxrImporter($site['generator'], $site['repository']))->import($file);
    assert_same([$base . 'photo-1.jpg'], $imported['attachments']);

    $importer = new ExternalSiteImporter($site['root'], $site['edit']);
    $importer->setTransport($wp['transport']);
    $assets = $importer->importAssetUrls($imported['attachments']);
    assert_same(1, count($assets['assets_saved']), 'only the original is downloaded');
    assert_same(1, count($wp['log']), 'one request');

    $html = (string) file_get_contents($site['root'] . '/2023/05/pic/index.html');
    assert_not_contains("https://example.com", $html, "no reference points at the old server");
    assert_not_contains("//example.com", $html);
    assert_not_contains('-1024x683', $html);
    assert_contains('/' . $assets['assets_saved'][0], $html);
});
