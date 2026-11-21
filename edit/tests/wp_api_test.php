<?php
declare(strict_types=1);

use WYSiteIWYG\ExternalSiteImporter;
use WYSiteIWYG\ImportMap;
use WYSiteIWYG\WordPressApiImporter;
use WYSiteIWYG\WordPressApiUnavailable;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_not_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_throws;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\fake_wordpress;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

require_once __DIR__ . '/fixtures/fake_wordpress.php';

/**
 * @param array<string, mixed> $wpOptions fake_wordpress() options (rest is on by default)
 * @param array<string, mixed> $jobOptions WordPressApiImporter::start() options
 * @return array<string, mixed> make_site() plus wp, importer, api, job, result, events
 */
function api_import(array $wpOptions = [], array $jobOptions = [], float $slice = 0): array
{
    $site = make_site();
    $wp = fake_wordpress($wpOptions + ['rest' => true]);
    $importer = new ExternalSiteImporter($site['root'], $site['edit']);
    $importer->setTransport($wp['transport']);
    $api = new WordPressApiImporter($site['generator'], $importer, $site['edit']);
    $events = [];
    $job = $api->start($wp['url'], $jobOptions);
    $runs = 0;
    do {
        $step = $api->run($job, $slice, static function (array $event) use (&$events): void {
            $events[] = $event;
        });
        $runs++;
    } while (!$step['done'] && $runs < 500);

    return $site + ['wp' => $wp, 'importer' => $importer, 'api' => $api, 'job' => $job, 'result' => $step['result'], 'events' => $events, 'runs' => $runs];
}

/** @return string[] */
function rest_requests(array $wp): array
{
    return array_values(array_filter($wp['log']->getArrayCopy(), static fn(string $url): bool => str_contains($url, '/wp-json/wp/v2/') && !str_contains($url, '/types')));
}

test('IMP-5: WordPress is detected and its REST API found', function (): void {
    $site = make_site();
    $wp = fake_wordpress(['rest' => true, 'rest_types' => ['project' => 3]]);
    $importer = new ExternalSiteImporter($site['root'], $site['edit']);
    $importer->setTransport($wp['transport']);
    $api = new WordPressApiImporter($site['generator'], $importer, $site['edit']);

    $found = $api->detect($wp['url']);
    assert_true($found['wordpress'] && $found['api']);
    assert_same('https://example.com/wp-json/', $found['api_root']);
    assert_same('Example Parish', $found['name']);
    assert_same([['slug' => 'project', 'name' => 'Projects', 'rest_base' => 'projects']], $found['types'], 'other public types are offered; core types are not');

    // No REST routes at all: the crawler is the answer.
    $plain = fake_wordpress();
    $importer->setTransport($plain['transport']);
    $none = $api->detect($plain['url']);
    assert_true($none['wordpress'], 'the api.w.org link still says WordPress');
    assert_false($none['api']);
    assert_throws(fn() => $api->start($plain['url']), 'REST API', WordPressApiUnavailable::class);

    // Blocked (401): the same.
    $blocked = fake_wordpress(['rest' => true]);
    $blocked['routes']['example.com/wp-json/'] = static fn(string $url, array $headers): array => ['status' => 401, 'headers' => [], 'body' => '{"code":"rest_cannot_access"}'];
    $importer->setTransport($blocked['transport']);
    assert_false($api->detect($blocked['url'])['api']);
});

