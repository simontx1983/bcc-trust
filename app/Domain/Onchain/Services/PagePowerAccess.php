<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Compose the existing live relationship and pure power policy for validator
 * tools. This does not change who owns a page or confer ownership powers.
 */
final class PagePowerAccess
{
    private const LOCK_WAIT_SECONDS = 5;

    /**
     * Read afresh. A missing relationship denies; an unreadable relationship
     * or delegated settings refuses rather than selecting the defaults.
     *
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal
     */
    public static function read(int $pageId, int $actorId): ?PagePowerContext
    {
        if ($actorId <= 0 || $pageId <= 0
            || !ValidatorPageOperatorAuthority::isValidatorPage($pageId)
            || !ValidatorLinkTargetCheck::eligible($actorId)
        ) {
            return null;
        }

        $place = ValidatorTeamService::placeOnPage($actorId, $pageId);
        $role = $place['role'];
        if ($role === PageClaimRolePolicy::ROLE_OPERATOR) {
            return new PagePowerContext($actorId, $pageId, $actorId, $role, true, []);
        }
        if ($role !== PageClaimRolePolicy::ROLE_ADMINISTRATOR && $role !== PageClaimRolePolicy::ROLE_REPRESENTATIVE) {
            return null;
        }
        if (!PageAccess::viewerMaySeeId($pageId, $actorId, false)) {
            return null;
        }

        $settings = PageTeamSettings::read($pageId);
        if ($settings === null) {
            throw new RelationshipRefusal('unavailable', 503);
        }

        // placeOnPage owns the role decision. The separate strict resolution
        // supplies ownership context only; it never promotes a team member.
        $owner = ClaimRepository::resolveVerifiedOperatorForPageStrict($pageId);
        if ($owner['state'] === ClaimRepository::OPERATOR_AMBIGUOUS) {
            throw new RelationshipRefusal('ownership_unresolved', 409);
        }
        $ownerId = $owner['state'] === ClaimRepository::OPERATOR_RESOLVED ? $owner['user_id'] : null;
        if ($ownerId === $actorId) {
            throw new RelationshipRefusal('unavailable', 503);
        }

        return new PagePowerContext($actorId, $pageId, $ownerId, $role, $place['reconfirmed'], $settings);
    }

    /** Safe projection for a control; an unavailable read never grants it. */
    public static function allowed(int $pageId, int $actorId, string $power): bool
    {
        try {
            return self::read($pageId, $actorId)?->may($power) === true;
        } catch (RepositoryReadFailure|RelationshipRefusal) {
            return false;
        }
    }

    /**
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal
     */
    public static function requirePower(int $pageId, int $actorId, string $power): PagePowerContext
    {
        $context = self::read($pageId, $actorId);
        if ($context === null || !$context->may($power)) {
            throw new RelationshipRefusal('forbidden', 403);
        }

        return $context;
    }

    /**
     * Serialize a tool write with the page's owner/team changes, then re-read
     * authority inside that lock. This takes no transaction or relationship-log
     * lock. A caller must never acquire the relationship-log lock in $write.
     * Review slot locks come AFTER this page lock; callbacks run before release.
     *
     * @template T
     * @param callable(PagePowerContext): T $write
     * @return T
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal
     */
    public static function write(int $pageId, int $actorId, string $power, callable $write): mixed
    {
        if ($pageId <= 0 || $actorId <= 0) {
            throw new RelationshipRefusal('forbidden', 403);
        }
        $lock = 'bcc_claim:page:' . $pageId . ':operator';
        if (!AdvisoryLock::acquire($lock, self::LOCK_WAIT_SECONDS)) {
            throw new RelationshipRefusal('busy', 503);
        }
        try {
            return $write(self::requirePower($pageId, $actorId, $power));
        } finally {
            AdvisoryLock::release($lock);
        }
    }
}
