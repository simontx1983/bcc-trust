<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\AccountSecurityMailer;
use BCC\Trust\Core\Services\ValidatorTeamInviteNotifier;
use BCC\Trust\Tests\Support\GateOrder;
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
        self::assertSame([
            [
                'hook' => 'bcc_validator_team_changed',
                'callback' => [AccountSecurityMailer::class, 'validatorTeamChanged'],
                'priority' => 10, 'accepted_args' => 8,
            ],
            [
                'hook' => 'bcc_validator_team_changed',
                'callback' => [ValidatorTeamInviteNotifier::class, 'onTeamChanged'],
                'priority' => 10, 'accepted_args' => 9,
            ],
        ], $GLOBALS['team_boot']['actions']);
    }

    public function testWordPressArgumentSlicingPreservesTheCommittedChangeIdentity(): void
    {
        Plugin::instance()->registerValidatorTeamListeners();
        $event = ['removed', 10, 22, 7, 'member', 40, 'representative', 80, true];
        foreach ($GLOBALS['team_boot']['actions'] as $registration) {
            call_user_func_array($registration['callback'], array_slice($event, 0, $registration['accepted_args']));
        }
        // The owner's mail takes the event as it was; the member's bells also need to know whether a place was lost.
        self::assertSame([array_slice($event, 0, 8), $event], $GLOBALS['team_boot']['delivered']);
    }

    /** Static placement only; the endpoint suite exercises its actual route registrations. */
    public function testRouteContainerIncludesTeamRegistration(): void
    {
        self::assertDirectCall('registerRoutes', ['\\BCC\\Trust\\Core\\REST\\ValidatorTeamEndpoint', '::', 'register', '(', ')', ';']);
    }

    /** Static caller placement; the tests above exercise actual listener registration and dispatch. */
    public function testAsyncContainerIncludesTeamMailRegistration(): void
    {
        self::assertDirectCall('registerAsyncJobs', ['$this', '->', 'registerValidatorTeamListeners', '(', ')', ';']);
    }

    /**
     * Reuse the canonical comment-free, brace-balanced method extractor.
     * Tokens distinguish executable calls from quoted examples, while depth
     * excludes calls deferred into a closure or conditional inside the method.
     * @param list<string> $call
     */
    private static function assertDirectCall(string $method, array $call): void
    {
        $body = GateOrder::body(GateOrder::code('app/Domain/Core/Plugin.php'), $method);
        $tokens = array_values(array_filter(
            \PhpToken::tokenize('<?php ' . $body),
            static fn (\PhpToken $token): bool => !$token->isIgnorable() && $token->id !== T_OPEN_TAG
        ));
        $depth = 0;
        $matches = 0;
        foreach ($tokens as $offset => $token) {
            if ($token->text === '{') {
                $depth++;
            } elseif ($token->text === '}') {
                $depth--;
            }
            if ($depth === 1 && array_map(
                static fn (\PhpToken $part): string => $part->text,
                array_slice($tokens, $offset, count($call))
            ) === $call) {
                $matches++;
            }
        }
        self::assertSame(1, $matches, $method . ' must directly register the team integration exactly once.');
    }
}
