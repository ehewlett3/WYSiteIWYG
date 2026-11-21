<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

use Closure;
use PDO;

/**
 * What the Members classes need from their host: a database, the site base URL
 * and the editor accounts. The plugin builds one from its PluginContext; the
 * include facade builds one from file paths, without booting the editor.
 */
final class Runtime
{
    private ?PDO $pdo = null;

    /**
     * @param Closure(): PDO $openDb
     * @param Closure(): array<string, bool> $editors username => is_admin of every editor account
     */
    public function __construct(
        private Closure $openDb,
        private Closure|string $baseUrl,
        private Closure $editors,
        private ?Closure $clock = null,
    ) {
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $pdo = ($this->openDb)();
            Migrator::run($pdo, dirname(__DIR__) . '/migrations');
            $this->pdo = $pdo;
        }

        return $this->pdo;
    }

    /** Site base URL path with a slash at both ends ("/" or "/sub/"). */
    public function baseUrl(): string
    {
        $base = $this->baseUrl instanceof Closure ? (string) ($this->baseUrl)() : $this->baseUrl;
        $trimmed = trim($base, '/');

        return $trimmed === '' ? '/' : '/' . $trimmed . '/';
    }

    /** @return array<string, bool> lowercase username => is_admin of every editor account */
    public function editors(): array
    {
        return array_change_key_case(($this->editors)(), CASE_LOWER);
    }

    /**
     * The role of the editor account with exactly this name (editor names are
     * case-sensitive: "Boss" and "boss" can be two accounts), null when none.
     */
    public function editorIsAdmin(string $username): ?bool
    {
        $editors = ($this->editors)();

        return array_key_exists($username, $editors) ? (bool) $editors[$username] : null;
    }

    public function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }
}
