<?php
declare(strict_types=1);

namespace WYSite\Ai;

use InvalidArgumentException;
use RuntimeException;
use WYSite\Content\NavigationService;
use WYSite\Content\PageIndex;
use WYSite\Import\HttpClient;
use WYSite\Jobs\JobRunner;
use WYSite\Security\Sanitizer;
use WYSite\Storage\JsonStore;
use WYSite\Storage\SettingsStore;
use WYSite\Themes\ThemeChecks;
use WYSite\Themes\ThemeManager;

/**
 * Anthropic + OpenAI-compatible AI Studio client.
 * - API key stored 0600 in edit/storage/ai.local.json and strictly bound to provider + base_url
 *   (changing base_url requires re-entering the key so an admin can't exfiltrate it to another host!)
 * - Supports live model discovery, connection testing, per-task model selection (fast vs theme),
 *   site-aware AI theme design (with automatic ThemeChecks + 1 repair round), and iterative revision with version revert!
 */
final class AiService
{
    private readonly string $aiFile;

    public function __construct(
        private readonly JsonStore $store,
        private readonly SettingsStore $settings,
        private readonly HttpClient $http,
        private readonly ThemeManager $themes,
        private readonly PageIndex $index,
        private readonly NavigationService $navigation,
        string $storageDir,
    ) {
        $this->aiFile = rtrim($storageDir, '/') . '/ai.local.json';
    }

    /** @return array<string, mixed> */
    public function config(bool $redactKey = true): array
    {
        $saved = $this->store->read($this->aiFile, []);
        $key = (string) ($saved['api_key'] ?? '');
        return [
            'provider' => (string) ($saved['provider'] ?? 'anthropic'),
            'base_url' => (string) ($saved['base_url'] ?? ''),
            'has_key' => $key !== '',
            'api_key' => $redactKey ? '' : $key,
            'model_fast' => (string) ($saved['model_fast'] ?? 'claude-haiku-4-5'),
            'model_theme' => (string) ($saved['model_theme'] ?? 'claude-sonnet-4-5'),
        ];
    }

    /** @param array<string, mixed> $input */
    public function saveConfig(array $input): array
    {
        $existing = $this->store->read($this->aiFile, []);
        $provider = in_array($input['provider'] ?? 'anthropic', ['anthropic', 'openai'], true)
            ? (string) $input['provider']
            : 'anthropic';
        $baseUrl = rtrim(trim((string) ($input['base_url'] ?? '')), '/');
        if ($baseUrl !== '' && !preg_match('/^https?:\/\//i', $baseUrl)) {
            throw new InvalidArgumentException('Base URL must start with http:// or https://.');
        }

        $newKey = trim((string) ($input['api_key'] ?? ''));
        $clearKey = !empty($input['clear_key']);

        // Security: changing base_url or provider while leaving api_key blank MUST NOT reuse stored key!
        $endpointChanged = ($provider !== (string) ($existing['provider'] ?? 'anthropic'))
            || ($baseUrl !== (string) ($existing['base_url'] ?? ''));

        if ($clearKey) {
            $finalKey = '';
        } elseif ($newKey !== '') {
            $finalKey = $newKey;
        } elseif ($endpointChanged) {
            throw new InvalidArgumentException('Please re-enter your API key when changing the provider or endpoint URL.');
        } else {
            $finalKey = (string) ($existing['api_key'] ?? '');
        }

        $next = [
            'provider' => $provider,
            'base_url' => $baseUrl,
            'api_key' => $finalKey,
            'model_fast' => trim((string) ($input['model_fast'] ?? ($existing['model_fast'] ?? ''))),
            'model_theme' => trim((string) ($input['model_theme'] ?? ($existing['model_theme'] ?? ''))),
        ];
        $this->store->write($this->aiFile, $next);
        return $this->config(true);
    }

