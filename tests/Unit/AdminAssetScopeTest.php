<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Admin\AdminMenus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The shared presentation layer must never activate legacy actions on another screen. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AdminAssetScopeTest extends TestCase
{
    /** @return iterable<string, array{string, bool, bool}> */
    public static function screens(): iterable
    {
        foreach (AdminMenus::pageSlugs() as $slug) {
            yield $slug => [$slug, true, in_array($slug, [
                'bcc-trust-dashboard', 'bcc-trust-moderation', 'bcc-trust-debug',
            ], true)];
        }
        foreach (['', 'bcc-developer', 'bcc-system-health', 'bcc-api-keys', 'bcc-unregistered'] as $slug) {
            yield 'outside-' . $slug => [$slug, false, false];
        }
    }

    #[DataProvider('screens')]
    public function testStylesCoverTrustScreensWhileScriptsStayLegacyOnly(string $slug, bool $css, bool $js): void
    {
        require_once __DIR__ . '/../Stubs/admin-assets-stubs.php';
        require_once __DIR__ . '/../../includes/enqueue.php';
        $_GET = ['page' => $slug];
        \BccAdminAssetsLog::$styles = [];
        \BccAdminAssetsLog::$scripts = [];

        \bcc_trust_enqueue_admin('');

        self::assertSame($css ? ['bcc-trust-admin-dashboard'] : [], \BccAdminAssetsLog::$styles);
        self::assertSame($js ? ['bcc-trust-admin'] : [], \BccAdminAssetsLog::$scripts);
    }
}
