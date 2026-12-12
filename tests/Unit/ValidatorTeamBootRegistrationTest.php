<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\AccountSecurityMailer;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamBootRegistrationTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/validator-team-boot-stubs.php';
        $GLOBALS['team_boot'] = ['actions' => [], 'delivered' => []];
    }

    public function testMailListenerRegistersTheCompleteCommittedEvent(): void
    {
        Plugin::instance()->registerValidatorTeamListeners();
        self::assertSame([[
            'hook' => 'bcc_validator_team_changed',
            'callback' => [AccountSecurityMailer::class, 'validatorTeamChanged'],
            'priority' => 10, 'accepted_args' => 8,
        ]], $GLOBALS['team_boot']['actions']);
    }

    public function testWordPressArgumentSlicingPreservesTheCommittedChangeIdentity(): void
    {
        Plugin::instance()->registerValidatorTeamListeners();
        $registration = $GLOBALS['team_boot']['actions'][0];
        $event = ['invited', 10, 22, 7, 'member', 40, 'representative', 80];
        call_user_func_array($registration['callback'], array_slice($event, 0, $registration['accepted_args']));
        self::assertSame([$event], $GLOBALS['team_boot']['delivered']);
    }
}
