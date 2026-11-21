<?php
declare(strict_types=1);

namespace WYSiteIWYG;

use RuntimeException;

/**
 * THM-5: the "ai-theme" job. Designing or revising a theme takes a few minutes,
 * so it runs on the job runner and the page polls it instead of holding one
 * request open.
 *
 *   generate  context -> design (model call, checks, one repair round) -> save as a new theme
 *   revise    context -> design (current files + feedback) -> save as a new version of the theme
 *
 * Screenshots are kept in edit/storage/ai-uploads/ for the job (not in its state
 * file) and deleted once used.
 */
final class AiThemeJob
{
    /** @param array<string, mixed> $s CoreJobs services plus 'ai' and 'aiContext' */
    public static function register(Jobs $jobs, array $s): void
    {
        $jobs->define('ai-theme', [
            'label' => 'Design a theme with AI',
            'params' => static fn(array $input): array => self::params($input, $s),
            'steps' => static fn(array $params): array => [
                ['name' => 'context', 'label' => 'Reading your site', 'run' => static function (JobContext $job) use ($s): void {
                    $job->set('context', $s['aiContext']()->context());
                }],
                ['name' => 'design', 'label' => 'Designing (this takes a few minutes)', 'run' => static function (JobContext $job) use ($s): void {
                    if ($job->get('design') === null) {
                        $job->set('design', self::design($job, $s));
                    }
                }],
                ['name' => 'save', 'label' => 'Saving the theme', 'run' => static function (JobContext $job) use ($s): void {
                    self::save($job, $s);
                }],
            ],
            'redirect' => static fn(): string => 'themes',
        ]);
    }

    private static function params(array $input, array $s): array
    {
        $ai = $s['ai']();
        if (!$ai->isConfigured('theme')) {
            throw new RuntimeException('Set up AI assistance (an API key and a theme design model) in Settings → AI first.');
        }
        if ((string) ($input['mode'] ?? '') === 'revise') {
            $id = trim((string) ($input['theme'] ?? ''));
            $s['themes']->assertThemeIsValid($id);
            if (($s['themes']->meta($id)['generated'] ?? '') !== 'ai') {
                throw new RuntimeException('Only a theme designed with AI can be revised.');
            }
            $feedback = trim((string) ($input['feedback'] ?? ''));
            if ($feedback === '') {
                throw new RuntimeException('Say what you want changed.');
            }

            return ['mode' => 'revise', 'theme' => $id, 'feedback' => mb_substr($feedback, 0, 4000)];
        }

        $name = trim((string) ($input['name'] ?? ''));
        $s['themes']->assertNewThemeName($name);
        $brief = trim((string) ($input['brief'] ?? ''));
        $urls = array_slice(array_values(array_filter(array_map('trim', preg_split('/\s+/', (string) ($input['sample_urls'] ?? '')) ?: []))), 0, 4);
        $restyle = !empty($input['restyle']);
        $images = function_exists('ai_theme_screenshots') ? \ai_theme_screenshots($_FILES['screenshots'] ?? null) : [];
        if ($brief === '' && $urls === [] && $images === [] && !$restyle) {
            throw new RuntimeException('Describe the look you want, give a sample site or screenshot to follow, or restyle your current site.');
        }
        $files = [];
        if ($images !== []) {
            $dir = $s['edit'] . '/storage/ai-uploads';
            Filesystem::ensureDirectory($dir);
            $file = $dir . '/' . bin2hex(random_bytes(8)) . '.json';
            Filesystem::atomicWrite($file, (string) json_encode($images));
            $files[] = $file;
        }

        return ['mode' => 'generate', 'name' => $name, 'brief' => mb_substr($brief, 0, 4000), 'sample_urls' => $urls, 'with_home' => !empty($input['with_home']), 'restyle' => $restyle, 'image_files' => $files];
    }

    /** @return array{meta:array, css:string, templates:array<string,string>, checks:string[], skipped?:string[]} */
    private static function design(JobContext $job, array $s): array
    {
        $ai = $s['ai']();
        $settings = $s['settings'];
        $themes = $s['themes'];
        $validate = static fn(string $kind, string $html): array => $themes->templateErrors($kind, ThemeManager::sanitizeGeneratedTemplate($html));
        $request = [
            'site_name' => (string) $settings->get('site_name'),
            'site_tagline' => (string) $settings->get('tagline'),
            'context' => (array) $job->get('context', []),
        ];
        $p = $job->params;

        if ($p['mode'] === 'revise') {
            return $ai->reviseTheme($request + ['name' => (string) $themes->getTheme((string) $p['theme'])['name'], 'feedback' => (string) $p['feedback']], $themes->designFiles((string) $p['theme']), $validate);
        }

        $samples = [];
        $skipped = [];
        foreach ((array) $p['sample_urls'] as $url) {
            try {
                $samples[] = $s['importer']()->fetchDesignSample((string) $url);
            } catch (\Throwable $error) {
                $skipped[] = $url . ' (' . $error->getMessage() . ')';
            }
        }
        if (!empty($p['restyle']) && ($own = $s['aiContext']()->restyleSample()) !== null) {
            array_unshift($samples, $own);
        }
        $images = [];
        foreach ((array) $p['image_files'] as $file) {
            $images = array_merge($images, (array) json_decode((string) @file_get_contents((string) $file), true));
        }
        if ($samples === [] && $images === [] && trim((string) $p['brief']) === '') {
            throw new RuntimeException('None of the sample sites could be fetched: ' . implode('; ', $skipped));
        }
        try {
            $design = $ai->generateTheme($request + ['name' => (string) $p['name'], 'brief' => (string) $p['brief'], 'with_home' => !empty($p['with_home'])], $samples, $images, $validate);
        } finally {
            foreach ((array) $p['image_files'] as $file) {
                @unlink((string) $file);
            }
        }
        $design['skipped'] = $skipped;

        return $design;
    }

    private static function save(JobContext $job, array $s): void
    {
        $design = (array) $job->get('design');
        $themes = $s['themes'];
        $p = $job->params;
        if ($p['mode'] === 'revise') {
            if ($job->get('version') === null) {
                $job->set('version', $themes->reviseGeneratedTheme((string) $p['theme'], (array) $design['meta'], (string) $design['css'], (array) $design['templates'], 'Before: ' . mb_substr((string) $p['feedback'], 0, 120)));
            }
            $job->report(['theme' => $p['theme'], 'version' => $job->get('version')]);
            $job->message('Revised ' . $themes->getTheme((string) $p['theme'])['name'] . '. The previous design is kept as version ' . $job->get('version') . ' and can be restored from its card.');
        } else {
            if ($job->get('new_theme') === null) {
                $id = $themes->createGeneratedTheme((string) $p['name'], (array) $design['meta'], (string) $design['css'], (array) $design['templates']);
                $themes->setBuilderTheme($id);
                $job->set('new_theme', $id);
            }
            $job->report(['theme' => $job->get('new_theme')]);
            $job->message('Designed the theme "' . $themes->getTheme((string) $job->get('new_theme'))['name'] . '". Preview it on its card and apply it when you are happy with it.');
        }
        foreach ((array) ($design['skipped'] ?? []) as $line) {
            $job->message('Not used (could not be fetched): ' . $line);
        }
        foreach ((array) $design['checks'] as $line) {
            $job->message('Check not met after one repair round: ' . $line);
        }
    }
}
