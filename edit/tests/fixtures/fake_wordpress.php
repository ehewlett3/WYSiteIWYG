<?php
declare(strict_types=1);

namespace WYSiteIWYG\Tests;

/**
 * A fake WordPress site served through ExternalSiteImporter::setTransport().
 *
 *   $wp = fake_wordpress(['posts' => 40, 'pages' => 10]);
 *   $importer->setTransport($wp['transport']);
 *   $wp['routes']['example.com/wp-json/wp/v2/posts'] = ['application/json', '[]'];   // add routes later
 *
 * Options (all optional):
 *   host        'example.com'
 *   posts       number of posts (default 40), at /2023/05/post-N/ with ?p=N aliases
 *   pages       number of pages (default 10): /about/, /page-2/ ...
 *   blog_page   true: the site has a /blog/ page listing the posts (default true)
 *   srcset      entries in each post image's srcset, 1..5 (default 5)
 *   shortlinks  true: post bodies link to ?p=N shortlinks (default true)
 *   blocks      true: page bodies use WordPress block markup (columns, gallery, buttons, cover, ...) (default false)
 *   head_assets true: typical WordPress head, 2 stylesheets + 4 scripts (default true)
 *
 * Returns:
 *   routes     ArrayObject "host/path[?query]" => [content-type, body] | Closure(string $url, array $headers): array
 *              (a callable returns ['status'=>int,'headers'=>[...],'body'=>string]); mutable after creation
 *   transport  callable for setTransport(); reads $routes at call time
 *   log        ArrayObject of every requested URL
 *   url        'https://example.com/'
 *   counts     ['posts'=>, 'pages'=>]
 *
 * @param array<string, mixed> $options
 * @return array{routes:\ArrayObject, transport:callable, log:\ArrayObject, url:string, counts:array<string,int>}
 */
