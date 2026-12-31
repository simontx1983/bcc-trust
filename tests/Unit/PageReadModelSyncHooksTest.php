<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\PageReadModelSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** What a privacy change does to the pages is in PageReadModelSyncIntegrationTest. */
#[CoversClass(PageReadModelSync::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageReadModelSyncHooksTest extends TestCase
{
    public function testAPrivacyChangeIsHeardWithTheListOfWhatChanged(): void
    {
        require_once dirname(__DIR__) . '/Stubs/page-read-model-sync-hooks-stubs.php';

        PageReadModelSync::register();

        self::assertSame(
            [[[PageReadModelSync::class, 'onPrivacyChanged'], 20, 2]],
            $GLOBALS['__bcc_rm_hooks']['bcc_privacy_settings_changed'] ?? null
        );
    }
}