    /**
     * Fetch live available model IDs from Anthropic or OpenAI-compatible `/models`.
     *
     * @return list<string>
     */
    public function listModels(?string $providerOverride = null, ?string $baseUrlOverride = null, ?string $keyOverride = null): array
    {
        $cfg = $this->resolveCallCredentials($providerOverride, $baseUrlOverride, $keyOverride);
        $endpoint = $cfg['provider'] === 'anthropic'
            ? ($cfg['base_url'] . '/v1/models')
            : ($cfg['base_url'] . '/v1/models');

        $headers = $cfg['provider'] === 'anthropic'
            ? ['x-api-key' => $cfg['api_key'], 'anthropic-version' => '2023-06-01']
            : ['Authorization' => 'Bearer ' . $cfg['api_key']];

        $res = $this->http->request($endpoint, ['headers' => $headers, 'timeout' => 12]);
        if (!$res['ok']) {
            throw new RuntimeException('Model list request failed (' . $res['error'] . ').');
        }
        $json = json_decode($res['body'], true);
        $ids = [];
        foreach ((array) ($json['data'] ?? []) as $row) {
            if (is_array($row) && !empty($row['id'])) {
                $ids[] = (string) $row['id'];
            }
        }
        sort($ids);
        return $ids;
    }

    /** @return array{ok: bool, message: string, model: string} */
    public function testConnection(): array
    {
        $cfg = $this->resolveCallCredentials();
        $model = $cfg['model_fast'] ?: ($cfg['provider'] === 'anthropic' ? 'claude-haiku-4-5' : 'gpt-4o-mini');
        $reply = $this->complete($cfg, $model, 'Reply with exactly: OK', 16);
        return ['ok' => true, 'message' => 'Connected (' . trim($reply) . ')', 'model' => $model];
    }

    /**
     * Execute an `ai-theme` job (generate new theme OR revise an existing AI theme with feedback),
     * running ThemeChecks with one automatic repair round!
     *
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    public function tickThemeJob(array $job, float $deadline): array
    {
        $params = $job['params'];
        $mode = (string) ($params['mode'] ?? 'generate'); // 'generate' | 'revise'
        $themeName = trim((string) ($params['name'] ?? 'AI Studio Theme'));
        $brief = trim((string) ($params['brief'] ?? ''));
        $reviseThemeId = trim((string) ($params['theme_id'] ?? ''));

        $cfg = $this->resolveCallCredentials();
        $model = $cfg['model_theme'] ?: ($cfg['provider'] === 'anthropic' ? 'claude-sonnet-4-5' : 'gpt-4o');

        $job['phase'] = $mode === 'revise' ? 'Revising theme with AI…' : 'Designing theme with AI…';
        $job = JobRunner::appendLog($job, 'Calling ' . $cfg['provider'] . ' (' . $model . ')…');

        $siteContext = $this->buildSiteContext();
        $prompt = $mode === 'revise' && $reviseThemeId !== ''
            ? $this->buildRevisionPrompt($reviseThemeId, $brief, $siteContext)
            : $this->buildGenerationPrompt($themeName, $brief, $siteContext);

        $rawReply = $this->complete($cfg, $model, $prompt, 6000);
        $parsed = $this->parseThemeJsonReply($rawReply);

        $check = ThemeChecks::validate($parsed['site_css'], ['page' => $parsed['page_html']]);
        if (!$check['ok']) {
            $job = JobRunner::appendLog($job, 'Running 1 automatic repair round for: ' . implode(' ', $check['issues']));
            $repairPrompt = "Fix these validation issues in the WYSite theme JSON and return ONLY valid JSON with keys name, description, variables, site_css, page_html, blog_post_html, blog_index_html:\n- "
                . implode("\n- ", $check['issues'])
                . "\n\nCurrent JSON:\n" . json_encode($parsed, JSON_UNESCAPED_SLASHES);
            $repairedReply = $this->complete($cfg, $model, $repairPrompt, 6000);
            try {
                $parsed = $this->parseThemeJsonReply($repairedReply);
            } catch (\Throwable) {
                // Keep first valid parse if repair JSON was malformed
            }
        }

        $targetId = $mode === 'revise' && $reviseThemeId !== ''
            ? ThemeManager::normalizeThemeId($reviseThemeId)
            : ThemeManager::normalizeThemeId($themeName . '-' . substr(bin2hex(random_bytes(2)), 0, 4));

        $savedId = $this->themes->saveTheme($targetId, [
            'name' => $mode === 'revise' ? $this->themes->getTheme($targetId)['name'] : $themeName,
            'description' => (string) ($parsed['description'] ?? ('AI-designed theme: ' . mb_substr($brief, 0, 120))),
            'ai_generated' => true,
            'variables' => is_array($parsed['variables'] ?? null) ? $parsed['variables'] : [],
        ], $parsed['site_css'], [
            'page' => $parsed['page_html'],
            'blog-post' => $parsed['blog_post_html'] ?: ThemeManager::synthesizeBlogTemplate($parsed['page_html'], 'blog-post'),
            'blog-index' => $parsed['blog_index_html'] ?: ThemeManager::synthesizeBlogTemplate($parsed['page_html'], 'blog'),
        ], $mode === 'revise');

        $job['status'] = 'completed';
        $job['phase'] = 'Completed';
        $job['processed'] = 1;
        $job['total'] = 1;
        $job['stats'] = ['theme_id' => $savedId];
        $job['summary'] = ($mode === 'revise' ? 'Revised theme "' : 'Created AI theme "') . $savedId . '". Preview it under Themes before applying.';
        return JobRunner::appendLog($job, $job['summary']);
    }

    /** @return array<string, mixed> */
    private function buildSiteContext(): array
    {
        $menuItems = $this->navigation->parseMenuItems();
        return [
            'site_name' => (string) $this->settings->get('site_name', 'My Site'),
            'tagline' => (string) $this->settings->get('tagline', ''),
            'has_logo' => trim((string) $this->settings->get('logo', '')) !== '',
            'menu_items_count' => count($menuItems),
            'pages_count' => count($this->index->allPublicPages(false)),
            'posts_count' => count($this->index->listedBlogPosts()),
        ];
    }

