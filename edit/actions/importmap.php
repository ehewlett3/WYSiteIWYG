<?php
declare(strict_types=1);

/**
 * Import map (THM-C): analyse imported pages, adjust regions, convert.
 *
 * PLG-0: route definitions for WYSiteIWYG\Router (see edit/src/Router.php for the
 * route keys). Handler bodies moved unchanged from the old edit/index.php; the
 * router has already enforced method, sign-in/admin and CSRF before they run.
 */

use WYSiteIWYG\Csrf;
use WYSiteIWYG\Filesystem;
use WYSiteIWYG\Flash;
use function WYSiteIWYG\h;
use function WYSiteIWYG\is_post;
use function WYSiteIWYG\json_response;
use function WYSiteIWYG\redirect;
use function WYSiteIWYG\request_data;

$routes = [];

$routes['import-analyze'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The analysis request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'repository' => $repository,
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'ai' => $ai,
            'appUrl' => $appUrl,
            'rootPath' => $rootPath,
        ] = $ctx;

        @set_time_limit(300);
        $importMap = new \WYSiteIWYG\ImportMap($rootPath, $app['editPath'], $repository, $generator, $externalImporter);
        $map = $importMap->analyze();
        $reviewed = 0;
        // THM-F: AI only reviews regions the comparison was unsure about.
        if ($ai->isConfigured('regions')) {
            foreach ($map['clusters'] as $cluster) {
                $kindRoles = $externalImporter->templateRoles($cluster['kind'] === 'home' ? 'home' : (string) $cluster['kind']);
                $unsure = array_filter($kindRoles, static fn(array $role): bool => (float) ($cluster['roles'][$role['id']]['confidence'] ?? 0) < 0.75);
                if ($unsure === []) {
                    continue;
                }
                try {
                    $html = $externalImporter->importedPageHtml((string) $cluster['representative']);
                    $suggestions = $ai->suggestRoles($html, (string) $cluster['kind'], array_values($unsure));
                    $dom = \WYSiteIWYG\HtmlDocument::parse($html);
                    foreach ($suggestions as $roleId => $path) {
                        $element = \WYSiteIWYG\HtmlDocument::elementAt($dom, $path);
                        if ($element !== null) {
                            $importMap->updateRole((string) $cluster['id'], (string) $roleId, \WYSiteIWYG\RegionSelector::generate($element), 'Suggested by AI because the page comparison was unsure.');
                            $reviewed++;
                        }
                    }
                } catch (Throwable $error) {
                    Flash::push('error', 'AI review skipped for layout ' . strtoupper((string) $cluster['id']) . ': ' . $error->getMessage());
                }
            }
        }
        Flash::push('success', 'Analysed ' . $map['pages_total'] . ' page(s): found ' . count($map['clusters']) . ' layout(s).' . ($reviewed > 0 ? ' AI reviewed ' . $reviewed . ' uncertain region(s).' : ''));
        redirect($appUrl . '/index.php?action=import-map');
    },
];

$routes['import-map-role'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'repository' => $repository,
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'appUrl' => $appUrl,
            'rootPath' => $rootPath,
        ] = $ctx;

        $importMap = new \WYSiteIWYG\ImportMap($rootPath, $app['editPath'], $repository, $generator, $externalImporter);
        $cluster = $importMap->updateRole((string) ($_POST['cluster'] ?? ''), (string) ($_POST['role'] ?? ''), (string) ($_POST['selector'] ?? ''));
        $info = $cluster['roles'][(string) ($_POST['role'] ?? '')];
        Flash::push('success', 'The selector matches exactly once on ' . (int) $info['matches']['1'] . ' of ' . count($cluster['pages']) . ' page(s).');
        redirect($appUrl . '/index.php?action=import-map');
    },
];

