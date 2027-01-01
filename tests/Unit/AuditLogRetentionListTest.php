<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\AuditLogRepository;
use PHPUnit\Framework\TestCase;

/**
 * Every action the code writes to the audit log is on one of two lists: its
 * rows stay after 12 months (AuditLogRepository::KEPT_PREFIX, KEPT_ACTIONS) or
 * they are deleted (DELETED below). At run time an action on neither list is
 * deleted; this test makes sure that somebody has decided it.
 */
final class AuditLogRetentionListTest extends TestCase
{
    private const HELP = "Decide whether its rows stay after 12 months. They stay when they settle a question about a staff action,\n"
        . "a page owner, a vote or a dispute: add it to AuditLogRepository::KEPT_ACTIONS. Otherwise add it to DELETED in this test.\n";

    /** @var list<string> */
    private const DELETED = [
        'abandoned_signup_reclaimed', 'account_deleted', 'account_email_change_requested', 'account_email_changed',
        'account_password_changed', 'announcement_comment_removed_by_author', 'attestation_reaffirmed',
        'automation_detected', 'content_auto_hidden', 'contribution_recovery_adjustment', 'cron_schedule_self_healed',
        'daily_fraud_high_risk', 'device_sharing_detected', 'downvote_velocity_alert', 'email_verified',
        'flag_created', 'fraud_analysis_vote', 'github_disconnected', 'github_verified',
        'group_create', 'group_invite_accepted', 'group_invite_revoked', 'group_invite_sent', 'group_join',
        'group_join_approved', 'group_join_denied', 'group_join_requested', 'group_leave', 'group_rejoin_block_failed',
        'group_rejoin_block_recorded', 'group_rejoin_block_recorded_rejoined', 'group_rejoin_block_recorded_unverified',
        'holder_group_auto_reconciled', 'holder_group_join', 'holder_group_leave', 'holder_group_revoked',
        'hourly_recalc_complete', 'multiple_accounts_detected', 'new_voter_race_detected', 'page_flag_created',
        'page_flag_removed', 'password_reset_completed', 'password_reset_requested', 'profile_owner_delete_comment', 'rate_limit_exceeded',
        'recalc_batch_complete', 'recalc_quarantine_reset', 'recalc_quarantined', 'recovery_email_confirmed',
        'recovery_email_requested', 'retroactive_correction_dispatched', 'score_velocity_alert',
        'server_fingerprint_shared', 'sessions_revoke_failed', 'sessions_revoked_all', 'user_blocked', 'user_unblocked',
        'validator_group_created', 'validator_group_join', 'validator_group_leave', 'validator_group_min_stake_changed',
        'validator_group_revoked', 'validator_step_up_started', 'vmq_delivery_failed', 'vmq_suppressed',
        'voter_diversity_alert', 'wallet_linked', 'wallet_unlinked', 'x_disconnected', 'x_verified',
        // The owner and team changes of a validator page also have a history of their own, bcc_validator_relationship_log.
        'validator_team_accepted', 'validator_team_declined', 'validator_team_escalation_refused', 'validator_team_invited', 'validator_team_left',
        'validator_team_permissions_changed', 'validator_team_reconfirmed', 'validator_team_removed',
        // Runs of a reading job, started by hand. No code writes them any more; older rows can have them.
        'cosmwasm_cli_pass_started', 'cosmwasm_cli_pass_ran',
    ];

    /** Methods that write an entry, and which of their arguments is the action. */
    private const WRITERS = [
        'log' => 0, 'logChecked' => 0,                                                                 // AuditLogger
        'audit' => 0, 'failure' => 1,                                                                  // AdminActionSupport
        'logAction' => 0,                                                                              // ModerationService
        'removeVotesCastBy' => 1, 'restoreModeratedVotes' => 1, 'restoreModeratedVotesCastBy' => 1,     // VoteRemovalService
    ];

    /** Inside those methods the action is only handed on; the calls to them are scanned. */
    private const HANDED_ON = ['AdminActionSupport.php $action', 'ModerationService.php $action', 'VoteRemovalService.php $action'];

