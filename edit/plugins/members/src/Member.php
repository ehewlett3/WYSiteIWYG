<?php
declare(strict_types=1);

namespace WYSiteIWYG\PluginMembers;

defined('WYSITE_APP') || exit;

/** A visitor account as other code sees it. */
final class Member
{
    /** @param string[] $groups group names, resolved live */
    public function __construct(
        public readonly int $id,
        public readonly string $username,
        public readonly string $email,
        public readonly string $displayName,
        public readonly string $status,
        public readonly string $source,
        public readonly array $groups,
        public readonly bool $isAdmin = false,
        public readonly string $createdAt = '',
        public readonly ?string $lastLoginAt = null,
    ) {
    }

    public function name(): string
    {
        return $this->displayName !== '' ? $this->displayName : $this->username;
    }

    public function inGroup(string $group): bool
    {
        return in_array(strtolower($group), array_map('strtolower', $this->groups), true);
    }
}