$routes['import-map-apply'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'repository' => $repository,
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'themes' => $themes,
            'appUrl' => $appUrl,
            'rootPath' => $rootPath,
            'backups' => $backups,
        ] = $ctx;

        @set_time_limit(900);
        $importMap = new \WYSiteIWYG\ImportMap($rootPath, $app['editPath'], $repository, $generator, $externalImporter);
        $backups->create('import-map');
        $messages = [];
        if (!empty($_POST['create_theme'])) {
            $name = trim((string) ($_POST['theme_name'] ?? '')) ?: 'Imported site';
            $newTheme = $app['themeImporter']->importFromPages($name, $importMap->themeSources(), [
                'rights_confirmed' => !empty($_POST['rights_confirmed']),
                'source_url' => implode(', ', $externalImporter->importedSourceHosts()),
            ]);
            $themes->setBuilderTheme($newTheme);
            $messages[] = 'Created the theme "' . $themes->getTheme($newTheme)['name'] . '".';
            if (!empty($_POST['apply_theme'])) {
                $generator->applyTheme($newTheme);
                $messages[] = 'Applied it to the site.';
            }
        }
        if (!empty($_POST['use_menu']) && ($menu = $importMap->menuHtml()) !== null) {
            $generator->syncMenu($generator->normalizeMenuHtml($menu));
            $messages[] = 'Set the imported menu as the site menu.';
        }
        if (!empty($_POST['convert_pages'])) {
            $converted = $importMap->convertPages(!empty($_POST['clean_markup']));
            $messages[] = 'Converted ' . $converted['converted'] . ' page(s)'
                . ($converted['skipped'] !== [] ? ', skipped ' . count($converted['skipped']) : '')
                . ($converted['failed'] !== [] ? ', ' . count($converted['failed']) . ' failed' : '') . '.';
            $reasons = array_count_values(array_values($converted['skipped_reasons'] ?? []));
            foreach (array_slice($reasons, 0, 5, true) as $reason => $count) {
                $messages[] = '- Skipped ' . $count . ': ' . $reason;
            }
            foreach (array_slice($converted['failed'], 0, 5) as $failure) {
                $messages[] = '- Failed: ' . $failure;
            }
            $attention = $converted['needs_attention'] ?? [];
            if ($attention !== []) {
                $messages[] = '- Needs attention (no layout matched, content picked automatically): '
                    . implode(', ', array_slice($attention, 0, 5)) . (count($attention) > 5 ? ' and ' . (count($attention) - 5) . ' more' : '');
            }
            foreach (array_slice($converted['tag_conflicts'] ?? [], 0, 3) as $conflict) {
                $messages[] = '- Tag page not built: ' . $conflict;
            }
        }
        Flash::push('success', implode("\n", $messages) ?: 'Nothing was selected.');
        redirect_to_view($appUrl, !empty($_POST['convert_pages']) ? 'dashboard' : 'themes');
    },
];

$routes['import-region-preview'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'repository' => $repository,
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'rootPath' => $rootPath,
            'siteBaseUrl' => $siteBaseUrl,
        ] = $ctx;

        $importMap = new \WYSiteIWYG\ImportMap($rootPath, $app['editPath'], $repository, $generator, $externalImporter);
        $cluster = $importMap->cluster((string) ($_GET['cluster'] ?? ''));
        $pagePath = (string) ($_GET['page'] ?? '');
        if (!in_array($pagePath, $cluster['pages'], true)) {
            throw new RuntimeException('That page is not in this layout group.');
        }
        \WYSiteIWYG\send_csp('preview');
        $nonce = \WYSiteIWYG\csp_nonce();
        $html = \WYSiteIWYG\strip_active_content($externalImporter->importedPageHtml($pagePath));
        $html = preg_replace('#\s*<base\b[^>]*>#i', '', $html) ?? $html;
        $roles = [];
        foreach ($cluster['roles'] as $role => $info) {
            $roles[$role] = (string) ($info['selector'] ?? '');
        }
        $inject = '<base href="' . h($siteBaseUrl) . '"><style>[data-wysite-role]{outline:3px solid #d9480f!important;outline-offset:2px;position:relative}[data-wysite-role]::before{content:attr(data-wysite-role);position:absolute;z-index:99999;top:-1.6em;left:0;background:#d9480f;color:#fff;font:600 12px/1.6 system-ui,sans-serif;padding:0 6px;border-radius:3px}</style>'
            . '<script nonce="' . h($nonce) . '">document.addEventListener("DOMContentLoaded",function(){var r=' . json_encode($roles, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';Object.keys(r).forEach(function(k){try{document.querySelectorAll(r[k]).forEach(function(e){e.setAttribute("data-wysite-role",k)})}catch(x){}})});</script>';
        echo preg_match('#<head\b[^>]*>#i', $html) === 1 ? (preg_replace('#(<head\b[^>]*>)#i', '$1' . $inject, $html, 1) ?? $html) : $inject . $html;
        return;
    },
];

