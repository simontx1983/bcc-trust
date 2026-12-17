<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\AccountRecoveryService as Recovery;
use BCC\Trust\Core\Services\UserLifecycleService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The has-a-password record: one row, right from the start, for every way an
 * account is made, and a reader that is right for accounts that already
 * carry the doubled row.
 *
 * The WordPress double ({@see tests/Stubs/wordpress-user-meta-stubs.php})
 * follows core, and the same sequences were run on a real WordPress core
 * (7.0.2) before this was written; WordPressHasPasswordRecordTest repeats
 * them there when a core is available.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AccountHasPasswordRecordTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/wordpress-user-meta-stubs.php';
        $GLOBALS['__bcc_um'] = ['rows' => [], 'hooks' => [], 'next' => 100, 'users' => []];
        // The hook the plugin registers for a set password.
        $lifecycle = (new \ReflectionClass(UserLifecycleService::class))->newInstanceWithoutConstructor();
        add_action('wp_set_password', [$lifecycle, 'onPasswordSet'], 10, 2);
    }

    /** @return list<mixed> */
    private static function rows(int $userId): array
    {
        return $GLOBALS['__bcc_um']['rows'][$userId][Recovery::META_HAS_PASSWORD] ?? [];
    }

    private static function create(bool $chosen, string $email = 'm@example.test'): int
    {
        $id = Recovery::createAccount(['user_login' => 'u' . uniqid(), 'user_email' => $email, 'user_pass' => 'x', 'meta_input' => ['bcc_handle' => 'h']], $chosen);
        self::assertIsInt($id);

        return $id;
    }

    /** The sign-ups where nobody knows the password: wallet, Google, X and GitHub all call it with false. */
    public function testAnAccountWithARandomPasswordHasOneRowAndItIsNo(): void
    {
        $id = self::create(false);

        self::assertSame(['0'], self::rows($id));
        self::assertFalse(Recovery::hasPassword($id));
    }

    public function testAnAccountWhoseMemberChoseThePasswordHasOneRowAndItIsYes(): void
    {
        $id = self::create(true);

        self::assertSame(['1'], self::rows($id));
        self::assertTrue(Recovery::hasPassword($id));
    }

    public function testSettingAPasswordLaterFlipsTheOneRowAndTheAnswer(): void
    {
        $id = self::create(false);

        wp_set_password('a new password', $id);

        self::assertSame(['1'], self::rows($id));
        self::assertTrue(Recovery::hasPassword($id));
    }

    public function testAnExistingMemberWithTheDoubledRowIsRightAtOnce(): void
    {
        // What core left for a wallet or OAuth sign-up before createAccount().
        $GLOBALS['__bcc_um']['rows'][7][Recovery::META_HAS_PASSWORD] = ['1', '0'];

        self::assertFalse(Recovery::hasPassword(7), 'a "0" row means no password was ever set');

        wp_set_password('a new password', 7);

        self::assertSame(['1', '1'], self::rows(7));
        self::assertTrue(Recovery::hasPassword(7), 'a real password rewrites every row');
    }

    /** @return array<string, array{list<string>, bool|null}> */
    public static function recordShapes(): array
    {
        return [
            'one yes'              => [['1'], true],
            'one no'               => [['0'], false],
            'yes then no'          => [['1', '0'], false],
            'no then yes'          => [['0', '1'], false],
            'two yes'              => [['1', '1'], true],
            'no record, real mail' => [[], null],
        ];
    }

    /** @param list<string> $rows */
    #[\PHPUnit\Framework\Attributes\DataProvider('recordShapes')]
    public function testTheReaderLetsANoRowWin(array $rows, ?bool $expected): void
    {
        if ($rows !== []) {
            $GLOBALS['__bcc_um']['rows'][9][Recovery::META_HAS_PASSWORD] = $rows;
        }
        $GLOBALS['__bcc_um']['users'][9] = ['email' => 'real@example.test'];

        self::assertSame($expected, Recovery::hasPassword(9));
    }

    public function testAnOldWalletAccountWithNoRecordIsNoOnItsPlaceholderEmail(): void
    {
        $GLOBALS['__bcc_um']['users'][9] = ['email' => 'w@' . Recovery::PLACEHOLDER_EMAIL_DOMAIN];

        self::assertFalse(Recovery::hasPassword(9));
    }

    public function testTheCreatorStandsTheHookAsideOnlyWhileItRuns(): void
    {
        self::assertFalse(Recovery::isCreatingAccount());

        self::create(false);

        self::assertFalse(Recovery::isCreatingAccount(), 'and it is released after a create');
        $id = self::create(false);
        wp_set_password('p', $id);
        self::assertSame(['1'], self::rows($id), 'the hook works again for a real password set');
    }

    public function testAFailedCreateReleasesTheHookToo(): void
    {
        // A wp_insert_user that throws must not leave the hook silenced.
        $GLOBALS['__bcc_um']['throw'] = true;
        try {
            Recovery::createAccount(['user_login' => 'x', 'user_email' => 'x@example.test', 'user_pass' => 'p'], false);
            self::fail('expected the insert to throw');
        } catch (\RuntimeException $e) {
            self::assertSame('insert failed', $e->getMessage());
        }

        self::assertFalse(Recovery::isCreatingAccount());
    }

    public function testACallerCannotSmuggleItsOwnRecordIn(): void
    {
        $id = Recovery::createAccount(['user_login' => 'a', 'user_email' => 'a@example.test', 'user_pass' => 'p', 'meta_input' => [Recovery::META_HAS_PASSWORD => '1']], false);

        self::assertSame(['0'], self::rows((int) $id));
    }
}