test('IMP-5: the fixture imports 50 items in under 10 content requests, with dates, tags and images', function (): void {
    $run = api_import(['posts' => 40, 'pages' => 9, 'blog_page' => true]);
    $result = $run['result'];

    assert_same([], $result['failed'], implode("\n", $result['failed']));
    assert_same(49, count($result['created']), 'every post and page is created');
    assert_same(['blog/index.html'], $result['skipped'], 'except the Blog page: the blog index is generated');
    $rest = rest_requests($run['wp']);
    assert_true(count($rest) < 10, 'content requests: ' . count($rest) . "\n" . implode("\n", $rest));
    foreach ($rest as $url) {
        assert_contains('_fields=', $url);
    }

    $repository = $run['repository'];
    $post = $repository->getPage('2023/05/post-5/index.html');
    assert_same('blog-post', $post['kind']);
    assert_same('Post 5', $post['meta']['title']);
    assert_same('2023-05-06', $post['meta']['date'], 'the date is the one WordPress shows');
    assert_same('#blog #news #music', $post['meta']['hashtags'], 'categories and tags carry over, without Uncategorized');
    assert_same('Fr. John', $post['meta']['author']);
    assert_contains('Excerpt of Post 5', $post['html']);
    assert_contains('Unique body text for post number 5', $post['html']);
    assert_true(str_starts_with((string) ($post['meta']['image'] ?? ''), '/assets/imported/'), 'the featured image is mirrored');
    assert_same('page', $repository->getPage('about/index.html')['kind']);

    // Media is mirrored only when referenced, one file per image (IMP-1).
    $html = (string) file_get_contents($run['root'] . '/2023/05/post-5/index.html');
    assert_not_contains('//example.com', $html);
    assert_not_contains('srcset', $html);
    $photos = glob($run['root'] . '/assets/imported/example.com/wp-content/uploads/2023/05/*') ?: [];
    assert_same(40, count($photos), 'one file per photo');
    $imageRequests = array_filter($run['wp']['log']->getArrayCopy(), static fn(string $u): bool => str_contains($u, '/uploads/2023/05/'));
    // 40 photos, plus the sample crawl re-checking the staged post's own photo (it overwrites its staged copy).
    assert_true(count($imageRequests) <= 41, 'each photo is downloaded once: ' . count($imageRequests));
    assert_same(40, count(array_unique(array_map(static fn(string $u): string => (string) preg_replace('~-\d+x\d+(?=\.jpg)~', '', $u), $imageRequests))), 'only originals are requested');
});

test('IMP-5: the Import map still has the pages it needs', function (): void {
    $run = api_import(['posts' => 12, 'pages' => 4, 'blog_page' => true]);
    $staged = $run['importer']->stagedPagePaths();
    foreach (['index.html', 'about/index.html', '2023/05/post-1/index.html', 'blog/index.html'] as $needed) {
        assert_true(in_array($needed, $staged, true), $needed . ' is staged; have ' . implode(', ', $staged));
    }
    assert_same(4, count($staged), 'only a handful of rendered pages are crawled');

    $map = new ImportMap($run['root'], $run['edit'], $run['repository'], $run['generator'], $run['importer']);
    $analysis = $map->analyze();
    assert_same('Example Parish', $analysis['identity']['site_name']['value']);
    assert_true($map->themeSources() !== [], 'a theme can be derived from the sample');
    assert_true($map->menuHtml() !== null, 'the menu is read from the sample');
});

test('IMP-5: the job resumes in slices and ends with the same result', function (): void {
    $whole = api_import(['posts' => 12, 'pages' => 3, 'blog_page' => false]);
    $sliced = api_import(['posts' => 12, 'pages' => 3, 'blog_page' => false], [], 0.00001);
    assert_true($sliced['runs'] > 5, 'it paused and resumed: ' . $sliced['runs'] . ' runs');
    assert_same(count($whole['result']['created']), count($sliced['result']['created']));
    assert_same([], $sliced['result']['failed']);
    $pausing = array_filter($sliced['events'], static fn(array $e): bool => $e['type'] === 'batch_done');
    assert_true($pausing !== [] && count(array_unique(array_column($pausing, 'job'))) === 1, 'every pause names this job, never a sub-job');
    assert_same($sliced['job'], array_values($pausing)[0]['job']);
    assert_same(1, count(array_filter($sliced['events'], static fn(array $e): bool => $e['type'] === 'complete')), 'one complete event, so the browser stops once');
});

test('IMP-5: other post types are offered, off by default, and imported when chosen', function (): void {
    $off = api_import(['posts' => 3, 'pages' => 2, 'blog_page' => false, 'rest_types' => ['project' => 3]]);
    assert_false(is_file($off['root'] . '/project/item-1/index.html'));
    assert_same(5, count($off['result']['created']));

    $on = api_import(['posts' => 3, 'pages' => 2, 'blog_page' => false, 'rest_types' => ['project' => 3]], ['post_types' => ['projects']]);
    assert_same(8, count($on['result']['created']));
    assert_same('page', $on['repository']->getPage('project/item-2/index.html')['kind']);
});

test('IMP-5: an empty API falls back to the crawler', function (): void {
    $run = api_import(['posts' => 0, 'pages' => 0, 'blog_page' => false]);
    assert_true($run['result']['fallback']);
    assert_true(count($run['result']['saved']) >= 1, 'the crawler saved the home page');
    assert_true(count(array_filter($run['events'], static fn(array $e): bool => $e['type'] === 'fallback')) === 1);
});