    /** @param array<string, mixed> $ctx */
    private function buildGenerationPrompt(string $themeName, string $brief, array $ctx): string
    {
        $ctxJson = json_encode($ctx, JSON_UNESCAPED_SLASHES);
        return <<<PROMPT
Design a complete, clean, responsive WYSite static HTML theme named "{$themeName}".
Site context: {$ctxJson}
Design brief: {$brief}

Requirements:
1. Return ONLY a single valid JSON object (no markdown fences) with keys:
   "description" (string),
   "variables" (array of {name, label, type:"color", default:"#hex"}),
   "site_css" (string),
   "page_html" (string),
   "blog_post_html" (string),
   "blog_index_html" (string).
2. No inline JavaScript or event handlers (strict CSP). No external font imports required.
3. site_css MUST style .main-menu, .wysite-page-block, .blog-card, .pagination, include a responsive @media (max-width: 720px) block, and pass WCAG AA 4.5:1 body text contrast.
4. page_html MUST include {{TITLE}}, {{SITE_NAME}}, {{SITE_LANG}}, {{THEME_CSS_HREF}}, {{HEAD_META}}, {{SITE_LOGO}}, <!-- WYSITE:BEGIN name="main-menu" type="menu" label="Main Menu" -->{{MAIN_MENU}}<!-- WYSITE:END name="main-menu" -->, {{PAGE_CONTENT_BLOCK}}, {{FOOTER}}, and {{WYSITE_PUBLIC_BRIDGE}}.
5. blog_post_html MUST include {{DATE_HUMAN}}, {{AUTHOR}}, {{TAG_LINKS}}, and <!-- WYSITE:BEGIN name="blog-post-content" type="blog-post" label="Post Content" -->{{BLOG_POST_CONTENT}}<!-- WYSITE:END name="blog-post-content" -->.
6. blog_index_html MUST include <!-- WYSITE:BEGIN name="blog-index-content" type="blog" label="Blog Intro" -->{{BLOG_INDEX_CONTENT}}<!-- WYSITE:END name="blog-index-content" -->, {{BLOG_ITEMS}}, and {{PAGINATION}}.
PROMPT;
    }

    /** @param array<string, mixed> $ctx */
    private function buildRevisionPrompt(string $themeId, string $feedback, array $ctx): string
    {
        $dir = $this->themes->themeDir($themeId);
        $css = (string) @file_get_contents($dir . '/site.css');
        $pageHtml = (string) @file_get_contents($dir . '/page.html');
        return "Revise this existing WYSite theme according to this feedback: {$feedback}\n"
            . "Preserve all required WYSite tokens and markers. Return ONLY a valid JSON object with keys description, variables, site_css, page_html, blog_post_html, blog_index_html.\n\n"
            . "Current site.css:\n" . mb_substr($css, 0, 12000) . "\n\nCurrent page.html:\n" . mb_substr($pageHtml, 0, 8000);
    }

