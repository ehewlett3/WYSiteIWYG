<?php
declare(strict_types=1);

namespace WYSiteIWYG;

/**
 * THM-1: read a site's identity (name, tagline, language, logo, favicon) from the
 * pages of an imported site. Feed every page to observe(); result() returns the
 * most common value per field with the evidence it came from. Only counts and a
 * few short strings are kept, so any number of pages can be streamed.
 */
final class SiteIdentity
{
    private const MAX_TITLES = 60;

    private int $pages = 0;
    /** @var string[] */
    private array $titles = [];
    /** @var array<string, array<string, int>> field => value => pages */
    private array $votes = [];

    public function observe(\DOMDocument $dom): void
    {
        $this->pages++;
        $xpath = new \DOMXPath($dom);
        $vote = function (string $field, string $value): void {
            $value = trim((string) preg_replace('/\s+/u', ' ', $value));
            if ($value !== '') {
                $this->votes[$field][$value] = ($this->votes[$field][$value] ?? 0) + 1;
            }
        };

        $html = $dom->documentElement;
        if ($html instanceof \DOMElement) {
            $vote('language', $html->getAttribute('lang'));
        }
        $og = $xpath->query('//meta[@property="og:site_name"]/@content')->item(0);
        $vote('og', $og?->nodeValue ?? '');
        $title = $xpath->query('//head/title')->item(0);
        if ($title !== null && count($this->titles) < self::MAX_TITLES) {
            $this->titles[] = trim((string) preg_replace('/\s+/u', ' ', $title->textContent));
        }
        $vote('title_element', $this->firstText($xpath, ['site-title', 'site-name', 'site__title', 'logo-text', 'navbar-brand']));
        $vote('tagline', $this->firstText($xpath, ['site-description', 'site-tagline', 'tagline', 'site__description']));

        $logo = $xpath->query('//img[contains(concat(" ", normalize-space(@class), " "), " custom-logo ")]/@src | //img[contains(concat(" ", normalize-space(@class), " "), " site-logo ")]/@src')->item(0)
            ?? $xpath->query('//header//img/@src')->item(0);
        $vote('logo', $logo?->nodeValue ?? '');
        $icon = $xpath->query('//link[contains(concat(" ", normalize-space(@rel), " "), " icon ") or @rel="shortcut icon"]/@href')->item(0);
        $vote('favicon', $icon?->nodeValue ?? '');
    }

    /**
     * @return array<string, array{value:string, source:string}> only the fields that were found
     */
    public function result(): array
    {
        $out = [];
        $name = $this->top('og');
        $source = 'og:site_name';
        if ($name === '') {
            $name = $this->commonTitlePart();
            $source = 'the part of the page titles every page shares';
        }
        if ($name === '') {
            $name = $this->top('title_element');
            $source = 'the site title in the page header';
        }
        if ($name !== '') {
            $out['site_name'] = ['value' => $name, 'source' => $source];
        }
        if (($tagline = $this->top('tagline')) !== '') {
            $out['tagline'] = ['value' => $tagline, 'source' => 'the site description in the page header'];
        }
        if (($lang = $this->top('language')) !== '') {
            $out['language'] = ['value' => $lang, 'source' => '<html lang>'];
        }
        if (($logo = $this->sitePath($this->top('logo'))) !== '') {
            $out['logo'] = ['value' => $logo, 'source' => 'the logo image in the header'];
        }
        if (($icon = $this->sitePath($this->top('favicon'))) !== '') {
            $out['favicon'] = ['value' => $icon, 'source' => 'the page icon link'];
        }

        return $out;
    }

    /** Text of the first element whose class list contains one of $classes. */
    private function firstText(\DOMXPath $xpath, array $classes): string
    {
        foreach ($classes as $class) {
            $node = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]')->item(0);
            if ($node !== null) {
                $text = trim((string) preg_replace('/\s+/u', ' ', $node->textContent));
                if ($text !== '' && strlen($text) <= 120) {
                    return $text;
                }
            }
        }

        return '';
    }

    private function top(string $field): string
    {
        $values = $this->votes[$field] ?? [];
        if ($values === []) {
            return '';
        }
        arsort($values);

        return (string) array_key_first($values);
    }

    /** The first or last segment of the titles that at least 60% of them share. */
    private function commonTitlePart(): string
    {
        $n = count($this->titles);
        if ($n < 2) {
            return '';
        }
        $counts = [];
        foreach ($this->titles as $title) {
            $parts = preg_split('/\s+[|\x{2013}\x{2014}\x{00B7}\x{00BB}-]\s+/u', $title) ?: [];
            if (count($parts) < 2) {
                continue;
            }
            foreach (array_unique([trim((string) end($parts)), trim((string) $parts[0])]) as $part) {
                $counts[$part] = ($counts[$part] ?? 0) + 1;
            }
        }
        arsort($counts);
        $best = (string) array_key_first($counts);

        return $best !== '' && $counts[$best] >= max(2, (int) ceil($n * 0.6)) ? $best : '';
    }

    /** A site-relative assets/ path from an imported (already localized) URL, or ''. */
    private function sitePath(string $url): string
    {
        $url = (string) preg_replace('/[?#].*$/', '', trim($url));
        $url = ltrim((string) preg_replace('#^(\./)+#', '', $url), '/');

        return preg_match('#^assets/[A-Za-z0-9._/-]+$#', $url) === 1 && !str_contains($url, '..') ? $url : '';
    }
}
