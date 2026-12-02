<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\REST\GroupsDiscoveryEndpoint;
use BCC\Trust\Core\Repositories\GroupCoverUrlRepository;
use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Services\GroupsService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Structure A row 17: a community card's `cover_photo_url`, from a real
 * `group_cover_photo` row to the emitted card, through BOTH producers.
 *
 * ## Why this suite exists
 *
 * ⚠⚠ THE UNIT TESTS COVER THE READER AND THE COMPOSER, NOT THE WIRING.
 * The reader is right and the composer passes a supplied value through,
 * and with both of those pinned a reviewer still found that each
 * producer's one line could be deleted without failing a test: three
 * mutants survived (discovery's card array passing `null`, discovery's
 * row ignoring the read, `getGroup()` passing `null`). The half that
 * delivers the feature was the uncovered half.
 *
 * ⇒ So this drives the two producers on a real engine, against real
 * `wp_postmeta` rows, and asserts the value on the emitted card rather
 * than anywhere upstream of it.
 *
 * ## What each case is for
 *
 * ⭐ THE COVER GROUP'S STORED ROW CARRIES A FOREIGN HOST, on purpose.
 * `group_cover_photo` holds a full URL built from `content_url()` at
 * upload time, so a row written before the headless cutover carries a
 * host that may not serve `/wp-content` at all. Asserting the exact
 * emitted URL therefore pins two things at once: that the wiring
 * reaches the card, and that the stored host was discarded.
 *
 * ⚠ THE NO-COVER GROUP IS THE ANTI-VACUITY CONTROL. Without it, a
 * producer that emitted the same cover for every group — or a test that
 * asserted on the wrong item — would pass.
 *
 * ⚠ THE DOT-SEGMENT GROUP proves the refusal travels with the value on
 * a real row, not just in the unit harness: the rule lives in
 * `PageCoverUrl::onContentOrigin()` and this reader delegates to it.
 *
 * —— ⚠⚠ WHY THIS SUITE RUNS IN SEPARATE PROCESSES ——
 *
 * `GroupContextResolver` reaches `get_post()`, which the shared bootstrap
 * does not define, so this suite brings its own shims — and a global
 * function declared from a `setUp()` is declared for every suite that runs
 * after it in the same process.
 *
 * MEASURED, not assumed: without isolation this suite's `get_post` won the
 * `function_exists()` guard in `tests/Stubs/page-read-model-sync-stubs.php`
 * (this file sorts earlier), so that file silently skipped its own — which
 * injects `post_author` from a test-controlled map — and ALL 21 cases of
 * `PageReadModelSyncIntegrationTest` failed, on both engines. Locally:
 * `OK (23 tests, 250 assertions)` alone → 21 failures with this suite ahead
 * of it.
 *
 * ⚠ This is the THIRD recorded instance of that exact collision, with the
 * same victim: see `ClaimBonusPlaceholderPageIntegrationTest`'s docblock
 * (same 21 cases) and `PageClaimBindingIntegrationTest`. Process isolation
 * is load-bearing here, not hygiene.
 *
 * ⭐ And the `post_name` line in the setUp control is what KEEPS it that
 * way: it can only pass while this class is isolated, so removing the
 * attribute fails here loudly instead of 21 tests away.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(GroupCoverUrlRepository::class)]
#[CoversClass(GroupsDiscoveryEndpoint::class)]
#[CoversClass(GroupsService::class)]
#[CoversClass(CardViewService::class)]
final class CommunityCoverProducersIntegrationTest extends TestCase
{
    private const COVER_GROUP    = 996101;
    private const NO_COVER_GROUP = 996102;
    private const DOT_GROUP      = 996103;

    /** The host these rows were written on, which no longer serves content. */
    private const OLD_ORIGIN = 'https://old-cms.example';

    /** PeepSo's own shape: `<peepso uri>groups/<id>/<hash>-cover.jpg`. */
    private const COVER_PATH = '/wp-content/peepso/groups/996101/9f8e7d-cover.jpg';

    /** @var array<int, array{string, string, string|null}> id => [title, slug, stored cover] */
    private const GROUPS = [
        self::COVER_GROUP    => ['Cover Community', 'cover-community', self::OLD_ORIGIN . self::COVER_PATH],
        self::NO_COVER_GROUP => ['Bare Community', 'bare-community', null],
        self::DOT_GROUP      => ['Dotted Community', 'dotted-community', self::OLD_ORIGIN . '/wp-content/peepso/groups/996103/../../../secret.jpg'],
    ];

