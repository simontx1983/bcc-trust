<?php
/**
 * ViewerCardService — the small "me": what the site shows of the signed-in
 * member on every page (picture, name, handle, tier, rank).
 *
 * Built once, used by GET /me/badges and GET /me/greeting, so the header, the
 * side menu and Home never need the member's whole profile for it, and the two
 * answers can't disagree. Every value comes from the same source as the
 * member's own profile (UserViewService::getUser() for oneself).
 *
 * Only ever for the viewer themselves: the name is the one the member sees of
 * themselves, also when they hide it from others.
 *
 *   - picture, name, handle: read on EVERY call, so a change shows at once.
 *     They come from the user row and meta WordPress has already loaded and
 *     from bcc-core's cached avatar URL, which a new picture busts.
 *   - tier and rank: remembered for STANDING_TTL_SECONDS, because the bell is
 *     polled. NULL means "could not be read", never a made-up "Neutral" or
 *     "New Member", and is not remembered.
 *
 * @package BCC\Trust\Core\Services
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\PeepSo\PeepSoMediaCache;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Support\PublicIdentity;
use BCC\Trust\Core\Support\ReputationTierMap;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Rank\Services\RankStateService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type Standing array{reputation_tier: string|null, reputation_tier_label: string|null, rank_label: string|null}
 * @phpstan-type ViewerCard array{
 *     user_id: int,
 *     handle: string,
 *     display_name: string,
 *     avatar_url: string,
 *     reputation_tier: string|null,
 *     reputation_tier_label: string|null,
 *     rank_label: string|null
 * }
 */
final class ViewerCardService
{
    private const CACHE_GROUP = 'bcc_viewer_card';

    /** As long as the bell's counts (BadgesService). */
    private const STANDING_TTL_SECONDS = 30;

    public function __construct(
        private readonly ReputationRepository $reputationRepo,
        private readonly RankStateService $rankStateService
    ) {
    }

    /**
     * For the polled bell: tier and rank may be STANDING_TTL_SECONDS old.
     *
     * @return ViewerCard|null null = no such account
     */
    public function forPoll(int $viewerId): ?array
    {
        return self::card($viewerId, fn (): array => $this->rememberedStanding($viewerId));
    }

    /**
     * For a page load: tier and rank are read now, and the bell gets the same.
     *
     * @return ViewerCard|null null = no such account
     */
    public function fresh(int $viewerId): ?array
    {
        return self::card($viewerId, fn (): array => $this->readStanding($viewerId));
    }

    /**
     * @param callable(): Standing $standing
     * @return ViewerCard|null
     */
    private static function card(int $viewerId, callable $standing): ?array
    {
        $user = $viewerId > 0 ? get_userdata($viewerId) : false;
        if ($user === false) {
            return null;
        }

        $identity = PublicIdentity::forUser($user, $viewerId);

        return [
            // Lets the website check whose card it holds; a handle can change.
            'user_id'      => $viewerId,
            'handle'       => $identity['handle'],
            'display_name' => $identity['display_name'],
            'avatar_url'   => PeepSoMediaCache::avatarUrl($viewerId),
        ] + $standing();
    }

    /** @return Standing */
    private function rememberedStanding(int $viewerId): array
    {
        $cached = wp_cache_get(self::standingKey($viewerId), self::CACHE_GROUP);
        if (
            is_array($cached)
            && is_string($cached['reputation_tier'] ?? null)
            && is_string($cached['reputation_tier_label'] ?? null)
            && is_string($cached['rank_label'] ?? null)
        ) {
            return [
                'reputation_tier'       => $cached['reputation_tier'],
                'reputation_tier_label' => $cached['reputation_tier_label'],
                'rank_label'            => $cached['rank_label'],
            ];
        }

        return $this->readStanding($viewerId);
    }

    /** @return Standing */
    private function readStanding(int $viewerId): array
    {
        $tier = $this->reputationRepo->getTierOrUnknown($viewerId);

        try {
            $rankLabel = $this->rankStateService->memberStateOrFail($viewerId)['rank_label'];
        } catch (RepositoryReadFailure) {
            $rankLabel = null; // logged by the repository
        }

        $standing = [
            'reputation_tier'       => $tier,
            'reputation_tier_label' => $tier !== null ? ReputationTierMap::toReputationTierLabel($tier) : null,
            'rank_label'            => $rankLabel,
        ];

        if ($tier !== null && $rankLabel !== null) {
            wp_cache_set(self::standingKey($viewerId), $standing, self::CACHE_GROUP, self::STANDING_TTL_SECONDS);
        }

        return $standing;
    }

    private static function standingKey(int $viewerId): string
    {
        return "standing:{$viewerId}";
    }
}
