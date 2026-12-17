<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\AccountSecurityMailer;
use BCC\Trust\Core\Services\AuthMailer;
use BCC\Trust\Core\Support\PlainTextFields;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A member's name in an email. WordPress stores it entity-encoded
 * ("Tom &amp; Jerry"); the mail greeting shows the text as typed.
 *
 *   - a plain-text mail (account security) shows "Tom & Jerry" and "<",
 *     not "&amp;" or "&lt;";
 *   - an HTML mail (sign-in) still escapes what it prints, so the page
 *     shows "Tom & Jerry" and a typed "<" can never open a tag;
 *   - a name can never add a line to a subject or a header: the subject
 *     is the same with every name, and a line break in a name is a space.
 *
 * Separate processes: the WordPress shims must not leak.
 */
#[CoversClass(PlainTextFields::class)]
#[CoversClass(AccountSecurityMailer::class)]
#[CoversClass(AuthMailer::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MailDisplayNameTest extends TestCase
{
    private const USER = 41;

    /** As WordPress stores what a member typed: Tom & Jerry <3 */
    private const STORED = 'Tom &amp; Jerry &lt;3';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        $this->giveTheMemberTheName(self::STORED);
    }

    private function giveTheMemberTheName(string $stored): void
    {
        $GLOBALS['__bcc_ph'] = [
            'users' => [self::USER => ['email' => 'member@example.test', 'login' => 'member', 'display' => $stored]],
            'meta'  => [self::USER => ['_bcc_email_verified' => '1']],
        ];
    }

    public function testAPlainTextMailShowsTheNameAsTyped(): void
    {
        AccountSecurityMailer::signInMethodAdded(self::USER, 'github', false);

        $body = $GLOBALS['__bcc_ph']['security_mail'][0]['body'];
        self::assertStringContainsString('Hello Tom & Jerry <3,', $body);
        self::assertStringNotContainsString('&amp;', $body);
        self::assertStringNotContainsString('&lt;', $body);
    }

    public function testAnHtmlMailStillEscapesTheNameItPrints(): void
    {
        AuthMailer::sendPasswordResetEmail(self::USER, 'member@example.test', 'https://example.test/reset', '203.0.113.9');

        $html = $GLOBALS['__bcc_ph']['mail'][0]['html'];
        // Typed "Tom & Jerry <3": the page shows exactly that, so the markup holds it escaped ONCE.
        self::assertStringContainsString('Hello, Tom &amp; Jerry &lt;3', $html);
        self::assertStringNotContainsString('&amp;amp;', $html, 'not escaped twice, which the page would show as "&amp;"');
        self::assertStringNotContainsString('Jerry <3', $html, 'a typed "<" never reaches the markup raw');
    }

    public function testATypedTagIsNeverRawInAnHtmlMail(): void
    {
        $this->giveTheMemberTheName('&lt;script&gt;alert(1)&lt;/script&gt;');

        AuthMailer::sendPasswordResetEmail(self::USER, 'member@example.test', 'https://example.test/reset', '203.0.113.9');

        $html = $GLOBALS['__bcc_ph']['mail'][0]['html'];
        self::assertStringNotContainsString('<script>alert(1)', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function testALineBreakInANameAddsNoLineToTheSubjectOrAHeader(): void
    {
        $this->giveTheMemberTheName("Mallory\r\nBcc: victim@example.test\r\nSubject: hi");

        AccountSecurityMailer::signInMethodAdded(self::USER, 'github', false);
        AuthMailer::sendPasswordResetEmail(self::USER, 'member@example.test', 'https://example.test/reset', '203.0.113.9');

        $text = $GLOBALS['__bcc_ph']['security_mail'][0];
        $html = $GLOBALS['__bcc_ph']['mail'][0];
        foreach ([$text['subject'], $html['subject']] as $subject) {
            self::assertStringNotContainsString("\n", $subject);
            self::assertStringNotContainsString("\r", $subject);
            self::assertStringNotContainsString('Mallory', $subject, 'the name is never in a subject');
        }
        // The greeting stays ONE line: the break became a space.
        self::assertStringContainsString('Hello Mallory Bcc: victim@example.test Subject: hi,', $text['body']);
        self::assertStringNotContainsString("Mallory\r", $text['body']);
        self::assertStringNotContainsString("Mallory\n", $text['body']);
    }

    public function testForMailKeepsAPlainNameAndAHandleFallback(): void
    {
        self::assertSame('Alex Rivera', PlainTextFields::forMail('Alex Rivera'));
        self::assertSame('a b', PlainTextFields::forMail("a\t\r\n\0 b"));
        self::assertSame('', PlainTextFields::forMail(" \r\n"));
        self::assertSame('&amp;', PlainTextFields::forMail('&amp;amp;'), 'one decode, as the encoding was one');
    }
}
