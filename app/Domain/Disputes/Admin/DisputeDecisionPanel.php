<?php

declare(strict_types=1);

namespace BCC\Trust\Disputes\Admin;

use BCC\Core\Feed\PostVisibilityLevel;
use BCC\Core\Repositories\PeepSoBlockRepository;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Support\ProfileAccess;
use BCC\Trust\Disputes\Domain\DisputeStatus;
use BCC\Trust\Disputes\DTO\DisputeDecisionDTO;
use BCC\Trust\Disputes\DTO\DisputeDetailDTO;
use BCC\Trust\Disputes\DisputesPlugin;
use BCC\Trust\Disputes\Repositories\DisputeAdminRepository;
use BCC\Trust\Disputes\Services\DisputeDecisionException;
use BCC\Trust\Disputes\Services\DisputeDecisionService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The staff decision on a dispute's wp-admin page: what members voted, what
 * the downvote looks like now, and one form. Nothing is preselected.
 *
 * Every rule is checked by DisputeDecisionService. This page only shows the
 * same facts, and hides the form where the service would refuse anyway.
 *
 * @phpstan-import-type StaffCase from DisputeDecisionService
 */
final class DisputeDecisionPanel
{
    private const NOT_CHOSEN = 'nothing_chosen';

    /** The most blocks that are counted; from here on it says "or more". */
    private const BLOCKS_COUNTED = 500;

    public static function render(DisputeDetailDTO $dispute): void
    {
        if ($dispute->status === DisputeStatus::DISMISSED) {
            return;
        }

        try {
            $case = DisputesPlugin::instance()->disputeDecisionService()->caseFor($dispute->id, get_current_user_id());
        } catch (DisputeDecisionException) {
            self::open();
            self::notice('error', __('This case could not be read. Reload the page to try again.', 'bcc-disputes'));
            self::close();
            return;
        }

        $status = $case['dispute']->status;
        if ($case['decision'] === null && !DisputeStatus::isOpen($status)) {
            return; // Ended before staff confirmed results.
        }

        self::open();
        if ($status === DisputeStatus::REVIEWING) {
            echo '<p>' . esc_html(DisputeDecisionException::messageFor(DisputeDecisionException::VOTE_STILL_OPEN)) . '</p>';
            if ($case['own_case'] === false) {
                self::memberSettings($case['dispute']->page_id);
            }
            self::close();
            return;
        }

        if ($case['decision'] === null && $case['own_case'] !== false) {
            // Part of the case, or not known: only that it waits for staff.
            self::notice('warning', DisputeDecisionException::messageFor(
                $case['own_case'] === true ? DisputeDecisionException::OWN_CASE : DisputeDecisionException::UNAVAILABLE
            ));
            echo '<table class="widefat striped" style="border:none;">';
            self::waitingSince($dispute->id);
            echo '</table>';
            self::close();
            return;
        }

        self::vote($case);
        if ($case['decision'] === null) {
            self::memberSettings($case['dispute']->page_id);
        }
        self::earlierDisputes($dispute);
        if ($case['decision'] !== null) {
            self::decided($case['decision'], $status);
        } else {
            self::form($dispute, $case);
        }
        self::close();
    }

    /** The result of the last attempt, from the redirect. */
    public static function renderNotice(): void
    {
        if (isset($_GET['decision_stored'])) {
            self::notice('success', __('Decision stored. It is carried out in a moment, and the people concerned are told.', 'bcc-disputes'));
            return;
        }
        if (!isset($_GET['decision_error'])) {
            return;
        }

        $kind = sanitize_key($_GET['decision_error']);
        self::notice('error', $kind === self::NOT_CHOSEN
            ? __('Choose a decision first. Nothing was stored.', 'bcc-disputes')
            : DisputeDecisionException::messageFor($kind));
    }

    /** admin_init: store the decision, then back to the case. */
    public static function handle(): void
    {
        if (!isset($_POST['bcc_dispute_decide'])) {
            return;
        }
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized.', 'bcc-disputes'));
        }

        $disputeId = absint($_POST['dispute_id'] ?? 0);
        if ($disputeId === 0) {
            return;
        }
        // Per dispute: a nonce for one case must not decide another.
        check_admin_referer(self::nonceAction($disputeId));

        $decision = sanitize_key($_POST['decision'] ?? '');
        $result   = ['decision_error' => self::NOT_CHOSEN];

