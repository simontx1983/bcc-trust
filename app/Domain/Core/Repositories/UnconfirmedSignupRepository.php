<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Repositories;

use BCC\Core\DB\DB;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Disputes\Repositories\DisputeDecisionRepository;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Disputes\Repositories\UserReportRepository;
use BCC\Trust\Onchain\Repositories\ClaimHoldRepository;
use BCC\Trust\Onchain\Repositories\GuardsReadFailures;
use BCC\Trust\Onchain\Repositories\NftSelectionRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Accounts whose email address was never confirmed, and every trace a member
 * can leave. For {@see \BCC\Trust\Core\Services\UnconfirmedSignups}.
 *
 * Every read that did not run throws: "could not look" is never "no trace".
 */
final class UnconfirmedSignupRepository
{
    use GuardsReadFailures;

    /**
     * Accounts that still carry the sign-up mark and an unconfirmed address,
     * made before $beforeUtc. Only candidates: the caller judges each one.
     *
     * @return list<int>
     * @throws RepositoryReadFailure
     */
    public function candidates(string $beforeUtc, int $afterId, int $limit): array
    {
        global $wpdb;
        $rows = self::runRead($wpdb->prepare(
            "SELECT DISTINCT u.ID FROM {$wpdb->users} u
               JOIN {$wpdb->usermeta} mark ON mark.user_id = u.ID AND mark.meta_key = %s AND mark.meta_value = '1'
               JOIN {$wpdb->usermeta} mail ON mail.user_id = u.ID AND mail.meta_key = %s AND mail.meta_value = '0'
              WHERE u.ID > %d AND u.user_registered < %s ORDER BY u.ID ASC LIMIT %d",
            AuthSupport::META_WELCOME_DUE,
            AuthSupport::META_EMAIL_VERIFIED,
            $afterId,
            $beforeUtc,
            max(1, $limit)
        ), __FUNCTION__, true);

        return array_map(static fn (object $row): int => (int) get_object_vars($row)['ID'], $rows);
    }

