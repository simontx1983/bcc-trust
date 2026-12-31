<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\UserMiniRepository;
use BCC\Trust\Core\Services\MessagesService;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * What a conversation shows when somebody in it deleted their account.
 *
 * bcc-core's eraser leaves an empty message of author 0 and, in a 1-on-1,
 * participant 0. Those are the only signs. A member whose name could not be
 * read looks almost the same and must never be called deleted.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(MessagesService::class)]
final class DeletedMemberThreadTest extends TestCase
{
    private const VIEWER = 7;
    private const PEER   = 8;
    private const OTHER  = 9;
    private const ROOT   = 500;

    private const NOBODY_LEFT = ['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'messaging_unavailable'];

    protected function setUp(): void
    {
        require_once CoreSibling::require('src/Feed/ActivityFeedService.php');
        require_once __DIR__ . '/../Stubs/deleted-member-thread-stubs.php';
        \DmWorld::reset();
        \DmWorld::$participants = [self::VIEWER, self::PEER];
    }

    private static function service(): MessagesService
    {
        return new MessagesService(new UserMiniRepository());
    }

    /** @return array<string, mixed> */
    private static function inboxRow(int $root, int $author, string $text, bool $group = false): array
    {
        return [
            'root_msg_id'        => $root,
            'is_group'           => $group,
            'last_msg_id'        => $root + 1,
            'last_msg_author_id' => $author,
            'last_msg_content'   => $text,
            'last_msg_posted_at' => '2026-12-22 12:00:00',
            'last_activity'      => null,
        ];
    }

    /** @return array<string, mixed> */
    private static function threadRow(int $id, int $author, string $text): array
    {
        return ['id' => $id, 'author_id' => $author, 'body' => $text, 'posted_at' => '2026-12-22 12:00:00', 'post_type' => 'peepso-message'];
    }

    /** What the eraser leaves: core drops participant 0, so the viewer is alone in the list. */
    private static function peerDeleted(): void
    {
        \DmWorld::$participants     = [self::VIEWER];
        \DmWorld::$deletedPeerRoots = [self::ROOT];
    }

    /** @return array<string, mixed> */
    private static function thread(): array
    {
        return self::service()->getThread(self::VIEWER, self::ROOT, 1, 20);
    }

    // ── Thread ───────────────────────────────────────────────────────────

    public function testTheThreadSaysWhichMessagesAreDeletedAndThatTheOtherMemberIs(): void
    {
        self::peerDeleted();
        \DmWorld::$threadRows = [self::threadRow(501, 0, ''), self::threadRow(502, self::VIEWER, 'mine')];

        $out = self::thread();

        $this->assertNull($out['conversation']['peer']);
        $this->assertTrue($out['conversation']['peer_deleted']);
        $this->assertSame(self::NOBODY_LEFT, $out['conversation']['can_reply']);
        $this->assertSame(['Message deleted', 'mine'], array_column($out['items'], 'body'));
        $this->assertSame([true, false], array_column($out['items'], 'is_deleted'));
        $this->assertNull($out['items'][0]['author']);
    }

    public function testAnOrdinaryThreadIsNotDeletedAndDoesNotAsk(): void
    {
        \DmWorld::$threadRows = [self::threadRow(501, self::PEER, 'hello')];

        $out = self::thread();

        $this->assertFalse($out['conversation']['peer_deleted']);
        $this->assertSame(self::PEER, $out['conversation']['peer']['id']);
        $this->assertTrue($out['conversation']['can_reply']['allowed']);
        $this->assertFalse($out['items'][0]['is_deleted']);
        $this->assertSame('hello', $out['items'][0]['body']);
        $this->assertSame([], \DmWorld::$deletedPeerAsks);
    }

    /** The name is missing, but the author is still there. */
    public function testAnAuthorWhoseNameCannotBeReadIsNotDeleted(): void
    {
        \DmWorld::$noAccount[self::PEER] = true;
        \DmWorld::$threadRows = [self::threadRow(501, self::PEER, 'hello')];

        $out = self::thread();

        $this->assertNull($out['items'][0]['author']);
        $this->assertFalse($out['items'][0]['is_deleted']);
        $this->assertSame('hello', $out['items'][0]['body']);
        $this->assertFalse($out['conversation']['peer_deleted']);
    }

    /** A blocked peer is hidden from the list as well; the answer must not call them deleted. */
    public function testAHiddenPeerIsNotDeleted(): void
    {
        \DmWorld::$hiddenFromViewer[self::PEER] = true;

        $out = self::thread();

        $this->assertNull($out['conversation']['peer']);
        $this->assertFalse($out['conversation']['peer_deleted']);
        $this->assertSame([[self::ROOT]], \DmWorld::$deletedPeerAsks);
    }

    public function testAFailedReadIsNotDeleted(): void
    {
        self::peerDeleted();
        \DmWorld::$deletedPeerRoots = null;

        $this->assertFalse(self::thread()['conversation']['peer_deleted']);
    }

    /** That fallback set holds every author on the page, 0 included. */
    public function testADeletedMessageStaysDeletedWhenTheBlocksCannotBeRead(): void
    {
        \DmWorld::$blockSetFails = true;
        \DmWorld::$threadRows = [self::threadRow(501, 0, ''), self::threadRow(502, self::PEER, 'secret')];

        $items = self::thread()['items'];

        $this->assertSame(['Message deleted', 'Message from someone you have blocked'], array_column($items, 'body'));
        $this->assertSame([false, true], array_column($items, 'sender_blocked_by_viewer'));
        $this->assertSame([true, false], array_column($items, 'is_deleted'));

        \DmWorld::$inboxRows = [self::inboxRow(self::ROOT, 0, '')];
        $last = self::service()->listInbox(self::VIEWER, 1, 20)['items'][0]['last_message'];
        $this->assertSame(['Message deleted', false, true], [$last['preview'], $last['sender_blocked_by_viewer'], $last['is_deleted']]);
    }

    /** The row should be empty already. If it is not, nothing of it goes out. */
    public function testNoTextOfADeletedMessageLeavesTheServer(): void
    {
        \DmWorld::$threadRows = [self::threadRow(501, 0, 'LEFTOVER')];
        \DmWorld::$inboxRows  = [self::inboxRow(self::ROOT, 0, 'LEFTOVER')];

        $this->assertStringNotContainsString('LEFTOVER', (string) json_encode(self::thread()));
        $this->assertStringNotContainsString('LEFTOVER', (string) json_encode(self::service()->listInbox(self::VIEWER, 1, 20)));
    }

    // ── Inbox ────────────────────────────────────────────────────────────

    public function testTheInboxAsksOnceAndOnlyAboutConversationsThatShowNobodyElse(): void
    {
        \DmWorld::$participantsOf = [
            500 => [self::VIEWER],
            600 => [self::VIEWER, self::PEER],
            700 => [self::VIEWER],
            800 => [self::VIEWER],
        ];
        \DmWorld::$deletedPeerRoots = [500];
        \DmWorld::$inboxRows = [
            self::inboxRow(500, 0, ''),
            self::inboxRow(600, self::PEER, 'hello'),
            self::inboxRow(700, self::VIEWER, 'nobody shown'),
            self::inboxRow(800, self::VIEWER, 'a group', true),
        ];

        $items = self::service()->listInbox(self::VIEWER, 1, 20)['items'];

        $this->assertSame([[500, 700]], \DmWorld::$deletedPeerAsks);
        $this->assertSame([true, false, false, false], array_column($items, 'peer_deleted'));
        $this->assertSame([true, false, false, false], array_column(array_column($items, 'last_message'), 'is_deleted'));
        $this->assertSame('Message deleted', $items[0]['last_message']['preview']);
        $this->assertSame('hello', $items[1]['last_message']['preview']);
    }

    // ── Replying ─────────────────────────────────────────────────────────

    /** @return array<string, array{list<int>, list<int>}> participants, accounts that are gone */
    public static function nobodyLeft(): array
    {
        return [
            'the eraser took the other member out'     => [[self::VIEWER], []],
            'their account went before the eraser existed' => [[self::VIEWER, self::PEER], [self::PEER]],
        ];
    }

    /**
     * @param list<int> $participants
     * @param list<int> $gone
     */
    #[DataProvider('nobodyLeft')]
    public function testNobodyCanWriteToAConversationWithNobodyLeft(array $participants, array $gone): void
    {
        \DmWorld::$participants = $participants;
        \DmWorld::$noAccount    = array_fill_keys($gone, true);

        $post = self::service()->sendMessage(self::VIEWER, null, self::ROOT, 'hello');

        $this->assertSame(['error' => 'bcc_forbidden', 'message' => 'This conversation can\'t receive new messages.'], $post);
        $this->assertSame(self::NOBODY_LEFT, self::canReply(), 'the composer says it before the member writes');
    }

    /** The viewer takes part, so an empty list is a read that failed. */
    public function testAnEmptyParticipantListIsRetryable(): void
    {
        \DmWorld::$participants = [];

        $this->assertSame('bcc_unavailable', self::service()->sendMessage(self::VIEWER, null, self::ROOT, 'hello')['error'] ?? null);
        $this->assertSame('unavailable', self::canReply()['reason_code']);
    }

    public function testAGroupThatLostOneMemberGoesOn(): void
    {
        \DmWorld::$participants         = [self::VIEWER, self::OTHER, self::PEER];
        \DmWorld::$noAccount[self::PEER] = true;

        $this->assertTrue(self::canReply()['allowed']);
    }

    /** @return array{allowed: bool, unlock_hint: string|null, reason_code: string|null} */
    private static function canReply(): array
    {
        /** @var array{allowed: bool, unlock_hint: string|null, reason_code: string|null} */
        return (new ReflectionMethod(MessagesService::class, 'canReply'))->invoke(null, self::VIEWER, self::ROOT);
    }
}
