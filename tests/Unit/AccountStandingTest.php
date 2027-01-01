<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Admin\AccountStanding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Which words staff read about an account. */
#[CoversClass(AccountStanding::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AccountStandingTest extends TestCase
{
    /** @return array<string, array{array{bool, ?bool, ?bool, bool, 4?: ?int}, list<string>}> */
    public static function accounts(): array
    {
        return [
            'an ordinary member'               => [[false, false, false, false], ['Member']],
            'an administrator'                 => [[true, false, false, false], ['Administrator']],
            'banned'                           => [[false, true, false, false], ['Banned']],
            'banned with an end'               => [[false, true, false, false, 1799366400], ['Banned until Jan 8, 2027, 00:00 UTC']],
            'suspended'                        => [[false, false, true, false], ['Suspended']],
            'banned and suspended'             => [[false, true, true, false], ['Banned', 'Suspended']],
            'an administrator, both'           => [[true, true, true, false], ['Administrator', 'Banned', 'Suspended']],
            'waiting for email'                => [[false, false, false, true], ['Waiting for email']],
            'waiting and suspended'            => [[false, false, true, true], ['Suspended', 'Waiting for email']],
            'the ban could not be read'        => [[false, null, false, false], ['Could not be read']],
            'the suspension could not be read' => [[false, false, null, false], ['Could not be read']],
            'neither could be read'            => [[false, null, null, false], ['Could not be read']],
            'one read, the other not'          => [[false, null, true, false], ['Suspended', 'Could not be read']],
            'an end without a ban'             => [[false, false, false, false, 1799366400], ['Member']],
        ];
    }

    /**
     * @param array{bool, ?bool, ?bool, bool, 4?: ?int} $account
     * @param list<string>                              $words
     */
    #[DataProvider('accounts')]
    public function testEveryStateThatHoldsIsShown(array $account, array $words): void
    {
        require_once __DIR__ . '/../Stubs/lift-ban-stubs.php';

        self::assertSame('[' . implode('] [', $words) . ']', AccountStanding::html(...$account));
    }
}
