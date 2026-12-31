<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** "Lift ban" on the Moderate page: who may press it, and when it is there. */
#[CoversNothing]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class LiftBanPageTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/lift-ban-stubs.php';
        require_once dirname(__DIR__, 2) . '/includes/admin/moderation.php';
    }

    /** Opens the page after the button was pressed, as far as the action. */
    private function press(): void
    {
        $_POST = ['lift_ban' => '', 'user_id' => '7'];
        $_GET  = ['user_id' => '7'];
        ob_start();
        try {
            bcc_trust_render_moderation();
            self::fail('the stand-in stops before a view is drawn');
        } catch (\LiftBanStop $stop) {
            \LiftBanWorld::$stoppedBy = $stop->getMessage();
        } finally {
            ob_end_clean();
        }
    }

    public function testTheButtonLiftsTheBanOfThisMember(): void
    {
        $this->press();

        self::assertSame([7], \LiftBanWorld::$lifted);
        self::assertSame(['bcc_trust_moderation'], \LiftBanWorld::$nonces);
        self::assertSame('view', \LiftBanWorld::$stoppedBy, 'control: the action came before the view');
    }

    public function testWithoutTheRightNothingHappens(): void
    {
        \LiftBanWorld::$mayManage = false;
        $this->press();

        self::assertSame([], \LiftBanWorld::$lifted);
        self::assertSame('wp_die', \LiftBanWorld::$stoppedBy);
    }

    public function testWithoutTheNonceNothingHappens(): void
    {
        \LiftBanWorld::$nonceIsGood = false;
        $this->press();

        self::assertSame([], \LiftBanWorld::$lifted);
        self::assertSame('nonce', \LiftBanWorld::$stoppedBy);
    }

    /** @return array<string, array{array{end: int|null, over: bool}, bool, list<string>}> */
    public static function bans(): array
    {
        $free      = 'The member can post and write again at once.';
        $suspended = 'This account is also suspended and stays read-only.';
        $over      = 'This ban has ended. It clears by itself within the hour, or lift it now.';

        return [
            'a ban'                       => [['end' => null, 'over' => false], false, [$free]],
            'a ban, and suspended'        => [['end' => null, 'over' => false], true, [$suspended]],
            'a ban that is over'          => [['end' => 1700000000, 'over' => true], false, [$over]],
            'over, and suspended as well' => [['end' => 1700000000, 'over' => true], true, [$over, $suspended]],
        ];
    }

    /**
     * @param array{end: int|null, over: bool} $ban
     * @param list<string>                     $sentences
     */
    #[DataProvider('bans')]
    public function testTheButtonSaysWhatItDoes(array $ban, bool $suspended, array $sentences): void
    {
        $html = self::button($ban, $suspended);

        self::assertStringContainsString('<button name="lift_ban"', $html);
        self::assertStringContainsString('name="user_id" value="7"', $html);
        self::assertStringContainsString('value="bcc_trust_moderation"', $html);
        self::assertSame(1, preg_match('~<small>(.*)</small>~s', $html, $small));
        self::assertSame(implode(' ', $sentences), trim((string) preg_replace('~\s+~', ' ', $small[1])));
    }

    public function testWithoutABanThereIsNoButton(): void
    {
        self::assertSame('', self::button(null, true));
    }

    public function testTheButtonStandsWithTheAccountsStandingAndNowhereElse(): void
    {
        $page = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/admin/moderation-user.php');

        self::assertMatchesRegularExpression(
            '~<th>Account</th>\s*<td>\s*<\?php echo \$account\[\'html\'\]; \?>\s*<\?php bcc_trust_render_lift_ban\(~',
            $page
        );
        self::assertSame(1, substr_count($page, '<?php bcc_trust_render_lift_ban('));
    }

    /** @param array{end: int|null, over: bool}|null $ban */
    private static function button(?array $ban, bool $suspended): string
    {
        ob_start();
        bcc_trust_render_lift_ban(7, $ban, $suspended);

        return (string) ob_get_clean();
    }
}
