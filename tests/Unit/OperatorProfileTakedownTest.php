<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Core\Services\Admin\ModerationService;
use BCC\Trust\Onchain\REST\OperatorProfileEndpoint;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The operator-profile take-down outside the SQL: what the operator is told,
 * what the staff action writes to the admin log, and what wp-admin shows.
 */
#[CoversNothing]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class OperatorProfileTakedownTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/operator-profile-takedown-stubs.php';
    }

    /** @return array<string, mixed> */
    private static function profile(?string $hiddenAt = null): array
    {
        return [
            'user_id'            => 7,
            'brand_name'         => '<b>Brand</b>',
            'bio'                => '<script>alert(1)</script>',
            'website_url'        => 'https://op.example/?a=1&b="2"',
            'x_url'              => '',
            'discord_url'        => '',
            'telegram_url'       => '',
            'youtube_url'        => '',
            'links'              => '',
            'logo_attachment_id' => 4242,
            'hidden_at'          => $hiddenAt,
            'updated_at'         => '2026-12-01 00:00:00',
        ];
    }

    /** @return array<string, mixed> */
    private function read(): array
    {
        $response = (new OperatorProfileEndpoint())->get(new \WP_REST_Request());
        self::assertSame(200, $response->status);

        return $response->data;
    }

    // ── What the operator is told ───────────────────────────────────────

    public function testAHiddenOperatorSeesTheirSavedValuesAndCanStillEdit(): void
    {
        \TakedownWorld::$profile = self::profile('2026-12-10 08:30:00');
        \TakedownWorld::$claims  = [(object) ['page_id' => 5, 'validator_id' => 1, 'operator_address' => 'cosmosvaloper1one']];

        $data = $this->read();

        self::assertSame('2026-12-10T08:30:00Z', $data['hidden_at']);
        self::assertSame(['allowed' => true, 'unlock_hint' => null, 'reason_code' => null], $data['permissions']['can_edit']);
        self::assertSame('<script>alert(1)</script>', $data['profile']['bio']);
        self::assertArrayNotHasKey('hidden_at', $data['profile']);
        self::assertSame('<script>alert(1)</script>', $data['pages'][0]['effective']['bio']);
    }

    /** The list of an operator's pages names each validator as its page does. */
    public function testEachPageNamesItsValidator(): void
    {
        \TakedownWorld::$profile = self::profile();
        $claim = static fn (int $page, ?string $moniker, ?string $title): object => (object) [
            'page_id' => $page, 'validator_id' => $page, 'operator_address' => 'cosmosvaloper1one', 'moniker' => $moniker, 'page_title' => $title,
        ];
        \TakedownWorld::$claims = [$claim(5, 'Named', 'Old name'), $claim(6, null, 'Page title'), $claim(7, '', 'cosmosvaloper1one')];

        self::assertSame(
            ['Named', 'Page title', 'Unnamed validator cosmos...1one'],
            array_map(static fn (array $page): string => $page['validator']['moniker'], $this->read()['pages'])
        );
    }

    public function testAProfileThatIsNotHiddenHasNoHiddenTime(): void
    {
        \TakedownWorld::$profile = self::profile();
        \TakedownWorld::$claims  = [(object) ['page_id' => 5, 'validator_id' => 1, 'operator_address' => 'cosmosvaloper1one']];

        self::assertNull($this->read()['hidden_at']);
    }

    public function testASuspendedOperatorIsToldTheyCannotEdit(): void
    {
        \TakedownWorld::$suspended = true;
        \TakedownWorld::$claims    = [(object) ['page_id' => 5, 'validator_id' => 1, 'operator_address' => 'cosmosvaloper1one']];

        self::assertSame(
            ['allowed' => false, 'unlock_hint' => 'Your account is suspended.', 'reason_code' => 'suspended'],
            $this->read()['permissions']['can_edit']
        );
    }

    public function testAMemberWithNoVerifiedValidatorCannotEdit(): void
    {
        $canEdit = $this->read()['permissions']['can_edit'];

        self::assertFalse($canEdit['allowed']);
        self::assertSame('not_operator', $canEdit['reason_code']);
    }

    // ── The staff action and its log ────────────────────────────────────

    /** @return array{success: bool, message: string} */
    private function staff(int $userId, bool $hidden): array
    {
        $service = (new ReflectionClass(ModerationService::class))->newInstanceWithoutConstructor();
        ob_start();
        try {
            return $service->setOperatorProfileHidden($userId, $hidden);
        } finally {
            ob_end_clean();
        }
    }

    public function testHidingAndShowingEachLogWhoDidIt(): void
    {
        self::assertTrue($this->staff(7, true)['success']);
        self::assertTrue($this->staff(7, false)['success']);

        self::assertSame([['hide', 7], ['unhide', 7]], \TakedownWorld::$writes);
        self::assertSame(
            ['admin_hide_operator_profile', 'admin_show_operator_profile'],
            array_column(\TakedownWorld::$audit, 'action')
        );
        foreach (\TakedownWorld::$audit as $entry) {
            self::assertSame(7, $entry['target']);
            self::assertSame('user', $entry['type']);
            self::assertSame(99, $entry['meta']['admin_id']);
            self::assertSame('A Staff Member', $entry['meta']['admin_name']);
        }
    }

    public function testAFailedWriteIsReportedAndNotLogged(): void
    {
        \TakedownWorld::$writeFails = true;

        self::assertFalse($this->staff(7, true)['success']);
        self::assertFalse($this->staff(0, true)['success']);
        self::assertSame([], \TakedownWorld::$audit);
    }

    /** @return array<string, array{string, string}> post key, the write it must make */
    public static function moderationButtons(): array
    {
        return [
            'Hide' => ['hide_operator_profile', 'hide'],
            'Show' => ['show_operator_profile', 'unhide'],
        ];
    }

    #[DataProvider('moderationButtons')]
    public function testEachModerationButtonGoesItsOwnWay(string $postKey, string $write): void
    {
        require_once __DIR__ . '/../Stubs/moderation-router-wp-stubs.php';
        require_once dirname(__DIR__, 2) . '/includes/admin/moderation.php';
        $_POST = [$postKey => '1', 'user_id' => '7'];
        // The router runs the action and then draws a view, which needs a
        // whole wp-admin. The action is what is under test.
        $_GET = ['user_id' => '7'];

        ob_start();
        try {
            bcc_trust_render_moderation();
        } catch (\Error) {
        } finally {
            ob_end_clean();
            $_POST = [];
            $_GET  = [];
        }

        self::assertSame([[$write, 7]], \TakedownWorld::$writes);
    }

    public function testARowWithNothingInItIsNoProfile(): void
    {
        $empty = self::profile('2026-12-10 08:30:00');
        foreach (['brand_name', 'bio', 'website_url'] as $field) {
            $empty[$field] = '';
        }
        $empty['logo_attachment_id'] = null;
        \TakedownWorld::$profile = $empty;

        $data = $this->read();

        self::assertNull($data['profile']);
        self::assertSame('2026-12-10T08:30:00Z', $data['hidden_at'], 'the take-down is still reported');
    }

    // ── The wp-admin panel ──────────────────────────────────────────────

    /**
     * @param array<string, mixed>|null              $profile
     * @param array<int, array<string, string|null>> $overrides
     */
    private function panel(?array $profile, array $overrides = [], bool $suspended = false): string
    {
        require_once dirname(__DIR__, 2) . '/includes/admin/moderation-user.php';
        ob_start();
        bcc_trust_render_operator_profile_panel(7, $profile, $overrides, $suspended);

        return (string) ob_get_clean();
    }

    public function testTheSavedTextIsShownEscaped(): void
    {
        $html = $this->panel(self::profile(), [5 => ['bio' => '<img src=x onerror=alert(2)>', 'brand_name' => null]]);

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringNotContainsString('<b>Brand', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $html);
        self::assertStringContainsString('Description on page 5', $html);
        self::assertStringNotContainsString('Name on page 5', $html, 'an inherited field is not an override');
        self::assertStringContainsString('https://bcc.test/logo-4242.png', $html);
    }

    /** The names of the two new boxes were approved with the feature; a link is text here, not a way out. */
    public function testOwnLinksAreShownAsPlainText(): void
    {
        $links = static fn (string $label): string => (string) json_encode([['label' => $label, 'url' => 'https://op.example/?a=1&b=2']]);
        $html  = $this->panel(
            ['links' => $links('<i>Docs</i>'), 'youtube_url' => 'https://youtu.be/abc'] + self::profile(),
            [5 => ['links' => $links('Page only')], 6 => ['links' => '']]
        );

        self::assertStringContainsString('Own links', $html);
        self::assertStringContainsString('YouTube', $html);
        self::assertStringContainsString('https://youtu.be/abc', $html);
        self::assertStringContainsString('&lt;i&gt;Docs&lt;/i&gt;: https://op.example/?a=1&amp;b=2', $html);
        self::assertStringContainsString('Own links on page 5', $html);
        self::assertStringContainsString('Page only: https://op.example/', $html);
        self::assertStringNotContainsString('href="https://op.example', $html);
        self::assertStringNotContainsString('[{', $html, 'never the stored text itself');
    }

    public function testTheButtonMatchesTheState(): void
    {
        $showing = $this->panel(self::profile());
        self::assertStringContainsString('name="hide_operator_profile"', $showing);
        self::assertStringNotContainsString('name="show_operator_profile"', $showing);
        self::assertStringContainsString('value="bcc_trust_moderation"', $showing);
        self::assertStringContainsString('delete it in the Media Library', $showing);

        $hidden = $this->panel(self::profile('2026-12-10 08:30:00'));
        self::assertStringContainsString('name="show_operator_profile"', $hidden);
        self::assertStringNotContainsString('name="hide_operator_profile"', $hidden);
        self::assertStringContainsString('Hidden by staff since 2026-12-10 08:30:00 UTC', $hidden);
        self::assertStringContainsString('&lt;script&gt;', $hidden, 'the current text stays visible to staff while hidden');

        self::assertStringContainsString('while this account is suspended', $this->panel(self::profile(), [], true));
    }

    public function testStaffAreToldWhenTheProfileCannotBeRead(): void
    {
        require_once dirname(__DIR__, 2) . '/includes/admin/moderation-user.php';
        $draw = static function (): string {
            ob_start();
            bcc_trust_render_operator_profile_of(7, false);

            return (string) ob_get_clean();
        };
        \TakedownWorld::$claims    = [(object) ['page_id' => 5], (object) ['page_id' => null]];
        \TakedownWorld::$profile   = self::profile();
        \TakedownWorld::$overrides = [5 => ['bio' => 'Page text']];
        self::assertStringContainsString('Page text', $draw());

        foreach (['profile', 'overrides'] as $read) {
            \TakedownWorld::$unreadable = $read;
            self::assertStringContainsString('The operator profile could not be read.', $draw());
        }
    }

    public function testAMemberWithNoOperatorProfileGetsNoPanel(): void
    {
        self::assertSame('', $this->panel(null));
    }
}
