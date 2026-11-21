<?php
/*
 * Members include facade, for a separate PHP app on the same site (a wiki, a
 * forum…). It boots only what it needs (the members database, no editor, no
 * plugin system) and returns the Members API:
 *
 *   $members = require '/path/to/edit/plugins/members/include.php';
 *   $m = $members->current();            // ?Member: ->username ->groups ->name()
 *   if (!$m) { header('Location: ' . $members->loginUrl($_SERVER['REQUEST_URI'])); exit; }
 *   // or in one line:  $m = $members->require(['staff']);
 *
 * The site's base URL is worked out from the document root; set the constant
 * WYSITE_MEMBERS_BASE_URL (e.g. '/sub/') before requiring this file to override;
 * WYSITE_MEMBERS_EDIT_PATH overrides the edit/ folder (a symlinked plugin).
 */
defined('WYSITE_APP') || define('WYSITE_APP', true);

return (static function (): \WYSiteIWYG\PluginMembers\MembersApi {
    static $api = null;
    if ($api !== null) {
        return $api;
    }
    if (!extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('The Members include needs the PHP pdo_sqlite extension.');
    }
    foreach (['Migrator', 'Member', 'Runtime', 'Accounts', 'Sessions', 'MembersApi'] as $class) {
        require_once __DIR__ . '/src/' . $class . '.php';
    }

    $edit = defined('WYSITE_MEMBERS_EDIT_PATH') ? rtrim((string) WYSITE_MEMBERS_EDIT_PATH, '/') : dirname(__DIR__, 2);
    $root = dirname($edit);
    $base = defined('WYSITE_MEMBERS_BASE_URL') ? (string) WYSITE_MEMBERS_BASE_URL : '/';
    if (!defined('WYSITE_MEMBERS_BASE_URL')) {
        $docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $realRoot = realpath($root);
        if ($docRoot !== false && $realRoot !== false && $realRoot !== $docRoot && str_starts_with($realRoot, $docRoot . '/')) {
            $base = substr($realRoot, strlen($docRoot));
        }
    }

    $runtime = new \WYSiteIWYG\PluginMembers\Runtime(
        static function () use ($edit): PDO {
            $dir = $edit . '/storage/plugins/members';
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException('The Members storage folder is missing.');
            }
            $pdo = new PDO('sqlite:' . $dir . '/data.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA foreign_keys = ON');

            return $pdo;
        },
        $base,
        static function () use ($edit): array {
            $file = $edit . '/storage/users.local.php';
            $data = is_file($file) ? require $file : [];
            $editors = [];
            foreach ((is_array($data) ? ($data['users'] ?? []) : []) as $username => $user) {
                $editors[(string) $username] = !empty($user['is_admin']);
            }

            return $editors;
        },
    );
    $accounts = new \WYSiteIWYG\PluginMembers\Accounts($runtime);

    return $api = new \WYSiteIWYG\PluginMembers\MembersApi($accounts, new \WYSiteIWYG\PluginMembers\Sessions($runtime), $runtime);
})();
