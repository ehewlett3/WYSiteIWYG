<?php
declare(strict_types=1);

namespace WYSiteIWYG\Tests;

/*
 * The test runner require_once's every file in edit/src/, which hides a class the
 * real entry points never load (UI-1 found SiteIdentity missing from bootstrap.php).
 * Load bootstrap.php alone in a fresh PHP process and check that every class
 * declared in edit/src/*.php exists there. Router and Dashboard belong to the web
 * front controller (index.php loads them) and Migrate to cli.php.
 */
test('bootstrap.php loads every class in edit/src on its own', function (): void {
    $edit = dirname(__DIR__);
    $script = '$_SERVER["SCRIPT_NAME"] = "/edit/index.php"; $_SERVER["HTTP_HOST"] = "localhost";'
        . ' $app = require ' . var_export($edit . '/bootstrap.php', true) . ';'
        . ' $entryOnly = ["Router", "Dashboard", "Migrate", "Updater"];'
        . ' $missing = [];'
        . ' foreach (glob(' . var_export($edit . '/src/*.php', true) . ') as $file) {'
        . '   if (preg_match_all("/^(?:final |abstract )?(?:class|interface|trait|enum) (\\\\w+)/m", file_get_contents($file), $m)) {'
        . '     foreach ($m[1] as $name) { $fq = "WYSiteIWYG\\\\" . $name; if (!in_array($name, $entryOnly, true) && !class_exists($fq, false) && !interface_exists($fq, false) && !trait_exists($fq, false) && !enum_exists($fq, false)) { $missing[] = $name; } }'
        . '   }'
        . ' }'
        . ' echo json_encode($missing);';
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r ' . escapeshellarg($script) . ' 2>/dev/null');
    $missing = json_decode((string) $out, true);
    assert_true(is_array($missing), 'bootstrap subprocess produced no result: ' . var_export($out, true));
    assert_same([], $missing, 'classes not loaded by bootstrap.php');
});
