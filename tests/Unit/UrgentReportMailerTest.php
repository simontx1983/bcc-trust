<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\ContentReportService;
use BCC\Trust\Core\Services\UrgentReportMailer;
use BCC\Trust\Core\Support\UrgentReportReasons;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Staff get a mail when something a member wrote is reported for a reason they must see first, and it names nobody. */
#[CoversClass(UrgentReportMailer::class)]
#[CoversClass(UrgentReportReasons::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class UrgentReportMailerTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/urgent-report-mail-stubs.php';
        $GLOBALS['__urm'] = ['allow' => true, 'queue' => true, 'sent' => true, 'origin' => 'https://site.example', 'throttle' => [], 'jobs' => [], 'mails' => [], 'logs' => [], 'counted' => [], 'hooks' => []];
        UrgentReportMailer::register();
    }

    /** As WordPress calls it: with what the report's own action carries. */
    private static function report(string $reason, string $kind = ContentReportService::KIND_FEED_ITEM): void
    {
        [$callback, , $args] = $GLOBALS['__urm']['hooks']['bcc_content_reported'];
        $callback(...array_slice([9, $kind, 700, 31, $reason], 0, $args));
    }

    public function testOnlyTheseReasonsCauseAMail(): void
    {
        foreach (ContentReportService::REASON_CODES as $reason) {
            self::report($reason);
        }

        self::assertSame(
            array_map(static fn (string $reason): array => [UrgentReportMailer::HOOK, [31, 'feed_item', $reason]], UrgentReportReasons::STAFF_FIRST),
            $GLOBALS['__urm']['jobs']
        );
        self::assertSame([], $GLOBALS['__urm']['logs']);
        self::assertSame([10, 86400, 'urgent_report_mail:9'], $GLOBALS['__urm']['throttle'][0]);
        self::assertGreaterThan(40, $GLOBALS['__urm']['hooks']['bcc_content_reported'][1], 'after the auto-hide and the bell');
    }

    public function testTheMailHoldsTheNumberTheReasonAndALink(): void
    {
        self::report('intimate_picture');
        self::report('under_18', ContentReportService::KIND_ANNOUNCEMENT);
        [$send, , $args] = $GLOBALS['__urm']['hooks'][UrgentReportMailer::HOOK];
        foreach ($GLOBALS['__urm']['jobs'] as [, $job]) {
            $send(...array_slice($job, 0, $args));
        }

        $text = "%s was reported.\n\nReason: %s\n\nPlease look at it now and decide:\nhttps://site.example/admin/moderation\n";
        self::assertSame([
            ['staff@example.test', '[BCC] Urgent: report #31', sprintf($text, 'A post or a comment', 'Intimate picture')],
            ['staff@example.test', '[BCC] Urgent: report #31', sprintf($text, 'An announcement', 'May be under 18')],
        ], $GLOBALS['__urm']['mails']);
    }

    /** The reporter's answer never depends on it, and it is never silent. */
    public function testAMailThatCannotBeQueuedIsLogged(): void
    {
        foreach ([['queue', false, 'not queued'], ['queue', new \RuntimeException('no store'), 'no store'], ['allow', false, 'over the limit per member, or the limit could not be read']] as [$what, $answer, $error]) {
            $GLOBALS['__urm'] = [$what => $answer, 'logs' => []] + $GLOBALS['__urm'];
            self::report('child_abuse');
            self::assertSame([['report_id' => 31, 'error' => $error]], $GLOBALS['__urm']['logs']);
            $GLOBALS['__urm'] = [$what => true] + $GLOBALS['__urm'];
        }
    }

    public function testAMailThatIsNotSentFailsItsJob(): void
    {
        $GLOBALS['__urm']['sent']   = false;
        $GLOBALS['__urm']['origin'] = null;
        try {
            UrgentReportMailer::send(31, 'feed_item', 'child_abuse');
            self::fail('a failed send has to be seen');
        } catch (\RuntimeException) {
            self::assertSame([['report_id' => 31, 'error' => 'wp_mail failed']], $GLOBALS['__urm']['logs']);
            self::assertSame(['urgent_report_notification'], $GLOBALS['__urm']['counted']);
            self::assertStringContainsString("\nhttps://example.test/wp-admin/\n", $GLOBALS['__urm']['mails'][0][2]);
        }
    }
}
