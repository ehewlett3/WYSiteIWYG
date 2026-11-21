<?php
declare(strict_types=1);

namespace WYSiteIWYG\Plugins;

use InvalidArgumentException;

/**
 * PLG-2: an embed render. $css and $js are paths inside the plugin's public/
 * folder (published to <site>/assets/plugins/<id>/); each is added once to the
 * page <head> as a stylesheet link or a deferred script.
 */
final class EmbedOutput
{
    /** @var string[] */
    public readonly array $css;
    /** @var string[] */
    public readonly array $js;

    /**
     * @param string[] $css
     * @param string[] $js
     */
    public function __construct(public readonly string $html, array $css = [], array $js = [])
    {
        $this->css = self::paths($css, 'css');
        $this->js = self::paths($js, 'js');
    }

    /** @return string[] */
    private static function paths(array $files, string $extension): array
    {
        $out = [];
        foreach ($files as $file) {
            $file = ltrim((string) $file, '/');
            if (preg_match('#^[A-Za-z0-9_-][A-Za-z0-9_.-]*(?:/[A-Za-z0-9_-][A-Za-z0-9_.-]*)*\.' . $extension . '$#', $file) !== 1 || str_contains($file, '..')) {
                throw new InvalidArgumentException('Invalid embed asset "' . $file . '".');
            }
            $out[] = $file;
        }

        return array_values(array_unique($out));
    }
}
