<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Services\Mentions\MentionExtractor;
use BCC\Trust\Core\Services\Mentions\MentionOverlayService;
use BCC\Trust\Core\Services\ModerationQueueService;
use BCC\Trust\Tests\Stubs\MentionWorld;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The name stored inside a mention stays in the database (contract §3.3.12):
 * what is sent carries the member's handle in its place, for every member.
 * DeletedMemberMentionTest covers who becomes "Deleted member" and the cost.
 */
#[CoversClass(MentionExtractor::class)]
#[CoversClass(MentionOverlayService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class MentionCarriesTheHandleTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/mention-overlay-stubs.php';
        MentionWorld::reset();
        MentionWorld::account(7, 'alice', 'Alice Newname');
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function members(): array
    {
        return [
            'nothing special'    => [[], 'bob'],
            'real name hidden'   => [['bcc_privacy_real_name_hidden' => '1'], 'bob'],
            'hidden from search' => [['peepso_is_hide_profile_from_user_listing' => '1'], 'bob'],
            'without a handle'   => [['bcc_handle' => ''], 'member-8'],
        ];
    }

    /** @param array<string, string> $meta */
    #[DataProvider('members')]
    public function testEveryMembersCodeHoldsTheHandle(array $meta, string $handle): void
    {
        MentionWorld::$accounts[8] = ['name' => 'Bob Jones', 'meta' => $meta + ['bcc_handle' => 'bob']];

        $shown = (new MentionOverlayService())->forText('Hi @peepso_user_8(Bob Oldname)!');

        self::assertSame("Hi @peepso_user_8({$handle})!", $shown['text']);
        self::assertSame($handle, $shown['mentions'][0]['handle']);
        self::assertSame([3, strlen($shown['text']) - 1], $shown['mentions'][0]['range']);
    }

    /** The overlay asks nothing about a suspension, so it can't change the mention. */
    public function testASuspendedMembersMentionIsAnyMembersMention(): void
    {
        $text = '@peepso_user_7(Alice Oldname)';
        $before = (new MentionOverlayService())->forText($text);

        require_once dirname(__DIR__) . '/Support/SuspendedMembers.php';
        \BCC\Trust\Tests\Support\SuspendedMembers::$suspended = [7];

        self::assertSame($before, (new MentionOverlayService())->forText($text));
        self::assertSame('@peepso_user_7(alice)', $before['text']);
        self::assertCount(1, $before['mentions']);
    }

    public function testTwoMentionsOfOnePersonAndEveryOtherCharacter(): void
    {
        $around = ["🚀 é (a) ", " \n\t&amp; <b> @peepso_user_ @alice () ", ' (Boss) 🎉)  '];
        $shown  = (new MentionOverlayService())->forText(
            $around[0] . '@peepso_user_7(Alice Oldname)' . $around[1] . '@PeepSo_User_7(Al)' . $around[2]
        );

        self::assertSame($around[0] . '@peepso_user_7(alice)' . $around[1] . '@PeepSo_User_7(alice)' . $around[2], $shown['text']);
        self::assertSame(
            ['@peepso_user_7(alice)', '@PeepSo_User_7(alice)'],
            array_map(static fn (array $m): string => self::cut($shown['text'], $m['range']), $shown['mentions'])
        );
    }

    /** @return array<string, array{string}> */
    public static function lengths(): array
    {
        return ['a handle longer than the name' => ['Al'], 'a shorter one' => [str_repeat('Alice ', 20)]];
    }

    #[DataProvider('lengths')]
    public function testTheRangesFitWhateverTheNamesLength(string $name): void
    {
        $shown = (new MentionOverlayService())->forText("🚀 @peepso_user_7({$name}) 🎉 @peepso_user_7({$name})");

        self::assertSame('🚀 @peepso_user_7(alice) 🎉 @peepso_user_7(alice)', $shown['text']);
        self::assertSame([[3, 24], [28, 49]], array_column($shown['mentions'], 'range'));
    }

    /** @return array<string, array{string, string}> */
    public static function typedCodes(): array
    {
        return [
            'a number that is no account' => ['a @peepso_user_999(Mallory) b', 'a Deleted member b'],
            'a number out of range'       => ['a @peepso_user_99999999999999999999999(Mallory) b', 'a Deleted member b'],
            'no name'                     => ['a @peepso_user_7 b', 'a @peepso_user_7(alice) b'],
            'empty brackets'              => ['a @peepso_user_7() b', 'a @peepso_user_7(alice)() b'],
            'number zero is no mention'   => ['a @peepso_user_0(Nobody) b', 'a @peepso_user_0(Nobody) b'],
        ];
    }

    #[DataProvider('typedCodes')]
    public function testACodeTypedByHand(string $typed, string $sent): void
    {
        self::assertSame($sent, (new MentionOverlayService())->forText($typed)['text']);
    }

    /** @return array<string, array{string, string}> */
    public static function bracketNames(): array
    {
        return [
            'a pair in the middle'          => ['@peepso_user_7(Alice (Boss) Example) ok', '@peepso_user_7(alice) ok'],
            'a pair at the end'             => ['@peepso_user_7(Alice (Boss)) ok', '@peepso_user_7(alice) ok'],
            'two pairs'                     => ['@peepso_user_7((A) lice (B)), ok', '@peepso_user_7(alice), ok'],
            'the author\'s own brackets'    => ['@peepso_user_7(Alice) (Boss) ok', '@peepso_user_7(alice) (Boss) ok'],
            // Nobody can tell where the name ended: nothing the author wrote may go.
            'one bracket that never closes' => ['@peepso_user_7(Alice (Boss) ok', '@peepso_user_7(alice) ok'],
            'closed on another line'        => ["@peepso_user_7(Alice (Boss) ok\nand :)", "@peepso_user_7(alice) ok\nand :)"],
        ];
    }

    #[DataProvider('bracketNames')]
    public function testANameWithBracketsIsTakenWhole(string $stored, string $sent): void
    {
        self::assertSame($sent, (new MentionOverlayService())->forText($stored)['text']);
    }

    public function testOfADeletedMembersNameNothingIsLeft(): void
    {
        self::assertSame(
            ['text' => 'Hi Deleted member ok', 'mentions' => []],
            (new MentionOverlayService())->forText('Hi @peepso_user_404(Gone (Boss) Example) ok')
        );
    }

    /** @return array<string, array{string}> */
    public static function longTexts(): array
    {
        return [
            'only opening brackets' => [str_repeat('(', 60000)],
            'pairs without an end'  => ['(' . str_repeat('(a)', 20000)],
            'a name without an end' => ['(' . str_repeat('a', 60000)],
        ];
    }

    /** As much as the text column holds: found all the same, and nothing is lost. */
    #[DataProvider('longTexts')]
    public function testALongTextIsStillSearched(string $long): void
    {
        $text  = '@peepso_user_7(Alice Oldname) @peepso_user_7' . $long;
        $shown = (new MentionOverlayService())->forText($text)['text'];

        self::assertStringStartsWith('@peepso_user_7(alice) @peepso_user_7(alice)', $shown);
        self::assertStringNotContainsString('Oldname', $shown);
        self::assertGreaterThan(39990, strlen($shown));
    }

    public function testATextThatCannotBeSearchedIsNotSent(): void
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        $text   = 'Hi @peepso_user_7(Alice Oldname)';
        $tokens = MentionExtractor::extract($text);
        $shown  = (new MentionOverlayService())->forText($text);
        // PHPUnit needs its own patterns to report a failure.
        ini_restore('pcre.backtrack_limit');

        self::assertNull($tokens);
        self::assertSame(['text' => '', 'mentions' => []], $shown);
    }

    /** The bell reads the stored text and goes by the number alone. */
    public function testWhoIsMentionedDoesNotDependOnTheName(): void
    {
        self::assertSame(
            [7, 8],
            MentionExtractor::extractUserIds('@peepso_user_7(A (B) C) @peepso_user_8 @peepso_user_7(alice)')
        );
    }

    /** @return array<string, array{string, string, string}> */
    public static function reportedPosts(): array
    {
        $a = str_repeat('a', 200);
        $b = ' @peepso_user_7(Alice Maria Oldname Example) and more words';
        $c = ' @peepso_user_7(alice) and more words';

        return [
            // Cut first, this one would end inside the stored name.
            'the text'                      => ['', $a . $b, $a . $c],
            'the summary, never cut'        => [$a . $a . $b, 'other', $a . $a . $c],
        ];
    }

    /** Staff see a reported post's text as readers get it, cut to length afterwards. */
    #[DataProvider('reportedPosts')]
    public function testTheStaffPreviewOfAReportedPost(string $excerpt, string $content, string $preview): void
    {
        if (!class_exists('BCC\\Core\\Feed\\FeedItemNormalizer', false)) {
            require_once CoreSibling::require('src/Feed/FeedItemNormalizer.php');
        }
        eval('class WP_Post { public function __construct(public string $post_excerpt, public string $post_content) {} }');
        eval('function get_post($id = null) { return $GLOBALS["__reported"]; }');
        $GLOBALS['__reported'] = new \WP_Post($excerpt, $content);

        $call   = static fn (string $method, mixed ...$args): mixed => (new \ReflectionMethod(ModerationQueueService::class, $method))->invoke(null, ...$args);
        $target = $call(
            'shapeTarget',
            (object) ['target_kind' => 'feed_item', 'target_id' => 9],
            (object) ['act_module_id' => '1', 'act_external_id' => 5, 'act_user_id' => 3],
            '',
            null,
            [],
            $call('shownTexts', [5])
        );

        self::assertSame($preview, $target['preview']);
    }

    /** What the website cuts out with String.prototype.substring(). */
    private static function cut(string $text, array $range): string
    {
        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');

        return mb_convert_encoding(substr($utf16, $range[0] * 2, ($range[1] - $range[0]) * 2), 'UTF-8', 'UTF-16LE');
    }
}
