<?php
declare(strict_types=1);

namespace WYSite\Import;

use WYSite\Content\PageIndex;
use WYSite\Security\PageLocks;
use WYSite\Storage\SettingsStore;

/**
 * IMP-R: Import is for setting a site up. Once an import has finished (or an admin marks it done), Import is
 * "retired": it stays reachable from Tools, but starting another import (or a bulk adoption) needs a warning
 * and a typed confirmation, on the web and in the CLI.
 */
final class ImportRetirement
{
    /** What an admin types to confirm an import (or bulk adoption) on a retired site. */
    public const CONFIRM_WORD = 'import';

    public const IMPORT_JOB_TYPES = ['crawl', 'wp-api', 'wxr'];

    public function __construct(
        private readonly SettingsStore $settings,
        private readonly PageIndex $index,
        private readonly PageLocks $locks,
    ) {}

    /** ISO-8601 time the import was retired, or '' while Import is still in its first-use state. */
    public function retiredAt(): string
    {
        return (string) $this->settings->stateGet('site_imported_at', '');
    }

    public function isRetired(): bool
    {
        return $this->retiredAt() !== '';
    }

    /** How it was retired: "job <id>" or "marked done by <user>". */
    public function retiredHow(): string
    {
        return (string) $this->settings->stateGet('site_imported_how', '');
    }

    /** Short date for labels: "Import (used 2026-12-12)". */
    public function retiredDate(): string
    {
        return substr($this->retiredAt(), 0, 10);
    }

    public function markDone(string $how): void
    {
        if ($this->isRetired()) {
            return;
        }
        $this->settings->stateSave(['site_imported_at' => gmdate('c'), 'site_imported_how' => $how]);
    }

    /**
     * Job observer: the first completed import (crawl, WordPress REST/mirror, WXR) retires Import. Theme-sampling
     * crawls (into a private sample folder) don't count.
     *
     * @param array<string, mixed> $job
     */
    public function onJobTick(array $job): void
    {
        if (($job['status'] ?? '') !== 'completed' || !in_array((string) ($job['type'] ?? ''), self::IMPORT_JOB_TYPES, true)) {
            return;
        }
        if (isset($job['params']['sample_dir'])) {
            return;
        }
        $this->markDone('job ' . (string) ($job['id'] ?? ''));
    }

    public function confirmed(string $typed): bool
    {
        return strtolower(trim($typed)) === self::CONFIRM_WORD;
    }

    /**
     * What another import could do to this site, for the warning.
     *
     * @return array{pages: int, could_overwrite: int, locked: int}
     */
    public function preflight(bool $overwrite): array
    {
        $pages = 0;
        $locked = 0;
        foreach ($this->index->allPublicPages(false) as $p) {
            $pages++;
            if (!$this->locks->allows((string) $p['key'], 'import-overwrite')) {
                $locked++;
            }
        }
        return [
            'pages' => $pages,
            'could_overwrite' => $overwrite ? $pages - $locked : 0,
            'locked' => $locked,
        ];
    }

    /** The warning, as one paragraph (dashboard and CLI). */
    public function warning(string $source, string $mode, bool $overwrite): string
    {
        $pf = $this->preflight($overwrite);
        return sprintf(
            'This site\'s import was already used (%s). Importing again from %s (%s, overwrite %s) %s %d locked page(s) will be skipped.',
            $this->retiredDate() !== '' ? $this->retiredDate() : 'earlier',
            $source !== '' ? $source : 'the given source',
            $mode,
            $overwrite ? 'on' : 'off',
            $overwrite
                ? sprintf('could replace up to %d of the site\'s %d existing page(s).', $pf['could_overwrite'], $pf['pages'])
                : sprintf('adds pages but leaves the site\'s %d existing page(s) as they are.', $pf['pages']),
            $pf['locked']
        );
    }
}
