<?php
/**
 * ValidatorTeamInviteNotifier — the invited member's bell and email.
 *
 * Listens to `bcc_validator_team_changed` (fired after a team change
 * committed, by ValidatorTeamService::afterChange) and acts only on
 * 'invited': the person invited, whether by a team member or by staff, gets
 * an in-app bell and an email. Every other event is ignored here; the
 * owner's email (AccountSecurityMailer::validatorTeamChanged) is a separate
 * listener on the same hook.
 *
 * The two channels are independent: a failed bell does not stop the email
 * and the reverse. Neither can fail the change, which has committed.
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
     * Same arguments as the hook (8): the event, the page, the invited member,
     * the actor and its kind, the membership id, the role and the log event id.
     */
    public static function onTeamChanged(string $event, int $pageId, int $memberId, int $actorId, string $actorKind, int $membershipId, string $role, int $eventId = 0): void
    {
        if ($event !== 'invited' || $pageId <= 0 || $memberId <= 0) {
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
}
