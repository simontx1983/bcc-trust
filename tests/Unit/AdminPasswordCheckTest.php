<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\AdminPasswordCheck as Check;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** An administrator's password, asked again: what is looked at, in which order, and what it answers. */
#[CoversClass(Check::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminPasswordCheckTest extends TestCase
{
    private const LIMIT   = 'limit:hall_archive_password:7:10/900';
    private const COMPARE = 'compare:7:verify';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/validator-step-up-stubs.php';
        \StepUpWorld::reset();
    }

    /** @return array<string, array{bool|null, mixed, string, string|null, list<string>}> */
    public static function answers(): array
    {
        $both = [self::LIMIT, self::COMPARE];

        return [
            'right'                                => [true, 'x', 'password', null, $both],
            'right, not known if there is one'     => [null, 'x', 'password', null, $both],
            'wrong'                                => [true, 'x', 'mismatch', 'password', $both],
            'wrong, not known if there is one'     => [null, 'x', 'mismatch', 'password_unknown', $both],
            'a wallet is no password'              => [true, 'x', 'wallet', 'password', $both],
            'a wallet, not known if there is one'  => [null, 'x', 'wallet', 'password_unknown', $both],
            'the account has none, one was typed'  => [false, 'x', 'password', 'password_not_set', []],
            'the account has none, a wallet would' => [false, null, 'wallet', 'password_not_set', []],
            'none sent'                            => [true, null, 'password', 'password', []],
            'empty'                                => [null, '', 'password', 'password', []],
            'not a text'                           => [null, ['x'], 'password', 'password', []],
        ];
    }

    /** @param list<string> $steps what was counted and compared */
    #[DataProvider('answers')]
    public function testWhatIsAnswered(?bool $hasPassword, mixed $typed, string $credential, ?string $reason, array $steps): void
    {
        \StepUpWorld::$hasPassword = $hasPassword;
        \StepUpWorld::$credential  = $credential;

        self::assertSame(
            $reason === null ? null : ['error' => 'bcc_step_up_failed', 'message' => 'Confirm it.', 'data' => ['reason' => $reason]],
            Check::refusal(new \WP_REST_Request(['current_password' => $typed]), 7, 'hall_archive_password', 'Confirm it.')
        );
        self::assertSame($steps, \StepUpWorld::$steps);
    }

    public function testAfterTooManyTriesNothingIsCompared(): void
    {
        \StepUpWorld::$limits = ['hall_archive_password:7' => false];
        foreach ([true, null] as $hasPassword) {
            \StepUpWorld::$hasPassword = $hasPassword;
            \StepUpWorld::$steps       = [];
            $refused = Check::refusal(new \WP_REST_Request(['current_password' => 'x']), 7, 'hall_archive_password', 'Confirm it.');
            self::assertSame(['bcc_rate_limited', ['retry_after' => 120]], [$refused['error'] ?? null, $refused['data'] ?? null]);
            self::assertSame([self::LIMIT], \StepUpWorld::$steps);
        }
    }
}
