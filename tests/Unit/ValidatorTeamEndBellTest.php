<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PushSubscriptionRepository;
use BCC\Trust\Core\Services\NotificationDispatcher;
use BCC\Trust\Core\Services\NotificationViewService;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\PushDispatcher;
use BCC\Trust\Core\Support\NotificationType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The bell of a member whose place on a validator page's team ended: removed,
 * or the whole team ended. It names the page and nobody else, and one end
 * rings once.
 */
#[CoversClass(NotificationDispatcher::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorTeamEndBellTest extends TestCase
{
    private const MEMBER = 4;
    private const PAGE   = 501;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/mention-audience-stubs.php';
        if (!function_exists('get_the_title')) {
            eval('function get_the_title(int $postId): string { return $GLOBALS["__bcc_title"]; }');
        }
        $GLOBALS['__bcc_title'] = 'Iqlusion &amp; Co';
        $GLOBALS['__bcc_mna']   = ['meta' => [self::MEMBER => ['bcc_handle' => 'member4']], 'unmentionable' => [], 'bells' => [], 'pushes' => [], 'logs' => []];
    }

    private static function dispatcher(): NotificationDispatcher
    {
        $bare = static fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();

        return new NotificationDispatcher(
            $bare(PageOwnerResolver::class),
            new PushDispatcher($bare(PushSubscriptionRepository::class)),
            $bare(CommentRepository::class),
            static fn (int $actId, int $viewerId): bool => true
        );
    }

    /** @return list<array{to: int, from: int, type: string, external_id: int, message: string}> */
    private static function bells(): array
    {
        /** @var list<array{to: int, from: int, type: string, external_id: int, message: string}> */
        return $GLOBALS['__bcc_mna']['bells'];
    }

    /** @return array<string, array{bool, string}> */
    public static function texts(): array
    {
        return [
            'removed'        => [false, 'You were removed from the team of Iqlusion & Co.'],
            'the team ended' => [true, 'The team of Iqlusion & Co has ended. You no longer have a role on that page.'],
        ];
    }

    /** The row is the member's own notice: its sender is the member, so nobody is shown as having done it. */
    #[DataProvider('texts')]
    public function testTheMemberIsToldAndNobodyIsNamed(bool $teamEnded, string $text): void
    {
        self::dispatcher()->onValidatorTeamPlaceEnded(self::PAGE, self::MEMBER, $teamEnded, 900);

        $bells = self::bells();
        self::assertCount(1, $bells);
        self::assertSame(
            [self::MEMBER, self::MEMBER, NotificationType::VALIDATOR_TEAM_ENDED, self::PAGE, $text],
            [$bells[0]['to'], $bells[0]['from'], $bells[0]['type'], $bells[0]['external_id'], $bells[0]['message']]
        );
    }

    /** A long page name is cut, never the sentence after it. */
    public function testALongPageNameKeepsTheWholeSentence(): void
    {
        $GLOBALS['__bcc_title'] = str_repeat('é', 300);

        self::dispatcher()->onValidatorTeamPlaceEnded(self::PAGE, self::MEMBER, true, 900);

        self::assertSame('The team of ' . str_repeat('é', 80) . ' has ended. You no longer have a role on that page.', self::bells()[0]['message']);
    }

    public function testAPageWithoutATitleStillReadsAsASentence(): void
    {
        $GLOBALS['__bcc_title'] = '';

        self::dispatcher()->onValidatorTeamPlaceEnded(self::PAGE, self::MEMBER, false, 900);

        self::assertSame('You were removed from the team of a validator page.', self::bells()[0]['message']);
    }

    /** ⭐ The key is the end's own log event: the same end twice rings once, a later one on the same page rings again. */
    public function testOneEndRingsOnceAndALaterEndRingsAgain(): void
    {
        $d = self::dispatcher();
        $d->onValidatorTeamPlaceEnded(self::PAGE, self::MEMBER, false, 900);
        $d->onValidatorTeamPlaceEnded(self::PAGE, self::MEMBER, false, 900);
        self::assertCount(1, self::bells());

        $d->onValidatorTeamPlaceEnded(self::PAGE, self::MEMBER, false, 950);
        self::assertCount(2, self::bells());
    }

    /** An invitation's bell and an end's bell never share a window, even on the same event number. */
    public function testTheEndHasItsOwnWindow(): void
    {
        $GLOBALS['__bcc_mna']['transients']['bcc_vti_bell_e900'] = ['value' => 1, 'ttl' => 0, 'expires' => 0];

        self::dispatcher()->onValidatorTeamPlaceEnded(self::PAGE, self::MEMBER, false, 900);

        self::assertCount(1, self::bells());
    }

    public function testAFailedWriteCanRingOnARetry(): void
    {
        $GLOBALS['__bcc_mna']['bell_write_fails'] = true;
        self::dispatcher()->onValidatorTeamPlaceEnded(self::PAGE, self::MEMBER, false, 900);
        self::assertSame([], self::bells());

        unset($GLOBALS['__bcc_mna']['bell_write_fails']);
        self::dispatcher()->onValidatorTeamPlaceEnded(self::PAGE, self::MEMBER, false, 900);
        self::assertCount(1, self::bells());
    }

    public function testAMemberWhoTurnedThisBellOffGetsNone(): void
    {
        $GLOBALS['__bcc_mna']['meta'][self::MEMBER]['bcc_notif_pref_bell_' . NotificationType::VALIDATOR_TEAM_ENDED] = '0';

        self::dispatcher()->onValidatorTeamPlaceEnded(self::PAGE, self::MEMBER, true, 900);

        self::assertSame([], self::bells());
    }

    public function testNothingRingsWithoutAPageOrAMember(): void
    {
        self::dispatcher()->onValidatorTeamPlaceEnded(0, self::MEMBER, false, 900);
        self::dispatcher()->onValidatorTeamPlaceEnded(self::PAGE, 0, false, 901);

        self::assertSame([], self::bells());
    }

    /** A click opens the page the notice is about. */
    public function testAClickOpensThePage(): void
    {
        eval('final class WP_Post { public int $ID = 0; public string $post_name = ""; }');
        eval('function get_post(int $id): ?WP_Post { if ($id !== 501) { return null; } $p = new WP_Post(); $p->ID = $id; $p->post_name = "iqlusion"; return $p; }');
        eval('function get_post_meta(int $id, string $key, bool $single = false): string { return $key === "_bcc_page_type" ? "validator" : ""; }');
        $link = new \ReflectionMethod(NotificationViewService::class, 'resolveLink');

        self::assertSame('/v/iqlusion', $link->invoke(null, NotificationType::VALIDATOR_TEAM_ENDED, self::PAGE, 0, 'member4'));
        self::assertSame('/', $link->invoke(null, NotificationType::VALIDATOR_TEAM_ENDED, 999, 0, 'member4'), 'a page that is gone');
    }

    /** The website types this slug; in the app only, never in the weekly email. */
    public function testTheKindIsInTheAppOnly(): void
    {
        self::assertSame('bcc_validator_team_ended', NotificationType::VALIDATOR_TEAM_ENDED);
        self::assertContains(NotificationType::VALIDATOR_TEAM_ENDED, NotificationType::BELL_ONLY);
    }
}