    protected function setUp(): void
    {
        require_once __DIR__ . '/community-cover-integration-stubs.php';

        global $wpdb;
        $wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_group_members` (
                gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                gm_user_id BIGINT UNSIGNED NOT NULL,
                gm_group_id BIGINT UNSIGNED NOT NULL,
                gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
                gm_joined DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (gm_id)
            )"
        );
        $GLOBALS['__bcc_current_user'] = 0;
        $this->purge();
        $this->seed();

        // ⚠ HARNESS CONTROL — prove the shims in effect are the faithful
        // ones. Several tests/Stubs/ files declare these names behind the
        // same guards and whichever loads FIRST wins, so a rival
        // `get_post` returning a fabricated post would leave the resolver
        // happy, the page empty or wrong, and the cover assertions below
        // passing for the wrong reason.
        //
        // ⭐ AND `post_name` DOUBLES AS A CHECK THAT THE PROCESS ISOLATION
        // ON THIS CLASS IS STILL THERE. In the SHARED parent process a
        // rival wins: ValidatorLogoReplacementIntegrationTest declares a
        // three-property `WP_Post` (ID, post_type, post_parent) at FILE
        // level, and PHPUnit loads every test file to discover tests, so
        // that declaration beats any `require` from a setUp(). A child
        // process loads only THIS class, so this file's own shims win and
        // `post_name` is there — MEASURED, both ways. Drop the
        // #[RunTestsInSeparateProcesses] and this line fails immediately
        // with "Undefined property", which is the warning the next person
        // should get instead of 21 failures in a suite they never touched.
        $probe = get_post(self::COVER_GROUP);
        self::assertInstanceOf(\WP_Post::class, $probe, 'the get_post shim is not returning a WP_Post');
        self::assertSame(self::COVER_GROUP, $probe->ID, 'get_post is not reading the row it was asked for');
        self::assertSame('peepso-group', $probe->post_type, 'get_post is not reading the real wp_posts row');
        self::assertSame('cover-community', $probe->post_name, 'this suite is not process-isolated any more, or a rival get_post won');
        self::assertSame(
            'https://example.test/wp-content',
            content_url(),
            'content_url() is not this harness origin — the rebase assertions would be meaningless'
        );
    }

    protected function tearDown(): void
    {
        $this->purge();
        $GLOBALS['__bcc_current_user'] = 0;
    }

    /** The URL the cover group's row must be re-emitted as. */
    private static function expectedCover(): string
    {
        return 'https://example.test' . self::COVER_PATH;
    }

    // ── the reader, on real rows ────────────────────────────────────────

    /**
     * The precondition for everything below: the row is really in the
     * table and the reader rebases it. If this fails, a null further
     * down means "no fixture", not "no wiring".
     */
    public function testTheReaderRebasesTheStoredRowAndLeavesTheOthersNull(): void
    {
        global $wpdb;

        $covers = GroupCoverUrlRepository::forGroups(array_keys(self::GROUPS));

        self::assertSame('', (string) $wpdb->last_error);
        self::assertSame(self::expectedCover(), $covers[self::COVER_GROUP]);
        self::assertNull($covers[self::NO_COVER_GROUP], 'no row, no cover');
        self::assertNull($covers[self::DOT_GROUP], 'a dot segment is refused on a real row too');
        self::assertStringNotContainsString('old-cms', (string) $covers[self::COVER_GROUP], 'the stored host is gone');
    }

    // ── producer 1: GET /groups ─────────────────────────────────────────

    /**
     * ⭐ Kills the two discovery mutants: the card array passing `null`,
     * and the row never reading the cover map.
     */
    public function testDiscoveryEmitsTheCoverOnTheCard(): void
    {
        $covers = $this->coversBySlugFromDiscovery();

        self::assertSame(self::expectedCover(), $covers['cover-community']);
        self::assertNull($covers['bare-community'], 'control: a group with no cover row emits null, not the neighbour\'s cover');
        self::assertNull($covers['dotted-community']);
    }

    /**
     * ⚠ The field is PRESENT on every card, not merely non-false. An
     * absent key and a null one are the same to `??`, so a producer that
     * dropped the key would pass the assertions above.
     */
    public function testEveryDiscoveryCardCarriesTheKey(): void
    {
        foreach ($this->cardsFromDiscovery() as $slug => $card) {
            self::assertArrayHasKey('cover_photo_url', $card, $slug . ' carries the key');
        }
    }

    // ── producer 2: GET /groups/:slug ───────────────────────────────────

    /** ⭐ Kills the `getGroup()` mutant. */
    public function testTheGroupDetailEmitsTheCoverOnItsCard(): void
    {
        $detail = Plugin::instance()->groupsService()->getGroup(0, 'cover-community');

        self::assertIsArray($detail);
        self::assertArrayHasKey('card', $detail);
        self::assertSame(self::expectedCover(), $detail['card']['cover_photo_url']);
    }

    /** The same control on the detail surface. */
    public function testTheGroupDetailOfACoverlessGroupEmitsNull(): void
    {
        $detail = Plugin::instance()->groupsService()->getGroup(0, 'bare-community');

        self::assertIsArray($detail);
        self::assertArrayHasKey('cover_photo_url', $detail['card'], 'the key is present');
        self::assertNull($detail['card']['cover_photo_url']);
    }

    /** The refusal reaches the detail surface as well. */
    public function testTheGroupDetailRefusesADotSegmentRow(): void
    {
        $detail = Plugin::instance()->groupsService()->getGroup(0, 'dotted-community');

        self::assertIsArray($detail);
        self::assertNull($detail['card']['cover_photo_url']);
    }

    // ── the two surfaces agree ──────────────────────────────────────────

    /**
     * ⭐ Row 17's actual promise: ONE value per group, whichever surface
     * asked. Two producers filling one field from one reader is the
     * reason the reader exists, and divergence is the failure this
     * guards — a card that changes its cover when you open the group.
     */
    public function testBothSurfacesAgreeOnEveryGroup(): void
    {
        $fromList   = $this->coversBySlugFromDiscovery();
        $groups     = Plugin::instance()->groupsService();

        foreach (self::GROUPS as [, $slug]) {
            $detail = $groups->getGroup(0, $slug);
            self::assertIsArray($detail, $slug . ' resolves');
            self::assertSame(
                $fromList[$slug],
                $detail['card']['cover_photo_url'],
                $slug . ': the list and the detail emit the same cover'
            );
        }
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /** @return array<string, array<string, mixed>> slug => card */
    private function cardsFromDiscovery(): array
    {
        $response = (new GroupsDiscoveryEndpoint())->getList(new \WP_REST_Request());
        self::assertSame(200, $response->get_status());

        $items = $response->get_data()['data']['items'];
        self::assertCount(count(self::GROUPS), $items, 'the fixture groups are all on page 1');

        $cards = [];
        foreach ($items as $item) {
            $cards[(string) $item['slug']] = $item['card'];
        }

        return $cards;
    }

    /** @return array<string, string|null> slug => cover */
    private function coversBySlugFromDiscovery(): array
    {
        $covers = [];
        foreach ($this->cardsFromDiscovery() as $slug => $card) {
            $covers[$slug] = $card['cover_photo_url'];
        }

        return $covers;
    }

    private function seed(): void
    {
        global $wpdb;

        foreach (self::GROUPS as $id => [$title, $slug, $cover]) {
            self::assertNotFalse($wpdb->insert($wpdb->posts, [
                'ID'          => $id,
                'post_title'  => $title,
                'post_name'   => $slug,
                'post_type'   => 'peepso-group',
                'post_status' => 'publish',
            ]), $wpdb->last_error);
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
                'post_id'    => $id,
                'meta_key'   => 'peepso_group_privacy',
                'meta_value' => '0',
            ]), $wpdb->last_error);
            if ($cover !== null) {
                self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
                    'post_id'    => $id,
                    'meta_key'   => GroupCoverUrlRepository::META_KEY,
                    'meta_value' => $cover,
                ]), $wpdb->last_error);
            }
        }

        self::assertSame(
            count(self::GROUPS),
            (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'peepso-group'"),
            'fixture precondition: the fixture groups, and no stray from another suite'
        );
    }

    /**
     * wp_posts and wp_postmeta are emptied WHOLESALE, as
     * GroupNameFilterIntegrationTest does: another suite's leftover
     * published `peepso-group` is a real match for the browsable read,
     * and would break the page-1 count above.
     */
    private function purge(): void
    {
        global $wpdb;

        $wpdb->query("DELETE FROM {$wpdb->postmeta}");
        $wpdb->query("DELETE FROM {$wpdb->posts}");
    }
}
