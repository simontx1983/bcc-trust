<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Application\ScoreReadService;
use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Announcements\AnnouncementPageAccess;
use BCC\Trust\Core\Announcements\AnnouncementVisibility;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\FeedEndpoint;
use BCC\Trust\Core\REST\PagesEndpoint;
use BCC\Trust\Core\REST\PostsEndpoint;
use BCC\Trust\Core\Services\Feed\FeedRankingService;
use BCC\Trust\Core\Services\PostsService;
use BCC\Trust\Core\Support\PageCardPrefetcher;
use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Onchain\Services\ValidatorPageOperatorAuthority;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoActivitiesTable.php';

/**
 * Posts an operator writes for a validator page: who may write one, and where
 * it shows up afterwards. Also who may change the page's picture, which the
 * same operator decision answers.
 *
 * Every case calls the real endpoint and reads real tables. PeepSo is the only
 * thing doubled (see page-posts-stubs.php), so the marker, the page feed's JOIN
 * and the `page_context` hydration all run for real.
 *
 * Authority comes from claim rows and the page binding, the way
 * ValidatorPageOperatorAuthority reads them. No case sets post_author or a page
 * mirror row to grant anything, because neither may confer authority.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(PostsEndpoint::class)]
#[CoversClass(PostsService::class)]
#[CoversClass(PagesEndpoint::class)]
#[CoversClass(FeedRankingService::class)]
final class PagePostsIntegrationTest extends TestCase
{
    private const OPERATOR   = 140;
    private const OPERATOR_B = 141;
    private const STRANGER   = 142;

    private const PAGE_A       = 3101;
    private const PAGE_B       = 3102;
    private const PAGE_NOT_VAL = 3103;

    private const REFUSAL_BODY = [
        'code'    => 'bcc_forbidden',
        'message' => 'Only the verified operator of this validator page can post for it.',
        'status'  => 403,
        'data'    => ['reason_code' => 'not_claimer'],
    ];

    private int $chainId = 0;

    private int $validatorA = 0;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/page-posts-stubs.php';
        // bcc-core's write guard adds a filter around every post it writes and
        // takes it off again, so the real writer needs WordPress' filter API.
        require_once dirname(__DIR__) . '/Stubs/kses-window-hook-stubs.php';

        $GLOBALS['__bcc_actions']         = [];
        $GLOBALS['__bcc_throttle_calls']  = [];
        $GLOBALS['__bcc_marker_at_event'] = [];
        $GLOBALS['__bcc_current_user']    = self::OPERATOR;
        $GLOBALS['__bcc_thumbnail_removed'] = [];
        Logger::reset();

        $this->buildFeedTables();

        global $wpdb;
        $chain = $wpdb->get_var(
            "SELECT id FROM `{$wpdb->prefix}bcc_chains` WHERE chain_type = 'cosmos' ORDER BY id ASC LIMIT 1"
        );
        self::assertNotNull($chain, 'the bootstrap must seed a Cosmos chain');
        $this->chainId = (int) $chain;

        $this->insertPage(self::PAGE_A, 'Frozen Title A', 'page-a');
        $this->insertPage(self::PAGE_B, 'Frozen Title B', 'page-b');
        $this->insertPage(self::PAGE_NOT_VAL, 'Builder Page', 'builder-page');

        $this->validatorA = $this->bindValidator(self::PAGE_A, 'cosmosvaloper1aaa', 'Live Moniker A');
        $validatorB       = $this->bindValidator(self::PAGE_B, 'cosmosvaloper1bbb', 'Live Moniker B');
        $this->insertOperatorClaim(self::OPERATOR, $this->validatorA);
        $this->insertOperatorClaim(self::OPERATOR_B, $validatorB);
    }

    /**
     * ⚠ The last case's database is the one the next suite inherits: only the
     * bootstrap rebuilds it, and suites that share a process do not re-run that.
     * Published pages left here read as real pages to PageReadModelSync's batch
     * counts, which is how this was found.
     */
    protected function tearDown(): void
    {
        global $wpdb;

        foreach (['bcc_onchain_claims', 'bcc_onchain_validators', 'bcc_onchain_collections', 'bcc_wallet_links', 'bcc_hidden_activities', 'bcc_trust_page_scores'] as $table) {
            $wpdb->query("DELETE FROM {$wpdb->prefix}{$table}");
        }
        $stored = TableRegistry::pageReadModel();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $stored)) === $stored) {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$stored}` WHERE page_id IN (%d, %d, %d)", self::PAGE_A, self::PAGE_B, self::PAGE_NOT_VAL));
        }
        // Shared with other suites (created IF NOT EXISTS), so only this
        // suite's rows go.
        $members = $wpdb->prefix . 'peepso_page_members';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $members)) === $members) {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$members}` WHERE pm_page_id IN (%d, %d)", self::PAGE_A, self::PAGE_B));
        }
        $wpdb->query("DELETE FROM {$wpdb->postmeta}");
        $wpdb->query("DELETE FROM {$wpdb->posts}");
        // ⚠ peepso_users is deliberately NOT dropped here, unlike the two
        // tables this suite owns. It is created with IF NOT EXISTS, it holds
        // no rows this suite inserted, and the §F-02 gate in any later suite
        // needs it — dropping a shared table is the sabotage
        // BlogTabGroupVisibilityIntegrationTest::tearDown() documents at
        // length. An empty leftover table costs nothing.
        $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}peepso_activities, {$wpdb->prefix}peepso_blocks, {$wpdb->prefix}bcc_post_shortcodes");
        // Only what buildFeedTables() added: the bootstrap's own columns are
        // everybody's.
        if ($this->addedColumns !== []) {
            $wpdb->query("ALTER TABLE {$wpdb->posts} DROP COLUMN " . implode(', DROP COLUMN ', $this->addedColumns));
        }
    }

    // ── writing ─────────────────────────────────────────────────────────

    public function testOperatorPostIsStampedBeforeTheEventFires(): void
    {
        $response = $this->post(self::OPERATOR, ['target_page_id' => self::PAGE_A]);

        self::assertSame(200, $response->get_status());
        $data = $response->get_data()['data'];
        self::assertSame(['ok', 'feed_id', 'post_id', 'act_id'], array_keys($data));
        self::assertSame('feed_' . $data['act_id'], $data['feed_id']);

        self::assertSame((string) self::PAGE_A, get_post_meta($data['post_id'], '_bcc_page_id', true));
        self::assertSame(self::OPERATOR, (int) get_post($data['post_id'])->post_author);

        self::assertSame(
            [['bcc_post_created', self::OPERATOR, $data['post_id'], $data['act_id']]],
            $GLOBALS['__bcc_actions']
        );
        self::assertSame(
            [(string) self::PAGE_A],
            $GLOBALS['__bcc_marker_at_event'],
            'subscribers must see the marker on the post'
        );
    }

    public function testPlainStatusPostGetsNoMarker(): void
    {
        $response = $this->post(self::STRANGER);

        self::assertSame(200, $response->get_status());
        self::assertSame('', get_post_meta($response->get_data()['data']['post_id'], '_bcc_page_id', true));
    }

    public function testStrangerIsRefusedAndNothingIsWritten(): void
    {
        $this->assertRefusedWithoutWrites(self::STRANGER, self::PAGE_A);
    }

    public function testOperatorOfAnotherPageIsRefusedAndNothingIsWritten(): void
    {
        $this->assertRefusedWithoutWrites(self::OPERATOR_B, self::PAGE_A);
    }

    public function testUnclaimedPageIsRefusedAndNothingIsWritten(): void
    {
        $this->insertPage(3104, 'Unclaimed', 'unclaimed');
        $this->bindValidator(3104, 'cosmosvaloper1ccc', 'Unclaimed Moniker');

        $this->assertRefusedWithoutWrites(self::OPERATOR, 3104);
    }

    public function testAmbiguousPageRefusesBothClaimantsAndNothingIsWritten(): void
    {
        $this->insertOperatorClaim(self::STRANGER, $this->validatorA);

        $this->assertRefusedWithoutWrites(self::OPERATOR, self::PAGE_A);
        $this->assertRefusedWithoutWrites(self::STRANGER, self::PAGE_A);
    }

    public function testNonValidatorPageIsRefusedAndNothingIsWritten(): void
    {
        $this->assertRefusedWithoutWrites(self::OPERATOR, self::PAGE_NOT_VAL);
    }

    /**
     * post_author is moved by the claim flow, so owning the post must not read
     * as being the operator.
     */
    public function testPostAuthorOfThePageGrantsNothing(): void
    {
        global $wpdb;
        $wpdb->update($wpdb->posts, ['post_author' => self::STRANGER], ['ID' => self::PAGE_A]);

        $this->assertRefusedWithoutWrites(self::STRANGER, self::PAGE_A);
    }

    public function testSuspendedOperatorIsRefusedAsSuspendedAndNothingIsWritten(): void
    {
        $GLOBALS['__bcc_suspended'] = [self::OPERATOR];

        $before   = $this->snapshot();
        $response = $this->post(self::OPERATOR, ['target_page_id' => self::PAGE_A]);

        self::assertSame(403, $response->get_status());
        self::assertSame('Your account is suspended.', $response->get_data()['error']['message']);
        $this->assertNothingWritten($before);
    }

    public function testPageAndGroupTogetherAreRefusedEvenForTheOperator(): void
    {
        $before   = $this->snapshot();
        $response = $this->post(self::OPERATOR, ['target_page_id' => self::PAGE_A, 'group_id' => 77]);

        self::assertSame(400, $response->get_status());
        self::assertSame('bcc_invalid_request', $response->get_data()['error']['code']);
        $this->assertNothingWritten($before);
    }

    public function testAnOperatorsInvalidPostFailsOnContentNotOnAuthority(): void
    {
        $before   = $this->snapshot();
        $response = $this->post(self::OPERATOR, ['target_page_id' => self::PAGE_A, 'content' => '   ']);

        self::assertSame(400, $response->get_status());
        self::assertSame('bcc_invalid_request', $response->get_data()['error']['code']);
        $this->assertNothingWritten($before);
    }

    /** `target_page_id` on a review still names the page under review. */
    public function testReviewKeepsItsOwnMeaningOfTargetPageId(): void
    {
        $before   = $this->snapshot();
        $response = $this->post(self::STRANGER, [
            'kind'           => 'review',
            'target_page_id' => self::PAGE_A,
            'grade'          => 'not-a-grade',
        ]);

        self::assertSame(400, $response->get_status());
        self::assertSame('bcc_invalid_request', $response->get_data()['error']['code']);
        self::assertArrayNotHasKey('data', $response->get_data()['error'], 'no operator gate on a review');
        $this->assertNothingWritten($before);
    }

    // ── the page feed ───────────────────────────────────────────────────

    public function testFeedRouteIsARegisteredPublicGet(): void
    {
        $GLOBALS['__bcc_routes'] = [];
        PagesEndpoint::register();

        $routes = array_column($GLOBALS['__bcc_routes'], 'args', 'route');
        $route  = $routes['/pages/(?P<id>\d+)/feed'] ?? null;

        self::assertIsArray($route, 'the feed route must be registered');
        self::assertSame('GET', $route['methods']);
        self::assertSame('__return_true', $route['permission_callback']);
        self::assertSame(20, $route['args']['limit']['default']);
        self::assertSame(50, $route['args']['limit']['maximum']);
    }

    public function testFeedHoldsOnlyThatPagesPostsNewestFirst(): void
    {
        $first  = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $this->postedActId(self::OPERATOR_B, self::PAGE_B);
        $this->postedActId(self::OPERATOR);
        $this->postedActId(self::STRANGER);
        $second = $this->postedActId(self::OPERATOR, self::PAGE_A);

        $response = $this->feed(self::PAGE_A);

        self::assertSame(200, $response->get_status());
        self::assertSame(['feed_' . $second, 'feed_' . $first], $this->ids($response));
    }

    public function testAnonymousViewerCanReadWithTheGroupFeedHeaders(): void
    {
        $actId = $this->postedActId(self::OPERATOR, self::PAGE_A);

        $GLOBALS['__bcc_current_user'] = 0;
        $response                      = $this->feed(self::PAGE_A);

        self::assertSame(200, $response->get_status());
        self::assertSame(['feed_' . $actId], $this->ids($response));
        self::assertSame(
            ['Cache-Control' => 'private, no-store', 'Vary' => 'Authorization, Cookie'],
            $response->get_headers()
        );
        self::assertSame(['items', 'pagination'], array_keys($response->get_data()['data']));
        self::assertSame('v1', $response->get_data()['_meta']['version']);
    }

    /** "Operator of …" is only there while it is true; the post itself stays. */
    public function testAFormerOperatorsPostStaysWithoutItsLabelAndNewOnesAreRefused(): void
    {
        $actId = $this->postedActId(self::OPERATOR, self::PAGE_A);

        global $wpdb;
        $removed = $wpdb->delete($wpdb->prefix . 'bcc_onchain_claims', ['user_id' => self::OPERATOR]);
        self::assertSame(1, $removed);

        $this->assertRefusedWithoutWrites(self::OPERATOR, self::PAGE_A);

        $GLOBALS['__bcc_current_user'] = 0;
        $items = $this->feed(self::PAGE_A)->get_data()['data']['items'];
        self::assertSame('feed_' . $actId, $items[0]['id']);
        self::assertNull($items[0]['page_context']);
    }

    /**
     * With "Pages you run" off neither the line nor the OPERATOR mark is there,
     * for any reader, the author included; the post stays. A switch that
     * can't be read counts as off.
     */
    public function testPagesYouRunOffTakesTheMarkAndTheLineAwayForEverybody(): void
    {
        global $wpdb;
        $actId   = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $readers = [0, self::STRANGER, self::OPERATOR];
        $switch  = $this->pagesYouRunIs(...);
        try {
            foreach ($readers as $viewerId) {
                self::assertSame([true, 'Operator of Live Moniker A'], $this->markAndLine($actId, $viewerId), "control, viewer {$viewerId}");
            }

            $switch('0');
            foreach ($readers as $viewerId) {
                self::assertSame([false, null], $this->markAndLine($actId, $viewerId), "off, viewer {$viewerId}");
            }

            $switch('1');
            self::assertSame([true, 'Operator of Live Moniker A'], $this->markAndLine($actId, 0), 'on again');

            UserMetaRepository::forget(self::OPERATOR);
            $wpdb->failQueriesMatching = '/bcc_show_operator_on_profile/';
            self::assertSame([false, null], $this->markAndLine($actId, 0), 'the switch is unreadable');
        } finally {
            $wpdb->failQueriesMatching = null;
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE user_id = %d", self::OPERATOR));
            UserMetaRepository::forget(self::OPERATOR);
        }
    }

    /**
     * The mark says the author runs SOME page. The line names one, so it needs
     * the author to be that page's one owner today.
     */
    public function testTheLineNeedsTheAuthorToOwnThatPage(): void
    {
        global $wpdb;
        $claims  = $wpdb->prefix . 'bcc_onchain_claims';
        $actId   = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $another = $this->bindValidator(self::PAGE_NOT_VAL, 'cosmosvaloper1ccc', 'Live Moniker C');
        $this->insertOperatorClaim(self::OPERATOR, $another);
        $line = [true, 'Operator of Live Moniker A'];
        self::assertSame($line, $this->markAndLine($actId, 0), 'control: owner of both');

        $this->insertOperatorClaim(self::STRANGER, $this->validatorA);
        self::assertSame([true, null], $this->markAndLine($actId, 0), 'two people claim the page');

        $wpdb->delete($claims, ['user_id' => self::STRANGER]);
        self::assertSame($line, $this->markAndLine($actId, 0), 'one again');

        $wpdb->failQueriesMatching = '/w\.post_id AS page_id, cl\.user_id, cl\.id/';
        self::assertSame([true, null], $this->markAndLine($actId, 0), 'the claims are unreadable');
        $wpdb->failQueriesMatching = null;

        $wpdb->delete($claims, ['user_id' => self::OPERATOR, 'entity_id' => $this->validatorA]);
        self::assertSame([true, null], $this->markAndLine($actId, 0), 'owner of the other page only');

        $this->insertOperatorClaim(self::STRANGER, $this->validatorA);
        self::assertSame([true, null], $this->markAndLine($actId, 0), 'somebody else owns the page');
    }

    /**
     * The line asks for the mark first, so whoever owns a page must have it,
     * however the claim was proven, whatever kind of page it is and however
     * the page is tied to its validator.
     *
     * @param array{claim_role?: string, verification_method?: string, status?: string, entity_type?: string} $claim
     */
    #[DataProvider('claimsOfAnOwner')]
    public function testWhoeverOwnsAPageHasTheMark(array $claim, bool $owner): void
    {
        global $wpdb;
        $claims = $wpdb->prefix . 'bcc_onchain_claims';
        $wpdb->query("DELETE FROM `{$claims}`");
        self::assertSame([], ClaimRepository::getOperatorUserIdSet([self::OPERATOR]), 'control: no claim, no mark');

        $this->insertOperatorClaim(self::OPERATOR, $this->validatorA);
        if ($claim !== []) {
            self::assertSame(1, $wpdb->update($claims, $claim, ['user_id' => self::OPERATOR]), $wpdb->last_error);
        }

        self::assertSame($owner ? [self::OPERATOR => true] : [], ClaimRepository::getOperatorUserIdSet([self::OPERATOR]));
        if (($claim['entity_type'] ?? 'validator') === 'validator') {
            self::assertSame(
                $owner ? [self::OPERATOR] : [],
                array_column(ClaimRepository::ownerClaimsForPagesStrict([self::PAGE_A])[self::PAGE_A] ?? [], 'user_id')
            );
        }
    }

    /** @return array<string, array{array<string, string>, bool}> */
    public static function claimsOfAnOwner(): array
    {
        return [
            'proven by wallet'        => [[], true],
            'proven by a payment'     => [['verification_method' => 'memo_proof'], true],
            'linked by staff'         => [['verification_method' => 'staff'], true],
            'creator of a collection' => [['entity_type' => 'collection', 'claim_role' => 'creator'], true],
            'ended'                   => [['status' => 'revoked'], false],
        ];
    }

    /** Both people of a contested page have the mark; a page tied by its wallet row counts like any other. */
    public function testOwnersOfContestedAndWalletTiedPagesHaveTheMark(): void
    {
        global $wpdb;
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_onchain_claims`");
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
            'user_id'        => self::OPERATOR,
            'post_id'        => self::PAGE_B,
            'wallet_address' => 'cosmos1fixtureb',
            'chain_id'       => $this->chainId,
            'wallet_type'    => 'validator',
            'verified_at'    => gmdate('Y-m-d H:i:s'),
        ]), 'wallet fixture: ' . $wpdb->last_error);
        $walletLink = (int) $wpdb->insert_id;
        $validatorB = (int) get_post_meta(self::PAGE_B, '_bcc_onchain_validator_id', true);
        $wpdb->update($wpdb->prefix . 'bcc_onchain_validators', ['wallet_link_id' => $walletLink], ['id' => $validatorB]);
        $wpdb->delete($wpdb->postmeta, ['post_id' => self::PAGE_B, 'meta_key' => '_bcc_onchain_validator_id']);
        $this->insertOperatorClaim(self::OPERATOR, $validatorB);
        self::assertSame([self::OPERATOR => true], ClaimRepository::getOperatorUserIdSet([self::OPERATOR, self::STRANGER]));
        self::assertSame([self::OPERATOR], array_column(ClaimRepository::ownerClaimsForPagesStrict([self::PAGE_B])[self::PAGE_B] ?? [], 'user_id'));

        $this->insertOperatorClaim(self::OPERATOR, $this->validatorA);
        $this->insertOperatorClaim(self::STRANGER, $this->validatorA);
        $marked = ClaimRepository::getOperatorUserIdSet([self::OPERATOR, self::STRANGER]);
        ksort($marked);
        self::assertSame([self::OPERATOR => true, self::STRANGER => true], $marked);
    }

    /**
     * What the one post of PAGE_A says about its author, checked to be the
     * same on the page, on the author's wall and in the hot list.
     *
     * @return array{mixed, mixed} the OPERATOR mark, the line
     */
    private function markAndLine(int $actId, int $viewerId): array
    {
        $GLOBALS['__bcc_current_user'] = $viewerId;
        // The hot list's first page is stored; its renewal is not under test.
        unset($GLOBALS['__bcc_test_object_cache']['bcc_trust:feed']);
        $ranking = Plugin::instance()->feedRankingService();
        $lists   = [
            'page' => $this->feed(self::PAGE_A)->get_data()['data']['items'],
            'wall' => $ranking->getActivityForAuthor(self::OPERATOR, $viewerId)['items'],
            'hot'  => $ranking->getHotFeed(null, 20, $viewerId)['items'],
        ];
        $seen = [];
        foreach ($lists as $where => $items) {
            self::assertSame(['feed_' . $actId], array_column($items, 'id'), "the post stays: {$where}");
            $seen[$where] = [$items[0]['author']['is_operator'] ?? false, $items[0]['page_context']['label'] ?? null];
        }
        self::assertSame($seen['page'], $seen['wall']);
        self::assertSame($seen['page'], $seen['hot']);

        return $seen['page'];
    }

    public function testPagePostAlsoAppearsOnTheAuthorsWallTheFloorAndThePermalink(): void
    {
        $actId = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $id    = 'feed_' . $actId;
        $ranking = Plugin::instance()->feedRankingService();

        $expected = [
            'id'     => self::PAGE_A,
            'name'   => 'Live Moniker A',
            'handle' => 'page-a',
            'url'    => '/v/page-a',
            'label'  => 'Operator of Live Moniker A',
        ];

        $wall = $ranking->getActivityForAuthor(self::OPERATOR, 0)['items'];
        self::assertSame([$id], array_column($wall, 'id'));
        self::assertSame($expected, $wall[0]['page_context']);

        $floor = $ranking->getFeed(self::STRANGER, 'for_you')['items'];
        self::assertSame([$id], array_column($floor, 'id'));
        self::assertSame($expected, $floor[0]['page_context']);

        $hot = $ranking->getHotFeed()['items'];
        self::assertSame([$id], array_column($hot, 'id'));
        self::assertSame($expected, $hot[0]['page_context']);

        $permalink = (new FeedEndpoint())->feedItem(new \WP_REST_Request(['id' => $actId]));
        self::assertSame(200, $permalink->get_status());
        self::assertSame($expected, $permalink->get_data()['data']['page_context']);

        $pageFeed = $this->feed(self::PAGE_A)->get_data()['data']['items'];
        self::assertSame($expected, $pageFeed[0]['page_context']);
    }

    // ── announcements (§4.32.8) ─────────────────────────────────────────

    /**
     * One announcement beside an ordinary post, on every list, by link, and with the switch off and on
     * again. The object cache is left as it is, so the shared signed-out page follows the switch too.
     */
    public function testAnAnnouncementsCardIsCompleteOnEverySurfaceAndFollowsTheSwitch(): void
    {
        $this->announcementsAre(true);
        $actId  = $this->announcementFixture(self::PAGE_A);
        $postId = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $notice = 'feed_' . $actId;
        $post   = 'feed_' . $postId;

        foreach ($this->announcementSurfaces($actId) as $name => $read) {
            $cards = array_column($read(), null, 'id');
            self::assertArrayHasKey($notice, $cards, $name);
            $card = $cards[$notice];
            self::assertSame('announcement', $card['post_kind'], $name);
            self::assertSame(
                ['title' => 'Fees <change>', 'summary' => 'From Monday', 'published_at' => '2027-01-14T00:00:00Z'],
                $card['body'],
                $name
            );
            self::assertSame('/v/page-a/a/' . $this->externalId($actId), $card['links']['self'], $name);
            self::assertSame('Operator of Live Moniker A', $card['page_context']['label'] ?? null, $name);
        }

        $this->announcementsAre(false);
        foreach ($this->announcementSurfaces($actId) as $name => $read) {
            $ids = array_column($read(), 'id');
            self::assertNotContains($notice, $ids, $name . ', switched off');
            if ($name !== 'by its link') {
                self::assertContains($post, $ids, $name . ' keeps the ordinary post');
            }
        }

        $this->announcementsAre(true);
        foreach ($this->announcementSurfaces($actId) as $name => $read) {
            self::assertContains($notice, array_column($read(), 'id'), $name . ', switched on again');
        }
    }

    /**
     * With the author's "Pages you run" off, the card is on no list and its
     * link is a 404, for every reader, until the switch is on again. Other
     * posts stay, and so does the announcement on its page, where its comments
     * ask mayViewerSeeRow().
     */
    public function testAnAnnouncementFollowsPagesYouRunOnEverySurface(): void
    {
        global $wpdb;
        $this->announcementsAre(true);
        $post   = 'feed_' . $this->postedActId(self::OPERATOR, self::PAGE_A);
        $actId  = $this->announcementFixture(self::PAGE_A);
        $notice = 'feed_' . $actId;
        $row    = (object) ['act_module_id' => '205', 'act_external_id' => $this->externalId($actId)];
        $check  = function (bool $shown, string $when) use ($actId, $notice, $post, $row): void {
            foreach ([0, self::STRANGER, self::OPERATOR, self::OPERATOR_B] as $viewerId) {
                $GLOBALS['__bcc_current_user'] = $viewerId;
                foreach ($this->announcementSurfaces($actId, $viewerId) as $name => $read) {
                    $ids = array_column($read(), 'id');
                    $at  = "{$when}, {$name}, viewer {$viewerId}";
                    self::assertSame($shown, in_array($notice, $ids, true), $at);
                    if ($name !== 'by its link') {
                        self::assertContains($post, $ids, $at . ': the ordinary post stays');
                    }
                }
                self::assertTrue(AnnouncementPageAccess::mayViewerSeeRow($row, $viewerId), "{$when}: on its page, viewer {$viewerId}");
                self::assertSame($shown, Plugin::instance()->feedRankingService()->canView($actId, $viewerId), "{$when}: a bell to the link, viewer {$viewerId}");
            }
        };
        $GLOBALS['__bcc_site_admins'] = [self::OPERATOR_B];
        try {
            $check(true, 'never touched');
            $this->pagesYouRunIs('0');
            $check(false, 'off');
            $this->pagesYouRunIs('1');
            $check(true, 'on again');

            UserMetaRepository::forget(self::OPERATOR);
            $wpdb->failQueriesMatching = '/bcc_show_operator_on_profile/';
            $check(false, 'unreadable');
            self::assertGreaterThan(0, $wpdb->injectedFailures);
        } finally {
            $wpdb->failQueriesMatching = null;
            unset($GLOBALS['__bcc_site_admins']);
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE user_id = %d", self::OPERATOR));
            UserMetaRepository::forget(self::OPERATOR);
        }
    }

    /** The line beside a member's name in the starter list: what they did before it, or the neutral one. */
    public function testTheStarterListFollowsPagesYouRunToo(): void
    {
        $this->announcementsAre(true);
        $this->announcementFixture(self::PAGE_A);
        $read = new \ReflectionMethod(\BCC\Trust\Core\Services\FeedColdStartService::class, 'recentActions');
        $line = static fn (): string => $read->invoke(Plugin::instance()->feedColdStartService(), [self::OPERATOR], 0)[self::OPERATOR];
        try {
            self::assertSame('POSTED an announcement', $line());
            $this->pagesYouRunIs('0');
            self::assertSame('Recently on the floor.', $line());
            $this->postedActId(self::OPERATOR);
            self::assertSame('POSTED a status', $line());
        } finally {
            $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare("DELETE FROM {$GLOBALS['wpdb']->usermeta} WHERE user_id = %d", self::OPERATOR));
            UserMetaRepository::forget(self::OPERATOR);
        }
    }

    /**
     * The rule over one page of a stored list: one read for all authors, none
     * without an announcement, and a repost goes with its original.
     */
    public function testOneReadAnswersForAllAuthorsAndAnOriginalCounts(): void
    {
        global $wpdb;
        $keep   = new \ReflectionMethod(FeedRankingService::class, 'keepAnnouncementsOfShownOperators');
        $notice = static fn (string $id, mixed $author): array => ['id' => $id, 'post_kind' => 'announcement', 'author' => ['id' => $author]];
        $repost = static fn (string $id, string $text, array $root): array => ['id' => $id, 'post_kind' => 'status', 'author' => ['id' => self::STRANGER], 'body' => ['text' => $text], 'repost_of' => $root];
        $status = ['id' => 'status', 'post_kind' => 'status', 'author' => ['id' => self::OPERATOR]];
        $page   = [
            $notice('off', self::OPERATOR),
            $notice('off, as text', (string) self::OPERATOR),
            $notice('on', self::OPERATOR_B),
            $notice('nobody', null),
            $status,
            $repost('repost', '', $notice('root', self::OPERATOR)),
            $repost('quote', 'Look', $notice('root', self::OPERATOR)),
            $repost('repost of a shown one', '', $notice('root', self::OPERATOR_B)),
        ];
        $reads = static function (array $items) use ($keep, $wpdb): array {
            foreach ([self::OPERATOR, self::OPERATOR_B] as $userId) {
                UserMetaRepository::forget($userId);
            }
            $wpdb->failQueriesMatching = '/bcc_show_operator_on_profile/'; // counts them
            $before                    = $wpdb->injectedFailures;
            $kept                      = $keep->invoke(null, $items);
            $wpdb->failQueriesMatching = null;

            return [array_column($kept, 'id'), $wpdb->injectedFailures - $before];
        };
        try {
            $this->pagesYouRunIs('0');
            $kept = $keep->invoke(null, $page);
            self::assertSame(['on', 'status', 'quote', 'repost of a shown one'], array_column($kept, 'id'));
            self::assertNull($kept[2]['repost_of']);
            self::assertTrue($kept[2]['repost_of_unavailable']);
            self::assertSame('root', $kept[3]['repost_of']['id']);

            self::assertSame([['status', 'quote'], 1], $reads(array_slice($page, 0, 7)), 'one read for both authors, and it failed');
            self::assertSame([['status'], 0], $reads([$status]), 'no announcement, no read');
        } finally {
            $wpdb->failQueriesMatching = null;
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE user_id = %d", self::OPERATOR));
            UserMetaRepository::forget(self::OPERATOR);
        }
    }

    /** Stores the operator's "Pages you run" switch. */
    private function pagesYouRunIs(string $value): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = 'bcc_show_operator_on_profile'", self::OPERATOR));
        self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => self::OPERATOR, 'meta_key' => 'bcc_show_operator_on_profile', 'meta_value' => $value]));
        UserMetaRepository::forget(self::OPERATOR);
    }

    public function testAnEditShowsOnTheCardWithoutMovingIt(): void
    {
        global $wpdb;
        $this->announcementsAre(true);
        $actId = $this->announcementFixture(self::PAGE_A);
        $post  = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $wall  = fn (): array => Plugin::instance()->feedRankingService()->getActivityForAuthor(self::OPERATOR, 0)['items'];
        $order = ['feed_' . $post, 'feed_' . $actId];
        self::assertSame($order, array_column($wall(), 'id'));

        $wpdb->update($wpdb->posts, ['post_title' => 'Fees stay'], ['ID' => $this->externalId($actId)]);

        self::assertSame($order, array_column($wall(), 'id'));
        self::assertSame('Fees stay', $wall()[1]['body']['title']);
    }

    /** The archive and a moderator take the card away; one that was left behind stays hidden all the same. */
    public function testACardLeftBehindByAnArchiveOrAModeratorIsNotShown(): void
    {
        global $wpdb;
        $this->announcementsAre(true);
        $actId = $this->announcementFixture(self::PAGE_A);
        $id    = $this->externalId($actId);

        foreach ([AnnouncementVisibility::META_ARCHIVED_AT, AnnouncementVisibility::META_MODERATION_HIDDEN_AT] as $key) {
            update_post_meta($id, $key, '2027-01-17 00:00:00');
            $GLOBALS['__bcc_test_object_cache'] = []; // the shared signed-out page, built once per key
            foreach ($this->announcementSurfaces($actId) as $name => $read) {
                self::assertSame([], $read(), $name . ', ' . $key);
            }
            $wpdb->delete($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $key]);
        }
        self::assertCount(1, $this->announcementSurfaces($actId)['the wall'](), 'control: back without the marks');
    }

    public function testAfterAHandOverTheCardStaysWithoutTheOperatorLine(): void
    {
        global $wpdb;
        $this->announcementsAre(true);
        $actId  = $this->announcementFixture(self::PAGE_A);
        $claims = $wpdb->prefix . 'bcc_onchain_claims';
        $wpdb->delete($claims, ['user_id' => self::OPERATOR]);
        $this->insertOperatorClaim(self::STRANGER, $this->validatorA);

        $card = $this->announcementSurfaces($actId)['the wall']()[0];

        self::assertNull($card['page_context']);
        self::assertSame('/v/page-a/a/' . $this->externalId($actId), $card['links']['self']);
        self::assertSame('Fees <change>', $card['body']['title']);
    }

    private function announcementsAre(bool $on): void
    {
        $GLOBALS['__bcc_options']['bcc_announcements_enabled']      = $on;
        $GLOBALS['__bcc_test_options']['bcc_announcements_enabled'] = $on;
    }

    /**
     * Where an announcement's card can be read, each as a list of items.
     *
     * @return array<string, callable(): list<array<string, mixed>>>
     */
    private function announcementSurfaces(int $actId, int $viewerId = 0): array
    {
        $ranking = Plugin::instance()->feedRankingService();

        return [
            'the wall'     => static fn (): array => $ranking->getActivityForAuthor(self::OPERATOR, $viewerId)['items'],
            'the floor'    => static fn (): array => $ranking->getFeed($viewerId > 0 ? $viewerId : self::STRANGER, 'for_you')['items'],
            'the hot list' => static fn (): array => $ranking->getHotFeed(null, 20, $viewerId)['items'],
            'by its link'  => static function () use ($actId): array {
                $response = (new FeedEndpoint())->feedItem(new \WP_REST_Request(['id' => $actId]));

                return $response->get_status() === 200 ? [$response->get_data()['data']] : [];
            },
        ];
    }

    /** A published announcement of the operator's on `$pageId`, with its feed activity. Returns the act id. */
    private function announcementFixture(int $pageId): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'post_type'     => 'bcc_announcement',
            'post_status'   => 'publish',
            'post_author'   => self::OPERATOR,
            'post_parent'   => $pageId,
            'post_title'    => PlainTextFields::titleToStore('Fees <change>'),
            'post_excerpt'  => 'From Monday',
            'post_content'  => 'The long text',
            'post_date_gmt' => '2027-01-14 00:00:00',
        ]), 'announcement fixture: ' . $wpdb->last_error);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_activities', [
            'act_owner_id'    => self::OPERATOR,
            'act_module_id'   => 205,
            'act_external_id' => (int) $wpdb->insert_id,
        ]), 'announcement activity fixture: ' . $wpdb->last_error);

        return (int) $wpdb->insert_id;
    }

    private function externalId(int $actId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT act_external_id FROM {$wpdb->prefix}peepso_activities WHERE act_id = %d",
            $actId
        ));
    }

    /** Same post, every surface, with the member's suspension on and then lifted. */
    public function testASuspendedMembersPostLeavesEverySurfaceAndComesBack(): void
    {
        $actId   = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $other   = $this->postedActId(self::STRANGER);
        $mine    = 'feed_' . $actId;
        $rest    = 'feed_' . $other;
        $ranking = Plugin::instance()->feedRankingService();
        $seen    = function (int $viewerId) use ($ranking, $actId): array {
            $GLOBALS['__bcc_current_user'] = $viewerId;

            return [
                'home'  => array_column($ranking->getFeed($viewerId, 'for_you')['items'], 'id'),
                'hot'   => array_column($ranking->getHotFeed(null, 20, $viewerId)['items'], 'id'),
                'wall'  => array_column($ranking->getActivityForAuthor(self::OPERATOR, $viewerId)['items'], 'id'),
                'page'  => $this->ids($this->feed(self::PAGE_A)),
                'single' => (new FeedEndpoint())->feedItem(new \WP_REST_Request(['id' => $actId]))->get_status(),
            ];
        };
        $shown = ['home' => [$rest, $mine], 'hot' => [$rest, $mine], 'wall' => [$mine], 'page' => [$mine], 'single' => 200];
        $gone  = ['home' => [$rest], 'hot' => [$rest], 'wall' => [], 'page' => [], 'single' => 404];

        try {
            self::assertSame($shown, $seen(self::OPERATOR_B), 'before');

            $this->setSuspended(self::OPERATOR, 1);
            self::assertSame($gone, $seen(self::OPERATOR_B), 'another member');
            self::assertSame($gone, $seen(0), 'signed out');
            self::assertSame($shown, $seen(self::OPERATOR), 'the member');

            $this->setSuspended(self::OPERATOR, 0);
            self::assertSame($shown, $seen(self::OPERATOR_B), 'after');

            $this->setSuspended(self::OPERATOR, 1);
            $GLOBALS['wpdb']->failQueriesMatching = '/is_suspended = 1/';
            Logger::reset();
            self::assertSame([$rest, $mine], array_column($ranking->getFeed(self::OPERATOR_B, 'for_you')['items'], 'id'), 'unreadable');
            self::assertContains('[UserInfoRepository] suspended-ids read failed', array_column(Logger::$lines, 'message'));
        } finally {
            $GLOBALS['wpdb']->failQueriesMatching = null;
            $GLOBALS['wpdb']->query('DELETE FROM `' . TableRegistry::userInfo() . '` WHERE user_id = ' . self::OPERATOR);
        }
    }

    private function setSuspended(int $userId, int $flag): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query($wpdb->prepare(
            'INSERT INTO `' . TableRegistry::userInfo() . "` (user_id, user_login, user_email, display_name, is_suspended)
             VALUES (%d, 'op', 'op@example.invalid', 'Op', %d)
             ON DUPLICATE KEY UPDATE is_suspended = VALUES(is_suspended)",
            $userId,
            $flag
        )), (string) $wpdb->last_error);
    }

    public function testPlainPostCarriesANullPageContextKey(): void
    {
        $this->postedActId(self::STRANGER);

        $items = Plugin::instance()->feedRankingService()->getActivityForAuthor(self::STRANGER, 0)['items'];

        self::assertArrayHasKey('page_context', $items[0]);
        self::assertNull($items[0]['page_context']);
    }

    /** The blog tab builds FeedItems itself, outside the hydration pipeline. */
    public function testBlogTabItemsCarryANullPageContextKey(): void
    {
        $this->blogFixture(self::OPERATOR);

        $items = Plugin::instance()->blogService()->getUserBlog(self::OPERATOR, 0)['items'];

        self::assertCount(1, $items);
        self::assertArrayHasKey('page_context', $items[0]);
        self::assertNull($items[0]['page_context']);
    }

    public function testPageContextGoesNullOnceThePageIsNoLongerPublished(): void
    {
        $this->postedActId(self::OPERATOR, self::PAGE_A);
        global $wpdb;
        $wpdb->update($wpdb->posts, ['post_status' => 'trash'], ['ID' => self::PAGE_A]);

        $items = Plugin::instance()->feedRankingService()->getActivityForAuthor(self::OPERATOR, 0)['items'];

        self::assertCount(1, $items, 'the post itself stays on the wall');
        self::assertNull($items[0]['page_context']);
    }

    public function testPageContextFallsBackToThePageTitleWithoutAMoniker(): void
    {
        global $wpdb;
        $wpdb->update($wpdb->prefix . 'bcc_onchain_validators', ['moniker' => '  '], ['id' => $this->validatorA]);
        $this->postedActId(self::OPERATOR, self::PAGE_A);

        $context = $this->feed(self::PAGE_A)->get_data()['data']['items'][0]['page_context'];

        self::assertSame('Frozen Title A', $context['name']);
        self::assertSame('Operator of Frozen Title A', $context['label']);

        // A page titled by the address has no name to fall back to.
        $address = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT operator_address FROM {$wpdb->prefix}bcc_onchain_validators WHERE id = %d",
            $this->validatorA
        ));
        $wpdb->update($wpdb->posts, ['post_title' => $address], ['ID' => self::PAGE_A]);
        $short = strlen($address) <= 13 ? $address : substr($address, 0, 6) . '...' . substr($address, -4);

        self::assertSame(
            'Operator of Unnamed validator ' . $short,
            $this->feed(self::PAGE_A)->get_data()['data']['items'][0]['page_context']['label']
        );
    }

    public function testNotFoundUnlessThePageIsAPublishedValidatorPage(): void
    {
        global $wpdb;
        $trashed = 3105;
        $this->insertPage($trashed, 'Trashed', 'trashed');
        $this->bindValidator($trashed, 'cosmosvaloper1ddd', 'Trashed Moniker');
        $wpdb->update($wpdb->posts, ['post_status' => 'trash'], ['ID' => $trashed]);

        $wpdb->insert($wpdb->posts, ['ID' => 3106, 'post_type' => 'post', 'post_status' => 'publish']);
        update_post_meta(3106, '_bcc_onchain_validator_id', (string) $this->validatorA);

        foreach ([self::PAGE_NOT_VAL, $trashed, 3106, 999999, 0] as $pageId) {
            $response = $this->feed($pageId);

            self::assertSame(404, $response->get_status(), "page {$pageId}");
            self::assertSame('bcc_not_found', $response->get_data()['error']['code'], "page {$pageId}");
        }
    }

    /** A removed network leaves the validator row but not its chain record. */
    public function testAPageWhoseChainRecordIsGoneStillServesItsPosts(): void
    {
        $post = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $this->removeChainRecordOf($this->validatorA);

        foreach ([self::OPERATOR, self::STRANGER, 0] as $viewer) {
            $GLOBALS['__bcc_current_user'] = $viewer;
            self::assertSame(['feed_' . $post], $this->ids($this->feed(self::PAGE_A)), "viewer {$viewer}");
        }
        self::assertSame(404, $this->feed(self::PAGE_NOT_VAL)->get_status(), 'a page no validator binds to');
    }

    /** Reading the posts grants nothing: rights still need the chain record. */
    public function testAPageWhoseChainRecordIsGoneGainsNoOperatorRightsOrReplies(): void
    {
        $this->removeChainRecordOf($this->validatorA);

        self::assertFalse(ValidatorPageOperatorAuthority::isValidatorPage(self::PAGE_A));
        self::assertSame(
            ValidatorPageOperatorAuthority::REASON_NOT_A_VALIDATOR,
            ValidatorPageOperatorAuthority::decide(self::PAGE_A, self::OPERATOR)['reason']
        );
        $this->assertRefusedWithoutWrites(self::OPERATOR, self::PAGE_A);
        self::assertFalse(Plugin::instance()->reviewReplyService()->answersFor(self::PAGE_A, self::OPERATOR));
    }

    public function testAnUnreadableValidatorLookupKeepsTheFeedClosed(): void
    {
        $this->postedActId(self::OPERATOR, self::PAGE_A);

        $GLOBALS['wpdb']->failQueriesMatching = '/UNION ALL/';
        self::assertSame(404, $this->feed(self::PAGE_A)->get_status());
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault really hit the lookup');
        $GLOBALS['wpdb']->clearFaultInjection();

        $GLOBALS['wpdb']->failSilentlyMatching = '/UNION ALL/';
        self::assertSame(404, $this->feed(self::PAGE_A)->get_status());
        self::assertGreaterThan(0, $GLOBALS['wpdb']->silentFailures);
    }

    private function removeChainRecordOf(int $validatorId): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->update($wpdb->prefix . 'bcc_onchain_validators', ['chain_id' => 999999], ['id' => $validatorId]));
        self::assertSame('0', (string) $wpdb->get_var("SELECT COUNT(*) FROM `{$wpdb->prefix}bcc_chains` WHERE id = 999999"));
    }

    public function testASecretPagesFeedAnswersAsAMissingPageToAViewerItDoesNotAdmit(): void
    {
        $this->postedActId(self::OPERATOR, self::PAGE_A);
        $missing = $this->feed(999999);
        $this->makeSecret(self::PAGE_A);

        foreach ([self::STRANGER, 0] as $viewerId) {
            $GLOBALS['__bcc_current_user'] = $viewerId;
            $response = $this->feed(self::PAGE_A);

            self::assertSame(404, $response->get_status(), "viewer {$viewerId}");
            self::assertSame($missing->get_data(), $response->get_data(), "viewer {$viewerId}: exactly the missing-page answer");
        }
    }

    public function testASecretPagesFeedServesItsMembersAndInvitees(): void
    {
        $actId = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $this->makeSecret(self::PAGE_A);
        $this->addPageMember(self::PAGE_A, self::STRANGER, 'member');
        $this->addPageMember(self::PAGE_A, self::OPERATOR_B, 'pending_user');

        foreach ([self::STRANGER, self::OPERATOR_B] as $viewerId) {
            $GLOBALS['__bcc_current_user'] = $viewerId;

            self::assertSame(['feed_' . $actId], $this->ids($this->feed(self::PAGE_A)), "viewer {$viewerId}");
        }
    }

    public function testASecretPagesFeedAnswersAsAMissingPageToABannedMember(): void
    {
        $this->postedActId(self::OPERATOR, self::PAGE_A);
        $this->makeSecret(self::PAGE_A);
        $this->addPageMember(self::PAGE_A, self::STRANGER, 'member');
        $this->addPageMember(self::PAGE_A, self::STRANGER, 'banned');
        $GLOBALS['__bcc_current_user'] = self::STRANGER;

        self::assertSame(404, $this->feed(self::PAGE_A)->get_status(), 'banned wins over member');
    }

    /**
     * The secret-page gate answers BEFORE the feed is read (F-275 added a 503
     * for a read that fails). Otherwise a failing database would tell a
     * stranger a secret page (503) from a missing one (404).
     */
    public function testASecretPagesFeedIsStillAMissingPageWhenTheFeedReadFails(): void
    {
        $this->postedActId(self::OPERATOR, self::PAGE_A);
        $missing = $this->feed(999999);
        $this->makeSecret(self::PAGE_A);
        $GLOBALS['wpdb']->failQueriesMatching = self::ACTIVITY_READ;
        $GLOBALS['__bcc_current_user']        = self::STRANGER;

        $response = $this->feed(self::PAGE_A);

        self::assertSame(404, $response->get_status(), 'never the 503 a page the viewer may see gets');
        self::assertSame($missing->get_data(), $response->get_data(), 'exactly the missing-page answer');
        self::assertSame(0, $GLOBALS['wpdb']->injectedFailures, 'the feed is never read');

        // Control: a member of the same page reaches the read, and gets the 503.
        $this->addPageMember(self::PAGE_A, self::STRANGER, 'member');
        self::assertUnavailable($this->feed(self::PAGE_A), 'The feed is temporarily unavailable. Please try again.');
    }

    public function testPaginationWalksEveryPostOnceAndStops(): void
    {
        $expected = [];
        for ($i = 0; $i < 5; ++$i) {
            array_unshift($expected, 'feed_' . $this->postedActId(self::OPERATOR, self::PAGE_A));
            $this->postedActId(self::OPERATOR);
        }

        $seen   = [];
        $cursor = null;
        $pages  = [];
        do {
            $pagination = $this->feed(self::PAGE_A, $cursor, 2);
            $seen       = array_merge($seen, $this->ids($pagination));
            $meta       = $pagination->get_data()['data']['pagination'];
            $pages[]    = $meta['has_more'];
            $cursor     = $meta['next_cursor'];
        } while ($cursor !== null && count($pages) < 10);

        self::assertSame($expected, $seen);
        self::assertSame([true, true, false], $pages);
    }

    public function testPostsAtTheSameInstantStillPaginateWithoutLossOrRepeats(): void
    {
        $ids = [];
        for ($i = 0; $i < 3; ++$i) {
            $ids[] = $this->postedActId(self::OPERATOR, self::PAGE_A);
        }
        global $wpdb;
        $wpdb->query("UPDATE {$wpdb->posts} SET post_date_gmt = '2027-01-01 00:00:00' WHERE post_type = 'peepso-post'");

        $first  = $this->feed(self::PAGE_A, null, 2);
        $second = $this->feed(self::PAGE_A, $first->get_data()['data']['pagination']['next_cursor'], 2);

        self::assertSame(
            ['feed_' . $ids[2], 'feed_' . $ids[1], 'feed_' . $ids[0]],
            array_merge($this->ids($first), $this->ids($second))
        );
    }

    public function testModerationHiddenPostLeavesTheFeed(): void
    {
        $hidden  = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $visible = $this->postedActId(self::OPERATOR, self::PAGE_A);

        self::assertTrue(Plugin::instance()->hiddenActivityRepository()->add($hidden, self::STRANGER, 'spam'));

        self::assertSame(['feed_' . $visible], $this->ids($this->feed(self::PAGE_A)));
    }

    public function testBlockHidesTheAuthorInBothDirections(): void
    {
        global $wpdb;
        $this->postedActId(self::OPERATOR, self::PAGE_A);

        $table = $wpdb->prefix . 'peepso_blocks';
        self::assertNotFalse($wpdb->insert($table, ['blk_user_id' => self::STRANGER, 'blk_blocked_id' => self::OPERATOR]));
        $GLOBALS['__bcc_current_user'] = self::STRANGER;
        self::assertSame([], $this->ids($this->feed(self::PAGE_A)), 'viewer blocked the author');

        $wpdb->query("DELETE FROM {$table}");
        self::assertNotFalse($wpdb->insert($table, ['blk_user_id' => self::OPERATOR, 'blk_blocked_id' => self::STRANGER]));
        self::assertSame([], $this->ids($this->feed(self::PAGE_A)), 'author blocked the viewer');

        $GLOBALS['__bcc_current_user'] = 0;
        self::assertCount(1, $this->ids($this->feed(self::PAGE_A)), 'an anonymous viewer has no block list');
    }

    public function testReputationShadowListHidesTheAuthor(): void
    {
        global $wpdb;
        $this->postedActId(self::OPERATOR, self::PAGE_A);

        $ok = $wpdb->insert($wpdb->prefix . 'bcc_trust_page_scores', [
            'page_id'         => \BCC\Trust\Core\Services\MemberSelfPageService::ID_BASE + self::OPERATOR,
            'page_owner_id'   => self::OPERATOR,
            'category_id'     => 0,
            'reputation_tier' => 'caution',
        ]);
        self::assertNotFalse($ok, 'score fixture: ' . $wpdb->last_error);

        // Anyone else (anonymous here: no block list can explain an empty
        // page) does not see the flagged author's post.
        $GLOBALS['__bcc_current_user'] = 0;
        self::assertSame([], $this->ids($this->feed(self::PAGE_A)));

        // F-269 (user decision 2026-11-12): the author always sees their own.
        $GLOBALS['__bcc_current_user'] = self::OPERATOR;
        self::assertCount(1, $this->ids($this->feed(self::PAGE_A)), 'the flagged author still sees their own post');
    }

    // ── F-275: a feed read that did not run ─────────────────────────────
    //
    // The real Plugin wiring, the real bcc-core read and the real endpoints,
    // with ONE statement broken by the harness: the activity candidate read
    // (`FROM …peepso_activities a`, shared by the list reads and getById).
    // Before F-275 each of these answered 200 with an empty page, or 404.

    private const ACTIVITY_READ = '/FROM\s+\S*peepso_activities\s+a\s/';

    public function testAFailedPageFeedReadIsA503NotAnEmptyPage(): void
    {
        $this->postedActId(self::OPERATOR, self::PAGE_A);
        $GLOBALS['wpdb']->failQueriesMatching = self::ACTIVITY_READ;

        $response = $this->feed(self::PAGE_A);

        self::assertUnavailable($response, 'The feed is temporarily unavailable. Please try again.');
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault really hit the feed read');
    }

    /**
     * ⚠ wpdb's SILENT failure paths return false with no `last_error` and
     * leave the previous query's rows in `last_result`. bcc-core's trusted
     * read checks `query()`'s own return, so this is still a 503.
     */
    public function testASilentFailedReadIsA503Too(): void
    {
        $this->postedActId(self::OPERATOR, self::PAGE_A);
        $GLOBALS['wpdb']->failSilentlyMatching = self::ACTIVITY_READ;

        self::assertUnavailable($this->feed(self::PAGE_A), 'The feed is temporarily unavailable. Please try again.');
        self::assertGreaterThan(0, $GLOBALS['wpdb']->silentFailures);
    }

    /**
     * F-518 on real item shapes: the permalink of a member's post follows
     * that member's search opt-out, a post made through a page included.
     */
    public function testThePermalinkSaysWhetherItsPageMayBeIndexed(): void
    {
        global $wpdb;

        // This suite's PeepSo user table has no role column; the rule reads one.
        $users = $wpdb->prefix . 'peepso_users';
        if ($wpdb->get_var($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
            $users,
            'usr_role'
        )) === null) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$users} ADD COLUMN usr_role VARCHAR(20) NOT NULL DEFAULT 'member'"), $wpdb->last_error);
        }

        $members = [self::OPERATOR, self::STRANGER];
        try {
            // Listed members first: a handle is memoized for the request once
            // read, and these rows are written past the hooks that reset it.
            foreach ($members as $userId) {
                $this->removeListedMember($userId);
                self::assertNotFalse($wpdb->insert($wpdb->users, [
                    'ID' => $userId, 'user_login' => 'permalink_' . $userId,
                    'user_email' => $userId . '@example.test', 'display_name' => 'Permalink ' . $userId,
                ]), $wpdb->last_error);
                self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $userId, 'meta_key' => 'bcc_handle', 'meta_value' => 'permalink-' . $userId]), $wpdb->last_error);
                self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_users', ['usr_id' => $userId]), $wpdb->last_error);
            }

            $acts = [
                self::OPERATOR => $this->postedActId(self::OPERATOR, self::PAGE_A),
                self::STRANGER => $this->postedActId(self::STRANGER),
            ];
            $indexable = static fn (int $actId): mixed => (new FeedEndpoint())
                ->feedItem(new \WP_REST_Request(['id' => $actId]))->get_data()['data']['indexable'] ?? 'absent';
            $GLOBALS['__bcc_current_user'] = 0;

            foreach ($acts as $userId => $actId) {
                self::assertTrue($indexable($actId), "member {$userId}, listed");

                self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $userId, 'meta_key' => 'peepso_is_hide_profile_from_user_listing', 'meta_value' => '1']), $wpdb->last_error);
                self::assertFalse($indexable($actId), "member {$userId}, opted out");
            }
        } finally {
            foreach ($members as $userId) {
                $this->removeListedMember($userId);
            }
        }
    }

    private function removeListedMember(int $userId): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE user_id = %d", $userId));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->users} WHERE ID = %d", $userId));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}peepso_users WHERE usr_id = %d", $userId));
    }

    /** A read that did not run is not "this post does not exist". */
    public function testAFailedPermalinkReadIsA503NotA404(): void
    {
        $actId = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $GLOBALS['wpdb']->failQueriesMatching = self::ACTIVITY_READ;

        $response = (new FeedEndpoint())->feedItem(new \WP_REST_Request(['id' => $actId]));

        self::assertUnavailable($response, 'This post is temporarily unavailable. Please try again.');
    }

    /**
     * ⚠⚠ The hot feed's success is `public, max-age=60` and its first page is
     * held in a cache shared by every reader. A failed build must be neither:
     * not shared-cacheable, and not stored, or every reader would get an
     * empty hot feed for the cache TTL after the database recovered.
     */
    public function testAFailedHotFeedIsNeverCachedAnywhere(): void
    {
        $actId = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $GLOBALS['__bcc_current_user']        = 0;
        $GLOBALS['wpdb']->failQueriesMatching = self::ACTIVITY_READ;

        $failed = (new FeedEndpoint())->hot(new \WP_REST_Request([]));

        self::assertUnavailable($failed, 'The feed is temporarily unavailable. Please try again.');

        $GLOBALS['wpdb']->clearFaultInjection();
        $recovered = (new FeedEndpoint())->hot(new \WP_REST_Request([]));

        self::assertSame(200, $recovered->get_status());
        self::assertSame(['feed_' . $actId], $this->ids($recovered), 'the outage was not cached as an empty page');
    }

    public function testAFailedPersonalOrTagFeedReadIsA503(): void
    {
        $this->postedActId(self::OPERATOR, self::PAGE_A);
        $GLOBALS['wpdb']->failQueriesMatching = self::ACTIVITY_READ;

        $endpoint = new FeedEndpoint();
        self::assertUnavailable(
            $endpoint->feed(new \WP_REST_Request(['scope' => 'for_you'])),
            'The feed is temporarily unavailable. Please try again.'
        );
        self::assertUnavailable(
            $endpoint->tagFeed(new \WP_REST_Request(['tag' => 'validators'])),
            'The feed is temporarily unavailable. Please try again.'
        );
    }

    /**
     * The author wall and the group room read through the same service; the
     * real Plugin builds it to report the failure (their endpoints' catch is
     * pinned by FeedReadFailureWiringTest).
     */
    public function testTheWallAndTheRoomReportTheFailureRatherThanAnEmptyPage(): void
    {
        $GLOBALS['wpdb']->failQueriesMatching = self::ACTIVITY_READ;
        $ranking = Plugin::instance()->feedRankingService();

        foreach ([
            'wall' => static fn () => $ranking->getActivityForAuthor(self::OPERATOR, 0),
            'room' => static fn () => $ranking->getGroupFeed(self::STRANGER, 77),
        ] as $surface => $read) {
            try {
                $read();
                self::fail($surface . ' answered a page for a read that did not run');
            } catch (\BCC\Core\Contracts\ActivityReadFailedException) {
                // expected
            }
        }
    }

    /**
     * The profile Blog tab reads bcc-core's repository itself, outside the
     * ranking service, so it opts in on its own (UsersEndpoint::blog's
     * catch is pinned by FeedReadFailureWiringTest). Before, a failed read
     * showed a member who HAS written a blog as having written nothing.
     */
    public function testAFailedBlogTabReadIsReportedNotShownAsNoBlogs(): void
    {
        $this->blogFixture(self::OPERATOR);
        $GLOBALS['wpdb']->failQueriesMatching = self::ACTIVITY_READ;

        try {
            Plugin::instance()->blogService()->getUserBlog(self::OPERATOR, 0);
            self::fail('the Blog tab answered a page for a read that did not run');
        } catch (\BCC\Core\Contracts\ActivityReadFailedException) {
            self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault really hit the blog read');
        }
    }

    /**
     * The cold-start panel's `recent_action` line reads each operator's
     * latest activity. Before, a failed read gave them the fallback line,
     * as if they had done nothing. The panel's endpoint already turns the
     * exception into 503 (FeedReadFailureWiringTest).
     *
     * Driven directly: the panel only reaches this read for operators who
     * clear PeepSo's member search, which this harness does not carry, and
     * the hot-posts block would throw first under the same fault anyway.
     */
    public function testAFailedRecentActionReadIsReportedNotShownAsTheFallbackLine(): void
    {
        $this->postedActId(self::OPERATOR);
        $read = new \ReflectionMethod(\BCC\Trust\Core\Services\FeedColdStartService::class, 'recentActions');
        $cold = Plugin::instance()->feedColdStartService();

        self::assertSame([self::OPERATOR => 'POSTED a status'], $read->invoke($cold, [self::OPERATOR], 0), 'control: no fault, the real verb');

        $GLOBALS['wpdb']->failQueriesMatching = self::ACTIVITY_READ;
        try {
            $read->invoke($cold, [self::OPERATOR], 0);
            self::fail('recent_action answered for a read that did not run');
        } catch (\BCC\Core\Contracts\ActivityReadFailedException) {
            self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault really hit the read');
        }
    }

    /** The control: with no fault, the same routes still answer 200. */
    public function testWithoutAFaultTheSameRoutesStillAnswer(): void
    {
        $actId = $this->postedActId(self::OPERATOR, self::PAGE_A);

        self::assertSame(['feed_' . $actId], $this->ids($this->feed(self::PAGE_A)));
        self::assertSame(
            200,
            (new FeedEndpoint())->feedItem(new \WP_REST_Request(['id' => $actId]))->get_status()
        );
    }

    // ── F-438 / F-455: an exclusion list that could not be read ─────────
    //
    // The same real wiring, with the fault on the viewer's exclusion lists
    // instead of the activity read. Each list is read BEFORE any post or
    // page, so an outage is the same 503 for an id that exists and one that
    // doesn't. Before, a failed block read answered [] ("blocks nobody"):
    // the exact per-page check then emptied the page, so a list feed said
    // 200 with no items and the permalink said 404. A hidden list with no
    // last-good copy threw RepositoryException, uncaught: a 500.

    /** The two pre-filter reads: who the viewer blocks, who blocks the viewer. */
    private const BLOCK_LISTS = '/SELECT\s+blk_(?:blocked|user)_id\s+FROM\s+\S*peepso_blocks\s/';

    /** The exact per-page check over a page's authors (F-54), alone. */
    private const EXACT_CHECK = '/SELECT\s+blk_user_id,\s*blk_blocked_id\s+FROM\s+\S*peepso_blocks\s/';

    /** The moderation-hidden list's keyset read. */
    private const HIDDEN_READ = '/SELECT\s+act_id\s+FROM\s+\S*bcc_hidden_activities\s+WHERE\s+act_id\s+</';

    /** The shortcode lookup. */
    private const SHORTCODE_READ = '/SELECT\s+act_id\s+FROM\s+\S*bcc_post_shortcodes\s+WHERE\s+short_id\s/';

    /**
     * ⚠ THE SAME ANSWER FOR EVERY ID: the post that exists and the id that never did
     * get the same 503, because the block lists fail before either is looked
     * up.
     */
    public function testAnUnreadableBlockListIsTheSame503ForAPostThatExistsAndOneThatDoesNot(): void
    {
        $actId = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $GLOBALS['__bcc_current_user']        = self::STRANGER;
        $GLOBALS['wpdb']->failQueriesMatching = self::BLOCK_LISTS;

        $endpoint = new FeedEndpoint();
        $existing = $endpoint->feedItem(new \WP_REST_Request(['id' => $actId]));
        $missing  = $endpoint->feedItem(new \WP_REST_Request(['id' => $actId + 1000]));

        self::assertUnavailable($existing, 'This post is temporarily unavailable. Please try again.');
        self::assertUnavailable($missing, 'This post is temporarily unavailable. Please try again.');
        self::assertSame($existing->get_data(), $missing->get_data());
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault really hit the block read');
    }

    /**
     * ⚠ The shortcode route reads the lists BEFORE it resolves the code, so a
     * known code and an unknown one get the same 503. Resolving first would
     * 404 the unknown code straight away, so the answer would depend on the
     * code.
     */
    public function testTheShortcodeRouteAnswersEveryCodeAlikeWhenABlockListIsUnreadable(): void
    {
        $this->shortcodeTable();
        $code = $this->shortcodeFor($this->postedActId(self::OPERATOR, self::PAGE_A));
        $GLOBALS['__bcc_current_user'] = self::STRANGER;
        $endpoint = new FeedEndpoint();

        // The control first: no fault, the known code opens and the unknown 404s.
        self::assertSame(200, $endpoint->feedItemByShortcode(new \WP_REST_Request(['id' => $code]))->get_status());
        self::assertSame(404, $endpoint->feedItemByShortcode(new \WP_REST_Request(['id' => 'Qzqzqzqz']))->get_status());

        $GLOBALS['wpdb']->failQueriesMatching = self::BLOCK_LISTS;
        $known   = $endpoint->feedItemByShortcode(new \WP_REST_Request(['id' => $code]));
        $unknown = $endpoint->feedItemByShortcode(new \WP_REST_Request(['id' => 'Qzqzqzqz']));

        self::assertUnavailable($known, 'This post is temporarily unavailable. Please try again.');
        self::assertUnavailable($unknown, 'This post is temporarily unavailable. Please try again.');
        self::assertSame($known->get_data(), $unknown->get_data());
    }

    /** A code lookup that did not run is not "no such post". */
    public function testAFailedShortcodeLookupIsA503NotA404(): void
    {
        $this->shortcodeTable();
        $code = $this->shortcodeFor($this->postedActId(self::OPERATOR, self::PAGE_A));
        $GLOBALS['wpdb']->failQueriesMatching = self::SHORTCODE_READ;

        $response = (new FeedEndpoint())->feedItemByShortcode(new \WP_REST_Request(['id' => $code]));

        self::assertUnavailable($response, 'This post is temporarily unavailable. Please try again.');
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault really hit the lookup');
    }

    /**
     * The table check before the lookup: a SHOW TABLES that failed is not
     * "no table", so it is not "no such post" either.
     */
    public function testAFailedShortcodeTableCheckIsA503NotA404(): void
    {
        $this->shortcodeTable();
        $code = $this->shortcodeFor($this->postedActId(self::OPERATOR, self::PAGE_A));
        self::forgetTableChecks('bcc_post_shortcodes');
        $GLOBALS['wpdb']->failQueriesMatching = "/SHOW\s+TABLES\s+LIKE\s+'[^']*bcc_post_shortcodes'/";

        $response = (new FeedEndpoint())->feedItemByShortcode(new \WP_REST_Request(['id' => $code]));

        self::assertUnavailable($response, 'This post is temporarily unavailable. Please try again.');
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault really hit the table check');
    }

    /**
     * A table that is really missing is still "no such code", even when an
     * earlier, unrelated query left an error behind: the check starts clean.
     */
    public function testAMissingShortcodeTableIsStillNotFoundAfterAnUnrelatedError(): void
    {
        $shortcodes = Plugin::instance()->postShortcodeRepository();
        self::assertNull($shortcodes->resolveActId('Qzqzqzqz'), 'no table: no such code');

        // The answer "no table" is now remembered, so the next check runs no query.
        $GLOBALS['wpdb']->last_error = 'an earlier, unrelated failure';
        self::assertNull($shortcodes->resolveActId('Qzqzqzqz'));
    }

    /** Every signed-in list feed: a 503, never a 200 with no items. */
    public function testAnUnreadableBlockListIsA503OnTheListFeeds(): void
    {
        $this->postedActId(self::OPERATOR, self::PAGE_A);
        $GLOBALS['__bcc_current_user']        = self::STRANGER;
        $GLOBALS['wpdb']->failQueriesMatching = self::BLOCK_LISTS;

        $endpoint = new FeedEndpoint();
        foreach ([
            'page stream' => $this->feed(self::PAGE_A),
            'for you'     => $endpoint->feed(new \WP_REST_Request(['scope' => 'for_you'])),
            'tag'         => $endpoint->tagFeed(new \WP_REST_Request(['tag' => 'validators'])),
            'hot'         => $endpoint->hot(new \WP_REST_Request([])),
        ] as $surface => $response) {
            self::assertSame(503, $response->get_status(), $surface);
            self::assertUnavailable($response, 'The feed is temporarily unavailable. Please try again.');
        }
    }

    /** The anonymous reader reads no block lists, so the same fault cannot fail it. */
    public function testTheAnonymousReaderIsNotFailedByAnUnreadableBlockList(): void
    {
        $actId = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $GLOBALS['__bcc_current_user']        = 0;
        $GLOBALS['wpdb']->failQueriesMatching = self::BLOCK_LISTS;

        self::assertSame(['feed_' . $actId], $this->ids($this->feed(self::PAGE_A)));
        self::assertSame(200, (new FeedEndpoint())->feedItem(new \WP_REST_Request(['id' => $actId]))->get_status());
        self::assertSame(0, $GLOBALS['wpdb']->injectedFailures, 'no block list was read');
    }

    /**
     * ⚠ F-455, the row-dependent half. The lists were read, then the exact
     * check over this page's authors failed. It runs only when there ARE
     * posts, so it answers as if there were none: an EMPTY page and a 404,
     * never a 503 and never the page with the filter skipped.
     */
    public function testAFailedExactCheckAnswersAnEmptyPageAndA404NeverTheUnfilteredPost(): void
    {
        $actId = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $GLOBALS['__bcc_current_user'] = self::STRANGER;
        self::assertSame(['feed_' . $actId], $this->ids($this->feed(self::PAGE_A)), 'control: the stranger sees it');

        $GLOBALS['wpdb']->failQueriesMatching = self::EXACT_CHECK;

        self::assertSame([], $this->ids($this->feed(self::PAGE_A)), 'empty, never the unfiltered page');
        self::assertSame(404, (new FeedEndpoint())->feedItem(new \WP_REST_Request(['id' => $actId]))->get_status());
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault really hit the exact check');
    }

    /** A hidden list with no last-good copy: a 503 where it used to be a 500. */
    public function testAnUnreadableHiddenListWithNoLastGoodCopyIsA503(): void
    {
        $actId = $this->postedActId(self::OPERATOR, self::PAGE_A);
        $GLOBALS['__bcc_current_user']        = self::STRANGER;
        $GLOBALS['wpdb']->failQueriesMatching = self::HIDDEN_READ;
        self::assertFalse(get_option(\BCC\Trust\Core\Repositories\HiddenActivityRepository::LAST_GOOD_OPTION), 'no last-good copy');

        self::assertUnavailable($this->feed(self::PAGE_A), 'The feed is temporarily unavailable. Please try again.');
        self::assertUnavailable(
            (new FeedEndpoint())->feedItem(new \WP_REST_Request(['id' => $actId])),
            'This post is temporarily unavailable. Please try again.'
        );
        self::assertGreaterThan(0, $GLOBALS['wpdb']->injectedFailures, 'the fault really hit the hidden read');
    }

    // ── the card ────────────────────────────────────────────────────────

    /**
     * The frontend mounts the page stream on this key, so it must not inherit
     * the announcements switch, which omits the sibling `announcements` key.
     */
    public function testPageStreamIsEmittedWithAnnouncementsOffForEveryViewer(): void
    {
        $GLOBALS['__bcc_options']['bcc_announcements_enabled'] = false;
        $GLOBALS['__bcc_test_options']['bcc_announcements_enabled'] = false;
        self::assertFalse(\BCC\Trust\Core\Announcements\AnnouncementFeature::isEnabled());

        $cards = Plugin::instance()->cardViewService();

        foreach ([
            'operator'       => [self::OPERATOR, true],
            'other operator' => [self::OPERATOR_B, false],
            'stranger'       => [self::STRANGER, false],
            'anonymous'      => [0, false],
        ] as $who => [$viewerId, $canPost]) {
            $card = $cards->getCard('validator', 'page-a', $viewerId);

            self::assertIsArray($card, $who);
            self::assertArrayNotHasKey('announcements', $card, $who);
            self::assertSame(['can_post' => $canPost], $card['page_stream'] ?? null, $who);
        }
    }

    public function testPageStreamIsEmittedWithAnnouncementsOnToo(): void
    {
        $GLOBALS['__bcc_options']['bcc_announcements_enabled'] = true;
        $GLOBALS['__bcc_test_options']['bcc_announcements_enabled'] = true;
        self::assertTrue(\BCC\Trust\Core\Announcements\AnnouncementFeature::isEnabled());

        $card = Plugin::instance()->cardViewService()->getCard('validator', 'page-a', self::OPERATOR);

        self::assertIsArray($card);
        self::assertArrayHasKey('announcements', $card);
        self::assertSame(['can_post' => true], $card['page_stream']);
    }

    /**
     * The page-detail facts are on the SINGLE card only. A list card leaves
     * the keys absent and runs none of their reads; the single card after it
     * is the control that the same fault does fire.
     */
    public function testTheChainFactsAndTheIndexableFlagAreOnTheSingleCardOnly(): void
    {
        global $wpdb;
        // The page rule joins the read model; create it when no earlier
        // suite has, as the sibling suites do.
        $readModel = \BCC\Trust\Core\Database\TableRegistry::pageReadModel();
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $readModel)) !== $readModel) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-project.php';
            \bcc_trust_create_page_tables();
        }

        $cards = Plugin::instance()->cardViewService();
        $keys  = ['chain', 'chain_stopped', 'chain_context', 'neighbours', 'also_listed', 'indexable'];

        $single = $cards->getCard('validator', 'page-a', 0);
        self::assertIsArray($single);
        foreach ($keys as $key) {
            self::assertArrayHasKey($key, $single, $key);
        }
        $chain = $wpdb->get_row("SELECT slug, name FROM `{$wpdb->prefix}bcc_chains` WHERE id = " . $this->chainId);
        self::assertSame(['slug' => $chain->slug, 'name' => $chain->name], $single['chain'], 'a claimed page sends its chain');
        self::assertTrue($single['indexable']);
        self::assertNull($single['chain_stopped']);

        // The reads behind those keys, by their own column names.
        $GLOBALS['wpdb']->failQueriesMatching = '/AS kept_out|END AS unnamed/';
        $before = $GLOBALS['wpdb']->injectedFailures;

        $listed = $cards->getPageCardForList('validator', self::PAGE_A, 0, []);

        self::assertIsArray($listed);
        foreach ($keys as $key) {
            self::assertArrayNotHasKey($key, $listed, $key);
        }
        self::assertSame($before, $GLOBALS['wpdb']->injectedFailures, 'a list card runs none of these reads');

        $failed = $cards->getCard('validator', 'page-a', 0);
        self::assertIsArray($failed, 'the card still answers');
        self::assertNull($failed['chain'], 'a failed read is not guessed');
        self::assertNull($failed['indexable'], 'null, never false');
        self::assertGreaterThan($before, $GLOBALS['wpdb']->injectedFailures, 'the control: the fault does fire');
    }

    /**
     * A page backed by validators on two chains describes ONE of them: the
     * figures and the chain facts come from the same row.
     */
    public function testAPageOnTwoChainsShowsOneChainEverywhere(): void
    {
        global $wpdb;
        $readModel = \BCC\Trust\Core\Database\TableRegistry::pageReadModel();
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $readModel)) !== $readModel) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-project.php';
            \bcc_trust_create_page_tables();
        }

        $chains     = $wpdb->prefix . 'bcc_chains';
        $validators = $wpdb->prefix . 'bcc_onchain_validators';
        $wallets    = \BCC\Trust\Onchain\Repositories\WalletRepository::table();
        self::assertNotFalse($wpdb->insert($chains, [
            'slug' => 'two-chain-first', 'name' => 'Aaa Test Chain', 'chain_type' => 'cosmos',
        ]), 'chain fixture: ' . $wpdb->last_error);
        $second = (int) $wpdb->insert_id;
        // Both chains answer, so either row would show its commission.
        foreach ([$this->chainId, $second] as $chainId) {
            update_option('bcc_onchain_last_success_' . $chainId, time());
        }
        \BCC\Trust\Onchain\Support\ValidatorStatusProjection::reset();

        try {
            // The later chain name is linked first, so an unordered read picks it.
            self::assertNotFalse($wpdb->insert($validators, [
                'operator_address' => 'aaavaloper1twochain', 'chain_id' => $second, 'moniker' => 'Live Moniker A',
                'status' => 'active', 'commission_rate' => '5.00', 'expires_at' => '2030-01-01 00:00:00',
            ]), 'validator fixture: ' . $wpdb->last_error);
            $other = (int) $wpdb->insert_id;
            $wpdb->update($validators, ['commission_rate' => '20.00'], ['id' => $this->validatorA]);

            foreach ([[$this->validatorA, $this->chainId], [$other, $second]] as [$validatorId, $chainId]) {
                self::assertNotFalse($wpdb->insert($wallets, [
                    'user_id' => self::OPERATOR, 'post_id' => self::PAGE_A, 'wallet_address' => 'twochain-' . $validatorId,
                    'chain_id' => $chainId, 'is_primary' => 0, 'created_at' => gmdate('Y-m-d H:i:s'),
                ]), 'wallet fixture: ' . $wpdb->last_error);
                $wpdb->update($validators, ['wallet_link_id' => (int) $wpdb->insert_id], ['id' => $validatorId]);
            }

            $cards  = Plugin::instance()->cardViewService();
            $single = $cards->getCard('validator', 'page-a', 0);
            $listed = $cards->getPageCardForList('validator', self::PAGE_A, 0, [
                'validator_rows' => \BCC\Trust\Onchain\Repositories\ValidatorRepository::findCardRowsByPageIds([self::PAGE_A]),
            ]);

            self::assertIsArray($single);
            self::assertIsArray($listed);
            self::assertSame(['slug' => 'two-chain-first', 'name' => 'Aaa Test Chain'], $single['chain']);
            self::assertSame(0.05, $single['onchain_signals']['commission_rate'] ?? null, "the figures are the named chain's");
            self::assertSame(0.05, $listed['onchain_signals']['commission_rate'] ?? null, 'the list card agrees');
        } finally {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$wallets}` WHERE post_id = %d", self::PAGE_A));
            $wpdb->query($wpdb->prepare("DELETE FROM `{$chains}` WHERE id = %d", $second));
            foreach ([$this->chainId, $second] as $chainId) {
                delete_option('bcc_onchain_last_success_' . $chainId);
            }
            \BCC\Trust\Onchain\Support\ValidatorStatusProjection::reset();
        }
    }

    /**
     * A page on a stopped network keeps its card, says why the chain figures
     * are missing, sends none of them and is not for search.
     */
    public function testAStoppedNetworksPageSendsNoFiguresAndIsNotForSearch(): void
    {
        global $wpdb;
        $readModel = \BCC\Trust\Core\Database\TableRegistry::pageReadModel();
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $readModel)) !== $readModel) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-project.php';
            \bcc_trust_create_page_tables();
        }

        $chains     = $wpdb->prefix . 'bcc_chains';
        $validators = $wpdb->prefix . 'bcc_onchain_validators';
        $wallets    = \BCC\Trust\Onchain\Repositories\WalletRepository::table();

        $existing = $wpdb->get_var("SELECT id FROM `{$chains}` WHERE slug = 'kujira'");
        if ($existing === null) {
            self::assertNotFalse($wpdb->insert($chains, [
                'slug' => 'kujira', 'name' => 'Kujira', 'chain_type' => 'cosmos',
            ]), 'chain fixture: ' . $wpdb->last_error);
        }
        $kujira = (int) ($existing ?? $wpdb->insert_id);

        try {
            // Unclaimed, so a claim is on offer while the network runs.
            self::assertNotFalse($wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_onchain_claims` WHERE entity_id = " . $this->validatorA));
            $running = Plugin::instance()->cardViewService()->getCard('validator', 'page-a', self::OPERATOR);
            self::assertIsArray($running);
            self::assertIsArray($running['claim_target'], 'the control: a running network offers the claim');
            self::assertTrue($running['permissions']['can_claim']['allowed']);

            self::assertNotFalse($wpdb->insert($wallets, [
                'user_id' => self::OPERATOR, 'post_id' => self::PAGE_A, 'wallet_address' => 'stopped-fixture',
                'chain_id' => $kujira, 'is_primary' => 0, 'created_at' => gmdate('Y-m-d H:i:s'),
            ]), 'wallet fixture: ' . $wpdb->last_error);
            self::assertNotFalse($wpdb->update($validators, [
                'operator_address'  => 'kujiravaloper1stoppedfixture',
                'chain_id'          => $kujira,
                'wallet_link_id'    => (int) $wpdb->insert_id,
                'status'            => 'active',
                'commission_rate'   => '5.00',
                'uptime_30d'        => '99.00',
                'voting_power_rank' => 3,
                'total_stake'       => '1000',
                'delegator_count'   => 12,
                'last_indexed_at'   => gmdate('Y-m-d H:i:s'),
            ], ['id' => $this->validatorA]), 'validator fixture: ' . $wpdb->last_error);

            $cards  = Plugin::instance()->cardViewService();
            $single = $cards->getCard('validator', 'page-a', self::OPERATOR);
            $listed = $cards->getPageCardForList('validator', self::PAGE_A, self::OPERATOR, [
                'validator_rows' => \BCC\Trust\Onchain\Repositories\ValidatorRepository::findCardRowsByPageIds([self::PAGE_A]),
            ]);

            self::assertIsArray($single);
            self::assertIsArray($listed);
            // The old chain record is still there: no claim all the same.
            foreach (['single' => $single, 'listed' => $listed] as $which => $card) {
                self::assertNull($card['claim_target'], $which);
                self::assertFalse($card['permissions']['can_claim']['allowed'], $which);
                self::assertSame('not_applicable', $card['permissions']['can_claim']['reason_code'] ?? null, $which);
            }
            self::assertSame(['slug' => 'kujira', 'name' => 'Kujira'], $single['chain']);
            self::assertSame(['reason' => 'stopped_by_team', 'year' => 2026], $single['chain_stopped']);
            self::assertFalse($single['indexable']);
            self::assertArrayNotHasKey('chain_stopped', $listed, 'the single card only');
            foreach (['single' => $single, 'listed' => $listed] as $which => $card) {
                $signals = $card['onchain_signals'];
                self::assertIsArray($signals, $which);
                self::assertSame('unknown', $signals['status'], $which);
                foreach (['uptime_30d', 'commission_rate', 'voting_power_rank', 'total_stake', 'delegator_count'] as $figure) {
                    self::assertNull($signals[$figure], $which . ' ' . $figure);
                }
            }

            // The same page where the chain's own row is gone, as a removed
            // network leaves it: the validator's address still names it.
            self::assertNotFalse($wpdb->update($validators, [
                'operator_address' => 'starsvaloper1stoppedfixture',
                'chain_id'         => 999999,
                'wallet_link_id'   => null,
            ], ['id' => $this->validatorA]), 'chainless fixture: ' . $wpdb->last_error);

            $chainless = $cards->getCard('validator', 'page-a', 0);
            self::assertIsArray($chainless);
            self::assertSame(['slug' => 'stargaze', 'name' => 'Stargaze'], $chainless['chain']);
            self::assertSame(['reason' => 'listed_as_shut_down', 'year' => null], $chainless['chain_stopped']);
            self::assertNull($chainless['onchain_signals']);
            self::assertNull($chainless['claim_target'], 'record gone: no claim either');
            self::assertFalse($chainless['indexable']);
        } finally {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$wallets}` WHERE post_id = %d", self::PAGE_A));
            if ($existing === null) {
                $wpdb->query($wpdb->prepare("DELETE FROM `{$chains}` WHERE id = %d", $kujira));
            }
        }
    }

    /**
     * A page with validators on a stopped and a running network is not on a
     * stopped network: the card and the search rule say the same, whichever
     * row was linked first and whichever chain name sorts first.
     */
    public function testAPageWithARunningAndAStoppedNetworkIsNotCalledStoppedInEitherOrder(): void
    {
        global $wpdb;
        $readModel = \BCC\Trust\Core\Database\TableRegistry::pageReadModel();
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $readModel)) !== $readModel) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-project.php';
            \bcc_trust_create_page_tables();
        }

        $chains     = $wpdb->prefix . 'bcc_chains';
        $validators = $wpdb->prefix . 'bcc_onchain_validators';
        $wallets    = \BCC\Trust\Onchain\Repositories\WalletRepository::table();

        $existing = $wpdb->get_var("SELECT id FROM `{$chains}` WHERE slug = 'kujira'");
        if ($existing === null) {
            self::assertNotFalse($wpdb->insert($chains, [
                'slug' => 'kujira', 'name' => 'Kujira', 'chain_type' => 'cosmos',
            ]), 'chain fixture: ' . $wpdb->last_error);
        }
        $kujira = (int) ($existing ?? $wpdb->insert_id);
        self::assertNotFalse($wpdb->insert($chains, [
            'slug' => 'mixed-running', 'name' => 'Zulu Test Chain', 'chain_type' => 'cosmos',
        ]), 'chain fixture: ' . $wpdb->last_error);
        $running = (int) $wpdb->insert_id;

        try {
            self::assertNotFalse($wpdb->insert($validators, [
                'operator_address' => 'mixedvaloper1second', 'chain_id' => $running, 'moniker' => 'Second Row',
                'status' => 'active', 'commission_rate' => '5.00', 'expires_at' => '2030-01-01 00:00:00',
            ]), 'validator fixture: ' . $wpdb->last_error);
            $second = (int) $wpdb->insert_id;

            // [the page's own validator, then the one linked after it].
            $orders = [
                'stopped first' => [
                    [$this->validatorA, $kujira, 'kujiravaloper1mixedfirst'],
                    [$second, $running, 'mixedvaloper1second'],
                ],
                'running first' => [
                    [$this->validatorA, $running, 'mixedvaloper1first'],
                    [$second, $kujira, 'kujiravaloper1mixedsecond'],
                ],
            ];
            $cards = Plugin::instance()->cardViewService();

            foreach ($orders as $order => $rows) {
                $wpdb->query($wpdb->prepare("DELETE FROM `{$wallets}` WHERE post_id = %d", self::PAGE_A));
                foreach ($rows as [$validatorId, $chainId, $address]) {
                    self::assertNotFalse($wpdb->insert($wallets, [
                        'user_id' => self::OPERATOR, 'post_id' => self::PAGE_A,
                        'wallet_address' => 'mixed-' . $validatorId, 'chain_id' => $chainId,
                        'is_primary' => 0, 'created_at' => gmdate('Y-m-d H:i:s'),
                    ]), $order . ' wallet fixture: ' . $wpdb->last_error);
                    self::assertNotFalse($wpdb->update($validators, [
                        'operator_address' => $address,
                        'chain_id'         => $chainId,
                        'wallet_link_id'   => (int) $wpdb->insert_id,
                    ], ['id' => $validatorId]), $order . ' validator fixture: ' . $wpdb->last_error);
                }

                $single = $cards->getCard('validator', 'page-a', 0);

                self::assertIsArray($single, $order);
                self::assertNull($single['chain_stopped'], $order);
                self::assertNotSame('kujira', $single['chain']['slug'] ?? null, $order);
                self::assertTrue($single['indexable'], $order);
            }
        } finally {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$wallets}` WHERE post_id = %d", self::PAGE_A));
            $wpdb->query($wpdb->prepare("DELETE FROM `{$validators}` WHERE operator_address = %s", 'mixedvaloper1second'));
            $wpdb->query($wpdb->prepare("DELETE FROM `{$chains}` WHERE id = %d", $running));
            if ($existing === null) {
                $wpdb->query($wpdb->prepare("DELETE FROM `{$chains}` WHERE id = %d", $kujira));
            }
        }
    }

    /**
     * `can_post_as_entity` reads the mirror row and post_author moves with the
     * claim flow. Neither may open the composer, or the write gate behind it.
     */
    public function testMirrorRowAndOwnershipGrantNeitherTheComposerNorThePost(): void
    {
        global $wpdb;
        $GLOBALS['__bcc_owns_page'] = true;
        $wpdb->update($wpdb->posts, ['post_author' => self::STRANGER], ['ID' => self::PAGE_A]);
        $ok = $wpdb->insert($wpdb->prefix . 'bcc_onchain_claims', [
            'user_id'        => self::STRANGER,
            'entity_type'    => 'page',
            'entity_id'      => self::PAGE_A,
            'wallet_address' => 'cosmos1mirror',
            'chain_id'       => $this->chainId,
            'claim_role'     => 'operator',
            'status'         => 'verified',
            'verified_at'    => gmdate('Y-m-d H:i:s'),
        ]);
        self::assertNotFalse($ok, 'mirror fixture: ' . $wpdb->last_error);

        $card = Plugin::instance()->cardViewService()->getCard('validator', 'page-a', self::STRANGER);

        self::assertIsArray($card);
        self::assertSame(['can_post' => false], $card['page_stream']);
        $this->assertRefusedWithoutWrites(self::STRANGER, self::PAGE_A);
    }

    /**
     * The claimant's badge and profile are on their own page, and on one with
     * no author yet; never on a page that belongs to somebody else. The single
     * card and the list card give the same answer.
     */
    public function testTheCardNamesTheClaimantOnlyWhileThePageIsTheirs(): void
    {
        global $wpdb;
        $profiles = \bcc_onchain_operator_profiles_table();
        self::assertNotFalse(
            $wpdb->insert($profiles, ['user_id' => self::OPERATOR, 'brand_name' => 'Claimant Brand', 'bio' => 'Words']),
            'profile fixture: ' . $wpdb->last_error
        );

        $shown = [];
        try {
            foreach (['no author yet' => 0, 'the claimant' => self::OPERATOR, 'somebody else' => self::STRANGER] as $who => $author) {
                self::assertNotFalse($wpdb->update($wpdb->posts, ['post_author' => $author], ['ID' => self::PAGE_A]));
                $cards = Plugin::instance()->cardViewService();
                foreach ([
                    'single' => $cards->getCard('validator', 'page-a', 0),
                    'listed' => $cards->getPageCardForList('validator', self::PAGE_A, 0, PageCardPrefetcher::primeFor([self::PAGE_A], 0)),
                ] as $which => $card) {
                    self::assertIsArray($card);
                    $shown[$who][$which] = [$card['owner_verification']['label'] ?? null, $card['operator_profile']['brand_name'] ?? null];
                }
            }
        } finally {
            $wpdb->query($wpdb->prepare("DELETE FROM `{$profiles}` WHERE user_id = %d", self::OPERATOR));
        }

        $named  = ['Wallet Verified', 'Claimant Brand'];
        $nobody = [null, null];
        self::assertSame([
            'no author yet' => ['single' => $named, 'listed' => $named],
            'the claimant'  => ['single' => $named, 'listed' => $named],
            'somebody else' => ['single' => $nobody, 'listed' => $nobody],
        ], $shown);
    }

    public function testNonValidatorCardsHaveNoPageStream(): void
    {
        update_post_meta(self::PAGE_NOT_VAL, '_bcc_page_type', 'builder');

        $card = Plugin::instance()->cardViewService()->getCard('project', 'builder-page', self::OPERATOR);

        self::assertIsArray($card);
        self::assertArrayNotHasKey('page_stream', $card);
    }

    // ── the page picture ────────────────────────────────────────────────

    /**
     * Who may change a validator page's picture is the page's verified
     * operator, and the card's `can_edit_image` gives the route's answer.
     */
    public function testOnlyTheOperatorMayChangeAValidatorPagesPicture(): void
    {
        $this->assertPicture(self::OPERATOR, self::PAGE_A, 'page-a', true);
        $this->assertPicture(self::OPERATOR_B, self::PAGE_A, 'page-a', false);
        $this->assertPicture(self::STRANGER, self::PAGE_A, 'page-a', false);
        self::assertSame([self::PAGE_A], $GLOBALS['__bcc_thumbnail_removed'], 'only the operator\'s request reached the picture');
    }

    public function testASignedOutViewerIsAskedToSignInForThePicture(): void
    {
        self::assertSame(401, $this->deletePicture(0, self::PAGE_A)->get_status());

        $card = Plugin::instance()->cardViewService()->getCard('validator', 'page-a', 0);
        self::assertIsArray($card);
        self::assertFalse($card['permissions']['can_edit_image']['allowed']);
        self::assertSame('signin_required', $card['permissions']['can_edit_image']['reason_code']);
    }

    /** A page tied to its validator through the operator's wallet row. */
    public function testTheOperatorOfAWalletTiedPageMayChangeThePicture(): void
    {
        $this->walletTiedPage();

        $this->assertPicture(self::OPERATOR, 3105, 'wallet-tied', true);
        $this->assertPicture(self::STRANGER, 3105, 'wallet-tied', false);
    }

    /** Page 3105, tied through OPERATOR's wallet row only. @return int the validator */
    private function walletTiedPage(): int
    {
        global $wpdb;
        $this->insertPage(3105, 'Wallet Tied', 'wallet-tied');
        $validatorId = $this->bindValidator(3105, 'cosmosvaloper1ddd', 'Wallet Tied Moniker');
        $wpdb->delete($wpdb->postmeta, ['post_id' => 3105, 'meta_key' => '_bcc_onchain_validator_id']);
        $wpdb->update(
            $wpdb->prefix . 'bcc_onchain_validators',
            ['wallet_link_id' => $this->insertWalletLink(self::OPERATOR, 3105)],
            ['id' => $validatorId]
        );
        $this->insertOperatorClaim(self::OPERATOR, $validatorId);

        return $validatorId;
    }

    /** A validator page of a removed network has no operator, however it is tied. */
    public function testThePictureOfAPageWhoseChainRecordIsGoneIsClosed(): void
    {
        $tied = $this->walletTiedPage();
        $this->assertPicture(self::OPERATOR, 3105, 'wallet-tied', true);

        $this->removeChainRecordOf($tied);
        $this->removeChainRecordOf($this->validatorA);

        $this->assertPicture(self::OPERATOR, 3105, 'wallet-tied', false);
        $this->assertPicture(self::OPERATOR, self::PAGE_A, 'page-a', false);
    }

    /** The page mirror row follows a claim; it never stands in for one. */
    public function testAPageMirrorRowAloneDoesNotOpenThePicture(): void
    {
        $this->insertMirrorRow(self::STRANGER, self::PAGE_A);

        $this->assertPicture(self::STRANGER, self::PAGE_A, 'page-a', false);
    }

    public function testAContestedPagesPictureIsClosedToBothClaimants(): void
    {
        $this->insertOperatorClaim(self::STRANGER, $this->validatorA);
        $this->insertMirrorRow(self::OPERATOR, self::PAGE_A);
        $this->insertOperatorClaim(self::STRANGER, $this->walletTiedPage());

        foreach ([self::PAGE_A => 'page-a', 3105 => 'wallet-tied'] as $pageId => $slug) {
            $this->assertPicture(self::OPERATOR, $pageId, $slug, false);
            $this->assertPicture(self::STRANGER, $pageId, $slug, false);
        }
    }

    public function testThePictureClosesWhenTheClaimEnds(): void
    {
        global $wpdb;
        $this->insertMirrorRow(self::OPERATOR, self::PAGE_A);
        $this->assertPicture(self::OPERATOR, self::PAGE_A, 'page-a', true);

        $wpdb->delete($wpdb->prefix . 'bcc_onchain_claims', ['entity_type' => 'validator', 'entity_id' => $this->validatorA]);

        $this->assertPicture(self::OPERATOR, self::PAGE_A, 'page-a', false);
    }

    /** A list card decides from its bundle: same answer, for the viewer it was built for. */
    public function testAListCardGivesTheSamePictureAnswer(): void
    {
        $cards = Plugin::instance()->cardViewService();
        foreach ([[self::OPERATOR, true], [self::STRANGER, false]] as [$viewerId, $allowed]) {
            $bundle = PageCardPrefetcher::primeFor([self::PAGE_A], $viewerId);
            self::assertArrayHasKey(self::PAGE_A, $bundle['page_operators'], 'control: the bundle resolved the page');

            $card = $cards->getPageCardForList('validator', self::PAGE_A, $viewerId, $bundle);

            self::assertIsArray($card);
            self::assertSame($allowed, $card['permissions']['can_edit_image']['allowed']);
        }
    }

    // ── the page of a suspended operator ───────────────────────────────

    /**
     * While the operator is suspended the page stays claimed, names nobody,
     * shows no verification badge and takes no messages: the single card, the
     * list card and the send path give one answer. The operator and site admins keep the ordinary one, as on
     * the profile, and it is back for everybody when the suspension ends.
     */
    public function testThePageOfASuspendedOperatorNamesNobodyUntilItEnds(): void
    {
        update_option('bcc_validator_messaging_enabled', 1);
        $this->insertMirrorRow(self::OPERATOR, self::PAGE_A);
        $this->storePageA();
        $others = [0, self::STRANGER, self::OPERATOR_B];
        $before = [];
        try {
            // "Claimed" is read together with the claimer's account.
            self::assertNotFalse($GLOBALS['wpdb']->insert($GLOBALS['wpdb']->users, ['ID' => self::OPERATOR, 'user_login' => 'user140', 'display_name' => 'User 140']));
            foreach ($others as $viewerId) {
                $before[$viewerId] = $this->operatorAnswers($viewerId);
                self::assertSame('operator', $before[$viewerId]['messaging']['destination'], "control, viewer {$viewerId}");
                self::assertSame($viewerId > 0, $before[$viewerId]['messaging']['operator'] !== null, "control, viewer {$viewerId}");
                self::assertTrue($before[$viewerId]['is_claimed']);
                self::assertSame('wallet', $before[$viewerId]['owner_verification']['kind'] ?? null, "control, viewer {$viewerId}");
                self::assertTrue($before[$viewerId]['is_claim_verified'], "control, viewer {$viewerId}");
            }
            $own = $this->operatorAnswers(self::OPERATOR);
            self::assertNotSame('bcc_messaging_unavailable', $this->sendToPageA(self::STRANGER), 'control: the send path is open');

            $this->setSuspended(self::OPERATOR, 1);
            foreach ($others as $viewerId) {
                self::assertSame([
                    'messaging'          => ['destination' => 'unavailable', 'operator' => null],
                    'can_message'        => ['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'not_applicable'],
                    'is_claimed'         => true,
                    'owner_verification' => null,
                    'is_claim_verified'  => false,
                ], $this->operatorAnswers($viewerId), "viewer {$viewerId}");
            }
            self::assertSame('bcc_messaging_unavailable', $this->sendToPageA(self::STRANGER));

            self::assertSame($own, $this->operatorAnswers(self::OPERATOR), 'the operator');
            $GLOBALS['__bcc_site_admins'] = [self::STRANGER];
            self::assertSame($before[self::STRANGER], $this->operatorAnswers(self::STRANGER), 'a site admin');
            self::assertNotSame('bcc_messaging_unavailable', $this->sendToPageA(self::STRANGER), 'a site admin sends');
            $GLOBALS['__bcc_site_admins'] = [];

            $this->setSuspended(self::OPERATOR, 0);
            foreach ($others as $viewerId) {
                self::assertSame($before[$viewerId], $this->operatorAnswers($viewerId), "after, viewer {$viewerId}");
            }

            $this->setSuspended(self::OPERATOR, 1);
            $GLOBALS['wpdb']->failQueriesMatching = '/is_suspended = 1/';
            self::assertSame($before[self::STRANGER], $this->operatorAnswers(self::STRANGER), 'unreadable: as on the profile');
        } finally {
            $GLOBALS['wpdb']->failQueriesMatching = null;
            $GLOBALS['__bcc_site_admins'] = [];
            $GLOBALS['wpdb']->delete($GLOBALS['wpdb']->users, ['ID' => self::OPERATOR]);
            $GLOBALS['wpdb']->query('DELETE FROM `' . TableRegistry::userInfo() . '` WHERE user_id = ' . self::OPERATOR);
        }
    }

    /**
     * To everybody else the card of a suspended operator is, field for field,
     * the card the same page has while two people claim it; with messaging on
     * and off, on the page and in a list. When the suspension ends the badge
     * and the branding are back.
     */
    #[DataProvider('messagingSwitch')]
    public function testTheCardOfASuspendedOperatorIsTheCardOfAContestedPage(int $messaging): void
    {
        global $wpdb;
        update_option('bcc_validator_messaging_enabled', $messaging);
        update_option('bcc_announcements_enabled', 1);
        $this->insertMirrorRow(self::OPERATOR, self::PAGE_A);
        $this->storePageA();
        $profiles = TableRegistry::operatorProfiles();
        try {
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => self::OPERATOR, 'user_login' => 'user140', 'display_name' => 'User 140']));
            self::assertNotFalse($wpdb->insert($profiles, ['user_id' => self::OPERATOR, 'brand_name' => 'Brand of the operator', 'bio' => 'Bio']), (string) $wpdb->last_error);

            $before = $this->cardsOfPageA();
            foreach ($before as $which => $card) {
                self::assertSame('wallet', $card['owner_verification']['kind'] ?? null, "control, {$which}");
                self::assertSame('Brand of the operator', $card['operator_profile']['brand_name'] ?? null, "control, {$which}");
                self::assertTrue($card['is_claim_verified'], "control, {$which}");
            }

            $this->setSuspended(self::OPERATOR, 1);
            $suspended = $this->cardsOfPageA();
            $this->setSuspended(self::OPERATOR, 0);
            self::assertSame($before, $this->cardsOfPageA(), 'back when the suspension ends');

            $this->insertOperatorClaim(143, $this->validatorA);
            $this->storePageA();
            self::assertSame($this->cardsOfPageA(), $suspended);
            foreach ($suspended as $which => $card) {
                self::assertTrue($card['is_claimed'], $which);
                self::assertNull($card['owner_verification'], $which);
            }
        } finally {
            update_option('bcc_announcements_enabled', 0);
            $wpdb->delete($profiles, ['user_id' => self::OPERATOR]);
            $wpdb->delete($wpdb->users, ['ID' => self::OPERATOR]);
            $wpdb->query('DELETE FROM `' . TableRegistry::userInfo() . '` WHERE user_id = ' . self::OPERATOR);
        }
    }

    /** @return array<string, array{int}> */
    public static function messagingSwitch(): array
    {
        return ['messaging on' => [1], 'messaging off' => [0]];
    }

    /** PAGE_A's whole card, single and in a list, for readers who are not its operator. @return array<string, array<string, mixed>> */
    private function cardsOfPageA(): array
    {
        $cards = Plugin::instance()->cardViewService();
        $out   = [];
        foreach ([0, self::STRANGER, self::OPERATOR_B] as $viewerId) {
            $GLOBALS['__bcc_current_user'] = $viewerId;
            $single = $cards->getCard('validator', 'page-a', $viewerId);
            $list   = $cards->getPageCardForList('validator', self::PAGE_A, $viewerId, PageCardPrefetcher::primeFor([self::PAGE_A, self::PAGE_B], $viewerId));
            self::assertIsArray($single);
            self::assertIsArray($list);
            $out["single, viewer {$viewerId}"] = $single;
            $out["list, viewer {$viewerId}"]   = $list;
        }

        return $out;
    }

    /**
     * One read for the whole list, however many operators, whatever messaging
     * does; none for pages without an operator. (The branding batch has its
     * own.)
     */
    public function testAListAsksOnceWhichOperatorsAreSuspended(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = '/is_suspended = 1/'; // counts them
        $asked = static function () use ($wpdb): int {
            $before = $wpdb->injectedFailures;
            PageCardPrefetcher::primeFor([self::PAGE_A, self::PAGE_B], self::STRANGER);

            return $wpdb->injectedFailures - $before;
        };

        foreach ([0, 1] as $messaging) {
            update_option('bcc_validator_messaging_enabled', $messaging);
            self::assertSame(1 + 1, $asked(), "messaging {$messaging}");
        }
        $wpdb->query("DELETE FROM `{$wpdb->prefix}bcc_onchain_claims`");
        self::assertSame(0, $asked(), 'no operator');
        $wpdb->failQueriesMatching = null;
    }

    /**
     * What search is told about a marked page: the claim, which orders the
     * results, and whether the mark may be shown, which follows the card. The
     * first does not move with a suspension.
     */
    public function testSearchIsToldWhetherTheMarkMayBeShown(): void
    {
        $this->storePageA();
        $this->storePage(self::PAGE_B, self::OPERATOR_B);
        $this->storePage(self::PAGE_NOT_VAL);
        $before = $this->searchRows();
        self::assertTrue($before[self::PAGE_B]['claim_mark_shown'], "control: another operator's page");
        self::assertSame([true, true], [$before[self::PAGE_A]['is_claim_verified'], $before[self::PAGE_A]['claim_mark_shown']], 'control');
        self::assertSame([false, false], [$before[self::PAGE_NOT_VAL]['is_claim_verified'], $before[self::PAGE_NOT_VAL]['claim_mark_shown']], 'a page nobody claimed');
        try {
            $this->setSuspended(self::OPERATOR, 1);
            $suspended = $this->searchRows();
            self::assertFalse($suspended[self::PAGE_A]['claim_mark_shown']);
            $suspended[self::PAGE_A]['claim_mark_shown'] = true;
            self::assertSame($before, $suspended, 'nothing else moves: place, claim, figures, the other page');

            // Everybody reads the same stored results, so the operator and
            // site admins read this too.
            $GLOBALS['__bcc_admins'] = [self::STRANGER];
            foreach ([self::OPERATOR, self::STRANGER] as $viewerId) {
                $GLOBALS['__bcc_current_user'] = $viewerId;
                self::assertFalse($this->searchRows()[self::PAGE_A]['claim_mark_shown'], "viewer {$viewerId}");
            }

            $GLOBALS['wpdb']->failQueriesMatching = '/is_suspended = 1/';
            self::assertSame($before, $this->searchRows(), 'unreadable: as on the profile');
            $GLOBALS['wpdb']->failQueriesMatching = null;

            $this->setSuspended(self::OPERATOR, 0);
            self::assertSame($before, $this->searchRows(), 'back when the suspension ends');
        } finally {
            $GLOBALS['wpdb']->failQueriesMatching = null;
            $GLOBALS['__bcc_admins'] = [];
            $GLOBALS['wpdb']->query('DELETE FROM `' . TableRegistry::userInfo() . '` WHERE user_id = ' . self::OPERATOR);
        }
    }

    /** One suspension read for all results, none on a stored answer, and no read at all when no result carries the mark. */
    public function testSearchAsksOnceAboutAllMarkedPages(): void
    {
        global $wpdb;
        $this->storePageA();
        $this->storePage(self::PAGE_B, self::OPERATOR_B);
        $this->storePage(self::PAGE_NOT_VAL);
        $read = function (array $pageIds) use ($wpdb): array {
            $counts = [];
            // Both pages are tied to their validator by the page field, so
            // finding the operators takes both of its reads.
            foreach (['/is_suspended = 1/', "/cl.claim_role = 'operator'/"] as $pattern) {
                ScoreReadService::bustBatchCache();
                $wpdb->failQueriesMatching = $pattern;
                $before = $wpdb->injectedFailures;
                (new ScoreReadService())->getEnrichedScoresForPageIds($pageIds);
                $counts[] = $wpdb->injectedFailures - $before;
                (new ScoreReadService())->getEnrichedScoresForPageIds($pageIds);
                $counts[] = $wpdb->injectedFailures - $before;
            }
            $wpdb->failQueriesMatching = null;

            return $counts;
        };
        self::assertSame([1, 1, 2, 2], $read([self::PAGE_A, self::PAGE_B, self::PAGE_NOT_VAL]));
        self::assertSame([0, 0, 0, 0], $read([self::PAGE_NOT_VAL]));
    }

    /** @return array<int, array<string, mixed>> */
    private function searchRows(): array
    {
        ScoreReadService::bustBatchCache();

        return (new ScoreReadService())->getEnrichedScoresForPageIds([self::PAGE_A, self::PAGE_B, self::PAGE_NOT_VAL]);
    }

    /** PAGE_A's stored row, built from the claims as they are now. */
    private function storePageA(): void
    {
        $this->storePage(self::PAGE_A, self::OPERATOR);
    }

    private function storePage(int $pageId, int $ownerId = 0): void
    {
        global $wpdb;
        $wpdb->update($wpdb->posts, ['post_author' => $ownerId], ['ID' => $pageId]);
        $table = TableRegistry::pageReadModel();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-project.php';
            bcc_trust_create_page_tables();
        }
        // WordPress connects without the strict modes.
        $mode = (string) $wpdb->get_var('SELECT @@SESSION.sql_mode');
        $wpdb->query("SET SESSION sql_mode = ''");
        try {
            Plugin::instance()->pageReadModelRepository()->syncPage($pageId);
        } finally {
            $wpdb->query("SET SESSION sql_mode = '{$mode}'");
        }
    }

    /**
     * What PAGE_A's card says about its operator, checked to be the same on
     * the single card and on a list.
     *
     * @return array{messaging: mixed, can_message?: mixed, is_claimed: mixed, owner_verification: mixed, is_claim_verified: mixed}
     */
    private function operatorAnswers(int $viewerId): array
    {
        $GLOBALS['__bcc_current_user'] = $viewerId;
        $cards  = Plugin::instance()->cardViewService();
        $single = $cards->getCard('validator', 'page-a', $viewerId);
        $list   = $cards->getPageCardForList('validator', self::PAGE_A, $viewerId, PageCardPrefetcher::primeFor([self::PAGE_A, self::PAGE_B], $viewerId));
        self::assertIsArray($single);
        self::assertIsArray($list);
        $answers = static fn (array $card): array => [
            'messaging'          => $card['messaging'],
            'can_message'        => $card['permissions']['can_message'],
            'is_claimed'         => $card['is_claimed'],
            'owner_verification' => $card['owner_verification'],
            'is_claim_verified'  => $card['is_claim_verified'],
        ];
        [$one, $listed] = [$answers($single), $answers($list)];
        if ($viewerId === self::OPERATOR) {
            // On their own page the two word the refusal differently.
            unset($one['can_message'], $listed['can_message']);
        }
        self::assertSame($one, $listed, "single card and list card, viewer {$viewerId}");

        return $one;
    }

    private function sendToPageA(int $viewerId): ?string
    {
        $GLOBALS['__bcc_current_user'] = $viewerId;

        return Plugin::instance()->messagesService()->sendMessageToPage($viewerId, self::PAGE_A, '')['error'] ?? null;
    }

    /** A page that is no validator page keeps its own rule: the verified creator of its collection. */
    public function testTheCreatorOfACollectionPageMayStillChangeThePicture(): void
    {
        global $wpdb;
        $ok = $wpdb->insert($wpdb->prefix . 'bcc_onchain_collections', [
            'wallet_link_id'   => $this->insertWalletLink(self::OPERATOR, self::PAGE_NOT_VAL),
            'contract_address' => '0xpagepicture',
            'chain_id'         => $this->chainId,
            'collection_name'  => 'Fixture Collection',
            'expires_at'       => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        self::assertNotFalse($ok, 'collection fixture: ' . $wpdb->last_error);
        $this->insertOperatorClaim(self::OPERATOR, (int) $wpdb->insert_id, 'collection', 'creator');

        self::assertSame(200, $this->deletePicture(self::OPERATOR, self::PAGE_NOT_VAL)->get_status());
        self::assertSame(403, $this->deletePicture(self::STRANGER, self::PAGE_NOT_VAL)->get_status());
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * F-438: the permalink-code table. The suite's database has none, so it
     * is built here (tearDown drops it), FIRST in a test: TableRegistry::
     * exists() memoises its answer for the process, and creating a post
     * already asks it.
     */
    private function shortcodeTable(): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query(
            "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}bcc_post_shortcodes (
                act_id BIGINT UNSIGNED NOT NULL,
                short_id CHAR(8) NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (act_id),
                UNIQUE KEY short_id (short_id)
            ) DEFAULT CHARSET=utf8mb4"
        ), 'shortcode table: ' . $wpdb->last_error);
    }

    /** F-438: forget TableRegistry's remembered answer for one table, so the next check queries. */
    private static function forgetTableChecks(string $suffix): void
    {
        global $wpdb;
        $memo = new \ReflectionProperty(\BCC\Trust\Core\Database\TableRegistry::class, 'existsMemo');
        $memo->setValue(null, []);
        wp_cache_delete('exists_' . $wpdb->prefix . $suffix, 'bcc_tables');
    }

    /** F-438: `$actId`'s permalink code (shortcodeTable() first). */
    private function shortcodeFor(int $actId): string
    {
        $codes = Plugin::instance()->postShortcodeRepository()->ensureForActIds([$actId]);
        self::assertArrayHasKey($actId, $codes, 'the code was minted');

        return $codes[$actId];
    }

    private function assertRefusedWithoutWrites(int $userId, int $pageId): void
    {
        $GLOBALS['__bcc_actions']        = [];
        $GLOBALS['__bcc_throttle_calls'] = [];
        $before   = $this->snapshot();
        $response = $this->post($userId, ['target_page_id' => $pageId]);

        self::assertSame(403, $response->get_status());
        self::assertSame(self::REFUSAL_BODY, $response->get_data()['error']);
        $this->assertNothingWritten($before);
    }

    /** @param array<string, mixed> $before */
    private function assertNothingWritten(array $before): void
    {
        self::assertSame($before, $this->snapshot(), 'a refused post must not change any row');
        self::assertSame([], $GLOBALS['__bcc_actions'], 'a refused post must not fire any event');
        self::assertSame([], $GLOBALS['__bcc_throttle_calls'], 'a refused post must not burn a throttle slot');
    }

    /** @param array<string, mixed> $extra */
    private function post(int $userId, array $extra = []): \WP_REST_Response
    {
        $GLOBALS['__bcc_current_user'] = $userId;

        return (new PostsEndpoint())->create(new \WP_REST_Request($extra + [
            'kind'    => 'status',
            'content' => 'Everyday update',
        ]));
    }

    private function postedActId(int $userId, int $pageId = 0): int
    {
        $response = $this->post($userId, $pageId > 0 ? ['target_page_id' => $pageId] : []);
        self::assertSame(200, $response->get_status(), (string) json_encode($response->get_data()));

        return (int) $response->get_data()['data']['act_id'];
    }

    /** One published blog post by `$authorId`, with its activity row. */
    private function blogFixture(int $authorId): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'post_type'    => 'peepso-post',
            'post_status'  => 'publish',
            'post_author'  => $authorId,
            'post_content' => 'Long form',
            'post_excerpt' => 'Short form',
        ]), 'blog post fixture: ' . $wpdb->last_error);
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_activities', [
            'act_owner_id'    => $authorId,
            'act_module_id'   => 204, // what PeepSoActivityWriter stamps on a blog (F-392)
            'act_external_id' => (int) $wpdb->insert_id,
        ]), 'blog activity fixture: ' . $wpdb->last_error);
    }

    private function feed(int $pageId, ?string $cursor = null, ?int $limit = null): \WP_REST_Response
    {
        return (new PagesEndpoint())->feed(new \WP_REST_Request([
            'id'     => $pageId,
            'cursor' => $cursor,
            'limit'  => $limit,
        ]));
    }

    /** F-275: the retryable refusal, with nothing cached and no page in it. */
    private static function assertUnavailable(\WP_REST_Response $response, string $message): void
    {
        self::assertSame(503, $response->get_status());
        self::assertSame(
            ['code' => 'bcc_unavailable', 'message' => $message, 'status' => 503],
            $response->get_data()['error']
        );
        self::assertArrayNotHasKey('data', $response->get_data(), 'no page, not even an empty one');
        self::assertSame(['Cache-Control' => 'private, no-store'], $response->get_headers());
    }

    /** @return list<string> */
    private function ids(\WP_REST_Response $response): array
    {
        self::assertSame(200, $response->get_status());

        return array_column($response->get_data()['data']['items'], 'id');
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        global $wpdb;
        $out = [];
        foreach (
            [
                $wpdb->posts                       => 'ID',
                $wpdb->postmeta                    => 'meta_id',
                $wpdb->prefix . 'peepso_activities' => 'act_id',
            ] as $table => $order
        ) {
            $rows = $wpdb->get_results("SELECT * FROM `{$table}` ORDER BY `{$order}` ASC", ARRAY_A);
            self::assertSame('', (string) $wpdb->last_error, "snapshot of {$table} must really run");
            $out[$table] = $rows;
        }

        return $out;
    }

    /** @var list<string> the columns buildFeedTables() added to the shared wp_posts */
    private array $addedColumns = [];

    /**
     * The harness's wp_posts is deliberately reduced, and PeepSo's tables are
     * not part of it. Every case runs in its own process on a freshly rebuilt
     * database, so these are built once per case; tearDown() takes them away.
     */
    private function buildFeedTables(): void
    {
        global $wpdb;

        // Add only what the shared bootstrap's wp_posts lacks: other suites
        // widen that table too, and a second ADD of one column fails.
        $wanted = [
            'post_author'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_content'  => 'LONGTEXT NULL',
            'post_excerpt'  => 'TEXT NULL',
            'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
            'post_parent'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
        ];
        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $wpdb->posts
        ));
        $adds = [];
        foreach ($wanted as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $adds[] = "ADD COLUMN {$column} {$definition}";
                $this->addedColumns[] = $column;
            }
        }

        $statements = [];
        if ($adds !== []) {
            $statements[] = "ALTER TABLE {$wpdb->posts} " . implode(', ', $adds);
        }
        $statements = [
            ...$statements,
            "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_blocks (
                blk_user_id BIGINT UNSIGNED NOT NULL,
                blk_blocked_id BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (blk_user_id, blk_blocked_id)
            ) DEFAULT CHARSET=utf8mb4",
            // ⚠ Required by §F-02: the per-post visibility gate LEFT JOINs
            // this table to read each author's profile level. The join is
            // LEFT, so an author with no row reads as level 10 (public) and
            // the fixtures behave as they did — but a MISSING TABLE is a SQL
            // error, which surfaces as an empty result set rather than an
            // error, i.e. every feed assertion failing for a reason that
            // looks like a visibility bug. Same shape as peepso_blocks:
            // created if absent, dropped in teardown.
            "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_users (
                usr_id BIGINT UNSIGNED NOT NULL,
                usr_role VARCHAR(32) NOT NULL DEFAULT 'member',
                usr_profile_acc TINYINT NOT NULL DEFAULT 10,
                PRIMARY KEY (usr_id)
            ) DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($statements as $sql) {
            self::assertNotFalse($wpdb->query($sql), 'feed fixture: ' . $wpdb->last_error);
        }
        // This suite owns peepso_activities (tearDown drops it). The helper
        // builds it with the full column set bcc-core reads.
        PeepSoActivitiesTable::ensure();

        require_once dirname(__DIR__, 2) . '/includes/database/schema-hidden-activities.php';
        bcc_trust_create_hidden_activities_table();
    }

    private function insertPage(int $pageId, string $title, string $slug): void
    {
        global $wpdb;
        $ok = $wpdb->insert($wpdb->posts, [
            'ID'          => $pageId,
            'post_type'   => 'peepso-page',
            'post_status' => 'publish',
            'post_title'  => $title,
            'post_name'   => $slug,
        ]);
        self::assertNotFalse($ok, 'page fixture: ' . $wpdb->last_error);
        update_post_meta($pageId, '_bcc_page_type', 'validator');
    }

    /** PeepSo's own privacy row: 2 is SECRET. */
    private function makeSecret(int $pageId): void
    {
        update_post_meta($pageId, 'peepso_page_privacy', '2');
    }

    /** A PeepSo page membership row (only the columns bcc-core's rule reads). */
    private function addPageMember(int $pageId, int $userId, string $status): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'peepso_page_members';
        self::assertNotFalse(
            $wpdb->query(
                "CREATE TABLE IF NOT EXISTS `{$table}` (
                    pm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    pm_user_id BIGINT UNSIGNED NOT NULL,
                    pm_page_id BIGINT UNSIGNED NOT NULL,
                    pm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
                    PRIMARY KEY (pm_id)
                )"
            ),
            'members fixture: ' . $wpdb->last_error
        );
        self::assertNotFalse(
            $wpdb->insert($table, ['pm_page_id' => $pageId, 'pm_user_id' => $userId, 'pm_user_status' => $status]),
            'member row: ' . $wpdb->last_error
        );
    }

    private function bindValidator(int $pageId, string $operatorAddress, string $moniker): int
    {
        global $wpdb;
        $ok = $wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'operator_address' => $operatorAddress,
            'chain_id'         => $this->chainId,
            'moniker'          => $moniker,
            'expires_at'       => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);
        self::assertNotFalse($ok, 'validator fixture: ' . $wpdb->last_error);
        $validatorId = (int) $wpdb->insert_id;
        self::assertTrue(update_post_meta($pageId, '_bcc_onchain_validator_id', (string) $validatorId));

        return $validatorId;
    }

    /** Both picture routes and the card's flag, one answer for one viewer. */
    private function assertPicture(int $userId, int $pageId, string $slug, bool $allowed): void
    {
        $removed = $this->deletePicture($userId, $pageId);
        $upload  = (new PagesEndpoint())->uploadAvatar($this->pictureRequest($pageId));
        $card    = Plugin::instance()->cardViewService()->getCard('validator', $slug, $userId);
        self::assertIsArray($card);
        $flag = $card['permissions']['can_edit_image'];

        if ($allowed) {
            self::assertSame(200, $removed->get_status(), (string) json_encode($removed->get_data()));
            // Past the gate: what is missing now is the file.
            self::assertSame('bcc_invalid_request', $upload->get_data()['error']['code']);
            self::assertTrue($flag['allowed'], 'can_edit_image');

            return;
        }

        foreach ([$removed, $upload] as $response) {
            self::assertSame(403, $response->get_status());
            self::assertSame('bcc_forbidden', $response->get_data()['error']['code']);
            self::assertSame(
                'Only the verified operator of this page can change its image.',
                $response->get_data()['error']['message']
            );
        }
        self::assertFalse($flag['allowed'], 'can_edit_image');
        self::assertSame('not_claimer', $flag['reason_code']);
    }

    private function deletePicture(int $userId, int $pageId): \WP_REST_Response
    {
        $GLOBALS['__bcc_current_user'] = $userId;

        return (new PagesEndpoint())->deleteAvatar($this->pictureRequest($pageId));
    }

    /** A request with no file. The endpoint's namespace has its own get_post() double; it gets the real row. */
    private function pictureRequest(int $pageId): \WP_REST_Request
    {
        $GLOBALS['__bcc_posts'][$pageId] = get_post($pageId);

        return new class (['id' => $pageId]) extends \WP_REST_Request {
            /** @return array<string, mixed> */
            public function get_file_params(): array
            {
                return [];
            }
        };
    }

    private function insertMirrorRow(int $userId, int $pageId): void
    {
        $this->insertOperatorClaim($userId, $pageId, 'page');
    }

    private function insertWalletLink(int $userId, int $pageId): int
    {
        global $wpdb;
        $ok = $wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
            'user_id'        => $userId,
            'post_id'        => $pageId,
            'wallet_address' => 'cosmos1fixture' . $userId . 'p' . $pageId,
            'chain_id'       => $this->chainId,
            'wallet_type'    => 'validator',
            'verified_at'    => gmdate('Y-m-d H:i:s'),
        ]);
        self::assertNotFalse($ok, 'wallet fixture: ' . $wpdb->last_error);

        return (int) $wpdb->insert_id;
    }

    private function insertOperatorClaim(
        int $userId,
        int $entityId,
        string $entityType = 'validator',
        string $role = 'operator'
    ): void {
        global $wpdb;
        $ok = $wpdb->insert($wpdb->prefix . 'bcc_onchain_claims', [
            'user_id'        => $userId,
            'entity_type'    => $entityType,
            'entity_id'      => $entityId,
            'wallet_address' => 'cosmos1fixture' . $userId,
            'chain_id'       => $this->chainId,
            'claim_role'     => $role,
            'status'         => 'verified',
            'verified_at'    => gmdate('Y-m-d H:i:s'),
        ]);
        self::assertNotFalse($ok, 'claim fixture: ' . $wpdb->last_error);
    }
}