        if (in_array($decision, DisputeStatus::STAFF_DECISIONS, true)) {
            try {
                DisputesPlugin::instance()->disputeDecisionService()->decide(
                    $disputeId,
                    get_current_user_id(),
                    $decision,
                    sanitize_textarea_field(wp_unslash($_POST['reason'] ?? '')),
                    match (sanitize_key($_POST['penalty'] ?? '')) {
                        'apply' => true,
                        'none'  => false,
                        default => null,
                    },
                    sanitize_key($_POST['downvote_mark'] ?? '')
                );
                $result = ['decision_stored' => 1];
            } catch (DisputeDecisionException $refusal) {
                $result = ['decision_error' => $refusal->kind];
            }
        }

        wp_safe_redirect(add_query_arg(
            ['page' => 'bcc-disputes', 'dispute_id' => $disputeId] + $result,
            admin_url('admin.php')
        ));
        exit;
    }

    // ── parts ────────────────────────────────────────────────────────

    /** @phpstan-param StaffCase $case */
    private static function vote(array $case): void
    {
        $vote     = $case['vote'];
        $downvote = $case['downvote'];

        echo '<table class="widefat striped" style="border:none;">';
        if ($vote !== null) {
            self::row(__('Members voted', 'bcc-disputes'), self::voteLabel($vote['outcome']));
            self::row(__('Votes that counted', 'bcc-disputes'), (string) $vote['counted_voters']);
            if ($vote['not_eligible'] > 0) {
                // No number of points here: the minimum may have been changed since.
                self::row(__('Left out, too few points or suspended', 'bcc-disputes'), (string) $vote['not_eligible']);
            }
            self::row(
                __('Weight', 'bcc-disputes'),
                /* translators: 1: weight for removing the downvote, 2: weight for keeping it */
                sprintf(__('%1$s to remove, %2$s to keep', 'bcc-disputes'), number_format_i18n($vote['weight_uphold'], 2), number_format_i18n($vote['weight_reject'], 2))
            );
        }
        if ($case['decision'] === null) {
            // Once decided, only decided() says what became of the downvote:
            // it may be gone because staff removed it.
            self::row(__('Downvote now', 'bcc-disputes'), $downvote === null
                ? __('Gone. The member took it back or changed it, or moderation removed it.', 'bcc-disputes')
                : __('Still there', 'bcc-disputes'));
        }
        if ($downvote !== null) {
            self::row(__('Its text now', 'bcc-disputes'), trim(($downvote->reason ?? '') . "\n" . ($downvote->explanation ?? '')) ?: '—');
        }
        if ($case['decision'] === null) {
            self::waitingSince($case['dispute']->id);
        }
        echo '</table>';

        if ($vote !== null && in_array($vote['outcome'], ['inconclusive', 'none'], true)) {
            self::notice('warning', match (true) {
                $vote['outcome'] === 'none' => __('Members never voted on this dispute. The decision is yours alone.', 'bcc-disputes'),
                !$vote['quorum_met']        => __('Too few members voted for a result. The decision is yours alone.', 'bcc-disputes'),
                default                     => __('Enough members voted, but neither side had a clear majority. The decision is yours alone.', 'bcc-disputes'),
            });
        }
        if ($downvote === null && $case['decision'] === null) {
            self::notice('warning', __('There is no downvote left to remove or keep. The dispute still needs a decision to be closed, but nobody gets a penalty.', 'bcc-disputes'));
        }
    }

    /**
     * In a dispute about a review of a member: that member's own settings,
     * where they decide who can open the dispute and vote. Nothing when the
     * profile is open to all members and the member blocks nobody. A setting
     * that can't be read says so and never counts as open.
     */
    private static function memberSettings(int $pageId): void
    {
        if (!MemberSelfPageService::isSelfPage($pageId)) {
            return;
        }
        $member  = MemberSelfPageService::ownerOfSelfPage($pageId);
        $unknown = __('Could not be checked. Reload the page to try again.', 'bcc-disputes');
        $rows    = [];

        $level = ProfileAccess::canonicalProfileLevelFor($member);
        if ($level === null) {
            $rows[__('Profile', 'bcc-disputes')] = $unknown;
        } elseif ($level > PostVisibilityLevel::MEMBERS) {
            $rows[__('Profile', 'bcc-disputes')] = __('Not open to other members now', 'bcc-disputes');
        }

        $blocked = PeepSoBlockRepository::getBlockedIdsOrUnknown($member, self::BLOCKS_COUNTED);
        if ($blocked === null) {
            $rows[__('Blocks', 'bcc-disputes')] = $unknown;
        } elseif ($blocked !== []) {
            $count = count($blocked);
            $rows[__('Blocks', 'bcc-disputes')] = sprintf(
                $count >= self::BLOCKS_COUNTED
                    /* translators: %s: a number of members, 500 or more */
                    ? __('%s members or more now', 'bcc-disputes')
                    /* translators: %s: a number of members */
                    : _n('%s member now', '%s members now', $count, 'bcc-disputes'),
                number_format_i18n($count)
            );
        }
        if ($rows === []) {
            return;
        }

        echo '<h3>' . esc_html__('Settings of the member who opened this dispute', 'bcc-disputes') . '</h3>';
        echo '<p class="description">' . esc_html__('Only members who can open the profile can vote on this dispute. A member who is blocked can\'t.', 'bcc-disputes') . '</p>';
        echo '<table class="widefat striped" style="border:none;">';
        foreach ($rows as $label => $value) {
            self::row($label, $value);
        }
        echo '</table>';
    }

    private static function waitingSince(int $disputeId): void
    {
        $since = DisputeAdminRepository::getAwaitingStaffAt($disputeId);
        $since = $since !== null ? strtotime($since . ' UTC') : false;
        if ($since !== false) {
            self::row(__('Waiting for staff', 'bcc-disputes'), human_time_diff($since));
        }
    }

    private static function earlierDisputes(DisputeDetailDTO $dispute): void
    {
        $others = DisputeAdminRepository::listOtherDisputesOnVote($dispute->vote_id, $dispute->id);
        if ($others === []) {
            return;
        }

        echo '<h3>' . esc_html__('Other disputes about the same downvote', 'bcc-disputes') . '</h3><ul style="list-style:disc;margin-left:20px;">';
        foreach ($others as $other) {
            printf(
                '<li><a href="%s">#%d</a> %s (%s)%s</li>',
                esc_url(add_query_arg(['page' => 'bcc-disputes', 'dispute_id' => $other['id']], admin_url('admin.php'))),
                (int) $other['id'],
                esc_html(DisputeAdmin::statusLabel($other['status'])),
                esc_html($other['resolved_at'] ?? $other['created_at']),
                $other['downvote_gone'] ? esc_html__(', the downvote was already gone', 'bcc-disputes') : ''
            );
        }
        echo '</ul>';
    }

    private static function decided(DisputeDecisionDTO $decision, string $status): void
    {
        $staff = get_userdata($decision->decided_by);

        echo '<h3>' . esc_html__('Decision', 'bcc-disputes') . '</h3>';
        echo '<table class="widefat striped" style="border:none;">';
        self::row(__('Decided', 'bcc-disputes'), self::decisionLabel($decision->decision));
        self::row(__('By', 'bcc-disputes'), ($staff ? $staff->display_name : __('Deleted account', 'bcc-disputes')) . ' (#' . $decision->decided_by . ')');
        self::row(__('On', 'bcc-disputes'), $decision->decided_at . ' UTC');
        self::row(__('Reason', 'bcc-disputes'), $decision->reason !== '' ? $decision->reason : '—');
        self::row(__('Penalty', 'bcc-disputes'), match (true) {
            $decision->penalty_applied_at !== null => __('Applied', 'bcc-disputes'),
            $decision->apply_penalty               => __('Chosen, not applied', 'bcc-disputes'),
            default                                => __('None', 'bcc-disputes'),
        });
        self::row(__('Downvote', 'bcc-disputes'), match ($decision->downvote_result) {
            DisputeDecisionDTO::DOWNVOTE_REMOVED => __('Removed', 'bcc-disputes'),
            DisputeDecisionDTO::DOWNVOTE_KEPT    => __('Stays', 'bcc-disputes'),
            DisputeDecisionDTO::DOWNVOTE_GONE    => __('Was already gone', 'bcc-disputes'),
            default                              => __('Not carried out yet', 'bcc-disputes'),
        });
        echo '</table>';

        if ($status === DisputeStatus::AWAITING_STAFF) {
            self::notice('info', __('The decision is stored and will be carried out in a few minutes.', 'bcc-disputes'));
        }
    }

    /** @phpstan-param StaffCase $case */
    private static function form(DisputeDetailDTO $dispute, array $case): void
    {
        $vote = $case['vote'];
        if ($vote === null) {
            self::notice('warning', DisputeDecisionException::messageFor(DisputeDecisionException::VOTE_STILL_OPEN));
            return;
        }

        $clear   = in_array($vote['outcome'], ['passed', 'failed'], true);
        $choices = [
            DisputeStatus::ACCEPTED => __('Remove the downvote', 'bcc-disputes'),
            DisputeStatus::REJECTED => __('Keep the downvote', 'bcc-disputes'),
        ];
        if (!$clear) {
            $choices[DisputeStatus::TIMEOUT_NO_QUORUM] = __('No decision, the downvote stays. Nobody gets a penalty, and the member who opened the dispute can open a new one.', 'bcc-disputes');
        }

        echo '<h3>' . esc_html__('Your decision', 'bcc-disputes') . '</h3>';
        echo '<p class="description">' . esc_html__('It is final and can only be made once.', 'bcc-disputes') . '</p>';
        echo '<form method="post">';
        wp_nonce_field(self::nonceAction($dispute->id));
        printf('<input type="hidden" name="dispute_id" value="%d" />', $dispute->id);
        printf('<input type="hidden" name="downvote_mark" value="%s" />', esc_attr($case['downvote_mark']));

        echo '<fieldset style="margin:12px 0;"><legend class="screen-reader-text">' . esc_html__('Your decision', 'bcc-disputes') . '</legend>';
        foreach ($choices as $value => $label) {
            self::radio('decision', $value, $label, false);
        }
        echo '</fieldset>';

        echo '<p><label for="bcc-dispute-reason"><strong>' . esc_html__('Reason', 'bcc-disputes') . '</strong></label><br />';
        printf(
            '<textarea id="bcc-dispute-reason" name="reason" rows="4" maxlength="%d" style="width:100%%;"%s></textarea>',
            DisputeDecisionService::MAX_REASON_LENGTH,
            $clear ? '' : ' required'
        );
        echo '<span class="description">' . esc_html($clear
            ? __('Needed when you decide differently from the members. Only staff see it.', 'bcc-disputes')
            : __('Always needed when the vote had no clear result. Only staff see it.', 'bcc-disputes')) . '</span></p>';

        $hidden = $case['review_hidden'];
        echo '<fieldset style="margin:12px 0;"' . ($hidden ? ' disabled' : '') . '><legend><strong>' . esc_html__('Penalty', 'bcc-disputes') . '</strong></legend>';
        if ($hidden) {
            self::notice('warning', DisputeDecisionException::messageFor(DisputeDecisionException::REVIEW_HIDDEN));
        } else {
            echo '<p class="description">' . esc_html__('If the downvote is removed, it is for the member who gave it: 5 more on their fraud score. If it stays, it is for the member who opened the dispute: 5 points less, and 5 more on their fraud score.', 'bcc-disputes') . '</p>';
        }
        self::radio('penalty', 'default', $clear
            ? __('By the rule: only if you confirm what the members voted', 'bcc-disputes')
            : __('By the rule: none, because the vote had no clear result', 'bcc-disputes'), !$hidden);
        self::radio('penalty', 'apply', __('Give the penalty', 'bcc-disputes'), false);
        self::radio('penalty', 'none', __('No penalty', 'bcc-disputes'), $hidden);
        echo '</fieldset>';

        printf(
            '<button type="submit" name="bcc_dispute_decide" value="1" class="button button-primary">%s</button>',
            esc_html__('Decide', 'bcc-disputes')
        );
        echo '</form>';
    }

    // ── helpers ──────────────────────────────────────────────────────

    private static function voteLabel(string $outcome): string
    {
        return match ($outcome) {
            'passed'       => __('Remove the downvote', 'bcc-disputes'),
            'failed'       => __('Keep the downvote', 'bcc-disputes'),
            'inconclusive' => __('No clear result', 'bcc-disputes'),
            default        => __('No vote', 'bcc-disputes'),
        };
    }

    private static function decisionLabel(string $decision): string
    {
        return match ($decision) {
            DisputeStatus::ACCEPTED => __('Remove the downvote', 'bcc-disputes'),
            DisputeStatus::REJECTED => __('Keep the downvote', 'bcc-disputes'),
            default                 => __('No decision', 'bcc-disputes'),
        };
    }

    private static function nonceAction(int $disputeId): string
    {
        return 'bcc_dispute_decide_' . $disputeId;
    }

    private static function radio(string $name, string $value, string $label, bool $checked): void
    {
        printf(
            '<label style="display:block;margin:6px 0;"><input type="radio" name="%s" value="%s"%s%s /> %s</label>',
            esc_attr($name),
            esc_attr($value),
            $checked ? ' checked' : '',
            $name === 'decision' ? ' required' : '',
            esc_html($label)
        );
    }

    private static function row(string $label, string $value): void
    {
        printf('<tr><th style="width:140px;">%s</th><td>%s</td></tr>', esc_html($label), nl2br(esc_html($value)));
    }

    private static function notice(string $level, string $message): void
    {
        printf('<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr($level), esc_html($message));
    }

    private static function open(): void
    {
        echo '<div class="card" style="max-width:none;margin-top:16px;"><h2>' . esc_html__('Staff decision', 'bcc-disputes') . '</h2>';
    }

    private static function close(): void
    {
        echo '</div>';
    }
}
