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

    /** Registered where the plugin starts, beside the gate it feeds. */
    public function testThePluginRegistersIt(): void
    {
        self::assertStringContainsString(
            '\\BCC\\Trust\\Core\\Integration\\PeepSoBanListener::register();',
            (string) file_get_contents(dirname(__DIR__, 2) . '/bcc-trust.php')
        );
    }
}
