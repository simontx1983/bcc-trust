<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\UserMiniRepository;
use BCC\Trust\Core\Services\MessagesService;
use BCC\Trust\Onchain\Repositories\ValidatorMsgQueueRepository;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A message reads as it was typed, in the conversation and in the list.
 * Reading one message on request is in MessageRevealTest.
 *
 * WordPress cleans what an ORDINARY member saves and leaves an
 * administrator's "&" alone, so a test with an administrator as the sender
 * can't see this. The stored texts below are what WordPress' own clean-up
 * and PeepSo's text filter made of the typed ones, once per role. The way
 * back to plain text is bcc-core's real method, not a stand-in.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(MessagesService::class)]
final class MessageTextAsTypedTest extends TestCase
{
    private const VIEWER = 7;
    private const SENDER = 8;
    private const ROOT   = 500;

    protected function setUp(): void
    {
        require_once CoreSibling::require('src/Feed/ActivityFeedService.php');
        require_once __DIR__ . '/../Stubs/message-text-stubs.php';
        \DmWorld::reset();
        \DmWorld::$participants = [self::VIEWER, self::SENDER];
        ValidatorMsgQueueRepository::$bodies = [];
    }

    private static function service(): MessagesService
    {
        return new MessagesService(new UserMiniRepository());
    }

    /** @return array<string, array{string, string}> stored, typed; by an ordinary member unless it says otherwise */
    public static function savedTexts(): array
    {
        return [
            'an ampersand'                  => ['Tom &amp; Jerry', 'Tom & Jerry'],
            'a heart'                       => ['I &lt;3 you', 'I <3 you'],
            'a < and a > in one message'    => ['5 &lt; 6 and 7 &gt; 3', '5 < 6 and 7 > 3'],
            'an arrow'                      => ['&lt;-- look here --&gt;', '<-- look here -->'],
            'a web address with parameters' => [
                'see <a class="ps-media__link ps-media-link" href="https://x.io/p?a=1&amp;b=2" rel="nofollow" target="_blank">https://x.io/p?a=1&amp;b=2</a> now',
                'see https://x.io/p?a=1&b=2 now',
            ],
            'quotes'                        => ["\"quoted\" &amp; 'single'", "\"quoted\" & 'single'"],
            'a backslash'                   => ['back\\slash &amp; co', 'back\\slash & co'],
            'a saved paragraph'             => ['<p>Hello &amp; welcome</p>', 'Hello & welcome'],
            'plain words'                   => ['are you taking delegations?', 'are you taking delegations?'],
            'an administrator\'s ampersand' => ['Tom & Jerry', 'Tom & Jerry'],
            'an administrator\'s < and >'   => ['5 &lt; 6 and 7 > 3', '5 < 6 and 7 > 3'],
            'an administrator\'s address'   => [
                'see <a class="ps-media__link ps-media-link" href="https://x.io/p?a=1&b=2" rel="nofollow" target="_blank">https://x.io/p?a=1&b=2</a> now',
                'see https://x.io/p?a=1&b=2 now',
            ],
        ];
    }

    #[DataProvider('savedTexts')]
    public function testTheConversationShowsWhatWasTyped(string $stored, string $typed): void
    {
        self::assertSame($typed, self::bodyInTheThread($stored));
    }

    #[DataProvider('savedTexts')]
    public function testTheListShowsWhatWasTyped(string $stored, string $typed): void
    {
        self::assertSame($typed, self::previewInTheInbox($stored));
    }

    /** A notice inside a conversation takes the same way: no tag reaches the reader. */
    public function testANoticeWithTagsIsPlainText(): void
    {
        $stored = '<p>See <a href="https://x.io/p?a=1&amp;b=2">https://x.io/p?a=1&amp;b=2</a></p>';

        self::assertSame('See https://x.io/p?a=1&b=2', self::bodyInTheThread($stored, 'peepso-message-notic'));
    }

