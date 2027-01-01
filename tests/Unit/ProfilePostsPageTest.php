<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Admin\ProfilePostsPage;
use BCC\Trust\Core\Support\ProfilePostSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The site-wide switch: administrators only, from the form only, with an audit row. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(ProfilePostsPage::class)]
#[CoversClass(ProfilePostSettings::class)]
final class ProfilePostsPageTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/onchain-admin-action-stubs.php';
        require_once __DIR__ . '/../Stubs/profile-posts-page-stubs.php';
        \BccAdminTestState::reset();
        \BccAdminTestState::$validNonceAction = 'bcc_profile_posts_save';
        \BCC\Trust\Core\Security\AuditLogger::reset();
        $GLOBALS['__bcc_options']  = [];
        $_POST                     = ['enabled' => '1'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    private static function save(): \Throwable
    {
        try {
            ProfilePostsPage::handleSave();
        } catch (\BccAdminRedirect | \BccAdminDie $stop) {
            return $stop;
        }
    }

    public function testItIsOffUntilAnAdministratorTurnsItOn(): void
    {
        self::assertFalse(ProfilePostSettings::isOn());

        self::assertInstanceOf(\BccAdminRedirect::class, self::save());
        self::assertTrue(ProfilePostSettings::isOn());
        self::assertSame([['before' => false, 'after' => true]], array_column(\BCC\Trust\Core\Security\AuditLogger::$rows, 'meta'));

        $_POST = [];
        self::save();
        self::assertFalse(ProfilePostSettings::isOn(), 'an unticked box sends nothing');
    }

    public function testNobodyElseAndNoOtherWaySavesIt(): void
    {
        \BccAdminTestState::$can = false;
        self::assertInstanceOf(\BccAdminDie::class, self::save(), 'not an administrator');

        \BccAdminTestState::$can              = true;
        \BccAdminTestState::$validNonceAction = 'another_form';
        self::assertInstanceOf(\BccAdminDie::class, self::save(), 'not from this form');

        \BccAdminTestState::$validNonceAction = 'bcc_profile_posts_save';
        $_SERVER['REQUEST_METHOD']            = 'GET';
        self::assertInstanceOf(\BccAdminDie::class, self::save(), 'a link');

        self::assertSame([], $GLOBALS['__bcc_options']);
        self::assertSame([], \BCC\Trust\Core\Security\AuditLogger::$rows);
    }

    public function testThePageShowsTheStoredChoiceToAdministratorsOnly(): void
    {
        $page = static function (): string {
            ob_start();
            ProfilePostsPage::render();
            return (string) ob_get_clean();
        };

        self::assertStringNotContainsString(' checked', $page());
        ProfilePostSettings::save(true);
        self::assertStringContainsString(' checked', $page());

        \BccAdminTestState::$can = false;
        self::assertSame('', $page());
    }

    public function testThePageItselfNeedsAnAdministrator(): void
    {
        ProfilePostsPage::registerMenu();

        self::assertSame(['manage_options', 'bcc-profile-posts'], array_slice($GLOBALS['__bcc_submenus'][0], 3, 2));
    }
}
