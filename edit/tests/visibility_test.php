<?php
declare(strict_types=1);

use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_false;
use function WYSiteIWYG\Tests\assert_not_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

function visibility_site(): array
{
    $site = make_site('/');
    $site['generator']->settings()->update(['canonical_base_url' => 'https://example.org/']);
    $generator = $site['generator'];
    $generator->createBlogPost('Public Post', 'public-post', 'Open to all', '#blog #news');
    $generator->createBlogPost('Secret Post', 'secret-post', 'Hidden', '#blog #hush');
    $generator->createPage('Portfolio', 'portfolio');
    $generator->rebuildTagPages();
    return $site;
}

function visibility_discovery(array $site): string
{
    $root = $site['root'];
    $all = '';
    foreach (['sitemap.xml', 'blog/index.html', 'blog/feed.xml', 'news/index.html', 'news/feed.xml', 'hush/index.html', 'hush/feed.xml'] as $file) {
        if (is_file($root . '/' . $file)) {
            $all .= "\n" . file_get_contents($root . '/' . $file);
        }
    }
    return $all;
}

test('VIS-1: an unlisted page leaves every listing but stays reachable, with noindex kept across regeneration', function (): void {
    $site = visibility_site();
    ['root' => $root, 'repository' => $repository, 'generator' => $generator] = $site;
    assert_contains('secret-post', visibility_discovery($site));

    $repository->updateMetadata('secret-post/index.html', ['visibility' => 'unlisted']);
    $repository->updateMetadata('portfolio/index.html', ['visibility' => 'unlisted', 'exclude_template' => '1']);
    $generator->rebuildTagPages();

    $discovery = visibility_discovery($site);
    assert_not_contains('secret-post', $discovery);
    assert_not_contains('Secret Post', $discovery);
    assert_not_contains('portfolio', $discovery);
    assert_contains('public-post', $discovery);
    foreach ($repository->listBlogPosts() as $post) {
        assert_true($post['path'] !== 'secret-post/index.html', 'listBlogPosts omits unlisted');
    }

    // Direct access: the files exist and carry the noindex tag.
    foreach (['secret-post/index.html', 'portfolio/index.html'] as $path) {
        assert_true(is_file($root . '/' . $path));
        assert_contains('name="robots" content="noindex, nofollow"', (string) file_get_contents($root . '/' . $path));
    }
    $htaccess = (string) file_get_contents($root . '/.htaccess');
    assert_contains('# BEGIN WYSiteIWYG unlisted', $htaccess);
    assert_contains('X-Robots-Tag "noindex, nofollow"', $htaccess);
    assert_contains('secret\-post', $htaccess);
    assert_contains('portfolio', $htaccess);
    assert_not_contains('public\-post', $htaccess);

    // Editing, rebuilds, theme apply and regeneration keep it (once, not duplicated).
    $repository->updateBlock('secret-post/index.html', 'blog-post-content', '<p>Edited secret</p>');
    $generator->rebuildPage('secret-post/index.html');
    $generator->rebuildAllPages();
    $generator->rebuildPagesUsingTemplate('blog-post');
    $themes = array_column($generator->availableThemes(), 'id');
    $generator->applyTheme((string) end($themes));
    $generator->rebuildTagPages();
    foreach (['secret-post/index.html', 'portfolio/index.html'] as $path) {
        $html = (string) file_get_contents($root . '/' . $path);
        assert_same(1, substr_count($html, 'name="robots"'), $path . ' has exactly one robots tag');
        assert_contains('noindex, nofollow', $html);
    }
    assert_contains('Edited secret', (string) file_get_contents($root . '/secret-post/index.html'));
    assert_not_contains('secret-post', visibility_discovery($site));
    assert_not_contains('portfolio', (string) file_get_contents($root . '/sitemap.xml'));
});

test('VIS-1: switching back to public restores listings and removes the noindex tag and header', function (): void {
    $site = visibility_site();
    ['root' => $root, 'repository' => $repository, 'generator' => $generator] = $site;
    $repository->updateMetadata('secret-post/index.html', ['visibility' => 'unlisted']);
    $generator->rebuildTagPages();
    assert_not_contains('secret-post', (string) file_get_contents($root . '/sitemap.xml'));

    $repository->updateMetadata('secret-post/index.html', ['visibility' => '']);
    $generator->rebuildTagPages();
    assert_contains('secret-post', (string) file_get_contents($root . '/sitemap.xml'));
    assert_contains('Secret Post', (string) file_get_contents($root . '/blog/index.html'));
    assert_contains('secret-post', (string) file_get_contents($root . '/blog/feed.xml'));
    assert_not_contains('name="robots"', (string) file_get_contents($root . '/secret-post/index.html'));
    assert_not_contains('X-Robots-Tag', (string) @file_get_contents($root . '/.htaccess'));
});

test('VIS-1: unpublishing an unlisted page removes its public output; unlisted never publishes a draft', function (): void {
    $site = visibility_site();
    ['root' => $root, 'repository' => $repository, 'generator' => $generator] = $site;
    $repository->updateMetadata('secret-post/index.html', ['visibility' => 'unlisted']);
    $generator->rebuildTagPages();
    assert_contains('secret\-post', (string) file_get_contents($root . '/.htaccess'));

    $draft = $generator->unpublishPage('secret-post/index.html');
    assert_false(is_file($root . '/secret-post/index.html'));
    assert_not_contains('secret-post', (string) @file_get_contents($root . '/.htaccess'));

    // Choosing unlisted on a draft changes metadata only; nothing becomes public.
    $repository->updateMetadata($draft, ['visibility' => 'unlisted']);
    $generator->rebuildTagPages();
    assert_false(is_file($root . '/secret-post/index.html'));
    assert_not_contains('secret-post', visibility_discovery($site));

    // Publishing it later keeps it unlisted.
    $generator->publishDraft($draft);
    assert_true(is_file($root . '/secret-post/index.html'));
    assert_contains('noindex, nofollow', (string) file_get_contents($root . '/secret-post/index.html'));
    assert_not_contains('secret-post', visibility_discovery($site));
});

test('VIS-1: isListed is the single rule, and menus do not add unlisted pages', function (): void {
    $listed = ['path' => 'a/index.html', 'status' => '', 'paged' => '', 'visibility' => ''];
    assert_true(\WYSiteIWYG\PageVisibility::isListed($listed));
    assert_false(\WYSiteIWYG\PageVisibility::isListed(['visibility' => 'unlisted'] + $listed));
    assert_false(\WYSiteIWYG\PageVisibility::isListed(['status' => 'draft'] + $listed));
    assert_false(\WYSiteIWYG\PageVisibility::isListed(['paged' => '2'] + $listed));
    assert_false(\WYSiteIWYG\PageVisibility::isListed(['path' => 'draft:a/index.html'] + $listed));

    $site = visibility_site();
    $site['repository']->updateMetadata('portfolio/index.html', ['visibility' => 'unlisted']);
    $site['generator']->addMenuLink('portfolio/index.html', 'Portfolio');
    assert_not_contains('Portfolio</a>', (string) file_get_contents($site['root'] . '/public-post/index.html'));
    $site['generator']->addMenuLink('public-post/index.html', 'Public');
    assert_contains('Public</a>', (string) file_get_contents($site['root'] . '/public-post/index.html'));
});
