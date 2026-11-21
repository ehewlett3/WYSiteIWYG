<?php
declare(strict_types=1);

use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

/** Render through the private renderKind(), as every save and rebuild does. */
function render_kind_for_test(array $site, string $kind, array $data): string
{
    $method = new ReflectionMethod($site['generator'], 'renderKind');
    return (string) $method->invoke($site['generator'], $kind, $site['themes']->currentThemeId(), $data + ['path' => 'about/index.html', 'title' => 'About'], '/assets/site.css');
}

test('THM-7: template tokens written inside page content are shown, not substituted', function (): void {
    $site = make_site();
    $site['generator']->settings()->update(['site_name' => 'Real Name']);
    $content = '<p>Write {{SITE_NAME}} in a template, or {{TITLE}} or {{FOOTER}}.</p>';
    foreach (['page', 'home'] as $kind) {
        $html = render_kind_for_test($site, $kind, ['page_content_blocks' => [$content]]);
        assert_contains($content, $html, $kind . ' content keeps its literal tokens');
    }
    $post = render_kind_for_test($site, 'blog-post', ['blog_post_content' => $content, 'title' => 'Title {{SITE_NAME}}']);
    assert_contains($content, $post, 'post content keeps its literal tokens');
    assert_contains('Title {{SITE_NAME}}', $post, 'a title that mentions a token is not rewritten by the tokens after it');
    assert_contains('<title>Title {{SITE_NAME}} | Real Name</title>', $post);
});

// Set WYSITE_RENDER_DUMP=<file> to write renders of every kind, to compare a refactor byte for byte.
if (getenv('WYSITE_RENDER_DUMP') !== false) {
    test('THM-7: dump renders for a before/after comparison', function (): void {
        $site = make_site();
        $site['generator']->settings()->update(['site_name' => 'Real Name', 'footer_html' => '<p>Foot</p>']);
        $out = '';
        foreach (['page', 'home', 'blog-post', 'blog'] as $kind) {
            $out .= '=== ' . $kind . "\n" . render_kind_for_test($site, $kind, ['page_content_blocks' => ['<p>A</p>', '<p>B</p>'], 'blog_post_content' => '<p>Post</p>', 'blog_index_content' => '<p>Intro</p>', 'blog_items' => '<p>Items</p><!-- WYSITE:PAGINATION --><nav>p</nav>', 'tag' => 'blog']) . "\n";
        }
        file_put_contents((string) getenv('WYSITE_RENDER_DUMP'), $out);
    });
}
