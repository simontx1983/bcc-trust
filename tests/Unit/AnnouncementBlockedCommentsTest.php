<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\AnnouncementCommentService;
use BCC\Trust\Tests\Support\BlockedPairs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Support/BlockedPairs.php'; // the data providers need it

/**
 * Under an announcement, a reader does not get the comments of members
 * blocked either way. The page's operator and a site admin get every comment,
 * whatever they blocked themselves, so that they can moderate.
 *
 * Whoever may remove a comment still can. Which rows the list leaves out is
 * AnnouncementCommentRepositoryIntegrationTest's.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AnnouncementBlockedCommentsTest extends TestCase
{
    private const VIEWER    = 5;
    private const ADMIN     = 6;
    private const OPERATOR  = 7;
    private const COMMENTER = 42;
    private const PAGE      = 901;
    private const ANN       = 5002;
    private const COMMENT   = 77;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/announcement-operator-authority-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/announcement-endpoint-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/profile-access-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/secret-page-announcement-stubs.php';

        BlockedPairs::reset();
        $GLOBALS['__bcc_admins']       = [self::ADMIN];
        $GLOBALS['__bcc_operators']    = [self::PAGE => self::OPERATOR];
        $GLOBALS['__bcc_options']      = ['bcc_announcements_enabled' => '1'];
        $GLOBALS['__bcc_current_user'] = self::VIEWER;
        $GLOBALS['__bcc_posts']        = [
            self::PAGE => \bcc_ann_post(self::PAGE, 'peepso-page', 70, 0, 'open-page'),
            self::ANN  => \bcc_ann_post(self::ANN, 'bcc_announcement', 70, self::PAGE),
        ];
        $GLOBALS['__bcc_ann'] = [
            'rows'       => [],
            'public'     => [self::PAGE . ':' . self::ANN => \bcc_ann_row(self::ANN, 'notice')],
            'secret'     => [],
            'calls'      => [],
            'hides_for'  => [],
            'comment'    => self::comment(),
        ];
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['__bcc_admins'],
            $GLOBALS['__bcc_operators'],
            $GLOBALS['__bcc_options'],
            $GLOBALS['__bcc_current_user'],
            $GLOBALS['__bcc_posts'],
            $GLOBALS['__bcc_ann']
        );
    }

    /** @return iterable<string, array{0: array{0: int, 1: int}}> */
    public static function blocks(): iterable
    {
        yield from BlockedPairs::directions(self::VIEWER, self::COMMENTER);
    }

    public function testTheListLeavesOutByTheReadersBlocksOnly(): void
    {
        foreach ([self::VIEWER, self::OPERATOR, self::ADMIN, 0] as $viewer) {
            self::assertTrue((new AnnouncementCommentService())->listThread(self::ANN, 20, null, $viewer)['ok'] ?? false);
        }

        self::assertSame([self::VIEWER, 0, 0, 0], $GLOBALS['__bcc_ann']['hides_for'], 'nothing for the operator, an admin, nor signed out');
    }

    /** @param array{0: int, 1: int} $block */
    #[DataProvider('blocks')]
    public function testRemovingALeftOutCommentAnswersAsAMissingOne(array $block): void
    {
        self::assertSame(403, $this->remove(self::VIEWER)['status'] ?? null, 'control: without a block');

        BlockedPairs::$pairs = [$block];
        $leftOut             = $this->remove(self::VIEWER);
        $GLOBALS['__bcc_ann']['comment']->removed_at = '2026-01-02 00:00:00';
        $leftOutTombstone    = $this->remove(self::VIEWER);
        $GLOBALS['__bcc_ann']['comment'] = null;

        self::assertSame(404, $leftOut['status'] ?? null);
        self::assertSame($this->remove(self::VIEWER), $leftOut);
        self::assertSame($leftOut, $leftOutTombstone, 'its tombstone is left out too');
    }

    public function testUnreadableBlocksChangeNoRefusal(): void
    {
        BlockedPairs::$unreadable = true;

        self::assertSame(403, $this->remove(self::VIEWER)['status'] ?? null);

        $GLOBALS['__bcc_ann']['comment']->removed_at = '2026-01-02 00:00:00';
        self::assertSame(409, $this->remove(self::VIEWER)['status'] ?? null);
    }

    public function testTheAuthorStillRemovesTheirOwn(): void
    {
        BlockedPairs::$pairs = [[self::OPERATOR, self::COMMENTER], [self::VIEWER, self::COMMENTER]];

        self::assertRemoved($this->remove(self::COMMENTER), 'author');
    }

    public function testTheOperatorStillRemovesACommentOfAMemberTheyBlocked(): void
    {
        BlockedPairs::$pairs = [[self::OPERATOR, self::COMMENTER]];

        self::assertRemoved($this->remove(self::OPERATOR), 'validator');
    }

    /**
     * An admin has no removal of their own here (they restore, and see the
     * original), so the answer they get for a comment they can read is the
     * one it always was.
     */
    public function testAnAdminsAnswerDoesNotChangeWithTheirBlocks(): void
    {
        $before              = $this->remove(self::ADMIN);
        BlockedPairs::$pairs = [[self::ADMIN, self::COMMENTER]];

        self::assertSame(403, $before['status'] ?? null);
        self::assertSame($before, $this->remove(self::ADMIN));
        self::assertTrue((new AnnouncementCommentService())->adminOriginal(self::COMMENT)['ok'] ?? false, 'the admin view by id');
    }

    /** @return array<string, mixed> */
    private function remove(int $viewerId): array
    {
        return (new AnnouncementCommentService())->remove(self::COMMENT, $viewerId, '2026-01-03 00:00:00');
    }

    /** @param array<string, mixed> $result */
    private static function assertRemoved(array $result, string $actorType): void
    {
        self::assertTrue($result['ok'] ?? false);
        self::assertTrue($result['data']['is_removed'] ?? false);
        self::assertSame($actorType, $GLOBALS['__bcc_ann']['comment']->removed_actor);
    }

    private static function comment(): \stdClass
    {
        return (object) [
            'comment_ID'       => (string) self::COMMENT,
            'comment_post_ID'  => (string) self::ANN,
            'user_id'          => (string) self::COMMENTER,
            'comment_content'  => 'hello',
            'comment_date_gmt' => '2026-01-01 00:00:00',
            'removed_at'       => null,
            'removed_actor'    => null,
        ];
    }
}