$routes['import-map'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'auth' => $auth,
            'repository' => $repository,
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'themes' => $themes,
            'ai' => $ai,
            'appUrl' => $appUrl,
            'rootPath' => $rootPath,
            'siteBaseUrl' => $siteBaseUrl,
            'siteTitle' => $siteTitle,
            'installToken' => $installToken,
            'revisions' => $revisions,
            'settings' => $settings,
            'systemCheck' => $systemCheck,
            'siteReport' => $siteReport,
            'backups' => $backups,
            'action' => $action,
            'hashSummary' => $hashSummary,
            'user' => $user,
        ] = $ctx;

        $map = (new \WYSiteIWYG\ImportMap($rootPath, $app['editPath'], $repository, $generator, $externalImporter))->load();
        ob_start();
        include dirname(__DIR__) . '/views/import-map.php';
        layout('Import map', (string) ob_get_clean(), $appUrl, $siteTitle, $user);
        return;
    },
];

// THM-1: save the site identity found on the imported pages to Site settings.
$routes['import-map-identity'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'rejectMessage' => 'The request was rejected.',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'repository' => $repository,
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'settings' => $settings,
            'appUrl' => $appUrl,
            'rootPath' => $rootPath,
        ] = $ctx;

        $importMap = new \WYSiteIWYG\ImportMap($rootPath, $app['editPath'], $repository, $generator, $externalImporter);
        $fields = array_values(array_filter((array) ($_POST['identity'] ?? []), 'is_string'));
        $result = $importMap->applyIdentity($settings, $fields);
        $saved = array_keys(array_filter($result, static fn(string $r): bool => $r === 'saved'));
        $kept = array_keys(array_filter($result, static fn(string $r): bool => $r === 'kept'));
        Flash::push('success', ($saved !== [] ? 'Saved to Site settings: ' . implode(', ', array_map(static fn(string $f): string => str_replace('_', ' ', $f), $saved)) . '.' : 'Nothing was saved.')
            . ($kept !== [] ? ' Kept your own value for: ' . implode(', ', array_map(static fn(string $f): string => str_replace('_', ' ', $f), $kept)) . '.' : ''));
        redirect($appUrl . '/index.php?action=import-map');
    },
];

