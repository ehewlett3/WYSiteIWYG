<?php
declare(strict_types=1);

use WYSiteIWYG\AiAssistant;
use WYSiteIWYG\CoreJobs;
use WYSiteIWYG\Jobs;
use WYSiteIWYG\ThemeChecks;
use WYSiteIWYG\ThemeManager;
use function WYSiteIWYG\Tests\assert_contains;
use function WYSiteIWYG\Tests\assert_not_contains;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\assert_throws;
use function WYSiteIWYG\Tests\assert_true;
use function WYSiteIWYG\Tests\make_site;
use function WYSiteIWYG\Tests\test;

// ai_with_transport()/anthropic_reply() come from ai_test.php; migrate_fake_site() from migration_test.php.

function ai_theme_template(string $title = ''): string
{
    return '<!doctype html><html lang="{{SITE_LANG}}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<!-- WYSITE:META title="{{TITLE}}" kind="page" excerpt="{{EXCERPT}}" --><title>{{TITLE}} | {{SITE_NAME}}</title>'
        . '<link rel="stylesheet" href="{{THEME_CSS_HREF}}"></head><body class="{{BODY_CLASS}}"><header><a href="/">{{SITE_NAME}}</a>' . $title . '<nav>'
        . '<!-- WYSITE:BEGIN name="main-menu" type="menu" label="Main Menu" -->{{MAIN_MENU}}<!-- WYSITE:END name="main-menu" -->'
        . '</nav></header><main>{{PAGE_CONTENT_BLOCKS}}</main>{{WYSITE_PUBLIC_BRIDGE}}</body></html>';
}

const AI_THEME_GOOD_CSS = ':root{--ink:#222222;--paper:#ffffff}body{color:var(--ink);background:var(--paper)}.main-menu{display:flex}.wysite-page-block{padding:1rem}.blog-card{border:1px solid #ccc}.pagination{display:flex}@media (max-width:700px){.main-menu{display:block}}';

function ai_theme_reply(string $css = AI_THEME_GOOD_CSS, string $meta = '{"description":"Calm.","variables":[{"name":"ink","label":"Ink","type":"color","default":"#222222"}]}'): array
{
    return anthropic_reply("===== THEME.JSON =====\n" . $meta . "\n===== SITE.CSS =====\n" . $css . "\n===== PAGE.HTML =====\n" . ai_theme_template());
}

test('THM-5: the stylesheet checks cover the required selectors, a width query and body contrast', function (): void {
    assert_same([], ThemeChecks::check(AI_THEME_GOOD_CSS));
    $errors = ThemeChecks::check('body{color:#888;background:#999}.main-menu{}');
    $text = implode("\n", $errors);
    foreach (['.wysite-page-block', '.blog-card', '.pagination', 'media query', 'contrast'] as $needle) {
        assert_contains($needle, $text);
    }
    assert_not_contains('.main-menu', $text);
    assert_true(ThemeChecks::bodyContrast('body{color:#000;background:#fff}') > 20);
    assert_same(null, ThemeChecks::bodyContrast('body{color:#000;background:linear-gradient(red,blue)}'), 'a gradient is not a plain colour');
    assert_same(null, ThemeChecks::bodyContrast('body{color:#000}'), 'no background to compare');
    $vars = ThemeChecks::bodyContrast(':root{--a:#111;--b:#eee}body{color:var(--a);background:var(--b)}');
    assert_true($vars > 10, 'custom properties resolve');
});

test('THM-5: a failed check triggers exactly one repair round with the errors in it', function (): void {
    $site = make_site();
    $calls = [];
    $weak = str_replace('.pagination{display:flex}', '', AI_THEME_GOOD_CSS);
    $ai = ai_with_transport($site, static function (array $payload) use ($weak): array {
        $repair = str_contains(json_encode($payload), 'failed validation');
        return $repair ? anthropic_reply("===== SITE.CSS =====\n" . AI_THEME_GOOD_CSS) : ai_theme_reply($weak);
    }, ['task_models' => ['theme' => 'claude-opus-5-5']], $calls);
    $themes = $site['themes'];
    $design = $ai->generateTheme(['name' => 'T', 'brief' => 'calm', 'with_home' => false], [], [], static fn(string $kind, string $html): array => $themes->templateErrors($kind, ThemeManager::sanitizeGeneratedTemplate($html)));
    assert_same(2, count($calls));
    assert_contains('has no rules for .pagination', json_encode($calls[1]['payload']));
    assert_contains('.pagination{display:flex}', $design['css']);
    assert_same([], $design['checks']);

    // A reply that is still wrong after the repair is reported, not retried again.
    $calls = [];
    $stubborn = ai_with_transport($site, static fn(): array => ai_theme_reply($weak), [], $calls);
    $design = $stubborn->generateTheme(['name' => 'T', 'brief' => 'calm'], [], [], static fn(): array => []);
    assert_same(2, count($calls));
    assert_contains('.pagination', implode(' ', $design['checks']));
});