    /** The conversation keeps the lines; the list is one line. */
    public function testLineBreaks(): void
    {
        self::assertSame("one & two\nthree", self::bodyInTheThread("one &amp; two\nthree"));
        self::assertSame('one & two three', self::previewInTheInbox("one &amp; two\nthree"));
    }

    /**
     * Decoded once: "&lt;" or "&amp;" typed on purpose and kept as text stays
     * what it is. (PeepSo itself turns a typed "&amp;" into "&" while it saves;
     * then "&amp;" is stored, and nobody can tell it from a typed "&".)
     *
     * @return array<string, array{string, string}> stored, typed
     */
    public static function typedOnPurpose(): array
    {
        return [
            '"&lt;"'          => ['write &amp;lt; here', 'write &lt; here'],
            '"&amp;"'         => ['write &amp;amp; here', 'write &amp; here'],
            'a tag in it'     => ['&amp;lt;b&amp;gt; is bold', '&lt;b&gt; is bold'],
            'twice encoded'   => ['&amp;amp;lt;b', '&amp;lt;b'],
            'another one'     => ['&amp;copy; 2026 &amp;amp; co', '&copy; 2026 &amp; co'],
            'both in one'     => ['Tom &amp; Jerry, or &amp;amp;', 'Tom & Jerry, or &amp;'],
        ];
    }

    #[DataProvider('typedOnPurpose')]
    public function testTheTextIsDecodedOnlyOnce(string $stored, string $typed): void
    {
        self::assertSame($typed, self::bodyInTheThread($stored));
        self::assertSame($typed, self::previewInTheInbox($stored));
    }

    /** The cut counts what is read, so it never leaves half of an "&amp;". */
    public function testTheListIsCutAfterDecoding(): void
    {
        $preview = self::previewInTheInbox(str_repeat('&amp;', 300));

        self::assertMatchesRegularExpression('/^&+…$/u', $preview);
        self::assertGreaterThan(100, mb_strlen($preview));
    }

    /** Waiting messages are kept as typed, so they are shown as they are. */
    public function testTheSendersWaitingMessageShowsWhatWasTyped(): void
    {
        ValidatorMsgQueueRepository::$bodies = ['I <3 you & 5 < 6, 7 > 3', "write &lt;\nhere"];

        $out = self::service()->listQueuedForSender(self::VIEWER, 1, 20);

        self::assertSame(['I <3 you & 5 < 6, 7 > 3', 'write &lt; here'], array_column($out['items'], 'preview'));
    }

    /** Nobody can say who is blocked, so the text stays out of both answers. An ordinary block is in BlockedSenderShapeTest. */
    public function testNoTextIsSentWhileTheBlockListCannotBeRead(): void
    {
        \DmWorld::$blockSetFails = true;

        $answers = json_encode(
            [self::bodyInTheThread('SENTINEL &amp; more'), self::previewInTheInbox('SENTINEL &amp; more')],
            JSON_THROW_ON_ERROR
        );

        self::assertStringNotContainsString('SENTINEL', $answers);
    }

    private static function bodyInTheThread(string $stored, string $postType = 'peepso-message'): string
    {
        \DmWorld::$threadRows = [[
            'id'        => 501,
            'author_id' => self::SENDER,
            'body'      => $stored,
            'posted_at' => '2026-12-28 12:00:00',
            'post_type' => $postType,
        ]];
        $out = self::service()->getThread(self::VIEWER, self::ROOT, 1, 30);

        return $out['items'][0]['body'];
    }

    private static function previewInTheInbox(string $stored): string
    {
        \DmWorld::$inboxRows = [[
            'root_msg_id'        => self::ROOT,
            'is_group'           => false,
            'last_msg_id'        => 501,
            'last_msg_author_id' => self::SENDER,
            'last_msg_content'   => $stored,
            'last_msg_posted_at' => '2026-12-28 12:00:00',
            'last_activity'      => null,
        ]];
        $out = self::service()->listInbox(self::VIEWER, 1, 20);

        return $out['items'][0]['last_message']['preview'];
    }
}
