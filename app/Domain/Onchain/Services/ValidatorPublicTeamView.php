<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Support\MemberSummaryPrefetcher;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Core\Support\ValidatorContentAttribution;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Optional public roster for one private, per-viewer validator card detail.
 * A failed optional read is omitted, never a fabricated empty roster.
 *
 * @phpstan-import-type UserRef from ValidatorContentAttribution
 * @phpstan-type PublicMember array{user:UserRef,role:'administrator'|'representative',label:'team'|'staff'}
 */
final class ValidatorPublicTeamView
{
    /**
     * Existing profile visibility is current-viewer-only. Slim/shared card
     * producers do not call this method or serialize this viewer's roster.
     *
     * @return list<PublicMember>|null
     */
    public static function forPage(int $pageId, int $viewerId): ?array
    {
        if ($pageId <= 0 || !function_exists('get_current_user_id') || $viewerId !== get_current_user_id()) {
            return null;
        }
        try {
            $members = ClaimRepository::liveTeamMembershipsForPageStrict($pageId, time());
            if (count($members) > ValidatorTeamService::MAX_TEAM_SIZE) {
                return null;
            }
            $candidates = [];
            foreach ($members as $member) {
                if ($member['status'] !== 'active' || !$member['show_publicly']) {
                    continue;
                }
                $role = $member['role'];
                if ($role !== PageClaimRolePolicy::ROLE_ADMINISTRATOR && $role !== PageClaimRolePolicy::ROLE_REPRESENTATIVE) {
                    return null;
                }
                if ($member['user_id'] <= 0 || isset($candidates[$member['user_id']])) {
                    return null;
                }
                $candidates[$member['user_id']] = ['role' => $role, 'added_by_staff' => $member['added_by_staff']];
            }
            $visible = ProfileAccess::filterVisible(array_keys($candidates), false);
            if ($visible === []) {
                return [];
            }
            $prefetched = MemberSummaryPrefetcher::primeFor($visible, $viewerId);
            $users = Plugin::instance()->userViewService();
            $out = [];
            foreach ($visible as $id) {
                $member = $candidates[$id] ?? null;
                if ($member === null) {
                    return null;
                }
                $summary = $users->getSummary($id, $viewerId, $prefetched);
                if ($summary === null) {
                    continue;
                }
                if ($summary['id'] !== $id) {
                    return null;
                }
                $out[] = [
                    'user' => ValidatorContentAttribution::userRef($summary),
                    'role' => $member['role'],
                    'label' => $member['added_by_staff'] ? 'staff' : 'team',
                ];
            }
            return $out;
        } catch (RepositoryReadFailure) {
            return null;
        }
    }
}