    /** @return array{description: string, variables: list<mixed>, site_css: string, page_html: string, blog_post_html: string, blog_index_html: string} */
    private function parseThemeJsonReply(string $raw): array
    {
        $clean = trim($raw);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/si', $clean, $m)) {
            $clean = $m[1];
        } elseif (($start = strpos($clean, '{')) !== false && ($end = strrpos($clean, '}')) !== false) {
            $clean = substr($clean, $start, $end - $start + 1);
        }
        $decoded = json_decode($clean, true);
        if (!is_array($decoded) || empty($decoded['site_css']) || empty($decoded['page_html'])) {
            throw new RuntimeException('AI response did not contain valid theme JSON (site_css + page_html).');
        }
        return [
            'description' => (string) ($decoded['description'] ?? ''),
            'variables' => is_array($decoded['variables'] ?? null) ? $decoded['variables'] : [],
            'site_css' => Sanitizer::css((string) $decoded['site_css'], ['*']),
            'page_html' => (string) $decoded['page_html'],
            'blog_post_html' => (string) ($decoded['blog_post_html'] ?? ''),
            'blog_index_html' => (string) ($decoded['blog_index_html'] ?? ''),
        ];
    }

    /** @param array{provider: string, base_url: string, api_key: string, model_fast: string, model_theme: string} $cfg */
    private function complete(array $cfg, string $model, string $prompt, int $maxTokens): string
    {
        if ($cfg['provider'] === 'anthropic') {
            $payload = json_encode([
                'model' => $model,
                'max_tokens' => $maxTokens,
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $res = $this->http->request($cfg['base_url'] . '/v1/messages', [
                'method' => 'POST',
                'headers' => [
                    'Content-Type' => 'application/json',
                    'x-api-key' => $cfg['api_key'],
                    'anthropic-version' => '2023-06-01',
                ],
                'body' => (string) $payload,
                'timeout' => 90,
            ]);
            if (!$res['ok']) {
                throw new RuntimeException('Anthropic API error: ' . ($res['error'] ?: substr($res['body'], 0, 200)));
            }
            $json = json_decode($res['body'], true);
            $text = '';
            foreach ((array) ($json['content'] ?? []) as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'text') {
                    $text .= (string) ($block['text'] ?? '');
                }
            }
            return $text;
        }

        // OpenAI / OpenAI-compatible
        $payload = json_encode([
            'model' => $model,
            'max_tokens' => $maxTokens,
            'messages' => [['role' => 'user', 'content' => $prompt]],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $res = $this->http->request($cfg['base_url'] . '/v1/chat/completions', [
            'method' => 'POST',
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $cfg['api_key'],
            ],
            'body' => (string) $payload,
            'timeout' => 90,
        ]);
        if (!$res['ok']) {
            throw new RuntimeException('AI API error: ' . ($res['error'] ?: substr($res['body'], 0, 200)));
        }
        $json = json_decode($res['body'], true);
        return (string) ($json['choices'][0]['message']['content'] ?? '');
    }

    /** @return array{provider: string, base_url: string, api_key: string, model_fast: string, model_theme: string} */
    private function resolveCallCredentials(?string $providerOverride = null, ?string $baseUrlOverride = null, ?string $keyOverride = null): array
    {
        $saved = $this->config(false);
        $provider = $providerOverride ?: $saved['provider'];
        $defaultBase = $provider === 'anthropic' ? 'https://api.anthropic.com' : 'https://api.openai.com';
        $savedBase = $saved['base_url'] ?: $defaultBase;
        $baseUrl = rtrim($baseUrlOverride !== null && $baseUrlOverride !== '' ? $baseUrlOverride : $savedBase, '/');

        if ($keyOverride !== null && trim($keyOverride) !== '') {
            $apiKey = trim($keyOverride);
        } elseif ($baseUrl !== $savedBase || $provider !== $saved['provider']) {
            throw new InvalidArgumentException('API key must be provided when testing a new endpoint URL.');
        } else {
            $apiKey = (string) $saved['api_key'];
        }

        if ($apiKey === '') {
            throw new RuntimeException('No AI API key configured. Add your key in Settings → AI.');
        }

        return [
            'provider' => $provider,
            'base_url' => $baseUrl,
            'api_key' => $apiKey,
            'model_fast' => (string) $saved['model_fast'],
            'model_theme' => (string) $saved['model_theme'],
        ];
    }
}
