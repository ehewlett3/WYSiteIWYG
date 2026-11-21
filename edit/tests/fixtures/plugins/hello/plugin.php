<?php
defined('WYSITE_APP') || exit;

use WYSiteIWYG\Plugins\EmbedContext;
use WYSiteIWYG\Plugins\EmbedOutput;
use WYSiteIWYG\Plugins\EmbedRenderer;
use WYSiteIWYG\Plugins\PluginContext;
use WYSiteIWYG\Plugins\PublicContext;
use WYSiteIWYG\Plugins\Registrar;
use WYSiteIWYG\Plugins\Request;
use WYSiteIWYG\Plugins\Response;

/*
 * Test fixture: one of everything in the Registrar v1 API. Classes are
 * anonymous so copies of this plugin in several scratch sites can load in one
 * test process.
 */
return static function (Registrar $r): void {
    $r->settings([
        ['key' => 'greeting', 'label' => 'Greeting', 'type' => 'text', 'default' => 'Hello'],
        ['key' => 'loud', 'label' => 'Shout', 'type' => 'checkbox', 'default' => false],
        ['key' => 'size', 'label' => 'Size', 'type' => 'select', 'options' => ['s' => 'Small', 'l' => 'Large'], 'default' => 's'],
        ['key' => 'count', 'label' => 'Count', 'type' => 'number', 'default' => 3],
    ]);

    $r->adminPage('greetings', 'Greetings', static fn(PluginContext $ctx): string => '<section class="wysite-panel"><h2>'
        . htmlspecialchars((string) $ctx->settings()->get('greeting')) . '</h2>' . $ctx->csrfField() . '</section>', ['nav' => true, 'scripts' => ['admin.js']]);

    $r->action('greet', static fn(PluginContext $ctx): array => ['ok' => true, 'greeting' => $ctx->settings()->get('greeting')], ['response' => 'json']);
    $r->action('wave', static function (PluginContext $ctx): void {
        $ctx->storage()->writeJson('waved', ['by' => $ctx->user()['username'] ?? '']);
    });

    $r->embed('hello', new class implements EmbedRenderer {
        public function render(array $attrs, EmbedContext $ctx): EmbedOutput
        {
            if (isset($attrs['data-fail'])) {
                throw new RuntimeException('asked to fail');
            }
            $greeting = (string) ($ctx->plugin?->settings()->get('greeting') ?? 'Hello');

            return new EmbedOutput(
                '<p class="hello-embed">' . htmlspecialchars($greeting . ', ' . $attrs['id']) . '</p><img src="' . htmlspecialchars($ctx->url('assets/uploads/hello.png')) . '" alt="">',
                ['hello.css'],
                ['hello.js']
            );
        }
    }, ['label' => 'Hello box', 'insertable' => true, 'editPage' => 'greetings', 'items' => static fn(PluginContext $ctx): array => [['id' => 'world', 'label' => 'World']]]);

    $r->schedule('tick', static function (PluginContext $ctx): void {
        $count = (int) $ctx->storage()->readJson('ticks', 0);
        $ctx->storage()->writeJson('ticks', $count + 1);
    }, 3600);

    $r->on('page.saved', static function (array $payload, PluginContext $ctx): void {
        $saved = (array) $ctx->storage()->readJson('saved', []);
        $saved[] = $payload['path'];
        $ctx->storage()->writeJson('saved', $saved);
    });
    $r->on('plugin.enabled', static function (array $payload, PluginContext $ctx): void {
        $ctx->storage()->writeJson('enabled-event', $payload);
    });

    $r->mediaReferences(static fn(PluginContext $ctx): array => ['assets/uploads/hello-gallery.jpg']);

    $r->service('hello', new class {
        public function greet(string $name): string
        {
            return 'Hello, ' . $name;
        }
    });

    $r->publicRoute('hello', static function (Request $req, PublicContext $ctx): Response {
        return match ($req->path()) {
            '/' => $ctx->page('Hello page', '<p class="hello-public">Hi there</p><form method="post" action="' . htmlspecialchars($ctx->url('sign')) . '">' . $ctx->csrfField() . '<button>Sign</button></form>'),
            '/json' => $ctx->json(['path' => $req->path()]),
            '/sign' => $req->isPost() ? Response::text('signed') : $ctx->notFound(),
            default => $ctx->notFound(),
        };
    });
};
