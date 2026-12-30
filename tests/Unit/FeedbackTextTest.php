<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\FeedbackService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The words of a feedback message, as they are kept. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FeedbackTextTest extends TestCase
{
    private static function text(string $typed): ?string
    {
        return (new \ReflectionMethod(FeedbackService::class, 'text'))->invoke(null, $typed);
    }

    public function testBlanksGoAtBothEndsOnly(): void
    {
        self::assertSame("a \u{00A0} b\n\nc", self::text(" \n\u{3000}\ta \u{00A0} b\r\n\r\nc\u{2003}\n "));
        self::assertSame('', self::text(" \n\u{00A0} "));
        self::assertSame('a', self::text('a'));
    }

    public function testWhatNobodyCanSeeIsNoText(): void
    {
        self::assertSame('', self::text(" \u{200B}\n\u{2060}\u{FEFF}\u{200D} "));
        self::assertSame("\u{1F469}\u{200D}\u{1F527}", self::text("\u{1F469}\u{200D}\u{1F527}"), 'a joined emoji stays whole');
        self::assertSame('7', self::text('7'));
        self::assertSame('?', self::text('?'));
    }

    /** Also without compiled patterns, and with little room to try again. */
    public function testALongRunOfBlanksIsReadOnce(): void
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '500');
        $run = str_repeat(' ', 5000);

        self::assertSame("a{$run}b", self::text("{$run}a{$run}b{$run}"));
    }
}