    /**
     * Calls whose action isn't a plain string, and what it can be. Names that
     * found() sees in the source have to be in the list here; it can't see
     * every way to build one.
     *
     * @var array<string, list<string>>
     */
    private const PUT_TOGETHER = [
        'AttestationService.php $action'                                    => ['attestation_vouch_created', 'attestation_stand_behind_created'],
        'AnnouncementCommentService.php (string) Policy::auditActionFor($actorType)' => ['announcement_comment_removed_by_author', 'announcement_comment_removed_by_validator'],
        'AnnouncementCommentService.php Policy::AUDIT_RESTORED_BY_ADMIN'    => ['announcement_comment_restored_by_admin'],
        'AnnouncementWriteService.php self::AUDIT_ARCHIVED_NOT_AUTHOR'      => ['announcement_archived_not_author'],
        'NftGroupGateService.php self::rejoinBlockRecordedAction($userId, $groupId)' => ['group_rejoin_block_recorded', 'group_rejoin_block_recorded_rejoined', 'group_rejoin_block_recorded_unverified'],
        'SolanaGateIdentityRepairService.php self::AUDIT_ACTION'            => ['nft_collection_identity_repaired'],
        'AdminHallsService.php $action'                                     => ['admin_hall_archived', 'admin_hall_unarchived'],
        'CommunityOwnerAppointmentService.php $action'                      => ['admin_community_owner_appointed', 'admin_community_owner_unconfirmed'],
        'CommunitySettingsService.php $action'                              => ['admin_community_edited', 'admin_community_edit_unconfirmed', 'admin_community_cover_removed', 'admin_community_cover_unconfirmed'],
        "CommentService.php \$isAdmin ? 'admin_delete_comment' : 'profile_owner_delete_comment'" => ['admin_delete_comment', 'profile_owner_delete_comment'],
        'DisputeVoteService.php $action'                                    => ['dispute_review_deleted', 'dispute_vote_cast', 'dispute_vote_withdrawn'],
        'DelegatorGroupOwnerAligner.php self::AUDIT_APPOINTED'              => ['delegator_group_owner_appointed'],
        'DelegatorGroupOwnerAligner.php self::AUDIT_RELEASED'               => ['delegator_group_owner_released'],
        'DelegatorGroupOwnerAligner.php self::AUDIT_BANNED'                 => ['delegator_group_owner_banned'],
        "NftCommunityNamesCommand.php 'nft_community_names_' . \$direction"  => ['nft_community_names_rename', 'nft_community_names_undo'],
        'ValidatorLogoPanel.php $auditAction'                               => ['admin_remove_validator_logo', 'admin_allow_validator_logo'],
        "ValidatorLogoPanel.php \$auditAction . '_failed'"                  => ['admin_remove_validator_logo_failed', 'admin_allow_validator_logo_failed'],
        'VerifyCollectionsPage.php self::hideFailedAction($hide)'           => ['admin_vc_hide_failed', 'admin_vc_unhide_failed'],
        'VerifyCollectionsPage.php self::hideAuditAction($hide)'            => ['admin_vc_hide_applied', 'admin_vc_unhide_applied'],
        'FeedbackPage.php $audit'                                           => ['admin_feedback_done', 'admin_feedback_reopened', 'admin_feedback_deleted'],
        'ClaimHoldService.php $action'                                      => ['admin_claim_hold_set', 'admin_claim_hold_ended'],
        'NftIndexerStatusView.php $action'                                  => ['admin_helius_webhook_recreated', 'admin_helius_webhook_reregistered', 'admin_helius_webhook_reregister_failed'],
        'NftCapabilityEditor.php $auditFailed'                              => ['admin_nft_product_support_enable_failed', 'admin_nft_product_support_disable_failed', 'admin_nft_manual_discovery_disable_failed'],
        'NftCapabilityEditor.php $auditUnconfirmed'                         => ['admin_nft_product_support_enable_unconfirmed', 'admin_nft_product_support_disable_unconfirmed', 'admin_nft_manual_discovery_disable_unconfirmed'],
        'NftCapabilityEditor.php $auditChanged'                             => ['admin_nft_product_support_enabled', 'admin_nft_product_support_disabled', 'admin_nft_product_disabled_manual_cleared', 'admin_nft_manual_discovery_disabled', 'admin_nft_driver_override_enabled', 'admin_nft_driver_override_disabled', 'admin_nft_driver_override_inherited', 'admin_nft_stale_override_removed'],
        "ValidatorRelationshipService.php 'validator_' . \$logAction"       => ['validator_owner_revoked', 'validator_owner_link_cancelled'],
        "ValidatorTeamService.php 'validator_team_' . \$event"              => ['validator_team_accepted', 'validator_team_declined', 'validator_team_invited', 'validator_team_left', 'validator_team_permissions_changed', 'validator_team_reconfirmed', 'validator_team_removed'],
    ];

    public function testEveryActionIsOnOneOfTheTwoLists(): void
    {
        $open  = [];
        $calls = $this->calls();
        self::assertGreaterThan(120, count($calls), 'precondition: the scan found the calls');

        foreach ($calls as [$file, $line, $argument]) {
            foreach ([...$this->names($file, $argument), ...$this->found($file, $argument)] as $name) {
                if ($name === null) {
                    $open[] = "{$file}:{$line} writes {$argument}: add what it can be to PUT_TOGETHER.";
                } elseif (!$this->stays($name) && !in_array($name, [...self::DELETED, ...AuditLogRepository::DELETED_DESPITE_PREFIX], true)) {
                    $open[] = "{$file}:{$line} writes '{$name}'.";
                }
            }
            foreach (array_diff($this->found($file, $argument), self::PUT_TOGETHER["{$file} {$argument}"] ?? []) as $name) {
                $open[] = "{$file}:{$line} can write '{$name}': add it to PUT_TOGETHER.";
            }
        }

        self::assertSame([], array_values(array_unique($open)), "An action is on neither list.\n" . self::HELP);
    }

