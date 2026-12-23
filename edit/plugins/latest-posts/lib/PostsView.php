<?php
declare(strict_types=1);

namespace WYSitePlugins\LatestPosts;

use DateTimeImmutable;
use DateTimeZone;

/** Renders feed items as the `.wysite-latest` cards. public/posts.css gives them a plain layout that themes can restyle. */
final class PostsView
{
    /**
     * The posts to show, in order.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    public static function pick(array $items, int $count, bool $audioOnly): array
    {
        if ($audioOnly) {
            $items = array_filter($items, static fn(array $i): bool => ($i['audio'] ?? '') !== '');
        }
        return array_slice(array_values($items), 0, $count);
    }

    /**
     * @param list<array<string, mixed>> $items already picked
     * @param array{link_text: string, player: bool, tz: DateTimeZone} $opts
     */
    public static function render(array $items, array $opts): string
    {
        $html = '<ul class="wysite-latest">';
        foreach ($items as $i) {
            $url = self::e((string) $i['url']);
            $html .= '<li class="wysite-latest__item"><article class="wysite-latest__card">';
            if ((int) $i['at'] > 0) {
                $d = (new DateTimeImmutable('@' . (int) $i['at']))->setTimezone($opts['tz']);
                $html .= '<time class="wysite-latest__date" datetime="' . $d->format('Y-m-d') . '">' . $d->format('F j, Y') . '</time>';
            }
            $html .= '<h3 class="wysite-latest__title"><a href="' . $url . '">' . self::e((string) $i['title']) . '</a></h3>';
            if ((string) $i['summary'] !== '') {
                $html .= '<p class="wysite-latest__summary">' . self::e((string) $i['summary']) . '</p>';
            }
            if ($opts['player'] && (string) $i['audio'] !== '') {
                // preload="none": nothing is downloaded until someone presses play.
                $html .= '<audio class="wysite-latest__audio" controls preload="none" src="' . self::e((string) $i['audio']) . '"></audio>';
            }
            if ($opts['link_text'] !== '') {
                $html .= '<a class="wysite-latest__more" href="' . $url . '">' . self::e($opts['link_text']) . '</a>';
            }
            $html .= '</article></li>';
        }
        return $html . '</ul>';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
