<?php
defined('WYSITE_APP') || exit;

return static function (WYSiteIWYG\Plugins\Registrar $r): void {
    $r->action('never', static fn() => null);
    throw new RuntimeException('broken on purpose');
};
