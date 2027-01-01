<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Repositories\PublicIndexRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\PublicProfileIndex;
use BCC\Trust\Core\Support\PrivacySettings;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * F-518 on REAL ROWS: the public index the app sitemap is built from.
 *
 * Real MySQL runs PublicIndexRepository's SQL, bcc-core's UserMetaRepository
 * and openGroupsAfter(), and GroupContextResolver, against seeded users,
 * PeepSo user rows, user_info, usermeta, pages, groups and post meta. Every
 * exclusion has its own seeded row and its own assertion, and every seeded
 * member's `isIndexable()` must agree with whether the list carries them.
 *
 * F-678 adds the announcements section and `updated_at`: every announcement
 * exclusion (the public predicate's parts, and the parent page's listable
 * rule and validator type) has its own seeded row.
 *
 * Fixture ids live in 9518xx and are cleaned up by id; the shared schema is
 * only ever WIDENED (columns added when missing), never dropped.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PublicSitemapIndexIntegrationTest extends TestCase
{
    private const FIRST_ID = 951800;

    /**
     * Members whose ONLY exclusion is the legacy opt-out key. members()
     * gives the answer while the fold is not done (no marker, as on a fresh
     * install); once it is done these two are listed.
     */
    private const LEGACY_ONLY_EXCLUSIONS = [951825, 951829];

    /**
     * id => [handle|null, peepso row [role, acc]|null, user_info suspended|null,
     *        usermeta extra rows, listed?]
     *
     * @return array<int, array{0: ?string, 1: ?array{0: string, 1: int}, 2: ?int, 3: list<array{0: string, 1: string}>, 4: bool, 5: string}>
     */
    private static function members(): array
    {
        $hide   = 'peepso_is_hide_profile_from_user_listing';
        // The staff-set exclusion, read from the repository that writes it
        // rather than retyped, so a key change cannot leave this fixture
        // asserting a key nothing uses.
        $staffHide = \BCC\Trust\Core\Repositories\PublicExclusionRepository::META_KEY;
        $member = ['member', 10];

        return [
            951801 => ['f518-public', $member, null, [], true, 'public, no user_info row'],
            951802 => ['f518-acc-zero', ['member', 0], null, [], true, 'access 0 (BCC writes it) is public'],
            951803 => ['f518-force-public', ['member', -1], null, [], true, 'access -1 (force public)'],
            951804 => ['f518-no-peepso', null, null, [], false, 'no PeepSo user row'],
            951805 => ['f518-register', ['register', 10], null, [], false, 'role register (email unvalidated)'],
            951806 => ['f518-verified', ['verified', 10], null, [], false, 'role verified (awaiting approval)'],
            951807 => ['f518-ban', ['ban', 10], null, [], false, 'role ban'],
            951808 => ['f518-acc-members', ['member', 20], null, [], false, 'access 20 (members only)'],
            951809 => ['f518-acc-friends', ['member', 30], null, [], false, 'access 30 (friends)'],
            951810 => ['f518-acc-private', ['member', 40], null, [], false, 'access 40 (owner only)'],
            951811 => ['f518-suspended', $member, 1, [], false, 'suspended'],
            951812 => ['f518-not-suspended', $member, 0, [], true, 'a user_info row that is not suspended'],
            951813 => ['f518-hidden-listing', $member, null, [[$hide, '1']], false, 'hidden from listings'],
            951814 => ['f518-hide-off', $member, null, [[$hide, '0']], true, 'hide-from-listings row reading 0'],
            951819 => [null, $member, null, [], false, 'no handle'],
            951820 => ['alice@example.test', $member, null, [], false, 'legacy email-shaped handle'],
            951821 => ['member-951821', $member, null, [], false, 'the member-{id} fallback handle'],
            951822 => ['F518-Upper', $member, null, [], false, 'not the current handle shape (upper case)'],
            951823 => ['f518--double', $member, null, [], false, 'not the current handle shape (double hyphen)'],
            951824 => ['f518-two-hide-rows', $member, null, [[$hide, '0'], [$hide, '1']], false, 'any hide row reading 1 excludes'],
            // The shared listing opt-out fragment (F-519): the truthy set, and
            // the legacy key until the fold is done (LEGACY_ONLY_EXCLUSIONS).
            951825 => ['f518-legacy-optout', $member, null, [['bcc_privacy_discovery_optout', '1']], false, 'the legacy opt-out key, fold not done'],
            951826 => ['f518-hide-yes', $member, null, [[$hide, 'yes']], false, 'hide stored as "yes" (PeepSo saves the raw value)'],
            951827 => ['f518-hide-true-upper', $member, null, [[$hide, 'TRUE']], false, 'hide stored as "TRUE" (case-insensitive)'],
            951828 => ['f518-legacy-off', $member, null, [['bcc_privacy_discovery_optout', '0']], true, 'a legacy opt-out row reading 0'],
            951829 => ['f518-hide-off-legacy-on', $member, null, [[$hide, '0'], ['bcc_privacy_discovery_optout', '1']], false, "hide '0' but legacy '1', fold not done"],
            951830 => ['f518-hide-on', $member, null, [[$hide, 'on']], false, 'hide stored as "on"'],
            951831 => ['f518-hide-true', $member, null, [[$hide, 'true']], false, 'hide stored as "true"'],
            // The staff-set "keep off public surfaces" flag. One row here
            // proves BOTH properties on a real engine, because
            // testEachMemberIsListedExactlyWhenEveryRuleAllowsIt() and
            // testIsIndexableAgreesWithTheListForEveryMember() both walk
            // this table — so the sitemap and the profile's robots tag
            // cannot disagree about a flagged account.
            951832 => ['f518-staff-hidden', $member, null, [[$staffHide, '1']], false, 'staff marked the account off public surfaces'],
            // ⚠ Anti-vacuity, and the difference from the member's own
            // opt-out above: ONLY the exact '1' counts. The opt-out folds
            // several legacy spellings ('yes', 'true', 'on'); this key has
            // one writer and no history, so anything else is not a flag.
            951833 => ['f518-staff-flag-off', $member, null, [[$staffHide, '0']], true, "the staff flag reading '0' does not hide"],
            951834 => ['f518-staff-flag-yes', $member, null, [[$staffHide, 'yes']], true, '"yes" is not an on-value for this flag, unlike the member opt-out'],
        ];
    }

    /**
     * id => [post_type, status, slug, privacy rows, extra meta, expected path|null, why]
     *
     * @return array<int, array{0: string, 1: string, 2: string, 3: list<string>, 4: list<array{0: string, 1: string}>, 5: ?string, 6: string}>
     */
    private static function posts(): array
    {
        $page  = 'peepso-page';
        $group = 'peepso-group';

        return [
            // Entity pages.
            951851 => [$page, 'publish', 'f518-val', [], [['_bcc_page_type', 'validator']], '/v/f518-val', 'validator page'],
            951852 => [$page, 'publish', 'f518-proj', [], [], '/p/f518-proj', 'no page type is a project'],
            951853 => [$page, 'publish', 'f518-art', [], [['_bcc_page_type', 'nft']], '/c/f518-art', 'creator page'],
            951854 => [$page, 'publish', 'f518-secret-page', ['2'], [['_bcc_page_type', 'builder']], null, 'secret page'],
            951855 => [$page, 'draft', 'f518-draft-page', [], [['_bcc_page_type', 'builder']], null, 'draft page'],
            951856 => [$page, 'publish', '', [], [['_bcc_page_type', 'builder']], null, 'page with no slug'],
            951857 => [$page, 'publish', 'f518-mystery', [], [['_bcc_page_type', 'mystery']], null, 'unknown page type'],
            951858 => [$page, 'publish', 'f518-closed-page', ['1'], [['_bcc_page_type', 'builder']], '/p/f518-closed-page', 'closed page is public to read'],
            951859 => [$page, 'publish', 'f518-two-types', [], [['_bcc_page_type', 'validator'], ['_bcc_page_type', 'nft']], '/v/f518-two-types', 'two type rows: the first counts, as get_post_meta reads it'],
            // F-678: validator pages that are NOT listed, as announcement parents.
            951860 => [$page, 'publish', 'f518-secret-val', ['2'], [['_bcc_page_type', 'validator']], null, 'secret validator page'],
            951861 => [$page, 'draft', 'f518-draft-val', [], [['_bcc_page_type', 'validator']], null, 'draft validator page'],
            self::QUIET_PAGE => [$page, 'publish', 'f518-quiet-val', [], [['_bcc_page_type', 'validator']], null, 'the page rule keeps it out: nothing has happened on it and it has no chain record'],
            // Groups.
            951871 => [$group, 'publish', 'f518-open', ['0'], [], '/communities/f518-open', 'open community'],
            951872 => [$group, 'publish', 'f518-hall', ['0'], [['_bcc_group_kind', 'hall']], '/communities/f518-hall', 'open Hall'],
            951873 => [$group, 'publish', 'f518-closed', ['1'], [], null, 'closed group'],
            951874 => [$group, 'publish', 'f518-secret', ['2'], [], null, 'secret group'],
            951875 => [$group, 'publish', 'f518-split-kind', ['0'], [['_bcc_group_kind', ''], ['_bcc_group_kind', 'hall']], null, 'disagreeing kind rows: the app cannot place it'],
            951876 => [$group, 'publish', 'f518-holders', ['0'], [['_bcc_group_kind', 'holders']], '/communities/f518-holders', 'open holder community'],
            951877 => [$group, 'draft', 'f518-draft-group', ['0'], [], null, 'draft group'],
            951878 => [$group, 'publish', 'f518-no-privacy', [], [], null, 'no privacy row'],
        ];
    }

    /** Published and listable, but kept out by the page rule: the one page seeded without a review. */
    private const QUIET_PAGE = 951862;

    /** The member every fixture announcement is authored by. */
    private const ANN_AUTHOR = 951801;

    /**
     * F-678. id => [parent page id, post_status, authorized?, extra meta,
     *               post_date_gmt, expected path|null, why]
     *
     * @return array<int, array{0: int, 1: string, 2: bool, 3: list<array{0: string, 1: string}>, 4: string, 5: ?string, 6: string}>
     */
    private static function announcements(): array
    {
        $past     = '2026-01-01 00:00:00';
        $archived = \BCC\Trust\Core\Announcements\AnnouncementVisibility::META_ARCHIVED_AT;
        $hidden   = \BCC\Trust\Core\Announcements\AnnouncementVisibility::META_MODERATION_HIDDEN_AT;

        return [
            951881 => [951851, 'publish', true, [], $past, '/v/f518-val/a/951881', 'public, on a listed validator page'],
            951882 => [951851, 'publish', true, [[$archived, $past]], $past, '/v/f518-val/a/951882', 'archived is still public'],
            951883 => [951852, 'publish', true, [], $past, null, 'parent is a project page, not /v/'],
            951884 => [951860, 'publish', true, [], $past, null, 'parent validator page is secret'],
            951885 => [951861, 'publish', true, [], $past, null, 'parent validator page is a draft'],
            951886 => [951851, 'draft', true, [], $past, null, 'draft announcement'],
            951887 => [951851, 'publish', false, [], $past, null, 'no publication-authorization marker'],
            951888 => [951851, 'publish', true, [[$hidden, $past]], $past, null, 'taken down by an administrator'],
            951889 => [951851, 'publish', true, [], '2099-01-01 00:00:00', null, 'date not reached'],
            951890 => [self::QUIET_PAGE, 'publish', true, [], $past, null, 'the page rule keeps its parent page out of search'],
        ];
    }

    private bool $peepsoUsersWasOurs = false;

    protected function setUp(): void
    {
        require_once __DIR__ . '/blog-tab-visibility-integration-stubs.php';
        $this->ensureSchema();
        $this->removeFixtures();
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();
        if ($this->peepsoUsersWasOurs) {
            global $wpdb;
            $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'peepso_users');
        }
    }

    private static function index(): PublicProfileIndex
    {
        return new PublicProfileIndex(
            new PublicIndexRepository(new UserInfoRepository()),
            new GroupContextResolver()
        );
    }

    // ── members ────────────────────────────────────────────────────────

    public function testEachMemberIsListedExactlyWhenEveryRuleAllowsIt(): void
    {
        $page = self::index()->membersAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX);
        self::assertNotNull($page);

        $listed = self::ownPaths($page['items'], '/u/f518-');
        $expected = [];
        foreach (self::members() as [$handle, , , , $isListed]) {
            if ($isListed) {
                $expected[] = '/u/' . $handle;
            }
        }
        self::assertSame($expected, $listed);

        foreach (self::members() as $id => [$handle, , , , $isListed, $why]) {
            if ($handle === null || $isListed) {
                continue;
            }
            self::assertNotContains('/u/' . $handle, array_column($page['items'], 'path'), "excluded: {$why}");
        }
    }

    /** P1: the profile's `indexable` flag agrees with the list for every member. */
    public function testIsIndexableAgreesWithTheListForEveryMember(): void
    {
        $index = self::index();
        foreach (self::members() as $id => [, , , , $isListed, $why]) {
            self::assertSame($isListed, $index->isIndexable($id), "member {$id}: {$why}");
        }
        self::assertFalse($index->isIndexable(951899), 'no such user');
        self::assertFalse($index->isIndexable(0));
    }

    /**
     * Until fold_discovery_optout_v1 is done (no done-marker), the legacy
     * opt-out still excludes: a legacy '1' alone, and a legacy '1' beside
     * hide '0'. Nobody who opted out before the fold is listed while it runs.
     */
    public function testUntilTheFoldIsDoneTheLegacyOptOutStillExcludes(): void
    {
        unset($GLOBALS['__bcc_test_options'][PrivacySettings::FOLD_DONE_OPTION]);

        $index = self::index();
        $page  = $index->membersAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX);
        self::assertNotNull($page);
        $paths = array_column($page['items'], 'path');

        foreach (self::LEGACY_ONLY_EXCLUSIONS as $id) {
            [$handle, , , , , $why] = self::members()[$id];
            self::assertNotContains('/u/' . $handle, $paths, "fold not done, listed: {$why}");
            self::assertFalse($index->isIndexable($id), "fold not done, indexable: {$why}");
        }
    }

    /**
     * Once the fold is done the legacy key is no longer read. The fold left
     * the legacy rows in place and the settings toggle now writes the hide
     * key alone, so a member who opted out the old way and later turned
     * listing back on holds hide '0' + legacy '1'. They must be LISTED and
     * indexable again. Every other exclusion is unchanged, the list and
     * `indexable` still agree for every member.
     */
    public function testOnceTheFoldIsDoneTheLegacyKeyNoLongerHidesAnyone(): void
    {
        // What the migration runner stores on completion: time().
        $GLOBALS['__bcc_test_options'][PrivacySettings::FOLD_DONE_OPTION] = 1_700_000_000;

        $index = self::index();
        $page  = $index->membersAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX);
        self::assertNotNull($page);

        $expected = [];
        foreach (self::members() as $id => [$handle, , , , $isListed]) {
            if ($isListed || in_array($id, self::LEGACY_ONLY_EXCLUSIONS, true)) {
                $expected[] = '/u/' . $handle;
            }
        }
        self::assertSame($expected, self::ownPaths($page['items'], '/u/f518-'));
        self::assertContains('/u/f518-hide-off-legacy-on', $expected, 'the member who turned listing back on');

        foreach (self::members() as $id => [, , , , $isListed, $why]) {
            $listedNow = $isListed || in_array($id, self::LEGACY_ONLY_EXCLUSIONS, true);
            self::assertSame($listedNow, $index->isIndexable($id), "fold done, member {$id}: {$why}");
        }
    }

    public function testMembersWalkInKeysetPagesAndNextAfterIsTheLastScannedId(): void
    {
        $index = self::index();

        // The SQL pass keeps every member whose exclusion is the HANDLE
        // check, which usermeta cannot express in SQL, so the first page of
        // 5 scans 01, 02, 03, 12, 14 and every one of them is listed.
        $first = $index->membersAfter(self::FIRST_ID, 5);
        self::assertNotNull($first);
        self::assertSame(
            ['/u/f518-public', '/u/f518-acc-zero', '/u/f518-force-public', '/u/f518-not-suspended', '/u/f518-hide-off'],
            array_column($first['items'], 'path')
        );
        self::assertSame(951814, $first['next_after']);

        // ⚠⚠ AN EMPTY PAGE IS NOT THE END, and this is the case that
        // proves `next_after` is the last SCANNED id rather than the last
        // RETURNED one — there is no returned id here to mistake it for.
        // The next 5 SQL survivors are 19..23, every one dropped by the
        // handle check, so the page is empty and still advances. A consumer
        // that stopped on an empty page would never reach 828.
        //
        // ℹ This page USED to return 951818 `f518-flag-false`. The four
        // moderation-flag fixtures sat at 15..18 and were SQL survivors
        // (a usermeta flag cannot be excluded in SQL), so they filled this
        // window; they went with the three flags F-582 retired, and the
        // window moved on to the handle-shape fixtures.
        $second = $index->membersAfter(951814, 5);
        self::assertNotNull($second);
        self::assertSame([], array_column($second['items'], 'path'));
        self::assertSame(951823, $second['next_after']);

        // The last page is SHORT AND NON-EMPTY: three survivors — 828, 833
        // and 834 — scanned out of a limit of 5, so the walk ends here.
        // Asserted so the pair above cannot be satisfied by a reader that
        // simply stops returning members after the first page — something
        // has to come back after the empty one.
        //
        // ℹ 832 sits in this window and does NOT survive: it is the account
        // staff marked as not-for-public-surfaces, removed by the staff
        // clause in SQL. 833 and 834 carry that key with values the clause
        // does NOT treat as set ('0' and 'yes'), so they survive — which is
        // the engine-level proof that only the exact '1' hides, and is why
        // those fixtures are listed members rather than excluded ones.
        $third = $index->membersAfter(951823, 5);
        self::assertNotNull($third);
        self::assertSame(
            ['/u/f518-legacy-off', '/u/f518-staff-flag-off', '/u/f518-staff-flag-yes'],
            array_column($third['items'], 'path')
        );
        self::assertNull($third['next_after'], 'fewer ids scanned than the limit = the end');

        // Walking to the end collects exactly the listed set, once each.
        $walked = [];
        $after  = self::FIRST_ID;
        for ($guard = 0; $guard < 50; ++$guard) {
            $page = $index->membersAfter($after, 3);
            self::assertNotNull($page);
            foreach ($page['items'] as $item) {
                $walked[] = $item['path'];
            }
            if ($page['next_after'] === null) {
                break;
            }
            self::assertGreaterThan($after, $page['next_after'], 'the cursor always advances');
            $after = $page['next_after'];
        }
        $listed = self::index()->membersAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX);
        self::assertSame(array_column($listed['items'] ?? [], 'path'), $walked);
    }

    // ── pages and groups ───────────────────────────────────────────────

    public function testEntityPagesListOnlyPublishedNonSecretTypedPagesWithTheirCanonicalPath(): void
    {
        $page = self::index()->pagesAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX);
        self::assertNotNull($page);
        $this->assertPostPaths('peepso-page', $page['items']);
    }

    public function testGroupsListOnlyOpenGroupsTheAppCanPlace(): void
    {
        $page = self::index()->groupsAfter(self::FIRST_ID, 1000);
        self::assertNotNull($page);
        $this->assertPostPaths('peepso-group', $page['items']);
    }

    // ── announcements and updated_at (F-678) ───────────────────────────

    public function testAnnouncementsAreListedExactlyWhenPublicAndTheirPageIsAListedValidatorPage(): void
    {
        $GLOBALS['__bcc_test_options'][\BCC\Trust\Core\Announcements\AnnouncementFeature::OPTION] = '1';

        $page = self::index()->announcementsAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX);
        self::assertNotNull($page);
        $paths = array_column($page['items'], 'path');

        $expected = [];
        foreach (self::announcements() as $id => [, , , , , $path, $why]) {
            if ($path !== null) {
                $expected[] = $path;
                continue;
            }
            foreach ($paths as $p) {
                self::assertFalse(str_ends_with($p, '/a/' . $id), "excluded: {$why}");
            }
        }
        self::assertSame($expected, self::ownPaths($page['items'], '/v/f518-'));

        // Keyset: one at a time walks the same set.
        $walked = [];
        $after  = self::FIRST_ID;
        for ($guard = 0; $guard < 50; ++$guard) {
            $one = self::index()->announcementsAfter($after, 1);
            self::assertNotNull($one);
            foreach ($one['items'] as $item) {
                $walked[] = $item['path'];
            }
            if ($one['next_after'] === null) {
                break;
            }
            $after = $one['next_after'];
        }
        self::assertSame($expected, array_values(array_filter($walked, static fn (string $p): bool => str_starts_with($p, '/v/f518-'))));
    }

    public function testWithTheFeatureOffNoAnnouncementIsListed(): void
    {
        $GLOBALS['__bcc_test_options'][\BCC\Trust\Core\Announcements\AnnouncementFeature::OPTION] = '0';

        self::assertSame(
            ['items' => [], 'next_after' => null],
            self::index()->announcementsAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX)
        );
    }

    /**
     * A public date belongs to a published text: an announcement carries
     * `updated_at`, the later of its GMT date and GMT modified time, in ISO
     * 8601 UTC. Members, pages and groups carry their path and nothing else.
     */
    public function testOnlyAnnouncementsCarryUpdatedAt(): void
    {
        global $wpdb;
        $GLOBALS['__bcc_test_options'][\BCC\Trust\Core\Announcements\AnnouncementFeature::OPTION] = '1';

        foreach ([951851 => ['2026-02-01 00:00:00', '2026-02-03 04:05:06'], 951871 => ['2026-02-05 00:00:00', '2026-02-02 00:00:00']] as $id => [$date, $modified]) {
            self::assertNotFalse($wpdb->update($wpdb->posts, ['post_date_gmt' => $date, 'post_modified_gmt' => $modified], ['ID' => $id]), $wpdb->last_error);
        }
        self::assertNotFalse($wpdb->update($wpdb->posts, ['post_modified_gmt' => '2026-03-01 10:00:00'], ['ID' => 951881]), $wpdb->last_error);

        $index = self::index();
        $byPath = static function (?array $page): array {
            self::assertNotNull($page);
            $out = [];
            foreach ($page['items'] as $item) {
                $out[$item['path']] = $item;
            }

            return $out;
        };

        $anns = $byPath($index->announcementsAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX));
        self::assertSame('2026-03-01T10:00:00Z', $anns['/v/f518-val/a/951881']['updated_at'] ?? null);
        self::assertSame('2026-01-01T00:00:00Z', $anns['/v/f518-val/a/951882']['updated_at'] ?? null, 'never modified: the date');

        $sections = [
            'members' => $index->membersAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX),
            'pages'   => $index->pagesAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX),
            'groups'  => $index->groupsAfter(self::FIRST_ID, 1000),
        ];
        foreach ($sections as $section => $page) {
            self::assertNotEmpty($page['items'] ?? [], $section);
            foreach ($page['items'] as $item) {
                self::assertSame(['path'], array_keys($item), $section);
            }
        }
    }

    /** Saving a page or a group, with another author even, changes nothing in the index. */
    public function testSavingAPageOrAGroupChangesNothingInTheIndex(): void
    {
        global $wpdb;
        $GLOBALS['__bcc_test_options'][\BCC\Trust\Core\Announcements\AnnouncementFeature::OPTION] = '1';

        $read = static function (): array {
            $index = self::index();

            return [
                'members'       => $index->membersAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX),
                'pages'         => $index->pagesAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX),
                'groups'        => $index->groupsAfter(self::FIRST_ID, 1000),
                'announcements' => $index->announcementsAfter(self::FIRST_ID, PublicIndexRepository::PAGE_MAX),
            ];
        };

        $before = $read();
        foreach ($before as $section => $page) {
            self::assertNotEmpty($page['items'] ?? [], $section);
        }

        foreach ([951851, 951871] as $id) {
            self::assertSame(1, $wpdb->update($wpdb->posts, ['post_author' => self::ANN_AUTHOR, 'post_modified_gmt' => '2026-04-05 06:07:08'], ['ID' => $id]), $wpdb->last_error);
        }

        self::assertSame($before, $read());
    }

    // ── helpers ────────────────────────────────────────────────────────

    /**
     * @param list<array{path: string}> $items
     */
    private function assertPostPaths(string $postType, array $items): void
    {
        $paths = array_column($items, 'path');
        $own   = array_values(array_filter($paths, static fn (string $p): bool => str_contains($p, '/f518-')));

        $expected = [];
        foreach (self::posts() as [$type, , , , , $path]) {
            if ($type === $postType && $path !== null) {
                $expected[] = $path;
            }
        }
        self::assertSame($expected, $own);

        foreach (self::posts() as [$type, , $slug, , , $path, $why]) {
            if ($type === $postType && $path === null && $slug !== '') {
                foreach ($paths as $p) {
                    self::assertFalse(str_ends_with($p, '/' . $slug), "excluded: {$why}");
                }
            }
        }
    }

    /**
     * @param list<array{path: string}> $items
     * @return list<string>
     */
    private static function ownPaths(array $items, string $prefix): array
    {
        return array_values(array_filter(
            array_column($items, 'path'),
            static fn (string $p): bool => str_starts_with($p, $prefix)
        ));
    }

    private function seed(): void
    {
        global $wpdb;
        $p = $wpdb->prefix;

        foreach (self::members() as $id => [$handle, $peepso, $suspended, $meta]) {
            self::assertNotFalse($wpdb->insert($wpdb->users, [
                'ID' => $id, 'user_login' => 'f518_' . $id, 'user_email' => $id . '@example.test', 'display_name' => 'F518 ' . $id,
            ]), $wpdb->last_error);
            if ($handle !== null) {
                self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => 'bcc_handle', 'meta_value' => $handle]), $wpdb->last_error);
            }
            foreach ($meta as [$key, $value]) {
                self::assertNotFalse($wpdb->insert($wpdb->usermeta, ['user_id' => $id, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
            }
            if ($peepso !== null) {
                self::assertNotFalse($wpdb->insert($p . 'peepso_users', [
                    'usr_id' => $id, 'usr_role' => $peepso[0], 'usr_profile_acc' => $peepso[1],
                ]), $wpdb->last_error);
            }
            if ($suspended !== null) {
                self::assertNotFalse($wpdb->insert($p . 'bcc_trust_user_info', [
                    'user_id' => $id, 'user_login' => 'f518_' . $id, 'user_email' => $id . '@example.test',
                    'display_name' => 'F518 ' . $id, 'is_suspended' => $suspended,
                ]), $wpdb->last_error);
            }
        }

        foreach (self::posts() as $id => [$type, $status, $slug, $privacy, $meta]) {
            self::assertNotFalse($wpdb->insert($wpdb->posts, [
                'ID' => $id, 'post_type' => $type, 'post_status' => $status, 'post_name' => $slug, 'post_title' => 'F518 ' . $id,
            ]), $wpdb->last_error);
            $privacyKey = $type === 'peepso-page' ? 'peepso_page_privacy' : 'peepso_group_privacy';
            // Every page fixture but QUIET_PAGE carries one review, so the
            // "nothing here yet" rule keeps none of the others out: their
            // exclusions are for their own reasons. That rule has its own
            // suite (ValidatorSeoFactsIntegrationTest).
            if ($type === 'peepso-page' && $id !== self::QUIET_PAGE) {
                self::assertNotFalse($wpdb->insert(\BCC\Trust\Core\Database\TableRegistry::pageReadModel(), [
                    'page_id' => $id, 'trust_score' => 50.0, 'vote_count' => 1,
                ]), $wpdb->last_error);
            }
            foreach ($privacy as $value) {
                self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $privacyKey, 'meta_value' => $value]), $wpdb->last_error);
            }
            foreach ($meta as [$key, $value]) {
                self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
            }
        }

        $postType = \BCC\Trust\Core\Announcements\AnnouncementPostType::POST_TYPE;
        foreach (self::announcements() as $id => [$parent, $status, $authorized, $meta, $dateGmt]) {
            self::assertNotFalse($wpdb->insert($wpdb->posts, [
                'ID' => $id, 'post_type' => $postType, 'post_status' => $status, 'post_name' => 'f518-ann-' . $id,
                'post_title' => 'F518 ' . $id, 'post_parent' => $parent, 'post_author' => self::ANN_AUTHOR,
                'post_date_gmt' => $dateGmt, 'post_modified_gmt' => $dateGmt,
            ]), $wpdb->last_error);
            if ($authorized) {
                $meta[] = [\BCC\Trust\Core\Announcements\AnnouncementVisibility::META_AUTHORIZED_AT, '2026-01-01 00:00:00'];
                $meta[] = [\BCC\Trust\Core\Announcements\AnnouncementVisibility::META_AUTHORIZED_USER_ID, (string) self::ANN_AUTHOR];
            }
            foreach ($meta as [$key, $value]) {
                self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
            }
        }
    }

    private function removeFixtures(): void
    {
        global $wpdb;
        $p = $wpdb->prefix;

        foreach (array_keys(self::members()) as $id) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->usermeta} WHERE user_id = %d", $id));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->users} WHERE ID = %d", $id));
            $wpdb->query($wpdb->prepare("DELETE FROM {$p}peepso_users WHERE usr_id = %d", $id));
            $wpdb->query($wpdb->prepare("DELETE FROM {$p}bcc_trust_user_info WHERE user_id = %d", $id));
        }
        foreach ([...array_keys(self::posts()), ...array_keys(self::announcements())] as $id) {
            $wpdb->query($wpdb->prepare('DELETE FROM `' . \BCC\Trust\Core\Database\TableRegistry::pageReadModel() . '` WHERE page_id = %d', $id));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id = %d", $id));
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->posts} WHERE ID = %d", $id));
        }
    }

    /**
     * PeepSo's user table with the three columns the index reads, and the
     * post columns the get_post() stub selects. Created or WIDENED, never
     * narrowed: other suites share these tables.
     */
    private function ensureSchema(): void
    {
        global $wpdb;

        $users = $wpdb->prefix . 'peepso_users';
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $users)) !== $users) {
            self::assertNotFalse($wpdb->query(
                "CREATE TABLE {$users} (
                    usr_id BIGINT UNSIGNED NOT NULL,
                    usr_role VARCHAR(20) NOT NULL DEFAULT 'member',
                    usr_profile_acc TINYINT NOT NULL DEFAULT 10,
                    PRIMARY KEY (usr_id)
                ) DEFAULT CHARSET=utf8mb4"
            ), $wpdb->last_error);
            $this->peepsoUsersWasOurs = true;
        } else {
            $this->addMissingColumns($users, ['usr_role' => "VARCHAR(20) NOT NULL DEFAULT 'member'"]);
        }

        $this->addMissingColumns($wpdb->posts, [
            'post_author'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_excerpt'  => 'TEXT NULL',
            'post_date_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
            // F-678: an announcement's parent page, and `updated_at`.
            'post_parent'       => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
            'post_modified_gmt' => "DATETIME NOT NULL DEFAULT '2000-01-01 00:00:00'",
        ]);

        // The page list reads the read model (a LEFT JOIN, for the page
        // rule behind the card's `indexable` flag), so its table must exist.
        // Created only when missing, as the sibling suites do.
        $readModel = \BCC\Trust\Core\Database\TableRegistry::pageReadModel();
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $readModel)) !== $readModel) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-project.php';
            \bcc_trust_create_page_tables();
        }
    }

    /** @param array<string, string> $wanted column => definition */
    private function addMissingColumns(string $table, array $wanted): void
    {
        global $wpdb;

        $existing = $wpdb->get_col($wpdb->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
            $table
        ));
        $adds = [];
        foreach ($wanted as $column => $definition) {
            if (!in_array($column, $existing, true)) {
                $adds[] = "ADD COLUMN {$column} {$definition}";
            }
        }
        if ($adds !== []) {
            self::assertNotFalse($wpdb->query("ALTER TABLE {$table} " . implode(', ', $adds)), $wpdb->last_error);
        }
    }
}
