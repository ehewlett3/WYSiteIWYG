<?php
declare(strict_types=1);

/**
 * Shipped defaults only. Per-install runtime state lives in
 * edit/storage/state.local.json and edit/storage/site.local.json.
 */
return [
    'version' => '2.0.0',
    'default_theme' => 'editorial',
    'session_name' => 'wysite_sid',
    'session_idle_seconds' => 28800,
    'hint_cookie_name' => 'wysite_editor',
    'install_window_seconds' => 1800,
    'max_revisions_per_page' => 20,
    'max_backups' => 10,
    'max_upload_bytes' => 16 * 1024 * 1024,
    'default_import_budget_mb' => 2048,
    'min_free_disk_mb' => 256,
];
