<?php
/**
 * ValidatorTeamInviteNotifier — what the member themselves hears about their
 * place on a validator page's team.
 *
 * Listens to `bcc_validator_team_changed` (fired after a team change
 * committed, by ValidatorTeamService) and acts on two events:
 *  - 'invited': the person invited, whether by a team member or by staff,
 *    gets an in-app bell and an email.
 *  - 'removed', for a member who had ACCEPTED: an in-app bell only. The
 *    system ends a membership only with the whole team, so its bell says the
 *    team ended; any other says they were removed. Never on 'left', and
 *    never for a change the member made themselves.
 * Every other event is ignored here; the owner's email
 * (AccountSecurityMailer::validatorTeamChanged) is a separate listener on
 * the same hook.
 *
 * The invitation's two channels are independent: a failed bell does not stop
 * the email and the reverse. Nothing here can fail the change, which has
 * committed.
 *
 * @package BCC\Trust\Core\Services
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

if (!defined('ABSPATH')) {
    exit;
}

final class ValidatorTeamInviteNotifier
{
    /**
     * Same arguments as the hook (9): the event, the page, the member it is
     * about, the actor and its kind, the membership id, the role, the log
     * event id, and on 'removed' whether an accepted member lost their place
     * (false for an invitation nobody accepted, and for a member who owns the
     * page from now on).
     */
    public static function onTeamChanged(string $event, int $pageId, int $memberId, int $actorId, string $actorKind, int $membershipId, string $role, int $eventId = 0, bool $lostPlace = false): void
    {
        if ($pageId <= 0 || $memberId <= 0) {
            return;
        }
        if ($event === 'removed' && $lostPlace && $actorId !== $memberId) {
            self::placeEnded($pageId, $memberId, $actorKind === 'system', $eventId);
            return;
        }
        if ($event !== 'invited') {
            return;
        }
        if (!in_array($actorKind, ['member', 'staff', 'system'], true)) {
            $actorKind = 'staff';
        }

        try {
            \BCC\Trust\Core\Plugin::instance()->notificationDispatcher()->onValidatorTeamInvited($pageId, $memberId, $actorId, $actorKind, $role, $eventId);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] validator team invite bell unavailable', ['page_id' => $pageId, 'error' => $e->getMessage()]);
        }

        AccountSecurityMailer::validatorTeamInvitee($pageId, $memberId, $actorId, $actorKind, $role, $eventId);
    }

    private static function placeEnded(int $pageId, int $memberId, bool $teamEnded, int $eventId): void
    {
        try {
            \BCC\Trust\Core\Plugin::instance()->notificationDispatcher()->onValidatorTeamPlaceEnded($pageId, $memberId, $teamEnded, $eventId);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] validator team end bell unavailable', ['page_id' => $pageId, 'error' => $e->getMessage()]);
        }
    }
}
