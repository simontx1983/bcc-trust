<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Integration\PeepSoBanListener;
use BCC\Trust\Core\Repositories\MemberBanRepository;
use BCC\Trust\Core\Support\JwtToken;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** PeepSo reports a role change; what we remembered goes, and on a ban the sign-ins too. */
#[CoversClass(PeepSoBanListener::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoBanListenerTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/peepso-ban-listener-stubs.php';
        PeepSoBanListener::register();
        (new MemberBanRepository())->primeFor([7, 8]);
        self::assertSame(1, $GLOBALS['wpdb']->queries);
    }

    /** @return array<string, array{mixed, string, list<int>, bool}> */
    public static function changes(): array
    {
        return [
            'banned'            => [7, 'ban', [7], true],
            'banned, id as text' => ['7', 'ban', [7], true],
            'lifted'            => [7, 'member', [], true],
            'no member'         => [0, 'ban', [], false],
            'not an id'         => ['x', 'ban', [], false],
        ];
    }

    /** @param list<int> $signedOut */
    #[DataProvider('changes')]
    public function testARoleChange(mixed $userId, string $role, array $signedOut, bool $told): void
    {
        do_action('peepso_action_user_role_change', $userId, $role);

        self::assertSame($signedOut, JwtToken::$revoked);
        self::assertSame($told ? [[7]] : [], $GLOBALS['__bcc_fired']['bcc_user_suspension_changed'] ?? []);
        (new MemberBanRepository())->isBanned(8);
        self::assertSame(1, $GLOBALS['wpdb']->queries, 'nobody else is read again');
        (new MemberBanRepository())->isBanned(7);
        self::assertSame($told ? 2 : 1, $GLOBALS['wpdb']->queries);
    }

    private const END = 'peepso_ban_user_date';

    /** Banned in PeepSo's dialog: ban() writes the date first, and it stays. */
    public function testANewBanKeepsItsOwnEnd(): void
    {
        $user = new \PeepSoUser(7);
        $end  = time() + 86400;

        $user->ban($end);
        self::assertSame([(string) $end], get_user_meta(7, self::END));

        $user->set_user_role('member');
        $user->ban(0);
        self::assertSame([], get_user_meta(7, self::END), 'without an end');
    }

    /** "Until today", chosen after the day has ended in UTC: over at once, not without an end. */
    public function testABanUntilTodayKeepsItsEnd(): void
    {
        $end = time() - 3600;

        (new \PeepSoUser(7))->ban($end);

        self::assertSame([(string) $end], get_user_meta(7, self::END));
    }

    public function testLiftingABanRemovesItsEnd(): void
    {
        $user = new \PeepSoUser(7);
        $user->ban(time() + 86400);

        $user->set_user_role('member'); // PeepSo's Unban does no more than this

        self::assertSame([], get_user_meta(7, self::END));
        $user->set_user_role('ban'); // chosen in the wp-admin member list
        self::assertSame([], get_user_meta(7, self::END), 'the new ban has no end');
    }

    /**
     * What a ban from the member list finds.
     *
     * @return array<string, array{list<mixed>, list<mixed>}> before, after
     */
    public static function leftovers(): array
    {
        $ahead = (string) (time() + 86400);
        $hours = static fn (int $ago): string => (string) (time() - $ago * 3600);
        [$one, $almostADay, $overADay, $twoDays] = [$hours(1), $hours(23), $hours(25), $hours(48)];

        return [
            'long over'             => [['1700000000'], []],
            'two days ago'          => [[$twoDays], []],
            'a little over a day'   => [[$overADay], []],
            'not yet a day ago'     => [[$almostADay], [$almostADay]],
            'an hour ago'           => [[$one], [$one]],
            'ahead'                 => [[$ahead], [$ahead]],
            'two rows, one is over' => [['1700000000', $ahead], [$ahead]],
            'twice the same'        => [['1700000000', '1700000000'], []],
            "none, PeepSo's 0"      => [['0'], ['0']],
            'empty'                 => [[''], ['']],
            'words'                 => [['31 December'], ['31 December']],
            'below zero'            => [['-5'], ['-5']],
            'no text at all'        => [[['a' => 1]], [['a' => 1]]],
            'nothing'               => [[], []],
        ];
    }

    /**
     * @param list<mixed> $before
     * @param list<mixed> $after
     */
    #[DataProvider('leftovers')]
    public function testABanFromTheMemberListOnlyLosesAnEndMoreThanADayOld(array $before, array $after): void
    {
        $GLOBALS['__bcc_meta'] = [7 => [self::END => $before], 8 => [self::END => ['1700000000']]];
        \BCC\Core\Log\Logger::$lines = [];

        (new \PeepSoUser(7))->set_user_role('ban');

        self::assertSame($after, get_user_meta(7, self::END));
        self::assertSame(['1700000000'], get_user_meta(8, self::END), 'nobody else');
        self::assertSame([], \BCC\Core\Log\Logger::$lines);
    }

    /** The rest still happens: what is remembered goes, and the sign-ins end. */
    public function testAnEndThatCannotBeRemovedIsLogged(): void
    {
        $GLOBALS['__bcc_meta'] = [7 => [self::END => ['1700000000']]];
        $GLOBALS['__bcc_meta_delete_fails'] = true;
        \BCC\Core\Log\Logger::$lines = [];

        (new \PeepSoUser(7))->set_user_role('ban');

        self::assertSame(['[MemberBanRepository] old end date not removed'], array_column(\BCC\Core\Log\Logger::$lines, 'message'));
        self::assertSame([7], JwtToken::$revoked);
        self::assertSame([[7]], $GLOBALS['__bcc_fired']['bcc_user_suspension_changed']);
    }

    /** Whoever asks when the change is announced gets the new answer. */
    public function testTheEndIsGoneBeforeTheChangeIsAnnounced(): void
    {
        $GLOBALS['__bcc_meta'] = [7 => [self::END => ['1700000000']]];
        $seen = null;
        add_action('bcc_user_suspension_changed', static function () use (&$seen): void {
            $seen = get_user_meta(7, self::END);
        });

        (new \PeepSoUser(7))->set_user_role('ban');

        self::assertSame([], $seen);
    }

    /** Registered where the plugin starts, beside the gate it feeds. */
    public function testThePluginRegistersIt(): void
    {
        self::assertStringContainsString(
            '\\BCC\\Trust\\Core\\Integration\\PeepSoBanListener::register();',
            (string) file_get_contents(dirname(__DIR__, 2) . '/bcc-trust.php')
        );
    }
}
