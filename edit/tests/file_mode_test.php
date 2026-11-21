<?php
declare(strict_types=1);

use WYSiteIWYG\Filesystem;
use function WYSiteIWYG\Tests\assert_same;
use function WYSiteIWYG\Tests\scratch_dir;
use function WYSiteIWYG\Tests\test;

test('REVIEW-d: atomicWrite keeps the mode of the file it rewrites', function (): void {
    $dir = scratch_dir();
    foreach ([0664, 0600] as $mode) {
        $file = $dir . '/page-' . decoct($mode) . '.html';
        file_put_contents($file, 'old');
        chmod($file, $mode);
        Filesystem::atomicWrite($file, 'new');
        clearstatcache();
        assert_same(decoct($mode), decoct(fileperms($file) & 0777));
        assert_same('new', file_get_contents($file));
    }
    $fresh = $dir . '/fresh.html';
    Filesystem::atomicWrite($fresh, 'x');
    clearstatcache();
    assert_same('644', decoct(fileperms($fresh) & 0777));
    $explicit = $dir . '/page-664.html';
    Filesystem::atomicWrite($explicit, 'y', 0640);
    clearstatcache();
    assert_same('640', decoct(fileperms($explicit) & 0777));
});