// THM-2: pick the content region on one page. The page is shown with the click-to-pick
// script; the pick is saved by import-map-override into overrides[path].
$routes['import-map-pick'] = [
    'methods' => ['GET'],
    'auth' => 'admin',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'repository' => $repository,
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'appUrl' => $appUrl,
            'rootPath' => $rootPath,
            'siteBaseUrl' => $siteBaseUrl,
        ] = $ctx;

        $importMap = new \WYSiteIWYG\ImportMap($rootPath, $app['editPath'], $repository, $generator, $externalImporter);
        $cluster = $importMap->cluster((string) ($_GET['cluster'] ?? ''));
        $pagePath = (string) ($_GET['page'] ?? '');
        if (!in_array($pagePath, $cluster['pages'], true)) {
            throw new RuntimeException('That page is not in this layout group.');
        }
        \WYSiteIWYG\send_csp('preview');
        $nonce = \WYSiteIWYG\csp_nonce();
        $html = \WYSiteIWYG\strip_active_content($externalImporter->importedPageHtml($pagePath));
        $html = preg_replace('#\s*<base\b[^>]*>#i', '', $html) ?? $html;
        $context = [
            'url' => $appUrl . '/index.php?action=import-map-override',
            'back' => $appUrl . '/index.php?action=import-map',
            'csrfToken' => Csrf::token(),
            'cluster' => (string) $cluster['id'],
            'page' => $pagePath,
        ];
        $inject = '<base href="' . h($siteBaseUrl) . '"><style>.wysite-pick-hover{outline:3px solid #d9480f!important;outline-offset:2px;cursor:pointer}#wysite-pick-bar{position:fixed;z-index:2147483647;left:0;right:0;bottom:0;background:#1f2933;color:#fff;font:600 14px/1.5 system-ui,sans-serif;padding:10px 16px}</style>'
            . '<script nonce="' . h($nonce) . '">document.addEventListener("DOMContentLoaded",function(){var c=' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';var bar=document.createElement("div");bar.id="wysite-pick-bar";bar.textContent="Click the part of this page that is its content. Nothing is saved until you click.";document.body.appendChild(bar);var last=null;function ok(t){return t&&t.nodeType===1&&!bar.contains(t)&&t.tagName!=="HTML"&&t.tagName!=="BODY"}document.addEventListener("mousemove",function(e){var t=e.target;if(t===last)return;if(last)last.classList.remove("wysite-pick-hover");last=ok(t)?t:null;if(last)last.classList.add("wysite-pick-hover")},true);function path(el){var p=[];while(el&&el.nodeType===1){var tag=el.tagName.toLowerCase(),i=1,s=el.previousElementSibling;while(s){if(s.tagName.toLowerCase()===tag&&s!==bar)i++;s=s.previousElementSibling}p.unshift({tag:tag,index:i});if(tag==="html")break;el=el.parentElement}return p}document.addEventListener("click",function(e){var t=e.target;if(!ok(t))return;e.preventDefault();e.stopPropagation();if(last)last.classList.remove("wysite-pick-hover");bar.textContent="Saving...";fetch(c.url,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json",Accept:"application/json"},body:JSON.stringify({csrfToken:c.csrfToken,cluster:c.cluster,page:c.page,path:path(t)})}).then(function(r){return r.json().then(function(j){return{ok:r.ok&&j.ok!==false,j:j}})}).then(function(x){if(x.ok){bar.textContent="Saved. Going back to the Import map...";location.href=c.back}else{bar.textContent=x.j.message||"That choice could not be saved. Click another part."}}).catch(function(){bar.textContent="Saving failed. Try again."})},true)});</script>';
        echo preg_match('#<head\b[^>]*>#i', $html) === 1 ? (preg_replace('#(<head\b[^>]*>)#i', '$1' . $inject, $html, 1) ?? $html) : $inject . $html;
        return;
    },
];

$routes['import-map-override'] = [
    'methods' => ['POST'],
    'auth' => 'admin',
    'response' => 'json',
    'handler' => static function (array $ctx): void {
        [
            'app' => $app,
            'repository' => $repository,
            'generator' => $generator,
            'externalImporter' => $externalImporter,
            'rootPath' => $rootPath,
        ] = $ctx;

        $data = \WYSiteIWYG\request_data();
        $importMap = new \WYSiteIWYG\ImportMap($rootPath, $app['editPath'], $repository, $generator, $externalImporter);
        try {
            $page = (string) ($data['page'] ?? '');
            $dom = \WYSiteIWYG\HtmlDocument::parse(\WYSiteIWYG\strip_active_content($externalImporter->importedPageHtml($page)));
            $element = is_array($data['path'] ?? null) ? \WYSiteIWYG\HtmlDocument::elementAt($dom, $data['path']) : null;
            if ($element === null) {
                throw new RuntimeException('That part of the page could not be found. Pick it again.');
            }
            $selector = \WYSiteIWYG\RegionSelector::generate($element);
            $importMap->setOverride((string) ($data['cluster'] ?? ''), $page, $selector);
        } catch (RuntimeException $error) {
            json_response(['ok' => false, 'message' => $error->getMessage()], 400);
        }
        json_response(['ok' => true, 'selector' => $selector]);
    },
];

return $routes;
