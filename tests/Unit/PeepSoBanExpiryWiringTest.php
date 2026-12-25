<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Integration\PeepSoBanExpiry;
use BCC\Trust\Core\Services\CronService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Scheduled hourly, known to the health page, and bound. What it does: PeepSoBanExpiryIntegrationTest. */
#[CoversClass(PeepSoBanExpiry::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoBanExpiryWiringTest extends TestCase
{
    public function testTheJobIsOwnedHourlyExpectedAndBound(): void
    {
        self::assertSame('hourly', CronService::ownedJobs()[PeepSoBanExpiry::CRON_HOOK] ?? null);

        $expected = require dirname(__DIR__, 2) . '/includes/cron-hooks.php';
        self::assertSame('hourly', $expected['recurring'][PeepSoBanExpiry::CRON_HOOK]['interval'] ?? null);

        self::assertStringContainsString(
            "\nadd_action(\\BCC\\Trust\\Core\\Integration\\PeepSoBanExpiry::CRON_HOOK, [\\BCC\\Trust\\Core\\Integration\\PeepSoBanExpiry::class, 'runScheduled']);",
            str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/bcc-trust.php'))
        );
    }
}