test('THM-5: the design request carries the site context, and revising sends the current files', function (): void {
    $site = make_site();
    $calls = [];
    $ai = ai_with_transport($site, static fn(): array => ai_theme_reply(), [], $calls);
    $context = [
        'inventory' => ['classes' => ['wp-block-columns' => 12, 'has-text-align-center' => 4], 'tags' => ['figure' => 5]],
        'menu' => ['items' => 7, 'depth' => 2],
        'logo' => true,
        'content_block' => '<p>Real sentence from the parish page.</p>',
    ];
    $ai->generateTheme(['name' => 'T', 'brief' => 'calm', 'context' => $context], [['url' => 'this site', 'html' => '<html><body><nav>x</nav></body></html>', 'css' => 'body{margin:0}']], [], static fn(): array => []);
    $sent = json_encode($calls[0]['payload'], JSON_UNESCAPED_SLASHES);
    foreach (['.wp-block-columns (12)', '7 item(s), nesting depth 2', 'the site has a logo', 'Real sentence from the parish page.', 'figure'] as $needle) {
        assert_contains($needle, (string) $sent);
    }

    $calls = [];
    $current = ['meta' => ['name' => 'T', 'generated' => 'ai'], 'css' => AI_THEME_GOOD_CSS, 'templates' => ['page' => ai_theme_template()]];
    $ai->reviseTheme(['name' => 'T', 'feedback' => 'a darker header', 'context' => $context], $current, static fn(): array => []);
    $sent = (string) json_encode($calls[0]['payload'], JSON_UNESCAPED_SLASHES);
    assert_contains('a darker header', $sent);
    assert_contains('.main-menu{display:flex}', $sent, 'the current site.css is sent');
    assert_contains('{{PAGE_CONTENT_BLOCKS}}', $sent, 'and the current templates');
    assert_contains('.wp-block-columns (12)', $sent);
    assert_throws(fn() => $ai->reviseTheme(['name' => 'T', 'feedback' => ' '], $current, static fn(): array => []), 'what you want changed');
});

test('THM-5: a revision is a new version of the same theme and any earlier version can be restored', function (): void {
    $site = make_site();
    $themes = $site['themes'];
    $id = $themes->createGeneratedTheme('Harbour', ['description' => 'First.'], AI_THEME_GOOD_CSS, ['page' => ai_theme_template()]);
    $dir = $site['edit'] . '/themes/' . $id;
    assert_same([], $themes->versions($id));

    $second = str_replace('#222222', '#101010', AI_THEME_GOOD_CSS);
    $kept = $themes->reviseGeneratedTheme($id, ['description' => 'Second.'], $second, ['page' => ai_theme_template('<span>NEW</span>')], 'darker');
    assert_same(1, $kept);
    assert_contains('#101010', (string) file_get_contents($dir . '/site.css'));
    assert_contains('NEW', (string) file_get_contents($dir . '/page.html'));
    assert_same('Second.', $themes->meta($id)['description']);
    assert_same('Harbour', $themes->meta($id)['name'], 'the same theme');
    assert_contains('#222222', (string) file_get_contents($dir . '/.versions/1/site.css'));
    assert_same('darker', $themes->versions($id)[0]['note']);

    $themes->revertToVersion($id, 1);
    assert_contains('#222222', (string) file_get_contents($dir . '/site.css'));
    assert_not_contains('NEW', (string) file_get_contents($dir . '/page.html'));
    assert_same('First.', $themes->meta($id)['description']);
    assert_same([2, 1], array_column($themes->versions($id), 'n'), 'the design that was replaced is kept too');
    assert_contains('#101010', (string) file_get_contents($dir . '/.versions/2/site.css'));
    assert_throws(fn() => $themes->revertToVersion($id, 9), 'no version 9');

    // A reply that does not validate leaves the theme as it was.
    assert_throws(fn() => $themes->reviseGeneratedTheme($id, [], 'body{}', ['page' => '<html><body>no tokens</body></html>']));
    assert_contains('#222222', (string) file_get_contents($dir . '/site.css'));

    // Versions are not exported with the theme.
    if (class_exists(ZipArchive::class)) {
        $zip = (new \WYSiteIWYG\ThemePackage($site['root'], $themes))->export($id);
        $archive = new ZipArchive();
        $archive->open($zip);
        for ($i = 0; $i < $archive->numFiles; $i++) {
            assert_not_contains('.versions', (string) $archive->getNameIndex($i));
        }
        $archive->close();
        @unlink($zip);
    }

    // Only AI-designed themes are revised this way.
    assert_throws(fn() => $themes->reviseGeneratedTheme($themes->defaultThemeId(), [], 'x', ['page' => 'x']), 'designed with AI');
});

