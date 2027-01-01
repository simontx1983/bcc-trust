<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\REST\MeBadgesEndpoint;
use BCC\Trust\Core\REST\MeGreetingEndpoint;
use BCC\Trust\Core\Support\PrivacySettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The small "me" on GET /me/badges and GET /me/greeting (ViewerCardService):
 * the header, the side menu and Home show the member from it.
 *
 *  - a new picture, name or handle is in the very next answer, also while the
 *    bell's counts and the tier and rank are remembered;
 *  - it is always the asking member's own, in both answers the same;
 *  - what could not be read is null, never "Neutral" or "New Member", and is
 *    not remembered;
 *  - Home's greeting doesn't read the 365-day streak.
 *
 * The harness is tests/Stubs/viewer-card-stubs.php.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ViewerCardTest extends TestCase
{
    private const VIEWER = 7;
    private const OTHER  = 8;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/viewer-card-stubs.php';
        $GLOBALS['__bcc_bd_cache']  = [];
        $GLOBALS['__bcc_bd']        = ['open' => 0, 'mode' => 'ok'];
        $GLOBALS['__bcc_bc_cached'] = [];
        $GLOBALS['__bcc_bc']        = ['viewer' => self::VIEWER, 'meta_throws' => false, 'before_delete' => null];
        $GLOBALS['__bcc_bc_meta']   = [
            self::VIEWER => ['bcc_handle' => 'dana', 'peepso_avatar_hash' => 'one'],
            self::OTHER  => ['bcc_handle' => 'sam', 'peepso_avatar_hash' => 'two'],
        ];
        $GLOBALS['__bcc_vc_users'] = [
            self::VIEWER => new \WP_User(self::VIEWER, 'u_dana', 'Dana Reed'),
            self::OTHER  => new \WP_User(self::OTHER, 'u_sam', 'Sam Cole'),
        ];
        $GLOBALS['__bcc_vc'] = [
            'tier' => [self::VIEWER => 'trusted'],
            'rank' => [self::VIEWER => 'journeyman'],
            'fail' => [],
        ];
        $GLOBALS['wpdb'] = new \ViewerCardWpdb();
    }

    /** @return array<string, array{0: string}> */
    public static function answers(): array
    {
        return ['the bell' => ['badges'], 'Home' => ['greeting']];
    }

    #[DataProvider('answers')]
    public function testItIsTheMembersOwnPictureNameHandleTierAndRank(string $answer): void
    {
        self::assertSame([
            'user_id'               => self::VIEWER,
            'handle'                => 'dana',
            'display_name'          => 'Dana Reed',
            'avatar_url'            => 'https://cms.example.test/avatars/7-one.jpg',
            'reputation_tier'       => 'trusted',
            'reputation_tier_label' => 'Trusted',
            'rank_label'            => 'Journeyman',
        ], self::me($answer));
    }

    #[DataProvider('answers')]
    public function testANewPictureNameAndHandleAreInTheNextAnswer(string $answer): void
    {
        self::me('badges'); // counts, tier, rank and picture are remembered now
        self::me($answer);

        update_user_meta(self::VIEWER, 'peepso_avatar_hash', 'new');
        self::assertSame('https://cms.example.test/avatars/7-new.jpg', self::me($answer)['avatar_url']);

        $GLOBALS['__bcc_vc_users'][self::VIEWER]->display_name = 'Dana Stone';
        self::assertSame('Dana Stone', self::me($answer)['display_name']);

        update_user_meta(self::VIEWER, 'bcc_handle', 'dana-stone');
        self::assertSame('dana-stone', self::me($answer)['handle']);

        update_user_meta(self::VIEWER, 'peepso_avatar_hash', '');
        self::assertSame('', self::me($answer)['avatar_url'], 'a removed picture is gone too');
    }

    public function testEachMemberGetsOnlyTheirOwnAlsoRightAfterAnother(): void
    {
        self::me('badges');
        self::me('greeting');
        $GLOBALS['__bcc_bc']['viewer'] = self::OTHER;

        foreach (['badges', 'greeting'] as $answer) {
            $me = self::me($answer);
            self::assertSame([self::OTHER, 'sam', 'Sam Cole', 'https://cms.example.test/avatars/8-two.jpg'], [$me['user_id'], $me['handle'], $me['display_name'], $me['avatar_url']]);
            self::assertSame(['neutral', 'New Member'], [$me['reputation_tier'], $me['rank_label']], 'no rows of their own yet');
        }
    }

    public function testAMemberWhoHidesTheirNameStillSeesItThemselves(): void
    {
        $GLOBALS['__bcc_bc_meta'][self::VIEWER]['bcc_privacy_real_name_hidden'] = '1';
        self::assertTrue(PrivacySettings::flag(self::VIEWER, 'real_name_hidden'), 'it is hidden');

        self::assertSame('Dana Reed', self::me('badges')['display_name']);
    }

    public function testASignupLoginIsNeverShownAsTheName(): void
    {
        $GLOBALS['__bcc_vc_users'][self::VIEWER]->display_name = 'u_dana';

        self::assertSame('dana', self::me('badges')['display_name']);
    }

    // ── What it costs ───────────────────────────────────────────────────

    public function testAPolledBellReadsTierAndRankOnceAndNothingMoreAfterwards(): void
    {
        self::me('badges');
        self::assertSame(1, self::countReads('tier'));
        self::assertSame(1, self::countReads('rank'));

        self::newRequest();
        self::me('badges');
        self::assertSame([], $GLOBALS['wpdb']->reads);
    }

    public function testHomeReadsTierAndRankNowAndTheBellAgreesAtOnce(): void
    {
        self::me('badges');
        $GLOBALS['__bcc_vc']['tier'][self::VIEWER] = 'elite';
        $GLOBALS['__bcc_vc']['rank'][self::VIEWER] = 'veteran';
        self::newRequest();

        $home = self::me('greeting');

        self::assertSame(['Elite', 'Veteran'], [$home['reputation_tier_label'], $home['rank_label']]);
        self::newRequest();
        self::assertSame($home, self::me('badges'));
    }

    public function testTheGreetingIsTheProfilesOwnWithoutTheStreakRead(): void
    {
        $data = self::answer('greeting')->get_data()['data'];

        self::assertSame(['me', 'today', 'comparison'], array_keys($data));
        self::assertSame(['reviews' => 3, 'solids_received' => 0, 'disputes_signed' => 3], $data['today']);
        self::assertSame('Top 10% this week', $data['comparison']['headline']);
        self::assertSame(0, self::countReads('streak'));

        $living = Plugin::instance()->livingService()->compose(self::VIEWER);
        self::assertSame(1, self::countReads('streak'), 'the profile still reads it');
        self::assertSame([$living['today'], $living['comparison']], [$data['today'], $data['comparison']]);
    }

    // ── A failed read ───────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string, 2: list<string>}> */
    public static function failures(): array
    {
        return [
            'tier, the bell' => ['badges', 'tier', ['reputation_tier', 'reputation_tier_label']],
            'tier, Home'     => ['greeting', 'tier', ['reputation_tier', 'reputation_tier_label']],
            'rank, the bell' => ['badges', 'rank', ['rank_label']],
            'rank, Home'     => ['greeting', 'rank', ['rank_label']],
        ];
    }

    /** @param list<string> $unknown */
    #[DataProvider('failures')]
    public function testAFailedReadIsNullNotAMadeUpOneAndIsReadAgain(string $answer, string $read, array $unknown): void
    {
        $GLOBALS['__bcc_vc']['fail'] = [$read];

        $me = self::me($answer);

        foreach (['reputation_tier', 'reputation_tier_label', 'rank_label'] as $field) {
            self::assertSame(in_array($field, $unknown, true), $me[$field] === null, $field);
        }
        self::assertSame('Dana Reed', $me['display_name']);

        $GLOBALS['__bcc_vc']['fail'] = [];
        self::newRequest();
        self::assertSame(['Trusted', 'Journeyman'], [self::me('badges')['reputation_tier_label'], self::me('badges')['rank_label']]);
    }

    public function testAFailedReadOnHomeLeavesTheBellWhatItKnew(): void
    {
        $known = self::me('badges');
        $GLOBALS['__bcc_vc']['fail'] = ['tier', 'rank'];
        self::newRequest();
        self::assertNull(self::me('greeting')['rank_label']);

        self::newRequest();
        self::assertSame($known, self::me('badges'));
    }

    #[DataProvider('answers')]
    public function testACardThatCannotBeBuiltIsNullAndTheRestIsAnswered(string $answer): void
    {
        $GLOBALS['__bcc_vc']['broken'] = true;

        $res  = self::answer($answer);
        $data = $res->get_data()['data'];

        self::assertSame(200, $res->get_status());
        self::assertArrayHasKey('me', $data);
        self::assertNull($data['me']);
        self::assertSame($answer === 'badges' ? 2 : 3, $answer === 'badges' ? $data['messages_unread'] : $data['today']['reviews']);
    }

    public function testAGreetingThatCannotBeReadStillGivesHomeTheMember(): void
    {
        $GLOBALS['__bcc_vc']['fail'] = ['comparison'];

        $data = self::answer('greeting')->get_data()['data'];

        self::assertSame('Dana Reed', $data['me']['display_name']);
        self::assertSame([null, null], [$data['today'], $data['comparison']]);
    }

    // ── Never in a shared or kept copy ──────────────────────────────────

    public function testHomesAnswerIsNeverKeptAndTheBellsIsKeyedOnTheMember(): void
    {
        self::assertSame('private, no-store', self::answer('greeting')->headers['Cache-Control']);

        $bell = self::answer('badges')->headers;
        self::assertSame('private, max-age=10', $bell['Cache-Control']);
        self::assertSame('Authorization, Cookie', $bell['Vary']);
    }

    #[DataProvider('answers')]
    public function testASignedOutCallerGetsNothing(string $answer): void
    {
        $GLOBALS['__bcc_bc']['viewer'] = 0;

        $res = self::answer($answer);

        self::assertSame(401, $res->get_status());
        self::assertArrayNotHasKey('data', $res->get_data());
        self::assertSame('private, no-store', $res->headers['Cache-Control']);
    }

    // ── Builders ────────────────────────────────────────────────────────

    private static function answer(string $answer): \WP_REST_Response
    {
        return $answer === 'badges'
            ? (new MeBadgesEndpoint())->get(new \WP_REST_Request())
            : (new MeGreetingEndpoint())->get(new \WP_REST_Request());
    }

    /** @return array<string, string|null> */
    private static function me(string $answer): array
    {
        $me = self::answer($answer)->get_data()['data']['me'];
        self::assertIsArray($me);

        return $me;
    }

    private static function countReads(string $what): int
    {
        return count(array_keys($GLOBALS['wpdb']->reads, $what, true));
    }

    /** The next request: nothing is left in PHP's memory, only in the object cache. */
    private static function newRequest(): void
    {
        (new \ReflectionProperty(ReputationRepository::class, 'rowMemo'))->setValue(null, []);
        $GLOBALS['wpdb']->reads = [];
    }
}
