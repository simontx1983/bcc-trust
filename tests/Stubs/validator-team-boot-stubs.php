<?php

namespace BCC\Trust\Core {
    function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        $GLOBALS['team_boot']['actions'][] = ['hook' => $hook, 'callback' => $callback, 'priority' => $priority, 'accepted_args' => $acceptedArgs];
    }
}

namespace BCC\Trust\Core\Services {
    final class AccountSecurityMailer
    {
        public static function validatorTeamChanged(string $event, int $pageId, int $memberId, int $actorId, string $actorKind, int $membershipId, string $role, int $eventId = 0): void
        {
            $GLOBALS['team_boot']['delivered'][] = [$event, $pageId, $memberId, $actorId, $actorKind, $membershipId, $role, $eventId];
        }
    }

    final class ValidatorTeamInviteNotifier
    {
        public static function onTeamChanged(string $event, int $pageId, int $memberId, int $actorId, string $actorKind, int $membershipId, string $role, int $eventId = 0, bool $lostPlace = false): void
        {
            $GLOBALS['team_boot']['delivered'][] = [$event, $pageId, $memberId, $actorId, $actorKind, $membershipId, $role, $eventId, $lostPlace];
        }
    }
}
