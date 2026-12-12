<?php
declare(strict_types=1);

namespace WYSite\Controllers;

use WYSite\App;
use WYSite\Http\Flash;
use WYSite\Http\Request;
use WYSite\Http\Response;
use WYSite\Http\Router;
use WYSite\Security\PageLocks;

/**
 * Settings → Locks (LCK-3). Admins add and remove lock rules; unlocking goes through a warning.
 * Editors may view the locks but not change them.
 */
final class LocksController
{
    /** How strict a level is, for telling a lock from an unlock. */
    private const STRENGTH = ['none' => 0, 'layout' => 1, 'full' => 2];

    public static function register(Router $router, App $app): void
    {
        $locksTab = static fn(string $extra = ''): string => $app->appUrl() . '/index.php?action=settings&tab=locks' . $extra;

        // Add or change a rule. A rule weaker than what governs that path today is an unlock: it needs the
        // warning's confirmation (and the typed path for folders, the whole site and full locks).
        $router->add('locks-set', static function (Request $req, ?array $user) use ($app, $locksTab): Response {
            $back = $locksTab();
            try {
                $path = PageLocks::normalizePath($req->inputString('path'));
                $level = $req->inputString('level');
                $note = $req->inputString('note');
                $locks = $app->pageLocks();
                $current = self::governingLevel($app, $path);
                if ((self::STRENGTH[$level] ?? -1) < (self::STRENGTH[$current] ?? 0)) {
                    self::assertUnlockConfirmed($req, $path, $current);
                }
                $rule = $locks->set($path, $level, $note, (string) $user['username']);
                $app->audit()->record((string) $user['username'], 'lock-set', PageLocks::describePath($path), [
                    'path' => $path, 'level' => $level, 'previous' => $current, 'note' => $rule['note'],
                ], $req->clientIp());
                Flash::success(ucfirst(PageLocks::describePath($path)) . ' now has a "' . $level . '" rule.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
                $page = trim($req->inputString('return_page'));
                if ($page !== '') {
                    $back = $locksTab('&page=' . rawurlencode($page));
                }
            }
            return Response::redirect($back);
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);

        // Remove a rule. Removing anything that relaxes a lock is an unlock (warning + confirmation).
        $router->add('locks-remove', static function (Request $req, ?array $user) use ($app, $locksTab): Response {
            $back = $locksTab();
            try {
                $path = PageLocks::normalizePath($req->inputString('path'));
                $locks = $app->pageLocks();
                $rule = $locks->ruleAt($path);
                if ($rule === null) {
                    throw new \RuntimeException('There is no rule for ' . PageLocks::describePath($path) . '.');
                }
                $after = self::levelWithout($app, $path);
                if ((self::STRENGTH[$after] ?? 0) < (self::STRENGTH[$rule['level']] ?? 0)) {
                    self::assertUnlockConfirmed($req, $path, (string) $rule['level']);
                }
                $locks->remove($path);
                $app->audit()->record((string) $user['username'], 'lock-remove', PageLocks::describePath($path), [
                    'path' => $path, 'level' => $rule['level'], 'now' => $after,
                ], $req->clientIp());
                Flash::success('Removed the rule for ' . PageLocks::describePath($path) . '.');
            } catch (\Throwable $e) {
                Flash::error($e->getMessage());
            }
            return Response::redirect($back);
        }, ['methods' => ['POST'], 'auth' => 'admin', 'csrf' => true]);
    }

    /** The data Settings → Locks shows. @return array<string, mixed> */
    public static function viewData(App $app, Request $req): array
    {
        $locks = $app->pageLocks();
        $keys = array_values(array_map(static fn(array $p): string => (string) $p['key'], $app->pageIndex()->all(false)));
        $rules = [];
        foreach ($locks->rules() as $r) {
            $r['coverage'] = $locks->coverage($r['path'], $keys);
            $rules[] = $r;
        }
        $page = trim($req->queryString('page'));
        $focus = null;
        if ($page !== '') {
            $rule = $locks->ruleFor($page);
            $focus = [
                'page' => $page,
                'rule' => $rule,
                'coverage' => $rule !== null ? $locks->coverage((string) $rule['path'], $keys) : null,
            ];
        }
        return ['lock_rules' => $rules, 'lock_focus' => $focus, 'lock_page_keys' => $keys];
    }

    /** What unlocking a level makes possible, for the warning. */
    public static function unlockEffect(string $level): string
    {
        return match ($level) {
            'full' => 'Pages it covers can be edited, moved, deleted and rebuilt again, and bulk tools and imports will change them.',
            'layout' => 'Pages it covers can be adopted into the theme (their own layout replaced) and overwritten by imports.',
            default => 'Nothing changes.',
        };
    }

    /** The level that governs a path today (its own rule, else the nearest above it). */
    private static function governingLevel(App $app, string $path): string
    {
        $probe = $path === '' ? '.site-probe.html' : (str_ends_with($path, '/') ? $path . '.probe.html' : $path);
        return $app->pageLocks()->levelFor($probe);
    }

    /** The level a path would have if its own rule were removed. */
    private static function levelWithout(App $app, string $path): string
    {
        $locks = $app->pageLocks();
        $best = 'none';
        $bestLen = -1;
        foreach ($locks->rules() as $r) {
            $p = (string) $r['path'];
            if ($p === $path) {
                continue;
            }
            $covers = $p === '' ? !str_starts_with($path, '@') : (str_ends_with($p, '/') && str_starts_with($path, $p));
            if ($covers && strlen($p) > $bestLen) {
                $best = (string) $r['level'];
                $bestLen = strlen($p);
            }
        }
        return $best;
    }

    /**
     * An unlock needs the warning's checkbox; unlocking a folder, the whole site or a full lock also needs the
     * path typed out ("site" for the whole site).
     */
    private static function assertUnlockConfirmed(Request $req, string $path, string $level): void
    {
        if (!$req->inputBool('confirm_unlock', false)) {
            throw new \RuntimeException('Unlocking needs confirmation: tick "I understand" in the warning.');
        }
        $needsTyping = $path === '' || str_ends_with($path, '/') || $level === 'full';
        if ($needsTyping) {
            $expected = $path === '' ? 'site' : $path;
            if (trim($req->inputString('confirm_path')) !== $expected) {
                throw new \RuntimeException('To unlock ' . PageLocks::describePath($path) . ', type "' . $expected . '" to confirm.');
            }
        }
    }
}