    /**
     * Accounts with an unconfirmed address that carry no sign-up mark and
     * weren't made with a wallet. Nothing proves that they never finished
     * signing up, so they are only counted.
     *
     * @throws RepositoryReadFailure
     */
    public function countWithoutMark(string $beforeUtc): int
    {
        global $wpdb;

        return (int) self::runReadVar($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->users} u
              WHERE u.user_registered < %s
                AND EXISTS (SELECT 1 FROM {$wpdb->usermeta} m WHERE m.user_id = u.ID AND m.meta_key = %s AND m.meta_value = '0')
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->usermeta} m WHERE m.user_id = u.ID AND m.meta_key IN (%s, %s))",
            $beforeUtc,
            AuthSupport::META_EMAIL_VERIFIED,
            AuthSupport::META_WELCOME_DUE,
            AccountRecoveryService::META_SIGNUP_WALLET_LINK
        ), __FUNCTION__, true);
    }

    /**
     * Did this account ever sign in?
     *
     * ⚠ Signing up is stored as a sign-in day too, with the source 'signup',
     * and one day has one row: a sign-in on that same day leaves none. That
     * gap is covered by the other rules: without a confirmed address there
     * was no way to sign in. Signing up sets the last sign-in too, so only
     * one more than a day after it counts (both columns are UTC).
     *
     * @throws RepositoryReadFailure
     */
    public function hasSignedIn(int $userId): bool
    {
        global $wpdb;

        return self::runReadVar($wpdb->prepare(
            'SELECT 1 FROM ' . TableRegistry::loginDays() . " WHERE user_id = %d AND source <> 'signup'
             UNION ALL SELECT 1 FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s AND meta_value NOT IN ('', 'a:0:{}')
             UNION ALL SELECT 1 FROM " . TableRegistry::userInfo() . " i JOIN {$wpdb->users} u ON u.ID = i.user_id
                        WHERE i.user_id = %d AND i.last_login > DATE_ADD(u.user_registered, INTERVAL 1 DAY)
             LIMIT 1",
            $userId,
            $userId,
            TokenStateRepository::WP_SESSIONS_KEY,
            $userId
        ), __FUNCTION__, true) !== null;
    }

    /**
     * Is there anything of this account, or about it, in the page history or
     * the tables of {@see traces()}? A table that can't be read throws, so it never
     * counts as "no".
     *
     * @throws RepositoryReadFailure
     */
    public function hasTrace(int $userId): bool
    {
        global $wpdb;
        if (ValidatorRelationshipLogRepository::namesMember($userId)) {
            return true;
        }
        foreach (self::traces() as $table => $columns) {
            // A part of PeepSo that isn't installed has no table, so nothing is in it.
            if (str_starts_with($table, $wpdb->prefix . 'peepso_')) {
                $exists = TableRegistry::existsOrUnknown($table);
                if ($exists === null) {
                    throw new RepositoryReadFailure(self::class, __FUNCTION__, 'could not tell whether ' . $table . ' exists');
                }
                if (!$exists) {
                    continue;
                }
            }
            foreach ($columns as $column) {
                if (self::runReadVar($wpdb->prepare("SELECT 1 FROM {$table} WHERE {$column} = %d LIMIT 1", $userId), __FUNCTION__, true) !== null) {
                    return true;
                }
            }
        }

        // Somebody vouched for this member. (What they vouched for is above.)
        return self::runReadVar($wpdb->prepare(
            'SELECT 1 FROM ' . TableRegistry::trustAttestations() . " WHERE target_kind = 'user_profile' AND target_id = %d LIMIT 1",
            $userId
        ), __FUNCTION__, true) !== null;
    }

    /**
     * Table => the columns that name a member, for everything a member makes,
     * owns or gets. A new table of that kind belongs here; the test
     * compares this list with our tables one by one. PeepSo's are those of
     * its install/activate.php files where a member is named for something
     * they did, own or got.
     *
     * ⚠ PeepSo can give every new account friends by itself (its list of
     * automatic friends, peepso_user_autofriends). Where that list is filled,
     * every account has a friend and no sign-up ever goes: look there when
     * the count is 0 and shouldn't be.
     *
     * Left out on purpose, because every account gets these rows without
     * doing anything: the user info, scores, tier and rank rows, device
     * checks, the sign-in days ({@see hasSignedIn()}) and the security log.
     * PeepSo's notifications too: the welcome is one, and whatever a member
     * did to cause one has its own row in a table below.
     *
     * @return non-empty-array<string, non-empty-list<string>>
     */
    public static function traces(): array
    {
        global $wpdb;
        $peepso = $wpdb->prefix . 'peepso_';

        return [
            $wpdb->posts                            => ['post_author'],
            $wpdb->comments                         => ['user_id'],
            $peepso . 'group_members'               => ['gm_user_id'],
            $peepso . 'group_followers'             => ['gf_user_id'],
            $peepso . 'page_members'                => ['pm_user_id'],
            $peepso . 'page_followers'              => ['pf_user_id'],
            $peepso . 'user_followers'              => ['uf_active_user_id', 'uf_passive_user_id'],
            $peepso . 'friends'                     => ['fnd_user_id', 'fnd_friend_id'],
            $peepso . 'friend_requests'             => ['freq_user_id', 'freq_friend_id'],
            $peepso . 'blocks'                      => ['blk_user_id', 'blk_blocked_id'],
            $peepso . 'activities'                  => ['act_owner_id'],
            $peepso . 'activity_followers'          => ['user_id'],
            $peepso . 'reactions'                   => ['reaction_user_id'],
            $peepso . 'likes'                       => ['like_user_id'],
            $peepso . 'saved_posts'                 => ['user_id'],
            $peepso . 'polls_user_answers'          => ['pu_user_id'],
            $peepso . 'photos'                      => ['pho_owner_id'],
            $peepso . 'photos_album'                => ['pho_owner_id'],
            $peepso . 'report'                      => ['rep_user_id'],
            $peepso . 'gdpr_request_data'           => ['request_user_id'],
            $peepso . 'message_participants'        => ['mpart_user_id'],
            $peepso . 'message_recipients'          => ['mrec_user_id'],
            TableRegistry::votes()                  => ['voter_user_id'],
            TableRegistry::ballots()                => ['voter_user_id'],
            TableRegistry::trustAttestations()      => ['attestor_user_id'],
            TableRegistry::userVerifications()      => ['user_id'],
            TableRegistry::suspensions()            => ['user_id', 'suspended_by', 'unsuspended_by'],
            TableRegistry::edges()                  => ['source_user_id', 'target_user_id'],
            TableRegistry::scores()                 => ['page_owner_id'],
            TableRegistry::pageReadModel()          => ['owner_id'],
            TableRegistry::findings()               => ['subject_user_id', 'issued_by'],
            TableRegistry::findingDecisions()       => ['decided_by'],
            TableRegistry::clusterFindings()        => ['representative_user_id', 'decided_by'],
            TableRegistry::pageFlags()              => ['user_id'],
            TableRegistry::pageFollows()            => ['user_id'],
            TableRegistry::watchBatches()           => ['user_id'],
            TableRegistry::contentReports()         => ['reporter_user_id', 'resolved_by'],
            TableRegistry::feedback()               => ['user_id', 'done_by'],
            TableRegistry::hiddenActivities()       => ['hidden_by_user_id'],
            TableRegistry::photoAlts()              => ['owner_id'],
            TableRegistry::stokes()                 => ['user_id'],
            TableRegistry::helpfulMarks()           => ['user_id'],
            TableRegistry::questLog()               => ['user_id'],
            TableRegistry::pushSubscriptions()      => ['user_id'],
            TableRegistry::communityOwnershipLog()  => ['user_id', 'counterparty_user_id'],
            TableRegistry::validatorStepUps()       => ['user_id', 'target_user_id'],
            TableRegistry::operatorProfiles()       => ['user_id'],
            TableRegistry::operatorProfileOverrides() => ['user_id'],
            DisputeRepository::disputes_table()     => ['voter_id', 'reporter_id'],
            DisputeDecisionRepository::decisions_table() => ['decided_by'],
            UserReportRepository::user_reports_table() => ['reporter_id', 'reported_id'],
            DB::table('onchain_claims')             => ['user_id', 'verified_by', 'invited_by'],
            DB::table('wallet_links')               => ['user_id'],
            NftSelectionRepository::table()         => ['user_id'],
            SignalRepository::table()               => ['user_id'],
            DB::table('collection_signals')         => ['user_id'],
            DB::table('validator_msg_queue')        => ['sender_user_id', 'resolved_operator_user_id'],
            DB::table('validator_msg_activation')   => ['first_operator_user_id'],
            ClaimHoldRepository::table()            => ['set_by', 'ended_by', 'last_try_by'],
        ];
    }
}