function fake_wordpress(array $options = []): array
{
    $host = (string) ($options['host'] ?? 'example.com');
    $posts = (int) ($options['posts'] ?? 40);
    $pages = (int) ($options['pages'] ?? 10);
    $blogPage = (bool) ($options['blog_page'] ?? true);
    $sizes = max(1, min(5, (int) ($options['srcset'] ?? 5)));
    $shortlinks = (bool) ($options['shortlinks'] ?? true);
    $headAssets = (bool) ($options['head_assets'] ?? true);
    $blocks = !empty($options['blocks'])
        ? '<div class="wp-block-columns"><div class="wp-block-column"><p>Left</p></div><div class="wp-block-column"><p class="has-text-align-center">Right</p></div></div>'
            . '<figure class="wp-block-gallery has-nested-images columns-3"><figure class="wp-block-image"><img src="x.jpg" alt=""><figcaption class="wp-element-caption">Cap</figcaption></figure></figure>'
            . '<div class="wp-block-buttons"><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="/about/">Go</a></div></div>'
            . '<div class="wp-block-cover"><div class="wp-block-cover__inner-container"><p>Cover</p></div></div>'
            . '<div class="wp-block-media-text"><div class="wp-block-media-text__content"><p>Media</p></div></div>'
            . '<figure class="wp-block-table"><table><tr><td>1</td></tr></table></figure><hr class="wp-block-separator">'
            . '<figure class="wp-block-embed is-type-video wp-embed-aspect-16-9 wp-has-aspect-ratio"><div class="wp-block-embed__wrapper"><iframe src="https://example.org/v"></iframe></div></figure>'
            . '<div class="special-area"><p>Only this</p></div>'
        : '';
    $site = 'https://' . $host;

    $menu = '<nav id="site-navigation" class="main-navigation"><ul id="primary-menu" class="menu"><li class="menu-item"><a href="' . $site . '/">Home</a></li><li class="menu-item"><a href="' . $site . '/about/">About</a></li><li class="menu-item"><a href="' . $site . '/blog/">Blog</a></li></ul></nav>';
    $head = static function (string $title, string $extra = '') use ($site, $headAssets): string {
        $h = '<!doctype html><html lang="en-US"><head><meta charset="utf-8"><title>' . $title . ' &#8211; Example Parish</title><meta property="og:site_name" content="Example Parish"><link rel="icon" href="' . $site . '/wp-content/uploads/2020/01/favicon.png">';
        if ($headAssets) {
            $h .= '<link rel="stylesheet" id="wp-block-library-css" href="' . $site . '/wp-includes/css/dist/block-library/style.min.css?ver=6.5" media="all">'
                . '<link rel="stylesheet" id="theme-css" href="' . $site . '/wp-content/themes/twentytwenty/style.css?ver=2.1" media="all">'
                . '<script src="' . $site . '/wp-includes/js/jquery/jquery.min.js?ver=3.7.1"></script>'
                . '<script src="' . $site . '/wp-includes/js/jquery/jquery-migrate.min.js?ver=3.4.1"></script>'
                . '<script src="' . $site . '/wp-content/themes/twentytwenty/assets/js/index.js?ver=2.1"></script>'
                . '<script src="' . $site . '/wp-content/plugins/contact-form-7/includes/js/index.js?ver=5.9"></script>';
        }
        return $h . '<link rel="https://api.w.org/" href="' . $site . '/wp-json/">' . $extra . '</head>';
    };
    $chrome = static fn(string $bodyClass, string $inner): string => '<body class="' . $bodyClass . '"><header id="site-header" class="header-footer-group"><div class="site-title"><a href="' . $site . '/">Example Parish</a></div><p class="site-description">Prayer and community</p><img class="custom-logo" src="' . $site . '/wp-content/uploads/2020/01/logo.png" srcset="' . $site . '/wp-content/uploads/2020/01/logo.png 400w, ' . $site . '/wp-content/uploads/2020/01/logo-300x100.png 300w">' . $menu . '</header>'
        . '<main id="site-content">' . $inner . '</main><aside id="secondary" class="widget-area"><h2>Archives</h2><ul><li>May 2023</li></ul></aside><footer id="site-footer"><p>&copy; Example Parish</p></footer></body></html>';
    // The first $sizes of these are listed in the srcset; src is always the first.
    $variants = array_slice(['-1024x683' => '1024w', '-300x200' => '300w', '-768x512' => '768w', '-1536x1024' => '1536w', '' => '2000w'], 0, $sizes, true);
    $img = static function (int $n) use ($site, $variants): string {
        $b = $site . '/wp-content/uploads/2023/05/photo-' . $n;
        $set = [];
        foreach ($variants as $suffix => $width) {
            $set[] = $b . $suffix . '.jpg ' . $width;
        }
        return '<figure class="wp-block-image size-large"><img src="' . $b . '-1024x683.jpg" srcset="' . implode(', ', $set) . '" sizes="(max-width: 1024px) 100vw, 1024px" class="wp-image-' . $n . '"></figure>';
    };

    $routes = new \ArrayObject();
    $postLinks = '';
    for ($i = 1; $i <= $posts; $i++) {
        $slug = 'post-' . $i;
        $date = '2023-05-' . sprintf('%02d', ($i % 28) + 1) . 'T10:00:00+00:00';
        $postLinks .= '<article class="post type-post"><h2 class="entry-title"><a href="' . $site . '/2023/05/' . $slug . '/">Post ' . $i . '</a></h2></article>';
        $page = $head('Post ' . $i, '<link rel="canonical" href="' . $site . '/2023/05/' . $slug . '/"><meta property="article:published_time" content="' . $date . '">')
            . $chrome('post-template-default single single-post postid-' . $i, '<article id="post-' . $i . '" class="post-' . $i . ' post type-post status-publish"><header class="entry-header"><h1 class="entry-title">Post ' . $i . '</h1><time class="entry-date published" datetime="' . $date . '">May</time></header><div class="entry-content">' . $img($i) . '<p>Unique body text for post number ' . $i . ' ' . str_repeat("lorem ipsum $i ", 40) . '</p><p>' . ($shortlinks ? '<a href="' . $site . '/?p=' . $i . '">shortlink</a> ' : '') . '<a href="' . $site . '/category/news/">News</a></p></div></article>');
        $routes[$host . '/2023/05/' . $slug . '/'] = ['text/html', $page];
        if ($shortlinks) {
            $routes[$host . '/?p=' . $i] = ['text/html', $page];
        }
        foreach (array_unique(array_merge(array_keys($variants), ['-1024x683'])) as $v) {
            $routes[$host . '/wp-content/uploads/2023/05/photo-' . $i . $v . '.jpg'] = ['image/jpeg', str_repeat(chr(65 + ($i % 26)), 2000) . $v . $i];
        }
    }
    $pageLinks = '';
    for ($i = 1; $i <= $pages; $i++) {
        $slug = $i === 1 ? 'about' : 'page-' . $i;
        $pageLinks .= '<a href="' . $site . '/' . $slug . '/">P' . $i . '</a> ';
        $routes[$host . '/' . $slug . '/'] = ['text/html', $head('Page ' . $i) . $chrome('page-template-default page page-id-' . (900 + $i), '<article class="page type-page"><header class="entry-header"><h1 class="entry-title">Page ' . $i . '</h1></header><div class="entry-content"><p>Page body ' . $i . ' ' . str_repeat("dolor sit $i ", 40) . '</p>' . $blocks . '</div></article>')];
    }
    $routes[$host . '/'] = ['text/html', $head('Home') . $chrome('home blog', '<div class="entry-content"><p>Welcome home</p>' . $pageLinks . '</div>' . $postLinks)];
    if ($blogPage) {
        $routes[$host . '/blog/'] = ['text/html', $head('Blog') . $chrome('blog', $postLinks)];
    }
    $routes[$host . '/category/news/'] = ['text/html', $head('News') . $chrome('archive category', $postLinks)];
    $themeBase = $host . '/wp-content/themes/twentytwenty/';
    $routes[$themeBase . 'style.css'] = ['text/css', ':root{--accent:#cd2653}body{font-family:"Inter",sans-serif;background:url(assets/images/bg.png)}@font-face{font-family:Inter;src:url(assets/fonts/inter.woff2)}'];
    $routes[$themeBase . 'assets/images/bg.png'] = ['image/png', 'PNGBG'];
    $routes[$themeBase . 'assets/fonts/inter.woff2'] = ['font/woff2', 'WOFF2DATA'];
    $routes[$host . '/wp-includes/css/dist/block-library/style.min.css'] = ['text/css', '.wp-block-image img{max-width:100%}'];
    foreach (['wp-includes/js/jquery/jquery.min.js', 'wp-includes/js/jquery/jquery-migrate.min.js', 'wp-content/themes/twentytwenty/assets/js/index.js', 'wp-content/plugins/contact-form-7/includes/js/index.js'] as $js) {
        $routes[$host . '/' . $js] = ['application/javascript', '/* ' . $js . ' */' . str_repeat('x', 5000)];
    }
    $routes[$host . '/wp-content/uploads/2020/01/logo.png'] = ['image/png', 'LOGO'];
    $routes[$host . '/wp-content/uploads/2020/01/favicon.png'] = ['image/png', 'FAVICON'];
    $routes[$host . '/wp-content/uploads/2020/01/logo-300x100.png'] = ['image/png', 'LOGO300'];

    $log = new \ArrayObject();
    $transport = static function (string $url, array $headers) use ($routes, $log): array {
        $log[] = $url;
        $p = parse_url($url);
        $h = (string) preg_replace('/^www\./', '', strtolower((string) ($p['host'] ?? '')));
        $path = rawurldecode((string) ($p['path'] ?? '/'));
        $q = (string) ($p['query'] ?? '');
        $r = $routes[$h . $path . ($q !== '' ? '?' . $q : '')] ?? ($routes[$h . $path] ?? null);
        if ($r === null) {
            return ['status' => 404, 'headers' => ['Content-Type' => 'text/html'], 'body' => 'missing'];
        }
        if ($r instanceof \Closure) {
            return $r($url, $headers);
        }
        return ['status' => 200, 'headers' => ['Content-Type' => $r[0]], 'body' => $r[1]];
    };

    return ['routes' => $routes, 'transport' => $transport, 'log' => $log, 'url' => $site . '/', 'counts' => ['posts' => $posts, 'pages' => $pages]];
}
