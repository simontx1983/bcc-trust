<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Repositories\ContentReportRepository;
use BCC\Trust\Core\Services\ContentReportService;
use BCC\Trust\Core\Support\UrgentReportReasons;
use BCC\Trust\Disputes\Domain\UserReportReasons;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** One list of reasons for reporting a post and one for a member; both hold the three urgent ones. */
#[CoversClass(UserReportReasons::class)]
final class ReportReasonsTest extends TestCase
{
    public function testAPostAndAMemberCanBeReportedForEachOfThem(): void
    {
        self::assertSame([], array_diff(UrgentReportReasons::STAFF_FIRST, ContentReportService::REASON_CODES));
        self::assertSame([], array_diff(UrgentReportReasons::STAFF_FIRST, array_keys(UserReportReasons::LABELS)));
    }

    /** They are stored in VARCHAR(40), and cleaned with sanitize_key(). */
    public function testEveryReasonIsAKeyThatFits(): void
    {
        foreach ([...ContentReportService::REASON_CODES, ...array_keys(UserReportReasons::LABELS)] as $code) {
            self::assertMatchesRegularExpression('/^[a-z0-9_]{1,40}$/', $code);
        }
    }

    public function testStaffCanFilterTheQueueByEveryReason(): void
    {
        $build = new \ReflectionMethod(ContentReportRepository::class, 'buildAdminFilterClauses');
        foreach (ContentReportService::REASON_CODES as $code) {
            self::assertSame([['r.reason_code = %s'], [$code]], array_slice($build->invoke(null, null, ['reason' => $code]), 0, 2));
        }
        self::assertSame([[], []], array_slice($build->invoke(null, null, ['reason' => 'made_up']), 0, 2));
    }

    public function testStaffReadWordsAndAnUnknownKeyAsItIs(): void
    {
        self::assertSame(['May be under 18', 'Intimate picture', 'Child abuse material'], array_map(UserReportReasons::label(...), UrgentReportReasons::STAFF_FIRST));
        self::assertSame('older_key', UserReportReasons::label('older_key'));
    }
}
