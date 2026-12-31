<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\Feed\GifBodyHydrator;
use BCC\Trust\Core\Services\Feed\PhotoBodyHydrator;
use BCC\Trust\Core\Services\Mentions\MentionExtractor;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A photo or GIF caption is plain text on the wire.
 *
 * PeepSo stores a web address as an `<a>` element and a typed `<` as
 * `&lt;`. The clean-up is bcc-core's REAL
 * ActivityFeedService::plainTextOfPost(), the one a status post uses, so this
 * suite fails if either side changes.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PhotoCaptionPlainTextTest extends TestCase
{
    private const POST = 7001;

    /** Exactly how PeepSo stores a typed https://example.com */
    private const STORED_LINK = '<a class="ps-media__link ps-media-link" href="https://example.com" rel="nofollow">https://example.com</a>';

    protected function setUp(): void
    {
        parent::setUp();
        require_once CoreSibling::require('src/Feed/ActivityFeedService.php');
        require_once __DIR__ . '/../Stubs/photo-caption-stubs.php';
        $GLOBALS['__bcc_caption_posts'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_caption_posts']);
        parent::tearDown();
    }

    /** @return array<string, array{string, string|null}> */
    public static function captions(): array
    {
        return [
            'a web address keeps its text'      => ['look: ' . self::STORED_LINK . ' nice', 'look: https://example.com nice'],
            'only a web address'                => [self::STORED_LINK, 'https://example.com'],
            'a typed <b> stays as typed'        => ['&lt;b&gt;bold&lt;/b&gt;', '<b>bold</b>'],
            'a typed < and & stay as typed'     => ['2 &lt; 3 &amp; 4', '2 < 3 & 4'],
            'a typed &lt; is decoded only once' => ['write &amp;lt; here', 'write &lt; here'],
            'line breaks survive'               => ["one\ntwo", "one\ntwo"],
            'plain text is unchanged'           => ['morning at the conference', 'morning at the conference'],
            'outer spaces are trimmed'          => ['  hello  ', 'hello'],
            'the empty-caption space is null'   => [' ', null],
        ];
    }

    #[DataProvider('captions')]
    public function testCaptionIsPlainText(string $stored, ?string $expected): void
    {
        $GLOBALS['__bcc_caption_posts'][self::POST] = $stored;

        self::assertSame($expected, PhotoBodyHydrator::resolvePhotoCaption(self::POST));
    }

    /** Something typed between "<" and ">" is only whole in the second column PeepSo saves. */
    public function testAWordInBracketsIsPartOfTheCaption(): void
    {
        $GLOBALS['__bcc_caption_posts'][self::POST] = ['our  at work', 'our &lt;validator&gt; at work'];

        self::assertSame('our <validator> at work', PhotoBodyHydrator::resolvePhotoCaption(self::POST));

        $bodies = (new GifBodyHydrator())->loadGifBodies([self::POST], [self::POST => 'https://media.giphy.com/x.gif']);
        self::assertSame('our <validator> at work', $bodies[self::POST]['caption'], 'a GIF caption too');
    }

    /**
     * ⭐ post_content decides: a caption that was taken out or changed there
     * does not come back from the other column.
     */
    public function testACaptionThatWasTakenOutDoesNotComeBack(): void
    {
        $GLOBALS['__bcc_caption_posts'][self::POST] = ['', 'our &lt;validator&gt; at work'];
        self::assertNull(PhotoBodyHydrator::resolvePhotoCaption(self::POST), 'emptied');

        $GLOBALS['__bcc_caption_posts'][self::POST] = [' ', 'our &lt;validator&gt; at work'];
        self::assertNull(PhotoBodyHydrator::resolvePhotoCaption(self::POST), 'the empty-caption space');

        $GLOBALS['__bcc_caption_posts'][self::POST] = ['our work', 'our &lt;validator&gt; at work'];
        self::assertSame('our work', PhotoBodyHydrator::resolvePhotoCaption(self::POST), 'changed');
    }

    public function testAMissingPostHasNoCaption(): void
    {
        self::assertNull(PhotoBodyHydrator::resolvePhotoCaption(self::POST));
        self::assertNull(PhotoBodyHydrator::resolvePhotoCaption(0));
    }

    /** A GIF post reads its caption through the same method. */
    public function testAGifCaptionIsPlainTextToo(): void
    {
        $GLOBALS['__bcc_caption_posts'][self::POST] = 'look: ' . self::STORED_LINK;

        $bodies = (new GifBodyHydrator())->loadGifBodies([self::POST], [self::POST => 'https://media.giphy.com/x.gif']);

        self::assertSame('look: https://example.com', $bodies[self::POST]['caption']);
    }

    /**
     * Mention ranges are computed from the caption that is sent, so a
     * mention after a link still points at its own token.
     */
    public function testAMentionAfterALinkKeepsItsPlace(): void
    {
        $token = '@peepso_user_42(Dana)';
        $GLOBALS['__bcc_caption_posts'][self::POST] = self::STORED_LINK . ' with ' . $token . ' today';

        $caption  = (string) PhotoBodyHydrator::resolvePhotoCaption(self::POST);
        $mentions = MentionExtractor::extract($caption);

        self::assertSame('https://example.com with ' . $token . ' today', $caption);
        self::assertCount(1, $mentions);
        self::assertSame(42, $mentions[0]['user_id']);
        self::assertSame(
            $token,
            substr($caption, $mentions[0]['range_start'], $mentions[0]['range_end'] - $mentions[0]['range_start'])
        );
    }
}
