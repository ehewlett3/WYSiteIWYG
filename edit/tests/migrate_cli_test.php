<?php
declare(strict_types=1);

use WYSiteIWYG\ExternalSiteImporter;
use WYSiteIWYG\Migrate;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\fake_wordpress;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

require_once __DIR__ . '/fixtures/fake_wordpress.php';

/**
 * Run Migrate::run() against a fake WordPress site.
 *
 * @return array{code:int, output:string, site:array<string,mixed>, wp:array<string,mixed>}
 */
function migrate_cli(array $options, array $wpOptions = ['posts' => 8, 'pages' => 3, 'rest' => true], ?string $url = null): array
{
    $site = make_site();
    $wp = fake_wordpress($wpOptions);
    $importer = new ExternalSiteImporter($site['root'], $site['edit']);
    $importer->setTransport($wp['transport']);
    $site['externalImporter'] = $importer;
    $lines = [];
    $code = Migrate::run($site, $url ?? $wp['url'], $options, static function (string $line) use (&$lines): void {
        $lines[] = $line;
    });

    return ['code' => $code, 'output' => implode("\n", $lines), 'site' => $site, 'wp' => $wp];
}

test('CLI-1: migrate runs import, analyse, theme and convert to the end (REST by default)', function (): void {
    $before = count(make_site()['themes']->listThemes());
    $run = migrate_cli([]);
    assert_same(0, $run['code'], $run['output']);
    foreach (['1/4 Importing', 'using the WordPress REST API', '2/4 Analysing', '3/4 Creating a theme', '4/4 Converting', 'Migration done.'] as $line) {
        assert_contains($line, $run['output']);
    }
    assert_true(count($run['site']['themes']->listThemes()) > $before, 'a theme was created from the site');
    assert_true(count($run['site']['repository']->listPages()) >= 10, 'the pages are managed pages after the convert job');
});

test('CLI-1: --crawl crawls, --theme=keep keeps the current theme', function (): void {
    $run = migrate_cli(['crawl' => true, 'theme' => 'keep'], ['posts' => 6, 'pages' => 2]);
    assert_same(0, $run['code'], $run['output']);
    assert_true(!str_contains($run['output'], 'REST API'), 'no API call was made');
    assert_contains('3/4 Keeping the current theme', $run['output']);
    assert_true(!in_array('/wp-json/', array_map(static fn(string $url): string => (string) parse_url($url, PHP_URL_PATH), $run['wp']['log']->getArrayCopy()), true), 'the REST root was never requested');
});

test('CLI-1: failures give a non-zero exit', function (): void {
    $noApi = migrate_cli(['api' => true], ['posts' => 3, 'pages' => 1]);
    assert_same(1, $noApi['code']);
    assert_contains('Error:', $noApi['output']);

    $badTheme = migrate_cli(['theme' => 'no-such-theme']);
    assert_same(1, $badTheme['code']);
    assert_same([], $badTheme['wp']['log']->getArrayCopy(), 'a bad theme id stops before anything is fetched');

    $both = migrate_cli(['api' => true, 'crawl' => true]);
    assert_same(1, $both['code']);

    $unreachable = migrate_cli([], ['posts' => 1], 'https://nothing.invalid/');
    assert_same(1, $unreachable['code']);
});
