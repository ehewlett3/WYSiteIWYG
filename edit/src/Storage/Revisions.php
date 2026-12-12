<?php
declare(strict_types=1);

namespace WYSite\Storage;

use InvalidArgumentException;

/**
 * Per-page revision history stored under edit/storage/revisions/<rel-path>/ with 0600 permissions.
 * Includes a memory-bounded line diff (never exceeds PHP memory_limit on large pages).
 */
final class Revisions
{
    private readonly string $revisionsDir;

    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
        string $storageDir,
        private readonly int $maxPerPage = 20,
    ) {
        $this->revisionsDir = rtrim($storageDir, '/') . '/revisions';
    }

    /** @var (\Closure(string): ?string)|null absolute path => member-area key ("@area/page.html") */
    private ?\Closure $areaKeyForAbs = null;

    /** Member-area pages (PA-4) keep revisions too, under "area__<id>/…" in WYSite's private storage. */
    public function setAreaKeys(\Closure $areaKeyForAbs): void
    {
        $this->areaKeyForAbs = $areaKeyForAbs;
    }

    public function snapshot(string $absPath, string $contents): ?string
    {
        $rel = $this->relativeForRevision($absPath);
        if ($rel === null) {
            return null;
        }
        $dir = $this->dirForRelative($rel);
        $this->fs->ensureDirectory($dir, true);

        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $target = $dir . '/' . $id . '.html';
        $this->fs->atomicWrite($target, $contents, 0600, true);
        $this->prune($dir);
        return $id;
    }

    /** @return list<array{id: string, created_at: string, size: int}> */
    public function listFor(string $pageKey): array
    {
        $rel = $this->paths->normalizePageKey($pageKey);
        $rel = str_starts_with($rel, '@') ? 'area__' . substr($rel, 1) : $rel;
        $dir = $this->dirForRelative(str_replace(':', '__', $rel));
        if (!is_dir($dir)) {
            return [];
        }
        $files = glob($dir . '/*.html') ?: [];
        rsort($files, SORT_STRING);
        $out = [];
        foreach ($files as $file) {
            $id = basename($file, '.html');
            $out[] = [
                'id' => $id,
                'created_at' => $this->formatIdTimestamp($id, @filemtime($file) ?: 0),
                'size' => (int) (@filesize($file) ?: 0),
            ];
        }
        return $out;
    }

    public function read(string $pageKey, string $id): string
    {
        if (!preg_match('/^[0-9]{8}-[0-9]{6}-[a-f0-9]{6}$/', $id)) {
            throw new InvalidArgumentException('Invalid revision id.');
        }
        $rel = $this->paths->normalizePageKey($pageKey);
        $rel = str_starts_with($rel, '@') ? 'area__' . substr($rel, 1) : $rel;
        $file = $this->dirForRelative(str_replace(':', '__', $rel)) . '/' . $id . '.html';
        if (!is_file($file)) {
            throw new InvalidArgumentException('Revision not found.');
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw)) {
            throw new InvalidArgumentException('Unable to read revision.');
        }
        return $raw;
    }

    /**
     * Memory-bounded line diff between old and new strings.
     *
     * @return list<array{type: 'ctx'|'add'|'del', line: string}>
     */
    public static function diffLines(string $old, string $new, int $maxLinesForLcs = 600): array
    {
        $a = preg_split("/\r\n|\n|\r/", $old) ?: [];
        $b = preg_split("/\r\n|\n|\r/", $new) ?: [];

        // Strip common prefix and suffix first to drastically shrink LCS table
        $prefix = 0;
        $n = count($a);
        $m = count($b);
        while ($prefix < $n && $prefix < $m && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }
        $suffix = 0;
        while ($suffix < ($n - $prefix) && $suffix < ($m - $prefix) && $a[$n - 1 - $suffix] === $b[$m - 1 - $suffix]) {
            $suffix++;
        }

        $result = [];
        for ($i = 0; $i < $prefix; $i++) {
            $result[] = ['type' => 'ctx', 'line' => $a[$i]];
        }

        $midA = array_slice($a, $prefix, $n - $prefix - $suffix);
        $midB = array_slice($b, $prefix, $m - $prefix - $suffix);
        $la = count($midA);
        $lb = count($midB);

        if ($la === 0 && $lb === 0) {
            // Identical
        } elseif ($la <= $maxLinesForLcs && $lb <= $maxLinesForLcs) {
            // Flat 1D integer DP table (much lower memory than nested arrays)
            $cols = $lb + 1;
            $dp = array_fill(0, ($la + 1) * $cols, 0);
            for ($i = $la - 1; $i >= 0; $i--) {
                $rowOff = $i * $cols;
                $nextOff = ($i + 1) * $cols;
                for ($j = $lb - 1; $j >= 0; $j--) {
                    if ($midA[$i] === $midB[$j]) {
                        $dp[$rowOff + $j] = $dp[$nextOff + $j + 1] + 1;
                    } else {
                        $down = $dp[$nextOff + $j];
                        $right = $dp[$rowOff + $j + 1];
                        $dp[$rowOff + $j] = $down >= $right ? $down : $right;
                    }
                }
            }
            $i = 0;
            $j = 0;
            while ($i < $la && $j < $lb) {
                if ($midA[$i] === $midB[$j]) {
                    $result[] = ['type' => 'ctx', 'line' => $midA[$i]];
                    $i++;
                    $j++;
                } elseif ($dp[($i + 1) * $cols + $j] >= $dp[$i * $cols + $j + 1]) {
                    $result[] = ['type' => 'del', 'line' => $midA[$i]];
                    $i++;
                } else {
                    $result[] = ['type' => 'add', 'line' => $midB[$j]];
                    $j++;
                }
            }
            while ($i < $la) {
                $result[] = ['type' => 'del', 'line' => $midA[$i++]];
            }
            while ($j < $lb) {
                $result[] = ['type' => 'add', 'line' => $midB[$j++]];
            }
        } else {
            // Fast fallback for huge diffs: emit removed then added without O(N*M) RAM blowup
            foreach ($midA as $line) {
                $result[] = ['type' => 'del', 'line' => $line];
            }
            foreach ($midB as $line) {
                $result[] = ['type' => 'add', 'line' => $line];
            }
        }

        for ($i = $n - $suffix; $i < $n; $i++) {
            $result[] = ['type' => 'ctx', 'line' => $a[$i]];
        }

        return $result;
    }

    private function relativeForRevision(string $absPath): ?string
    {
        $norm = str_replace('\\', '/', $absPath);
        $root = $this->paths->rootPath() . '/';
        $drafts = $this->paths->draftsDir() . '/';

        if (str_starts_with($norm, $drafts)) {
            return 'draft__' . substr($norm, strlen($drafts));
        }
        if (str_starts_with($norm, $root) && !str_starts_with($norm, $this->paths->editPath() . '/')) {
            return substr($norm, strlen($root));
        }
        $areaKey = $this->areaKeyForAbs !== null ? ($this->areaKeyForAbs)($norm) : null;
        return $areaKey !== null ? 'area__' . substr($areaKey, 1) : null;
    }

    private function dirForRelative(string $rel): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._\/-]/', '_', $rel) ?? 'page';
        return $this->revisionsDir . '/' . ltrim($safe, '/');
    }

    private function prune(string $dir): void
    {
        $files = glob($dir . '/*.html') ?: [];
        if (count($files) <= $this->maxPerPage) {
            return;
        }
        rsort($files, SORT_STRING);
        foreach (array_slice($files, $this->maxPerPage) as $old) {
            @unlink($old);
        }
    }

    private function formatIdTimestamp(string $id, int $mtime): string
    {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})-(\d{2})(\d{2})(\d{2})-/', $id, $m)) {
            return "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]} UTC";
        }
        return $mtime > 0 ? gmdate('Y-m-d H:i:s', $mtime) . ' UTC' : $id;
    }
}
