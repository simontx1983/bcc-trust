<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\CommentStokeEndpoint;
use BCC\Trust\Core\REST\HelpfulMarkEndpoint;
use BCC\Trust\Core\REST\StokeEndpoint;
use BCC\Trust\Tests\Support\PostGroupFactsWpdb;
use BCC\Trust\Tests\Support\SuspendedMembers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * While a member is suspended their posts take no new reactions, and whoever
 * reacted before can still take that back. Through the real endpoints and the
 * real gate.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SuspendedPostReactionsTest extends TestCase
{
    private const READER  = 7;
    private const POSTER  = 30;
    private const POST    = 101;
    private const COMMENT = 207;
    private const UNKNOWN = 999;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/reaction-endpoints-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/group-interaction-gate-stubs.php';
        $core = rtrim((string) (getenv('BCC_CORE_SRC') ?: dirname(__DIR__, 3) . '/bcc-core/src'), '/\\');
        require_once $core . '/Feed/FeedItemNormalizer.php';
        require_once $core . '/Feed/ReactionGrammarMap.php';

        $GLOBALS['__bcc_reactor']         = self::READER;
        $GLOBALS['__bcc_reaction_events'] = [];
        $GLOBALS['__bcc_gig']             = [
            'acts'         => [
                self::POST    => ['external_id' => 1001, 'author' => self::POSTER],
                self::COMMENT => ['external_id' => 2007, 'author' => 31],
            ],
            'comments'     => [self::COMMENT => ['parent_post_id' => 1001, 'parent_act_id' => self::POST]],
            'post_type'    => [1001 => 'peepso-post', 2007 => 'peepso-comment'],
            'group_of'     => [],
            'members'      => [],
            'access_calls' => [],
            'reactions'    => ['stokes' => [], 'marks' => []],
        ];
        $GLOBALS['wpdb'] = new PostGroupFactsWpdb(static fn (): string => '');

        SuspendedMembers::reset();
        SuspendedMembers::$suspended = [self::POSTER];
    }

    /** @return iterable<string, array{class-string, string, string, int, string}> endpoint, add, remove, act, table */
    public static function reactions(): iterable
    {
        yield 'stoke on the post'        => [StokeEndpoint::class, 'addStoke', 'removeStoke', self::POST, 'stokes'];
        yield 'stoke on a comment'       => [CommentStokeEndpoint::class, 'addStoke', 'removeStoke', self::COMMENT, 'stokes'];
        yield 'helpful mark on the post' => [HelpfulMarkEndpoint::class, 'addPostMark', 'removePostMark', self::POST, 'marks'];
        yield 'helpful on a comment'     => [HelpfulMarkEndpoint::class, 'addCommentMark', 'removeCommentMark', self::COMMENT, 'marks'];
    }

    /** @param class-string $endpoint */
    #[DataProvider('reactions')]
    public function testAReactionOfOnesOwnCanBeTakenBack(string $endpoint, string $add, string $remove, int $actId, string $table): void
    {
        $GLOBALS['__bcc_gig']['reactions'][$table] = ["{$actId}:" . self::READER => true, "{$actId}:8" => true];

        self::assertSame(200, self::call($endpoint, $remove, $actId)->get_status());
        self::assertSame(["{$actId}:8"], array_keys($GLOBALS['__bcc_gig']['reactions'][$table]), 'only the own one is gone');
    }

    /** @param class-string $endpoint */
    #[DataProvider('reactions')]
    public function testANewOneIsRefusedEvenWithAnOldOneThere(string $endpoint, string $add, string $remove, int $actId, string $table): void
    {
        $unknown = self::call($endpoint, $add, self::UNKNOWN);

        self::assertEquals($unknown, self::call($endpoint, $add, $actId));
        self::assertSame([], $GLOBALS['__bcc_gig']['reactions'][$table]);

        $GLOBALS['__bcc_gig']['reactions'][$table] = ["{$actId}:" . self::READER => true];
        self::assertEquals($unknown, self::call($endpoint, $add, $actId));
        self::assertSame([], $GLOBALS['__bcc_reaction_events']);
    }

    /** @param class-string $endpoint */
    #[DataProvider('reactions')]
    public function testWithNothingToTakeBackTheAnswerIsTheUnknownIds(string $endpoint, string $add, string $remove, int $actId, string $table): void
    {
        $GLOBALS['__bcc_gig']['reactions'][$table] = ["{$actId}:8" => true];

        $answer = self::call($endpoint, $remove, $actId);
        self::assertSame(404, $answer->get_status());
        self::assertEquals(self::call($endpoint, $remove, self::UNKNOWN), $answer);
    }

    /** @param class-string $endpoint */
    #[DataProvider('reactions')]
    public function testBothWorkWhenNobodyIsSuspended(string $endpoint, string $add, string $remove, int $actId, string $table): void
    {
        SuspendedMembers::$suspended = [];

        self::assertSame(200, self::call($endpoint, $add, $actId)->get_status());
        self::assertSame(["{$actId}:" . self::READER], array_keys($GLOBALS['__bcc_gig']['reactions'][$table]));
        self::assertSame(200, self::call($endpoint, $remove, $actId)->get_status());
        self::assertSame(200, self::call($endpoint, $remove, $actId)->get_status(), 'taking nothing back is still no error');
    }

    /** @param class-string $endpoint */
    private static function call(string $endpoint, string $method, int $actId): \WP_REST_Response
    {
        return (new \ReflectionClass($endpoint))->newInstanceWithoutConstructor()->{$method}(new \WP_REST_Request($actId));
    }
}
