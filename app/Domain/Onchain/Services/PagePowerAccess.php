<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\PagePowerReadRepository;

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

    /** Strict scope choice: an unreadable validator is never another page kind. */
    public static function isValidatorPage(int $pageId): bool
    {
        return $pageId > 0 && isset(PagePowerReadRepository::validatorPageAuthors([$pageId])[$pageId]);
    }

    /**
     * Read afresh. A missing relationship denies; an unreadable relationship
     * or delegated settings refuses rather than selecting the defaults.
     *
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal
     */
    public static function read(int $pageId, int $actorId): ?PagePowerContext
    {
        if ($actorId <= 0 || $pageId <= 0) {
            return null;
        }
        $fact = PagePowerReadRepository::validatorPageFacts([$pageId])[$pageId] ?? null;
        if ($fact === null || !$fact['published'] || !ValidatorLinkTargetCheck::eligible($actorId)) {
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
        $ownerId = self::ownerId($owner);
        if ($ownerId === $actorId) {
            throw new RelationshipRefusal('unavailable', 503);
        }

        return new PagePowerContext($actorId, $pageId, $ownerId, $role, $place['reconfirmed'], $settings);
    }

    /**
     * Strict facts for ONE bounded list projection. They include the viewer
     * and all candidate authors; callers must never reuse them for a write.
     *
     * @param list<array{page_id:int,user_id:int}> $pairs
     * @return array{pages:array<int,int>,published_pages:array<int,int>,contexts:array<string,PagePowerContext|null>}
     * @throws RepositoryReadFailure
     * @throws RelationshipRefusal
     */
    public static function readForPairs(array $pairs): array
    {
        if (count($pairs) > PagePowerReadRepository::MAX_PAIRS) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Power projection exceeds its pair bound.');
        }
        $asked = [];
        $pageIds = [];
        $out = [];
        foreach ($pairs as $pair) {
            if ($pair['page_id'] <= 0 || $pair['user_id'] <= 0) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Power projection requires positive pairs.');
            }
            $key = $pair['page_id'] . ':' . $pair['user_id'];
            $asked[$key] = $pair;
            $pageIds[$pair['page_id']] = true;
            $out[$key] = null;
        }
        if (count($pageIds) > PagePowerReadRepository::MAX_PAGES) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Power projection exceeds its page bound.');
        }
        $pageFacts = PagePowerReadRepository::validatorPageFacts(array_keys($pageIds));
        $pages = [];
        $publishedPages = [];
        foreach ($pageFacts as $id => $fact) {
            $pages[$id] = $fact['author_id'];
            if ($fact['published']) {
                $publishedPages[$id] = $fact['author_id'];
            }
        }
        $validatorPairs = array_filter($asked, static fn (array $pair): bool => isset($publishedPages[$pair['page_id']]));
        if ($validatorPairs === []) {
            return ['pages' => $pages, 'published_pages' => $publishedPages, 'contexts' => $out];
        }
        $owners = ClaimRepository::resolveVerifiedOperatorForPagesStrict(array_keys($publishedPages));
        $ownerIds = [];
        foreach ($owners as $page => $owner) {
            $ownerIds[$page] = self::ownerId($owner);
        }
        $actors = array_values(array_unique(array_column($validatorPairs, 'user_id')));
        $eligible = ValidatorLinkTargetCheck::eligibleManyForPagePowersStrict($actors);
        if ($eligible === null) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Member authority eligibility is unavailable.');
        }
        $members = ClaimRepository::activeTeamMembershipsForPairsStrict(array_values($validatorPairs));
        $delegatedPairs = [];
        $settingsPages = [];
        foreach ($validatorPairs as $key => $pair) {
            $ownerId = $ownerIds[$pair['page_id']];
            if (($eligible[$pair['user_id']] ?? false) !== true) {
                continue;
            }
            if ($ownerId === $pair['user_id']) {
                $out[$key] = new PagePowerContext($pair['user_id'], $pair['page_id'], $ownerId, PageClaimRolePolicy::ROLE_OPERATOR, true, []);
            } elseif (isset($members[$key])) {
                $delegatedPairs[] = $pair;
                $settingsPages[$pair['page_id']] = true;
            }
        }
        if ($delegatedPairs === []) {
            return ['pages' => $pages, 'published_pages' => $publishedPages, 'contexts' => $out];
        }
        $settings = PageTeamSettings::readMany(array_keys($settingsPages));
        $visible = PageAccess::visiblePairs($delegatedPairs, $publishedPages);
        if ($settings === null || $visible === null) {
            throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Delegated power projection is unavailable.');
        }
        foreach ($delegatedPairs as $pair) {
            $key = $pair['page_id'] . ':' . $pair['user_id'];
            $member = $members[$key];
            $role = $member['role'];
            $grid = $settings[$pair['page_id']] ?? null;
            if ($grid === null) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Delegated power settings are unavailable.');
            }
            if (($visible[$key] ?? false) === true
                && ($role === PageClaimRolePolicy::ROLE_ADMINISTRATOR || $role === PageClaimRolePolicy::ROLE_REPRESENTATIVE)
            ) {
                $out[$key] = new PagePowerContext($pair['user_id'], $pair['page_id'], $ownerIds[$pair['page_id']], $role, $member['reconfirmed'], $grid);
            }
        }
        return ['pages' => $pages, 'published_pages' => $publishedPages, 'contexts' => $out];
    }

    /** @param array{state:string,user_id:int|null} $owner */
    private static function ownerId(array $owner): ?int
    {
        if ($owner['state'] === ClaimRepository::OPERATOR_AMBIGUOUS) {
            throw new RelationshipRefusal('ownership_unresolved', 409);
        }
        if ($owner['state'] === ClaimRepository::OPERATOR_UNCLAIMED && $owner['user_id'] === null) {
            return null;
        }
        if ($owner['state'] === ClaimRepository::OPERATOR_RESOLVED && $owner['user_id'] !== null && $owner['user_id'] > 0) {
            return $owner['user_id'];
        }
        throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Page ownership is unavailable.');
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
