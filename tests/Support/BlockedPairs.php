<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Support;

/**
 * Who has blocked whom, for the tests of threads and reactions. The double
 * for bcc-core's PeepSoBlockRepository (tests/Stubs/blocked-pairs-stubs.php)
 * answers from it. The real statements are bcc-core's own tests and
 * CommentBlockFilterIntegrationTest's.
 */
final class BlockedPairs
{
    /** @var list<array{0: int, 1: int}> [who blocked, whom] */
    public static array $pairs = [];

    /** The block table cannot be read. */
    public static bool $unreadable = false;

    /** @var list<array{0: int, 1: list<int>}> every read that ran: the viewer and whom it asked about */
    public static array $reads = [];

    public static function reset(): void
    {
        self::$pairs      = [];
        self::$unreadable = false;
        self::$reads      = [];
    }

    /** @return iterable<string, array{0: array{0: int, 1: int}}> both directions between two members */
    public static function directions(int $viewer, int $other): iterable
    {
        yield 'the viewer blocked them' => [[$viewer, $other]];
        yield 'they blocked the viewer' => [[$other, $viewer]];
    }
}
