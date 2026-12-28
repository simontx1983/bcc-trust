<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Repositories {
    final class ClaimRepository
    {
        public const OPERATOR_AMBIGUOUS = 'ambiguous';
        public const OPERATOR_RESOLVED = 'resolved';
        public const OPERATOR_UNCLAIMED = 'unclaimed';
        public const TEAM_READ_LIMIT = 200;

        public static function resolveVerifiedOperatorForPageStrict(int $pageId): array
        {
            if (!$GLOBALS['team_owner']['locked']) {
                throw new \RuntimeException('Owner decisions must be made under the relationship locks.');
            }
            return ['state' => self::OPERATOR_RESOLVED, 'user_id' => $GLOBALS['team_owner']['owner']];
        }

        public static function activeTeamMembershipStrict(int $userId, int $pageId): ?array
        {
            foreach ($GLOBALS['team_owner']['members'] as $member) {
                if ($member['user_id'] === $userId && $member['page_id'] === $pageId && $member['status'] === 'active') {
                    return $member;
                }
            }
            return null;
        }

        public static function teamMembershipForUpdate(int $id): ?array
        {
            $GLOBALS['team_owner']['single_reads']++;
            return $GLOBALS['team_owner']['members'][$id] ?? null;
        }

        public static function teamMembershipStrict(int $id): ?array { return $GLOBALS['team_owner']['members'][$id] ?? null; }
        public static function teamInviteExpired(?string $at, int $now): bool { return $at === null || strtotime($at . ' UTC') <= $now; }

        public static function teamMembershipsByIdsStrict(int $pageId, array $ids): array
        {
            $GLOBALS['team_owner']['bulk_reads']++;
            return array_values(array_filter($GLOBALS['team_owner']['members'], static fn (array $m): bool => $m['page_id'] === $pageId && in_array($m['membership_id'], $ids, true)));
        }

        public static function updateTeamMembership(array $member, array $set): void
        {
            $GLOBALS['team_owner']['members'][$member['membership_id']] = array_replace($member, $set);
        }

        public static function liveInvitesSentByStrict(int $pageId, int $userId, int $now): array
        {
            return array_values(array_filter($GLOBALS['team_owner']['members'], static fn (array $m): bool => $m['page_id'] === $pageId && $m['invited_by'] === $userId && $m['status'] === 'invited' && !$m['added_by_staff']));
        }
        public static function liveTeamMembershipsForPageStrict(int $pageId, int $now): array { return []; }

        public static function inviteTeamMember(int $userId, int $pageId, string $role, ?int $invitedBy, bool $staff, bool $reconfirmed, int $now): array
        {
            foreach ($GLOBALS['team_owner']['members'] as $id => $member) {
                if ($member['user_id'] === $userId && $member['page_id'] === $pageId) {
                    if ($member['status'] !== 'revoked') {
                        return ['ok' => false, 'reason' => 'already_member'];
                    }
                    $GLOBALS['team_owner']['members'][$id] = array_replace($member, [
                        'status' => 'invited', 'role' => $role, 'invited_by' => $invitedBy,
                        'reconfirmed' => $reconfirmed, 'show_publicly' => false, 'accepted_at' => null,
                    ]);
                    return ['ok' => true, 'membership_id' => $id, 'prev' => ['role' => $member['role'], 'status' => $member['status']]];
                }
            }
            throw new \RuntimeException('Test expected an existing retained membership.');
        }
    }

    final class ValidatorRepository
    {
        public static function findFirstByPageIdStrict(int $pageId): object { return (object) ['validator_id' => 20]; }
    }

    final class ValidatorRelationshipLogRepository
    {
        public const MAX_PAGE = 500;
        public static function recoveryWindow(int $pageId, int $since): array
        {
            if ($GLOBALS['team_owner']['read_failed']) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'fixture read failure');
            }
            return array_values(array_map(static fn (object $r): object => (object) [
                'id' => (int) $r->id, 'seq' => (int) $r->seq, 'page_id' => (int) $r->page_id,
                'actor_user_id' => $r->actor_user_id === null ? null : (int) $r->actor_user_id,
                'subject_user_id' => $r->subject_user_id === null ? null : (int) $r->subject_user_id,
                'created_at' => $r->created_at, 'action' => $r->action, 'actor_kind' => $r->actor_kind, 'payload' => $r->payload,
            ], array_filter($GLOBALS['team_owner']['events'], static fn (object $r): bool => (int) $r->page_id === $pageId && strtotime($r->created_at . ' UTC') >= $since)));
        }

        public static function append(array $event): array
        {
            if ($GLOBALS['team_owner']['append_fail_on'] !== null && ($event['payload']['reason'] ?? null) === $GLOBALS['team_owner']['append_fail_on']) {
                throw new \RuntimeException('Fixture append failure.');
            }
            $id = 200 + count($GLOBALS['team_owner']['events']);
            $GLOBALS['team_owner']['events'][] = (object) [
                'id' => (string) $id, 'seq' => (string) $id, 'created_at' => gmdate('Y-m-d H:i:s'),
                'action' => $event['action'], 'page_id' => (string) $event['page_id'],
                'subject_user_id' => (string) $event['subject_user_id'], 'actor_kind' => $event['actor_kind'],
                'actor_user_id' => (string) $event['actor_user_id'], 'payload' => json_encode($event['payload'], JSON_THROW_ON_ERROR),
            ];
            return ['id' => $id, 'seq' => $id, 'row_hash' => 'fixture'];
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class PageTeamSettings
    {
        public static function read(int $pageId): ?array { return $GLOBALS['team_owner']['settings']; }
    }

    final class ValidatorLinkTargetCheck
    {
        public static function eligible(int $userId): bool { return !in_array($userId, $GLOBALS['team_owner']['ineligible'], true); }
    }

    final class ValidatorStepUpService
    {
        public static function consumeInTransaction(int $actor, string $id, string $action, int $page, int $target, string $role): bool { return true; }
    }

    final class ValidatorRelationshipLocks
    {
        public static function underLocks(int $validatorId, callable $work, callable $after, array $pageIds = []): array
        {
            $before = $GLOBALS['team_owner'];
            $GLOBALS['team_owner']['locked'] = true;
            try {
                $done = $work();
            } catch (RelationshipRefusal $e) {
                $GLOBALS['team_owner'] = $before;
                return ['ok' => false, 'reason' => $e->reason, 'status' => $e->status];
            } catch (\Throwable $e) {
                $GLOBALS['team_owner'] = $before;
                return ['ok' => false, 'reason' => 'unavailable', 'status' => 503];
            } finally {
                $GLOBALS['team_owner']['locked'] = false;
            }
            $GLOBALS['team_owner']['anchor'] = $done['appended'] ?? null;
            return $after($done);
        }
    }
}

namespace BCC\Trust\Core\Security {
    final class RateLimiter
    {
        public static function allowByKey(string $key, int $limit, int $window): bool { return true; }
        public static function retryAfterByKey(string $key, int $limit, int $window): int { return 1; }
    }
    final class AuditLogger
    {
        public static function log(string $event, int $pageId, array $context, string $kind, int $actor): void { $GLOBALS['team_owner']['audit'][] = $event; }
    }
}

namespace BCC\Core\Repositories {
    final class PeepSoBlockRepository
    {
        public static function isMutuallyBlockedOrUnknown(int $a, int $b): ?bool
        {
            $GLOBALS['team_owner']['block_pairs'][] = [$a, $b];
            return $GLOBALS['team_owner']['blocked'];
        }
    }
}

namespace BCC\Core\Observability {
    final class DegradationMetrics { public static function record(string $subsystem, string $event): void {} }
}

namespace BCC\Core\Log {
    final class Logger
    {
        public static function warning(string $message, array $context = []): void {}
        public static function error(string $message, array $context = []): void {}
    }
}

namespace {
    function do_action(string $hook, ...$args): void { $GLOBALS['team_owner']['hooks'][] = [$hook, ...$args]; }
}
