<?php
declare(strict_types=1);

namespace WYSite\Security;

use RuntimeException;

/**
 * Thrown when a page lock blocks an operation. The message names the rule and how to unlock it.
 */
final class LockedException extends RuntimeException
{
    private const VERBS = [
        'edit' => 'edited',
        'adopt-theme' => 'adopted into the theme',
        'adopt-in-place' => 'adopted',
        'import-overwrite' => 'overwritten by an import',
        'move' => 'moved',
        'delete' => 'deleted',
        'bulk' => 'changed by a bulk tool',
        'plugin' => 'changed by a plugin',
        'shared-sync' => 'updated with shared blocks',
        'rebuild' => 'rebuilt from the theme',
    ];

    /** @param array<string, mixed> $rule */
    public function __construct(
        public readonly string $pageKey,
        public readonly string $op,
        public readonly array $rule,
    ) {
        $level = (string) ($rule['level'] ?? '');
        $where = PageLocks::describePath((string) ($rule['path'] ?? ''));
        $note = trim((string) ($rule['note'] ?? ''));
        parent::__construct(sprintf(
            'LOCKED: %s can\'t be %s: %s has a %s lock%s. An administrator can unlock it under Settings → Locks.',
            $pageKey,
            self::VERBS[$op] ?? $op,
            $where,
            $level,
            $note !== '' ? ' ("' . $note . '")' : ''
        ));
    }
}
