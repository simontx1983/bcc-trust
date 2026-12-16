<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Admin\ValidatorLogoPanel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The staff screen that takes an automatic validator logo down, and back. */
#[CoversClass(ValidatorLogoPanel::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorLogoPanelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/validator-logo-panel-stubs.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST                     = ['validator_id' => '41', 'logo_q' => 'harbor nodes'];
        $_GET                      = [];
    }

    private static function submit(string $handler): string
    {
        try {
            ValidatorLogoPanel::$handler();
        } catch (\LogoPanelStop $stop) {
            return $stop->getMessage();
        }
        self::fail('the handler returned');
    }

    public function testRemovingIsGatedNoncedAuditedAndReturnsToTheSearch(): void
    {
        self::assertSame('redirected', self::submit('handle_remove'));

        self::assertSame(['bcc_validator_logo_remove_41'], \LogoPanel::$nonces);
        self::assertSame([['remove', 41]], \LogoPanel::$serviceCalls);
        self::assertSame([['admin_remove_validator_logo', 41, 'validator']], \LogoPanel::$audits);
        self::assertStringContainsString('subtab=logos&logo_result=removed&logo_q=harbor%20nodes', \LogoPanel::$redirect);
    }

    public function testAllowingAgainIsAuditedToo(): void
    {
        \LogoPanel::$serviceResult = 'restored';

        self::submit('handle_allow');

        self::assertSame(['bcc_validator_logo_allow_41'], \LogoPanel::$nonces);
        self::assertSame([['allow', 41]], \LogoPanel::$serviceCalls);
        self::assertSame([['admin_allow_validator_logo', 41, 'validator']], \LogoPanel::$audits);
    }

    public function testWithoutTheStaffRightNothingHappens(): void
    {
        \LogoPanel::$caps = ['upload_files', 'edit_posts'];

        foreach (['handle_remove', 'handle_allow'] as $handler) {
            self::assertSame('died 403', self::submit($handler));
        }
        self::assertSame([], \LogoPanel::$serviceCalls);
        self::assertSame([], \LogoPanel::$audits);
    }

    public function testALinkCannotRemoveALogo(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';

        self::assertSame('died 405', self::submit('handle_remove'));
        self::assertSame([], \LogoPanel::$serviceCalls);
    }

    public function testAnUnknownValidatorIsNotAudited(): void
    {
        \LogoPanel::$serviceResult = 'not_found';

        self::submit('handle_remove');

        self::assertSame([], \LogoPanel::$audits);
        self::assertStringContainsString('logo_result=not_found', \LogoPanel::$redirect);
    }

    public function testAFailureIsReportedByReferenceOnly(): void
    {
        \LogoPanel::$serviceThrows = new \RuntimeException('secret path /var/x');

        self::submit('handle_remove');

        self::assertMatchesRegularExpression('/ref=bcc-[0-9a-f]{8}&/', \LogoPanel::$redirect);
        self::assertStringNotContainsString('secret', \LogoPanel::$redirect);
        self::assertSame([['admin_remove_validator_logo_failed', 41, 'validator']], \LogoPanel::$audits);
    }

    public function testTheScreenOffersTheActionThatFitsEachRow(): void
    {
        $row = static fn (int $id, ?string $url, ?string $ref): object => (object) [
            'id' => (string) $id, 'chain_id' => '3', 'operator_address' => "address{$id}",
            'moniker' => "Name <{$id}>", 'logo_url' => $url, 'logo_source_ref' => $ref,
        ];
        \LogoPanel::$found   = [$row(1, 'https://site.test/u/one.png', 'https://a.example/1.png'), $row(2, null, null)];
        \LogoPanel::$removed = [$row(3, null, 'removed-by-staff')];
        $_GET                = ['logo_q' => 'name'];

        ob_start();
        ValidatorLogoPanel::render([(object) ['id' => '3', 'name' => 'Solana']]);
        $html = (string) ob_get_clean();

        self::assertSame(['name'], \LogoPanel::$searches);
        self::assertSame(1, substr_count($html, 'value="bcc_validator_logo_remove"'));
        self::assertSame(1, substr_count($html, 'value="bcc_validator_logo_allow"'));
        self::assertStringContainsString('value="bcc_validator_logo_remove_1"', $html);
        self::assertStringContainsString('value="bcc_validator_logo_allow_3"', $html);
        self::assertStringNotContainsString('bcc_validator_logo_remove_2', $html, 'no logo, nothing to remove');
        self::assertStringContainsString('Name &lt;1&gt;', $html);
        self::assertStringNotContainsString('Name <1>', $html);
        self::assertStringContainsString('Removed by staff', $html);
        self::assertStringContainsString('Solana', $html);
    }

    public function testEveryOutcomeHasItsOwnMessage(): void
    {
        $messages = [];
        foreach (['removed', 'removed_file_kept', 'restored', 'allowed', 'not_found', 'failed'] as $result) {
            $notice = ValidatorLogoPanel::noticeFor($result, 'bcc-1');
            self::assertNotNull($notice, $result);
            $messages[] = $notice['message'];
        }

        self::assertSame($messages, array_unique($messages));
        self::assertNull(ValidatorLogoPanel::noticeFor('', ''));
    }
}