test('THM-5: generating and revising run as the ai-theme job, which a page can poll', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 5, 'pages' => 3, 'shortlinks' => false], 'stop_after' => 'convert']);
    $calls = [];
    $ai = ai_with_transport($run, static fn(): array => ai_theme_reply(), [], $calls);
    $app = $run + ['ai' => $ai];
    $jobs = new Jobs($run['edit'] . '/storage/jobs');
    CoreJobs::register($jobs, $app);
    assert_true($jobs->has('ai-theme'));

    // No brief, sample or restyle: rejected before a job starts.
    assert_throws(fn() => $jobs->start('ai-theme', ['mode' => 'generate', 'name' => 'Nope']), 'Describe the look');

    $id = $jobs->start('ai-theme', ['mode' => 'generate', 'name' => 'Parish Calm', 'brief' => 'calm and warm', 'restyle' => '1']);
    $first = $jobs->status($id);
    assert_same('pending', $first['status']);
    $seen = [];
    for ($i = 0; $i < 20; $i++) {
        $progress = $jobs->run($id, 0.0);
        $seen[$progress['step_label']] = true;
        if (in_array($progress['status'], Jobs::FINISHED, true)) {
            break;
        }
    }
    assert_same('done', $progress['status'], (string) $progress['error']);
    assert_true(count($seen) >= 2, 'progress moves through steps a page can show');
    assert_same(100, (int) $jobs->status($id)['percent']);
    assert_same('themes', $jobs->redirectView($id));

    $sent = (string) json_encode($calls[0]['payload'], JSON_UNESCAPED_SLASHES);
    assert_contains('Content class names in use', $sent, 'the Import map inventory');
    assert_contains('Main menu:', $sent);
    assert_contains('Logo:', $sent);
    assert_contains('<content_block>', $sent);
    assert_contains('this site (its current look)', $sent, 'restyle sends the site\'s own outline and CSS');
    assert_same($run['themes']->builderThemeId(), 'parish-calm');
    $run['themes']->assertThemeIsValid('parish-calm');
    assert_same('ai', $run['themes']->meta('parish-calm')['generated']);

    // Revise: a new version of the same theme.
    $calls = [];
    $revise = $jobs->start('ai-theme', ['mode' => 'revise', 'theme' => 'parish-calm', 'feedback' => 'bigger headings']);
    $done = $jobs->runToEnd($revise);
    assert_same('done', $done['status'], (string) $done['error']);
    assert_contains('bigger headings', (string) json_encode($calls[0]['payload']));
    assert_same([1], array_column($run['themes']->versions('parish-calm'), 'n'));
    assert_contains('version 1', implode(' ', $done['messages']));

    // Not an AI theme / no feedback: refused up front.
    assert_throws(fn() => $jobs->start('ai-theme', ['mode' => 'revise', 'theme' => $run['themes']->defaultThemeId(), 'feedback' => 'x']), 'designed with AI');
    assert_throws(fn() => $jobs->start('ai-theme', ['mode' => 'revise', 'theme' => 'parish-calm', 'feedback' => ' ']), 'what you want changed');
});

test('THM-5: the AI form and the revise box are on the Themes page and in Migrate step 4', function (): void {
    $run = migrate_fake_site(['wp' => ['posts' => 3, 'pages' => 2, 'shortlinks' => false], 'stop_after' => 'convert']);
    $ai = ai_with_transport($run, static fn(): array => ai_theme_reply());
    $run['themes']->createGeneratedTheme('Parish Calm', ['description' => 'x'], AI_THEME_GOOD_CSS, ['page' => ai_theme_template()]);
    $run['themes']->reviseGeneratedTheme('parish-calm', [], AI_THEME_GOOD_CSS, ['page' => ai_theme_template()], 'one');
    $app = migrate_app($run);
    $app['ai'] = $ai;
    try {
        $themes = migrate_get($app, 'themes');
        assert_contains('data-wysite-job="ai-theme"', $themes);
        assert_contains('name="mode" value="revise"', $themes);
        assert_contains('action=ai-theme-revert', $themes);
        assert_contains('name="restyle"', $themes);
        assert_true(preg_match('/<script(?![^>]*\bsrc=)/i', $themes) === 0, 'no inline script');
        $step = migrate_get($app, 'migrate', ['step' => '4']);
        assert_contains('data-wysite-job="ai-theme"', $step);
    } finally {
        migrate_done($app);
    }
});
