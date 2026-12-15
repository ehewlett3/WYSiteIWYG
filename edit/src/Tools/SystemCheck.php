<?php
declare(strict_types=1);

namespace WYSite\Tools;

use WYSite\Storage\Filesystem;
use WYSite\Storage\SitePath;

/**
 * Environment preflight checks, shared-group permission check, and live HTTP exposure probe
 * (detecting Nginx/Caddy servers that ignore .htaccess and accidentally expose edit/storage/).
 */
final class SystemCheck
{
    public function __construct(
        private readonly Filesystem $fs,
        private readonly SitePath $paths,
    ) {}

    /**
     * @return array{ok: bool, checks: list<array{id: string, label: string, status: 'pass'|'warn'|'fail', detail: string}>}
     */
    public function run(?string $appBaseAbsoluteUrl = null): array
    {
        $checks = [];

        // 1. PHP Version (>= 8.2)
        $phpOk = version_compare(PHP_VERSION, '8.2.0', '>=');
        $checks[] = [
            'id' => 'php_version',
            'label' => 'PHP version',
            'status' => $phpOk ? 'pass' : 'fail',
            'detail' => PHP_VERSION . ($phpOk ? ' (8.2+ supported)' : ' — PHP 8.2 or newer is required'),
        ];

        // 2. Required extensions
        foreach (['dom' => 'HTML parsing (ext-dom)', 'json' => 'JSON state (ext-json)', 'mbstring' => 'UTF-8 text (ext-mbstring)'] as $ext => $label) {
            $ok = extension_loaded($ext);
            $checks[] = [
                'id' => 'ext_' . $ext,
                'label' => $label,
                'status' => $ok ? 'pass' : 'fail',
                'detail' => $ok ? 'Loaded' : 'Missing required PHP extension: ' . $ext,
            ];
        }

        // 3. Recommended extensions
        foreach (['curl' => 'Parallel site importing (ext-curl)', 'fileinfo' => 'Upload MIME detection (ext-fileinfo)', 'zip' => 'Backups & theme ZIPs (ext-zip)', 'gd' => 'Gallery thumbnails (ext-gd)'] as $ext => $label) {
            $ok = extension_loaded($ext);
            $checks[] = [
                'id' => 'ext_' . $ext,
                'label' => $label,
                'status' => $ok ? 'pass' : 'warn',
                'detail' => $ok ? 'Loaded' : 'Optional extension not installed (' . $ext . ')',
            ];
        }

        // 4. Writable directories
        $root = $this->paths->rootPath();
        $edit = $this->paths->editPath();
        $dirs = [
            'Site web root' => $root,
            'edit/storage/' => $edit . '/storage',
            'edit/templates/' => $edit . '/templates',
            'edit/themes/' => $edit . '/themes',
        ];
        foreach ($dirs as $label => $dir) {
            $writable = is_dir($dir) && is_writable($dir);
            $checks[] = [
                'id' => 'dir_' . preg_replace('/[^a-z0-9]/', '_', strtolower($label)),
                'label' => 'Writable: ' . $label,
                'status' => $writable ? 'pass' : 'fail',
                'detail' => $writable ? 'Writable' : 'PHP cannot write to ' . $label . '. Check ownership/permissions.',
            ];
        }

        // 5. Shared-group setgid directory check
        $rootPerms = @fileperms($root);
        if (is_int($rootPerms) && ($rootPerms & 02000) !== 0 && ($rootPerms & 00020) !== 0) {
            $newFileMode = $this->fs->publicFileMode();
            $groupWritable = ($newFileMode & 00020) !== 0;
            $checks[] = [
                'id' => 'shared_group',
                'label' => 'Shared-group file mode',
                'status' => $groupWritable ? 'pass' : 'warn',
                'detail' => $groupWritable
                    ? sprintf('New files inherit group-writable mode (0%o)', $newFileMode)
                    : sprintf('Site folder is setgid group-writable, but PHP umask creates 0%o files. Set UMask=0002 or WYSITE_FILE_MODE=0664.', $newFileMode),
            ];
        }

        // 6. Optional HTTP check: verify edit/storage/ is NOT publicly readable!
        if ($appBaseAbsoluteUrl !== null && $appBaseAbsoluteUrl !== '') {
            // A server may deny dotfiles everywhere while still serving private JSON.
            $probeUrl = rtrim($appBaseAbsoluteUrl, '/') . '/storage/probe.json';
            $status = is_file($edit . '/storage/probe.json') ? self::probeHttpStatus($probeUrl) : 0;
            if ($status >= 200 && $status < 300) {
                $checks[] = [
                    'id' => 'storage_exposure',
                    'label' => 'Storage directory protection',
                    'status' => 'fail',
                    'detail' => 'CRITICAL: edit/storage/ is publicly readable over HTTP! Add deny rules in your nginx/Caddy/Apache config immediately.',
                ];
            } elseif ($status === 403 || $status === 404) {
                $checks[] = [
                    'id' => 'storage_exposure',
                    'label' => 'Storage directory protection',
                    'status' => 'pass',
                    'detail' => 'Blocked over HTTP (HTTP ' . $status . ')',
                ];
            } else {
                $checks[] = [
                    'id' => 'storage_exposure',
                    'label' => 'Storage directory protection',
                    'status' => 'warn',
                    'detail' => 'Could not confirm protection. Check that edit/storage/probe.json returns 403 or 404.',
                ];
            }
        }

        $hasFail = false;
        foreach ($checks as $c) {
            if ($c['status'] === 'fail') {
                $hasFail = true;
                break;
            }
        }

        return ['ok' => !$hasFail, 'checks' => $checks];
    }

    public static function probeHttpStatus(string $url): int
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_NOBODY => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 3,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            return $code;
        }
        $ctx = stream_context_create(['http' => ['method' => 'HEAD', 'timeout' => 3, 'follow_location' => 0, 'ignore_errors' => true]]);
        @file_get_contents($url, false, $ctx);
        $headers = $http_response_header ?? [];
        foreach ($headers as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m)) {
                return (int) $m[1];
            }
        }
        return 0;
    }
}
