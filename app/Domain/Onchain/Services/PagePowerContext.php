<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A live page-power read. The actor remains the authenticated member; the
 * resolved owner identifies the page's ownership, never an impersonated user.
 *
 * Instances belong to one decision, not to a cache or a later write.
 */
final class PagePowerContext
{
    /** @param array<mixed> $settings */
    public function __construct(
        public readonly int $actorId,
        public readonly int $pageId,
        public readonly ?int $ownerUserId,
        public readonly string $role,
        public readonly bool $reconfirmed,
        private readonly array $settings
    ) {
    }

    public function may(string $power): bool
    {
        return PageClaimRolePolicy::may($this->role, $power, $this->settings, $this->reconfirmed);
    }

    /**
     * The stored byline role; null identifies an owner-authored item.
     * @return 'administrator'|'representative'|null
     */
    public function postedRole(): ?string
    {
        return match ($this->role) {
            PageClaimRolePolicy::ROLE_ADMINISTRATOR => PageClaimRolePolicy::ROLE_ADMINISTRATOR,
            PageClaimRolePolicy::ROLE_REPRESENTATIVE => PageClaimRolePolicy::ROLE_REPRESENTATIVE,
            default => null,
        };
    }
}
