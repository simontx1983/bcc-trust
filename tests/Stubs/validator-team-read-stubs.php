<?php

namespace BCC\Trust\Core\Services {
    function cache_users(array $ids): void { $GLOBALS['team_reads']['cache_users'][] = $ids; }
    function update_meta_cache(string $type, array $ids): void { $GLOBALS['team_reads']['meta_cache'][] = [$type, $ids]; }
    function get_avatar_url(int $id): string { return 'https://example.test/avatar/' . $id; }
}

namespace BCC\Trust\Core\Support {
    final class PageAccess
    {
        public static function viewerMaySeeId(int $page, int $viewer): bool { return !in_array($page, $GLOBALS['team_reads']['hidden'], true); }
        public static function visibleAmong(array $ids, int $viewer): array { return array_values(array_filter(array_unique($ids), static fn (int $id): bool => self::viewerMaySeeId($id, $viewer))); }
    }
    final class PrivacySettings
    {
        public static function prime(array $ids): void { $GLOBALS['team_reads']['privacy_prime'][] = $ids; }
        public static function flag(int $id, string $key): bool { return in_array($id, $GLOBALS['team_reads']['hidden_names'], true); }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class ValidatorTeamReadRepository
    {
        public static function pages(array $ids): array { return array_intersect_key($GLOBALS['team_reads']['pages'], array_flip($ids)); }
        public static function pendingInvites(int $viewer, int $before, int $limit, int $now): array { $GLOBALS['team_reads']['list_calls'][] = ['invites', $viewer, $before, $limit]; return $GLOBALS['team_reads']['invites']; }
        public static function activeTeams(int $viewer, int $before, int $limit): array { $GLOBALS['team_reads']['list_calls'][] = ['teams', $viewer, $before, $limit]; return $GLOBALS['team_reads']['active_teams']; }
    }
    final class ClaimRepository
    {
        public const TEAM_READ_LIMIT = 200;
        public static function liveTeamMembershipsForPageStrict(int $page, int $now): array { return $GLOBALS['team_reads']['members']; }
        public static function teamMembershipStrict(int $id): ?array
        {
            $GLOBALS['team_reads']['binding_calls'][] = $id;
            foreach ($GLOBALS['team_reads']['members'] as $member) {
                if ($member['membership_id'] === $id) { return $member; }
            }
            return null;
        }
        public static function activeTeamMembershipStrict(int $user, int $page): ?array
        {
            foreach ($GLOBALS['team_reads']['members'] as $member) {
                if ($member['user_id'] === $user && $member['page_id'] === $page && $member['status'] === 'active') { return $member; }
            }
            return null;
        }
    }
    final class ValidatorRepository
    {
        public static function findFirstByPageIdStrict(int $page): ?object { return $GLOBALS['team_reads']['validator'] ? (object) ['validator_id' => '5'] : null; }
    }
    final class AdminValidatorRepository
    {
        public static function users(array $ids): array
        {
            $GLOBALS['team_reads']['user_calls'][] = $ids;
            if ($GLOBALS['team_reads']['user_read_failure']) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'private account detail');
            }
            return array_intersect_key($GLOBALS['team_reads']['users'], array_flip($ids));
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class PageTeamSettings { public static function read(int $page): ?array { return $GLOBALS['team_reads']['settings']; } }
    final class ValidatorLinkTargetCheck { public static function eligible(int $id): bool { return $GLOBALS['team_reads']['eligible']; } }
    final class ValidatorTeamService
    {
        public const ACTION_REMOVE = 'remove_team_member';
        public const ACTION_RECONFIRM = 'reconfirm_team_member';
        public static function placeOnPage(int $viewer, int $page): array
        {
            $GLOBALS['team_reads']['place_calls'][] = [$viewer, $page];
            if ($GLOBALS['team_reads']['place_failure']) {
                throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(self::class, __FUNCTION__, 'private authority detail');
            }
            return $GLOBALS['team_reads']['places'] !== [] ? array_shift($GLOBALS['team_reads']['places']) : $GLOBALS['team_reads']['place'];
        }
        public static function revertable(int $viewer, int $page): array { $GLOBALS['team_reads']['revertable_calls'][] = [$viewer, $page]; return $GLOBALS['team_reads']['recovery_result'] ?? ['ok' => true, 'items' => $GLOBALS['team_reads']['events']]; }
        public static function permissionsView(int $viewer, int $page): array { return $GLOBALS['team_reads']['permissions']; }
    }
}