    public function testNoActionIsOnBothLists(): void
    {
        self::assertSame([], array_values(array_filter(self::DELETED, $this->stays(...))));
        self::assertSame([], array_values(array_intersect(AuditLogRepository::KEPT_ACTIONS, AuditLogRepository::DELETED_DESPITE_PREFIX)));
        self::assertFalse($this->stays('admin_whitelist_add'));
        self::assertTrue($this->stays('admin_suspend'));
    }

    /** No code writes these any more, so the scan above can't miss them. */
    public function testOldRecordsOfVotesVouchesAndDisputesStay(): void
    {
        $old = ['vote_cast', 'vote_pending_review', 'vouch_added', 'vouch_removed', 'endorse_general', 'endorse_revoked_general', 'dispute_panel_vote_cast'];

        self::assertSame($old, array_values(array_filter($old, $this->stays(...))));
    }

    private function stays(string $name): bool
    {
        return !in_array($name, AuditLogRepository::DELETED_DESPITE_PREFIX, true)
            && (str_starts_with($name, AuditLogRepository::KEPT_PREFIX) || in_array($name, AuditLogRepository::KEPT_ACTIONS, true));
    }

    /** @return list<string|null> null: the scan can't tell */
    private function names(string $file, string $argument): array
    {
        if (preg_match("/^'([a-z0-9_]+)'$/", $argument, $m) === 1) {
            return [$m[1]];
        }
        if (in_array("{$file} {$argument}", self::HANDED_ON, true)) {
            return [];
        }
        if (isset(self::PUT_TOGETHER["{$file} {$argument}"])) {
            return self::PUT_TOGETHER["{$file} {$argument}"];
        }

        // A choice between staff names, or a staff prefix with an ending.
        return $this->isStaffOnly($file, $argument) ? [] : [null];
    }

    /**
     * The names an action in a variable, or from a method, can have as far as
     * the source of its file shows it. Staff names are left out: they stay.
     *
     * @return list<string>
     */
    private function found(string $file, string $argument): array
    {
        if (!isset(self::PUT_TOGETHER["{$file} {$argument}"])) {
            return [];
        }
        if (preg_match('/(\w+)::(\w+)(\(?)/', $argument, $m) === 1) {
            $class = $m[1] === 'self' ? $file : ($m[1] === 'Policy' ? 'AnnouncementCommentPolicy.php' : $m[1] . '.php');
            $found = $m[3] === '(' ? $this->returned($class, $m[2]) : $this->inExpression($class, 'self::' . $m[2]);
        } elseif (preg_match('/\$\w+/', $argument, $m) === 1) {
            $around = array_pad(explode($m[0], str_replace(["'", ' . '], '', $argument), 2), 2, '');
            $found  = array_map(static fn (string $n): string => $around[0] . $n . $around[1], $this->values($file, $m[0]));
        } else {
            return [];
        }

        return array_values(array_filter(array_unique($found), static fn (string $n): bool => !str_starts_with($n, AuditLogRepository::KEPT_PREFIX)));
    }

    /**
     * What $variable is set to in $file, and what is passed for it when it is
     * a parameter.
     *
     * @return list<string>
     */
    private function values(string $file, string $variable): array
    {
        $source = $this->sources()[$file];
        preg_match_all('/' . preg_quote($variable, '/') . '\s*=\s*([^=>][^;]*);/', $source, $set);
        $expressions = $set[1];

        preg_match_all('/function (\w+)\(([^)]*' . preg_quote($variable, '/') . '\b[^)]*)\)/', $source, $functions, PREG_SET_ORDER);
        $tokens = token_get_all($source);
        foreach ($functions as [, $name, $parameters]) {
            $position = substr_count((string) strstr($parameters, $variable, true), ',');
            foreach ($tokens as $i => $token) {
                if (is_array($token) && $token[1] === $name && ($tokens[$i + 1] ?? null) === '(' && ($tokens[$i - 2][0] ?? null) !== T_FUNCTION) {
                    $expressions[] = $this->argument($tokens, $i + 2, $position);
                }
            }
        }

        $names = [];
        foreach ($expressions as $expression) {
            $names = [...$names, ...$this->inExpression($file, $expression)];
            if (preg_match('/^(?:\(string\) )?(\$\w+\[\'\w+\'\])$/', $expression, $m) === 1) {
                $names = [...$names, ...$this->values($file, $m[1])];
            }
        }

        return $names;
    }

    /** @return list<string> the names in the body of $method */
    private function returned(string $file, string $method): array
    {
        $names = [];
        foreach (preg_match("/function {$method}\(.*?\n    \}/s", $this->source($file), $m) === 1 ? [$m[0]] : [] as $body) {
            preg_match_all('/return\s([^;]+);/', $body, $returns);
            foreach ($returns[1] as $expression) {
                $names = [...$names, ...$this->inExpression($file, $expression)];
            }
        }

        return $names;
    }

    /** @return list<string> the strings and constants an expression can give, without the ones it compares with */
    private function inExpression(string $file, string $expression): array
    {
        $expression = (string) preg_replace(["/[!=]==?\s*'\w*'/", "/\['\w+'\]/", "/(?:'\w*'|self::\w+)\s*=>/", '/\w+\([^()]*\)/'], ' ', $expression);
        preg_match_all("/'([a-z0-9][a-z0-9_]*)'/", $expression, $names);
        preg_match_all('/self::(\w+)/', $expression, $constants);
        foreach ($constants[1] as $constant) {
            if (preg_match("/const (?:string )?{$constant}\s*=\s*'(\w+)'/", $this->source($file), $m) === 1) {
                $names[1][] = $m[1];
            }
        }

        return $names[1];
    }

    /**
     * True when the argument, or each branch of its choice, starts with a name
     * or a constant that has the staff prefix. What follows is an ending.
     */
    private function isStaffOnly(string $file, string $argument): bool
    {
        $branches = preg_split('/\s[?:]\s/', $argument) ?: [];
        foreach (count($branches) > 1 ? array_slice($branches, 1) : $branches as $branch) {
            if (preg_match("/^(?:'(\w+)'|(\w+)::(\w+)(?!\w|\())/", $branch, $m) !== 1) {
                return false;
            }
            $names = ($m[2] ?? '') === '' ? [$m[1]] : $this->inExpression($m[2] === 'self' ? $file : $m[2] . '.php', 'self::' . $m[3]);
            if (!str_starts_with($names[0] ?? '', AuditLogRepository::KEPT_PREFIX)) {
                return false;
            }
        }

        return $branches !== [];
    }

    /** @return list<array{string, int, string}> file name, line, action */
    private function calls(): array
    {
        $calls = [];
        foreach ($this->sources() as $file => $source) {
            $tokens = token_get_all($source);
            foreach ($tokens as $i => $token) {
                if (!is_array($token) || $token[0] !== T_STRING || !$this->isLogCall($tokens, $i)) {
                    continue;
                }
                $calls[] = [$file, $token[2], $this->argument($tokens, $i + 2, self::WRITERS[$token[1]])];
            }
        }

        return $calls;
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private function isLogCall(array $tokens, int $i): bool
    {
        if (!isset(self::WRITERS[$tokens[$i][1]]) || ($tokens[$i + 1] ?? null) !== '(' || !is_array($tokens[$i - 1])) {
            return false;
        }
        $class = strrchr('\\' . (is_array($tokens[$i - 2]) ? $tokens[$i - 2][1] : ''), '\\');

        return match ($tokens[$i][1]) {
            'log', 'logChecked'  => $class === '\\AuditLogger' || ($class === '\\self' && $this->inAuditLogger($tokens)),
            'audit', 'failure'   => $class === '\\AdminActionSupport',
            default              => $tokens[$i - 1][0] === T_OBJECT_OPERATOR,
        };
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private function inAuditLogger(array $tokens): bool
    {
        foreach ($tokens as $i => $token) {
            if (is_array($token) && $token[0] === T_CLASS) {
                return ($tokens[$i + 2][1] ?? '') === 'AuditLogger';
            }
        }

        return false;
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private function argument(array $tokens, int $i, int $position): string
    {
        $argument = '';
        for ($depth = 0; isset($tokens[$i]); $i++) {
            $text = is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if ($depth === 0 && $text === ',' && $position-- > 0) {
                $argument = '';
                continue;
            }
            if ($depth === 0 && ($text === ',' || $text === ')')) {
                break;
            }
            $depth    += in_array($text, ['(', '['], true) ? 1 : (in_array($text, [')', ']'], true) ? -1 : 0);
            $argument .= $text;
        }

        return trim((string) preg_replace('/\s+/', ' ', $argument));
    }

    private function source(string $file): string
    {
        return $this->sources()[$file] ?? (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Core/Announcements/' . $file);
    }

    /** @return array<string, string> name => source of the files that can write to the log */
    private function sources(): array
    {
        static $sources = [];
        if ($sources === []) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/app', \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $source = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
                if (preg_match('/\b(' . implode('|', array_keys(self::WRITERS)) . ')\(/', $source) === 1) {
                    $sources[$file->getFilename()] = $source;
                }
            }
        }

        return $sources;
    }
}
