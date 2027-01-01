<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Announcements\AnnouncementCapabilityResolver as Caps;
use BCC\Trust\Core\Announcements\AnnouncementPostType;
use BCC\Trust\Core\Announcements\AnnouncementVisibility as Vis;
use BCC\Trust\Core\Exceptions\RepositoryException;
use BCC\Trust\Core\Repositories\AnnouncementRepository;
use BCC\Trust\Core\Support\KeysetCursor as Cursor;
use BCC\Trust\Onchain\Services\ValidatorPageOperatorAuthority as Authority;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoBlocksTableFixture.php';

/**
 * Announcement reads — REAL SQL against a REAL engine.
 *
 * ── ⚠⚠ WHY OWNED FIXTURE TABLES ARE MANDATORY HERE ──────────────────────
 * The harness's shared `wp_posts` is a REDUCED table — `ID, post_title,
 * post_name, post_type, post_status` only, with **no `post_author` and no
 * `post_date_gmt`** (`tests/Integration/bootstrap.php:707`). Two of the
 * three §4.32.1 predicates read exactly those missing columns, so this SQL
 * **cannot be tested against the shared table at all**.
 *
 * And dropping the shared tables is not an option either: an earlier
 * revision of the sibling visibility suite did that and POISONED 57
 * UNRELATED INTEGRATION CASES in the same process. So the repository takes
 * its table names as constructor arguments and this suite owns
 * `wp_bcc_annrepo_*`.
 *
 * ── ⚠⚠⚠ THE THINGS THAT MUST NOT HAPPEN ─────────────────────────────────
 *  1. AN UNAUTHORIZED ROW IS PUBLIC. §4.32.1's predicate 3 — the
 *     publication-authorization marker — is the one that stops a row moved
 *     to `publish` early from going public without the ownership recheck.
 *     Each of the three predicates is removed independently here, on EVERY
 *     public read path.
 *  2. A FAILED QUERY LOOKS LIKE "NO ANNOUNCEMENTS". An empty announcement
 *     bar looks completely normal, so a silent `[]` on error would be
 *     invisible. Every read must throw instead.
 *  3. A KEYSET PAGE SKIPS A ROW. Pinning moves a row to the front
 *     mid-scroll (§4.32.12). Paging must not lose anything — and a dedupe
 *     assertion would pass while a row was lost, so the test compares the
 *     paged set against the whole set.
 *  4. THE OWNER LIST LEAKS. It is the only read that returns unpublished
 *     rows. A non-operator decision, a half-decision, and another
 *     operator's drafts must all come back empty.
 *  5. AN OFFSET SNEAKS IN. `LIMIT/OFFSET` with no unique tiebreak is the
 *     recorded creator-gallery defect (313/313 rows tied), and dedupe
 *     cannot recover a skipped row.
 *  6. A COMMENT COUNT IS INVENTED. It is a real grouped query; an id with
 *     no comments is ABSENT from the map, never a fabricated zero.
 *
 * ⚠ Tagged `mariadb` as well as `integration` because the SQL is
 * engine-sensitive: #324 found a collation mix that ERRORED on MySQL 8 and
 * a strict-mode default rejection that failed only there.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(AnnouncementRepository::class)]
final class AnnouncementRepositoryIntegrationTest extends TestCase
{
    use PeepSoBlocksTableFixture;

    private const POSTS    = 'wp_bcc_annrepo_posts';
    private const META     = 'wp_bcc_annrepo_meta';
    private const COMMENTS = 'wp_bcc_annrepo_comments';

    private const PAGE_ID  = 4471;
    private const OPERATOR = 7;

    /** A second page and a second operator, for the cross-boundary cases. */
    private const OTHER_PAGE_ID  = 5522;
    private const OTHER_OPERATOR = 8;

    private AnnouncementRepository $repo;

    protected function setUp(): void
    {
        global $wpdb;

        foreach ([self::COMMENTS, self::META, self::POSTS] as $t) {
            $wpdb->query('DROP TABLE IF EXISTS `' . $t . '`');
        }

        // ⚠ post_date_gmt has NO DEFAULT. WordPress ships
        // '0000-00-00 00:00:00', which MySQL strict mode REJECTS — the
        // fixture then never creates and every case fails on one engine
        // while passing on the other. Every seed supplies the value.
        $posts = $wpdb->query(
            'CREATE TABLE `' . self::POSTS . '` (
                ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                post_author BIGINT UNSIGNED NOT NULL DEFAULT 0,
                post_parent BIGINT UNSIGNED NOT NULL DEFAULT 0,
                post_date_gmt DATETIME NOT NULL,
                post_modified_gmt DATETIME NOT NULL,
                post_title TEXT NOT NULL,
                post_excerpt TEXT NOT NULL,
                post_content LONGTEXT NOT NULL,
                post_status VARCHAR(20) NOT NULL DEFAULT \'publish\',
                post_type VARCHAR(20) NOT NULL DEFAULT \'post\',
                PRIMARY KEY (ID),
                KEY type_parent (post_type, post_parent, post_status)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );
        // ⚠ $wpdb->query() returns false SILENTLY — without this assertion
        // every case below would run against a missing table and pass
        // vacuously.
        self::assertNotFalse($posts, 'posts fixture: ' . $wpdb->last_error);

        $meta = $wpdb->query(
            'CREATE TABLE `' . self::META . '` (
                meta_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                meta_key VARCHAR(255) DEFAULT NULL,
                meta_value LONGTEXT,
                PRIMARY KEY (meta_id),
                KEY post_key (post_id, meta_key(64))
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );
        self::assertNotFalse($meta, 'meta fixture: ' . $wpdb->last_error);

        $comments = $wpdb->query(
            'CREATE TABLE `' . self::COMMENTS . '` (
                comment_ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                comment_post_ID BIGINT UNSIGNED NOT NULL DEFAULT 0,
                user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                comment_content TEXT NOT NULL,
                comment_approved VARCHAR(20) NOT NULL DEFAULT \'1\',
                comment_type VARCHAR(20) NOT NULL DEFAULT \'comment\',
                PRIMARY KEY (comment_ID),
                KEY post_type (comment_post_ID, comment_type)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );
        self::assertNotFalse($comments, 'comments fixture: ' . $wpdb->last_error);

        $this->repo = new AnnouncementRepository(self::POSTS, self::META, self::COMMENTS);

        // Every public read needs the notice's page to be a published page.
        $this->seedPage(self::PAGE_ID);
        $this->seedPage(self::OTHER_PAGE_ID);
    }

    private function seedPage(int $id, string $status = 'publish', string $type = 'peepso-page'): void
    {
        global $wpdb;

        self::assertNotFalse($wpdb->insert(self::POSTS, [
            'ID'                => $id,
            'post_author'       => self::OPERATOR,
            'post_parent'       => 0,
            'post_date_gmt'     => '2025-01-01 00:00:00',
            'post_modified_gmt' => '2025-01-01 00:00:00',
            'post_title'        => 'page ' . $id,
            'post_excerpt'      => '',
            'post_content'      => '',
            'post_status'       => $status,
            'post_type'         => $type,
        ]), 'seeding page ' . $id . ': ' . $wpdb->last_error);
    }

    /** Change the page row itself; null deletes it. */
    private function setPage(?string $status, string $type = 'peepso-page'): void
    {
        global $wpdb;

        self::assertNotFalse($wpdb->query('DELETE FROM `' . self::POSTS . '` WHERE ID = ' . self::PAGE_ID), $wpdb->last_error);
        if ($status !== null) {
            $this->seedPage(self::PAGE_ID, $status, $type);
        }
    }

    protected function tearDown(): void
    {
        global $wpdb;
        foreach ([self::COMMENTS, self::META, self::POSTS] as $t) {
            $wpdb->query('DROP TABLE IF EXISTS `' . $t . '`');
        }
        $this->removePeepSoBlocksTable();
    }

    /**
     * Seed one announcement. Every knob is independent so each
     * must-not-happen case turns exactly one.
     */
    private function seed(
        string $title,
        string $dateGmt = '2026-01-01 00:00:00',
        string $status = 'publish',
        int $author = self::OPERATOR,
        int $parent = self::PAGE_ID,
        string $postType = AnnouncementPostType::POST_TYPE,
        ?string $authorizedAt = '2026-01-01 00:00:00',
        ?string $authorizedUserId = '7',
        ?string $archivedAt = null,
        ?string $pinnedAt = null,
        ?string $commentsEnabled = '1',
        ?string $publishAt = null,
        ?string $modifiedGmt = null
    ): int {
        global $wpdb;

        self::assertNotFalse($wpdb->insert(self::POSTS, [
            'post_author'       => $author,
            'post_parent'       => $parent,
            'post_date_gmt'     => $dateGmt,
            'post_modified_gmt' => $modifiedGmt ?? $dateGmt,
            'post_title'        => $title,
            'post_excerpt'      => 'summary of ' . $title,
            'post_content'      => 'body of ' . $title,
            'post_status'       => $status,
            'post_type'         => $postType,
        ]), 'seeding ' . $title . ': ' . $wpdb->last_error);

        $id = (int) $wpdb->insert_id;

        foreach ([
            Vis::META_AUTHORIZED_AT                   => $authorizedAt,
            Vis::META_AUTHORIZED_USER_ID              => $authorizedUserId,
            Vis::META_ARCHIVED_AT                     => $archivedAt,
            Vis::META_COMMENTS_ENABLED                => $commentsEnabled,
            AnnouncementRepository::META_PINNED_AT    => $pinnedAt,
            AnnouncementRepository::META_PUBLISH_AT   => $publishAt,
        ] as $key => $value) {
            if ($value === null) {
                continue;
            }
            self::assertNotFalse(
                $wpdb->insert(self::META, ['post_id' => $id, 'meta_key' => $key, 'meta_value' => $value]),
                'seeding meta ' . $key . ': ' . $wpdb->last_error
            );
        }

        return $id;
    }

    /** @return list<string> titles, in the order returned */
    private function titles(array $page): array
    {
        return array_map(
            static fn (object $r): string => (string) $r->post_title,
            $page['rows'] ?? $page
        );
    }

    /** @return array{decision: string, reason: string|null, operator_user_id: int|null} */
    private static function operator(int $id = self::OPERATOR): array
    {
        return ['decision' => Authority::DECISION_OPERATOR, 'reason' => null, 'operator_user_id' => $id];
    }

    // ── 1. The three predicates, independently, on EVERY public read ─────

    public function testAFullyAuthorizedDueRowIsReturnedByEveryPublicRead(): void
    {
        $this->seed('properly published');

        self::assertSame(['properly published'], $this->titles($this->repo->listActive(self::PAGE_ID, 20, null)));
        self::assertSame(['properly published'], $this->titles($this->repo->rotator(self::PAGE_ID)));
    }

    /**
     * ⚠⚠⚠ MUST-NOT-HAPPEN #1. Status is `publish`, the date is long past,
     * and the ONLY thing missing is the authorization marker — both
     * "obvious" predicates are satisfied.
     */
    public function testARowWithNoAuthorizationMarkerIsInvisibleOnEveryPublicRead(): void
    {
        $this->seed('forced to publish', authorizedAt: null, authorizedUserId: null);
        $this->seed('properly published');

        self::assertSame(['properly published'], $this->titles($this->repo->listActive(self::PAGE_ID, 20, null)));
        self::assertSame(['properly published'], $this->titles($this->repo->rotator(self::PAGE_ID)));
        self::assertSame([], $this->titles($this->repo->listArchived(self::PAGE_ID, 20, null)));
    }

    public function testHalfAMarkerAndAMismatchedMarkerBothStayInvisible(): void
    {
        $this->seed('timestamp only', authorizedUserId: null);
        $this->seed('user id only', authorizedAt: null);
        $this->seed('marker for someone else', authorizedUserId: '9');
        $this->seed('marker in the future', authorizedAt: '2099-01-01 00:00:00');
        $this->seed('properly published');

        self::assertSame(['properly published'], $this->titles($this->repo->listActive(self::PAGE_ID, 20, null)));
    }

    public function testADraftOrNotYetDueRowIsInvisibleOnThePublicReads(): void
    {
        $this->seed('a draft', status: 'draft');
        $this->seed('scheduled', status: 'future', dateGmt: '2099-01-01 00:00:00');
        // publish + a future date: status says live, the clock does not.
        $this->seed('published but not due', dateGmt: '2099-01-01 00:00:00');
        $this->seed('properly published');

        self::assertSame(['properly published'], $this->titles($this->repo->listActive(self::PAGE_ID, 20, null)));
    }

    public function testRowsFromAnotherValidatorPageAreNotReturned(): void
    {
        $this->seed('ours');
        $this->seedPage(9999);
        $this->seed('another page', parent: 9999);
        $this->seed('an ordinary post', postType: 'post');

        self::assertSame(['ours'], $this->titles($this->repo->listActive(self::PAGE_ID, 20, null)));
    }

    // ── 1b. hasActive() — backs Card.announcements.has_any ───────────

    /**
     * `has_any` only earns its place if it agrees with the rotator, because
     * the rotator is what the bar renders. These assert the agreement in
     * both directions rather than asserting the boolean alone — a true that
     * the bar then contradicts would reserve a strip for nothing.
     */
    public function testHasActiveIsTrueExactlyWhenTheRotatorHasSomethingToShow(): void
    {
        self::assertFalse($this->repo->hasActive(self::PAGE_ID), 'nothing seeded yet');
        self::assertSame([], $this->titles($this->repo->rotator(self::PAGE_ID)));

        $this->seed('properly published');

        self::assertTrue($this->repo->hasActive(self::PAGE_ID));
        self::assertSame(['properly published'], $this->titles($this->repo->rotator(self::PAGE_ID)));
    }

    /**
     * ⚠ The one that matters: a row EXISTS, so a naive count or an
     * `EXISTS` over the post type alone would answer true. It is invisible
     * because the authorization marker is absent, and `hasActive()` must
     * agree with the rotator rather than with the table.
     */
    public function testHasActiveIsFalseWhenTheOnlyRowFailsAVisibilityPredicate(): void
    {
        $this->seed('forced to publish', authorizedAt: null, authorizedUserId: null);

        self::assertSame([], $this->titles($this->repo->rotator(self::PAGE_ID)));
        self::assertFalse($this->repo->hasActive(self::PAGE_ID), 'a row the rotator will not show is not "any"');
    }

    /** A draft is the operator's business; the bar has nothing to reserve for it. */
    public function testHasActiveIsFalseForADraftOnly(): void
    {
        $this->seed('still a draft', status: 'draft');

        self::assertFalse($this->repo->hasActive(self::PAGE_ID));
    }

    /**
     * §4.32.6 keeps an archived announcement public, but the BAR shows the
     * active set, so an archived-only page reserves nothing. This is the
     * case a `COUNT(*) WHERE public` would get wrong.
     */
    public function testHasActiveIsFalseWhenEveryVisibleRowIsArchived(): void
    {
        $this->seed('archived early', archivedAt: '2026-04-01 00:00:00');

        self::assertSame([], $this->titles($this->repo->rotator(self::PAGE_ID)));
        self::assertNotSame([], $this->titles($this->repo->listArchived(self::PAGE_ID, 20, null)), 'still public, just archived');
        self::assertFalse($this->repo->hasActive(self::PAGE_ID));
    }

    /** Another page's announcement is not this page's. */
    public function testHasActiveDoesNotLeakAcrossPages(): void
    {
        $this->seed('belongs to another page', parent: self::OTHER_PAGE_ID);

        self::assertFalse($this->repo->hasActive(self::PAGE_ID));
    }

    // ── 2. Ordering and archival (§4.32.6, §4.32.12) ─────────────────────

    public function testTheActiveListIsPinnedFirstThenNewestFirst(): void
    {
        $this->seed('oldest', dateGmt: '2026-01-01 00:00:00');
        $this->seed('newest', dateGmt: '2026-03-01 00:00:00');
        $this->seed('pinned but old', dateGmt: '2026-02-01 00:00:00', pinnedAt: '2026-05-01 00:00:00');

        self::assertSame(
            ['pinned but old', 'newest', 'oldest'],
            $this->titles($this->repo->listActive(self::PAGE_ID, 20, null))
        );
    }

    /** ⚠ An EMPTY pinned meta is not pinned — a cleared pin must not stick. */
    public function testAnEmptyPinnedMetaIsNotPinned(): void
    {
        $this->seed('cleared pin', dateGmt: '2026-01-01 00:00:00', pinnedAt: '');
        $this->seed('newest', dateGmt: '2026-03-01 00:00:00');

        self::assertSame(['newest', 'cleared pin'], $this->titles($this->repo->listActive(self::PAGE_ID, 20, null)));
    }

    /**
     * §4.32.6: archival is a public record, not a deletion. An archived
     * announcement must be absent from the active list AND present in the
     * archived list — the two must partition the public set exactly.
     */
    public function testTheArchivalFiltersPartitionThePublicSetExactly(): void
    {
        $this->seed('archived early', archivedAt: '2026-04-01 00:00:00');
        $this->seed('archived late', archivedAt: '2026-06-01 00:00:00');
        $this->seed('active one');
        $this->seed('active two', dateGmt: '2026-02-01 00:00:00');

        $active   = $this->titles($this->repo->listActive(self::PAGE_ID, 20, null));
        $archived = $this->titles($this->repo->listArchived(self::PAGE_ID, 20, null));

        self::assertSame(['active two', 'active one'], $active);
        // Newest archived_at first — a DIFFERENT column from the active list.
        self::assertSame(['archived late', 'archived early'], $archived);

        self::assertSame([], array_intersect($active, $archived));
        self::assertCount(4, array_merge($active, $archived));
    }

    public function testTheRotatorIsCappedAtFiveAndPinnedFirst(): void
    {
        for ($i = 1; $i <= 8; $i++) {
            $this->seed('ann ' . $i, dateGmt: sprintf('2026-01-%02d 00:00:00', $i));
        }
        $this->seed('pinned', dateGmt: '2026-01-01 00:00:00', pinnedAt: '2026-05-01 00:00:00');

        $rows = $this->repo->rotator(self::PAGE_ID);

        self::assertCount(AnnouncementRepository::ROTATOR_CAP, $rows);
        self::assertSame('pinned', (string) $rows[0]->post_title);
    }

    // ── 3. Keyset paging — MUST-NOT-HAPPEN #3 and #5 ─────────────────────

    /**
     * ⚠⚠ Walk every page and compare the UNION against the whole set. A
     * dedupe assertion would pass while a row was lost; only set equality
     * catches a skip.
     */
    public function testWalkingEveryPageReturnsEachRowExactlyOnce(): void
    {
        $expected = [];
        for ($i = 1; $i <= 11; $i++) {
            $title      = 'ann ' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $expected[] = $title;
            $this->seed($title, dateGmt: sprintf('2026-01-%02d 00:00:00', $i));
        }

        $seen   = [];
        $cursor = null;
        $guard  = 0;

        do {
            $page = $this->repo->listActive(self::PAGE_ID, 3, $cursor);
            foreach ($this->titles($page) as $t) {
                $seen[] = $t;
            }

            $cursor = null;
            if ($page['has_more']) {
                $last   = $page['rows'][count($page['rows']) - 1];
                $cursor = Cursor::encode(
                    Cursor::SURFACE_ANNOUNCEMENTS_ACTIVE,
                    '0|' . (string) $last->post_date_gmt,
                    (int) $last->ID
                );
            }
            self::assertLessThan(20, ++$guard, 'paging must terminate');
        } while ($cursor !== null);

        sort($expected);
        $sorted = $seen;
        sort($sorted);

        self::assertSame($expected, $sorted, 'every row exactly once — no skips, no repeats');
        self::assertCount(count($seen), array_unique($seen), 'and no duplicates');
    }

    /**
     * ⚠⚠ MUST-NOT-HAPPEN #3 in its sharpest form: pin a row BETWEEN page 1
     * and page 2. Pinning moves it to the front of an order the reader has
     * already passed, so a reader must not LOSE a row they had not seen.
     */
    public function testPinningBetweenPagesDoesNotSkipAnUnseenRow(): void
    {
        $ids = [];
        for ($i = 1; $i <= 6; $i++) {
            $ids[$i] = $this->seed('ann ' . $i, dateGmt: sprintf('2026-01-%02d 00:00:00', $i));
        }

        $first = $this->repo->listActive(self::PAGE_ID, 3, null);
        self::assertTrue($first['has_more']);
        $seen = $this->titles($first);

        // Pin a row the reader has NOT yet seen (ann 1 is oldest ⇒ last).
        global $wpdb;
        $wpdb->insert(self::META, [
            'post_id'    => $ids[1],
            'meta_key'   => AnnouncementRepository::META_PINNED_AT,
            'meta_value' => '2026-05-01 00:00:00',
        ]);

        $last   = $first['rows'][count($first['rows']) - 1];
        $cursor = Cursor::encode(
            Cursor::SURFACE_ANNOUNCEMENTS_ACTIVE,
            '0|' . (string) $last->post_date_gmt,
            (int) $last->ID
        );
        $second = $this->repo->listActive(self::PAGE_ID, 3, $cursor);

        $all = array_merge($seen, $this->titles($second));

        // 'ann 1' jumped to the front, so page 2 no longer contains it —
        // which is the documented cost of an operator-mutable order. What
        // must NOT happen is losing a row that was never pinned.
        foreach (['ann 2', 'ann 3', 'ann 4', 'ann 5', 'ann 6'] as $unmoved) {
            self::assertContains($unmoved, $all, $unmoved . ' must not be skipped');
        }
    }

    /** `limit + 1` over-fetch: has_more must be exact at the boundary. */
    public function testHasMoreIsExactAtThePageBoundary(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->seed('ann ' . $i, dateGmt: sprintf('2026-01-%02d 00:00:00', $i));
        }

        $exact = $this->repo->listActive(self::PAGE_ID, 3, null);
        self::assertCount(3, $exact['rows']);
        self::assertFalse($exact['has_more'], 'an exact-boundary page must NOT claim more');

        $short = $this->repo->listActive(self::PAGE_ID, 2, null);
        self::assertCount(2, $short['rows']);
        self::assertTrue($short['has_more']);
    }

    public function testTheLimitIsClampedToTheContractMaximum(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $this->seed('ann ' . $i, dateGmt: '2026-01-01 00:00:00');
        }

        self::assertCount(AnnouncementRepository::LIMIT_MAX, $this->repo->listActive(self::PAGE_ID, 999, null)['rows']);
        self::assertCount(
            AnnouncementRepository::LIMIT_DEFAULT,
            $this->repo->listActive(self::PAGE_ID, 0, null)['rows'],
            'a non-positive limit takes the default, not everything'
        );
    }

    // ── 4. The owner read — MUST-NOT-HAPPEN #4 ───────────────────────────

    public function testTheOwnerListReturnsDraftsAndScheduledRowsForTheOperator(): void
    {
        $this->seed('a draft', status: 'draft', authorizedAt: null, authorizedUserId: null);
        $this->seed(
            'scheduled',
            status: 'future',
            dateGmt: '2099-01-01 00:00:00',
            authorizedAt: null,
            authorizedUserId: null,
            publishAt: '2099-01-01 00:00:00'
        );
        $this->seed('published');

        $drafts = $this->repo->listForOwner(
            self::PAGE_ID,
            self::operator(),
            [Caps::STATUS_DRAFT],
            20,
            null
        );
        self::assertSame(['a draft'], $this->titles($drafts));

        $both = $this->repo->listForOwner(
            self::PAGE_ID,
            self::operator(),
            [Caps::STATUS_DRAFT, Caps::STATUS_SCHEDULED],
            20,
            null
        );
        self::assertCount(2, $both['rows']);
    }

    /** ⚠ MUST-NOT-HAPPEN #4 — every non-operator shape returns empty. */
    public function testTheOwnerListIsEmptyForEveryNonOperatorDecision(): void
    {
        $this->seed('a draft', status: 'draft', authorizedAt: null, authorizedUserId: null);

        $denials = [
            'denied'            => ['decision' => Authority::DECISION_DENIED, 'reason' => Authority::REASON_NOT_CLAIMER, 'operator_user_id' => null],
            'ambiguous'         => ['decision' => Authority::DECISION_DENIED, 'reason' => Authority::REASON_CLAIM_AMBIGUOUS, 'operator_user_id' => null],
            'empty'             => [],
            'bool decision'     => ['decision' => true, 'operator_user_id' => self::OPERATOR],
            'operator, no id'   => ['decision' => Authority::DECISION_OPERATOR, 'reason' => null, 'operator_user_id' => null],
            'operator, zero id' => ['decision' => Authority::DECISION_OPERATOR, 'reason' => null, 'operator_user_id' => 0],
        ];

        foreach ($denials as $label => $decision) {
            /** @phpstan-ignore-next-line deliberately hostile shapes */
            $page = $this->repo->listForOwner(self::PAGE_ID, $decision, [Caps::STATUS_DRAFT], 20, null);
            self::assertSame([], $this->titles($page), $label . ' must return nothing');
        }
    }

    /**
     * ⚠ Even a VALID operator decision must not read another operator's
     * drafts — the repository binds `post_author` to the resolved operator
     * as a consistency check on the row.
     */
    public function testAnOperatorCannotReadAnotherOperatorsDrafts(): void
    {
        $this->seed('mine', status: 'draft', author: self::OPERATOR, authorizedAt: null, authorizedUserId: null);
        $this->seed('theirs', status: 'draft', author: 99, authorizedAt: null, authorizedUserId: null);

        $page = $this->repo->listForOwner(self::PAGE_ID, self::operator(), [Caps::STATUS_DRAFT], 20, null);

        self::assertSame(['mine'], $this->titles($page));
    }

    /**
     * An unrecognised status, or none at all, returns nothing rather than
     * everything — a filter that falls open is worse than one that refuses.
     *
     * ⚠ `blocked` and `published` USED TO BE IN THIS LIST, and the docblock
     * above it still claimed `blocked` was refused long after
     * `ownerStatuses()` began accepting it. The assertion kept passing for a
     * reason the comment did not describe: no seeded row carried arm C's
     * marker, so the blocked filter matched nothing. Both statuses are now
     * supported and have their own cases.
     */
    public function testTheOwnerListReturnsNothingForAnUnsupportedStatusSet(): void
    {
        $this->seed('a draft', status: 'draft', authorizedAt: null, authorizedUserId: null);
        $this->seed('published');

        foreach ([['nonsense'], []] as $statuses) {
            $page = $this->repo->listForOwner(self::PAGE_ID, self::operator(), $statuses, 20, null);
            self::assertSame([], $this->titles($page), 'unsupported status set must return nothing');
        }
    }

    /**
     * ⚠⚠ THE CASE THE WHOLE CHANGE EXISTS FOR, AND THE ONE THAT CATCHES THE
     * TRAP IN IT.
     *
     * `?status=published` must return the PUBLISHED row. Before this change
     * `wpStatusFor()` fell through to `'draft'` for every status it did not
     * recognise, so widening the accepted list alone would have composed
     * `p.post_status = 'draft'` and answered with the DRAFT — a wrong page
     * that looks right, and one a test asserting merely "non-empty" would
     * have waved straight through. Hence exact titles, with a draft present
     * to be wrongly returned.
     */
    public function testTheOwnerListReturnsPublishedRowsAndNotDrafts(): void
    {
        $this->seed('a draft', status: 'draft', authorizedAt: null, authorizedUserId: null);
        $this->seed('live on the billboard');

        $page = $this->repo->listForOwner(
            self::PAGE_ID,
            self::operator(),
            [Caps::STATUS_PUBLISHED],
            20,
            null
        );

        self::assertSame(['live on the billboard'], $this->titles($page));
    }

    /**
     * The default is UNCHANGED. §4.32.4 documents `['draft', 'scheduled']`,
     * and that is what every caller which does not send the parameter
     * receives — so adding a value to the vocabulary must not change the
     * meaning of a request nobody edited.
     */
    public function testThePublishedStatusIsOptInAndNotPartOfTheDefault(): void
    {
        $this->seed('a draft', status: 'draft', authorizedAt: null, authorizedUserId: null);
        $this->seed('live on the billboard');

        $page = $this->repo->listForOwner(
            self::PAGE_ID,
            self::operator(),
            [Caps::STATUS_DRAFT, Caps::STATUS_SCHEDULED],
            20,
            null
        );

        self::assertSame(['a draft'], $this->titles($page));
    }

    public function testTheOwnerListOrdersByEffectiveDateNewestFirst(): void
    {
        $this->seed(
            'scheduled soon',
            status: 'future',
            dateGmt: '2099-01-01 00:00:00',
            authorizedAt: null,
            authorizedUserId: null,
            publishAt: '2026-02-01 00:00:00'
        );
        $this->seed(
            'draft modified later',
            status: 'draft',
            dateGmt: '2026-01-01 00:00:00',
            authorizedAt: null,
            authorizedUserId: null,
            modifiedGmt: '2026-03-01 00:00:00'
        );

        $page = $this->repo->listForOwner(
            self::PAGE_ID,
            self::operator(),
            [Caps::STATUS_DRAFT, Caps::STATUS_SCHEDULED],
            20,
            null
        );

        self::assertSame(['draft modified later', 'scheduled soon'], $this->titles($page));
    }

    // ── 5. Comment counts — MUST-NOT-HAPPEN #6 ───────────────────────────

    public function testCommentCountsAreGroupedAndOmitIdsWithNoComments(): void
    {
        global $wpdb;

        $a = $this->seed('has comments');
        $b = $this->seed('has none');

        foreach (['1', '1', '0'] as $approved) {
            $wpdb->insert(self::COMMENTS, [
                'comment_post_ID'  => $a,
                'comment_content'  => 'x',
                'comment_approved' => $approved,
                'comment_type'     => AnnouncementPostType::COMMENT_TYPE,
            ]);
        }
        // Wrong type, and spam — neither counts.
        $wpdb->insert(self::COMMENTS, [
            'comment_post_ID' => $a, 'comment_content' => 'x',
            'comment_approved' => '1', 'comment_type' => 'comment',
        ]);
        $wpdb->insert(self::COMMENTS, [
            'comment_post_ID' => $a, 'comment_content' => 'x',
            'comment_approved' => 'spam', 'comment_type' => AnnouncementPostType::COMMENT_TYPE,
        ]);

        $counts = $this->repo->commentCountsFor([$a, $b], 0);

        self::assertSame(3, $counts[$a] ?? null, 'approved + pending (tombstone-bearing) only');
        self::assertArrayNotHasKey($b, $counts, 'an id with no comments is ABSENT, never a fabricated zero');
    }

    /** The count is what the reader's thread shows: blocks count both ways, tombstones too. */
    public function testCommentCountsLeaveOutTheReadersBlockedMembers(): void
    {
        global $wpdb;
        [$reader, $blocked, $blocker, $other] = [979401, 979402, 979403, 979404];
        $this->ensurePeepSoBlocksTable();
        $this->seedBlock($reader, $blocked);
        $this->seedBlock($blocker, $reader);
        $this->seedBlock(979405, $other); // someone else's

        $a = $this->seed('mixed');
        $b = $this->seed('only a blocked member');
        foreach ([[$a, $other, '1'], [$a, $blocked, '1'], [$a, $blocker, '0'], [$a, $reader, '1'], [$b, $blocked, '1']] as [$on, $author, $approved]) {
            self::assertNotFalse($wpdb->insert(self::COMMENTS, [
                'comment_post_ID' => $on, 'user_id' => $author, 'comment_content' => 'x',
                'comment_approved' => $approved, 'comment_type' => AnnouncementPostType::COMMENT_TYPE,
            ]), $wpdb->last_error);
        }

        $wpdb->resetQueryCount();
        self::assertSame([$a => 2], $this->repo->commentCountsFor([$a, $b], $reader), 'and none left is an absent id');
        self::assertSame(1, $wpdb->queryCount);
        self::assertSame([$a => 4, $b => 1], $this->repo->commentCountsFor([$a, $b], 0));
        self::assertSame([$a => 4, $b => 1], $this->repo->commentCountsFor([$a, $b], $other));
        self::assertSame([$a => 3, $b => 1], $this->repo->commentCountsFor([$a, $b], $blocked));

        $wpdb->failQueriesMatching = '/peepso_blocks/';
        try {
            $this->repo->commentCountsFor([$a], $reader);
            self::fail('blocks that cannot be read gave a count');
        } catch (RepositoryException) {
            $this->addToAssertionCount(1);
        } finally {
            $wpdb->clearFaultInjection();
        }
    }

    public function testCommentCountsHandleAnEmptyAndHostileIdList(): void
    {
        self::assertSame([], $this->repo->commentCountsFor([], 0));
        self::assertSame([], $this->repo->commentCountsFor([0, -1], 0));
    }

    // ── 6. Fail-closed — MUST-NOT-HAPPEN #2 ──────────────────────────────

    /**
     * ⚠⚠⚠ An errored read must THROW, never return `[]`. An empty
     * announcement bar looks completely normal, so a silent empty on error
     * would be invisible — a validator's official notices missing from
     * their own page with nothing to show why.
     *
     * Injected by dropping the posts table mid-test, which is the cheapest
     * real failure the engine will produce.
     */
    public function testAFailedReadThrowsRatherThanLookingLikeNoAnnouncements(): void
    {
        global $wpdb;

        $this->seed('present');
        self::assertCount(1, $this->repo->listActive(self::PAGE_ID, 20, null)['rows']);

        $wpdb->query('DROP TABLE `' . self::POSTS . '`');

        $threw = false;
        try {
            $this->repo->listActive(self::PAGE_ID, 20, null);
        } catch (RepositoryException) {
            $threw = true;
        }

        self::assertTrue($threw, 'a failed read must not present as an empty list');
    }

    public function testAFailedCommentCountAlsoThrows(): void
    {
        global $wpdb;

        $a = $this->seed('present');
        self::assertSame([], $this->repo->commentCountsFor([$a], 0));

        $wpdb->query('DROP TABLE `' . self::COMMENTS . '`');

        $threw = false;
        try {
            $this->repo->commentCountsFor([$a], 0);
        } catch (RepositoryException) {
            $threw = true;
        }

        self::assertTrue($threw);
    }

    // ── 6a. The page rule: a notice is shown only while its page is ─────

    /**
     * An offline, trashed or deleted page takes its notices with it on every
     * public read, the archive and the feed's page lookup included, and they
     * are back with the page. The notice rows themselves are never touched.
     */
    #[DataProvider('pagesThatAreNotOnline')]
    public function testAPageThatIsNotOnlineHidesItsNoticesUntilItIsBack(?string $status, string $type): void
    {
        $active   = $this->seed('active');
        $archived = $this->seed('archived', archivedAt: '2026-02-01 00:00:00');
        $other    = $this->seed('on another page', parent: self::OTHER_PAGE_ID);

        $everyRead = fn (): array => [
            'active'   => $this->titles($this->repo->listActive(self::PAGE_ID, 20, null)),
            'archived' => $this->titles($this->repo->listArchived(self::PAGE_ID, 20, null)),
            'rotator'  => $this->titles($this->repo->rotator(self::PAGE_ID)),
            'any'      => $this->repo->hasActive(self::PAGE_ID),
            'one'      => $this->repo->findPublic(self::PAGE_ID, $active) !== null,
            'old one'  => $this->repo->findPublic(self::PAGE_ID, $archived) !== null,
            'feed'     => $this->repo->pageIdsFor([$active, $archived, $other]),
        ];
        $online = [
            'active'   => ['active'],
            'archived' => ['archived'],
            'rotator'  => ['active'],
            'any'      => true,
            'one'      => true,
            'old one'  => true,
            'feed'     => [$active => self::PAGE_ID, $archived => self::PAGE_ID, $other => self::OTHER_PAGE_ID],
        ];
        self::assertEquals($online, $everyRead(), 'the page is online');

        $this->setPage($status, $type);

        self::assertSame([
            'active'   => [],
            'archived' => [],
            'rotator'  => [],
            'any'      => false,
            'one'      => false,
            'old one'  => false,
            'feed'     => [$other => self::OTHER_PAGE_ID],
        ], $everyRead(), 'only the other page is left');

        // The writer still finds both, and the owner read has no page rule.
        self::assertNotNull($this->repo->findPublishedEvenOffline(self::PAGE_ID, $active));
        self::assertNotNull($this->repo->findPublishedEvenOffline(self::PAGE_ID, $archived));
        self::assertNotNull($this->repo->findForOwner(self::PAGE_ID, self::operator(), $active));

        $this->setPage('publish');
        self::assertEquals($online, $everyRead(), 'back with the page');
    }

    /** @return iterable<string, array{string|null, string}> */
    public static function pagesThatAreNotOnline(): iterable
    {
        yield 'taken offline (draft)' => ['draft', 'peepso-page'];
        yield 'pending'               => ['pending', 'peepso-page'];
        yield 'private'               => ['private', 'peepso-page'];
        yield 'in the trash'          => ['trash', 'peepso-page'];
        yield 'deleted'               => [null, 'peepso-page'];
        yield 'not a page at all'     => ['publish', 'post'];
    }

    // ── 6b. The SINGLE-ROW finders — a separate SQL composition ──────────

    /**
     * ⚠⚠ `findPublic()` and `findForOwner()` share NO SQL with the list
     * methods — they are their own `WHERE` built in `findOne()`. So none of
     * the predicate coverage above transfers to them, and the route that
     * depends on them most is the one with the strongest rule: §4.32.4's
     * "404 to non-owners, never 403" is carried entirely by `findPublic()`
     * returning null for a row that exists but is not public.
     *
     * A list method that leaked would show an extra row in a collection
     * someone might notice. A finder that leaked would serve a draft at a
     * guessable URL.
     */
    public function testFindPublicReturnsAFullyAuthorizedDueRow(): void
    {
        $id  = $this->seed('public row');
        $row = $this->repo->findPublic(self::PAGE_ID, $id);

        self::assertNotNull($row);
        self::assertSame('public row', (string) $row->post_title);
        self::assertSame($id, (int) $row->ID);
    }

    /**
     * Each §4.32.1 predicate removed independently. The marker cases are
     * the ones with teeth: predicate 3 is what stops a row moved to
     * `publish` by any other path from going public without the ownership
     * recheck.
     *
     * @param array<string, string|null> $overrides
     */
    #[DataProvider('nonPublicRowShapes')]
    public function testFindPublicRefusesEveryNonPublicShape(string $label, array $overrides): void
    {
        $id = $this->seed(
            $label,
            $overrides['dateGmt'] ?? '2026-01-01 00:00:00',
            $overrides['status'] ?? 'publish',
            self::OPERATOR,
            self::PAGE_ID,
            AnnouncementPostType::POST_TYPE,
            array_key_exists('authorizedAt', $overrides) ? $overrides['authorizedAt'] : '2026-01-01 00:00:00',
            array_key_exists('authorizedUserId', $overrides) ? $overrides['authorizedUserId'] : '7'
        );

        self::assertNull(
            $this->repo->findPublic(self::PAGE_ID, $id),
            $label . ' must not be publicly findable'
        );
        self::assertNull(
            $this->repo->findPublishedEvenOffline(self::PAGE_ID, $id),
            $label . ' must not reach the writer as a published notice either'
        );
    }

    /** @return iterable<string, array{string, array<string, string|null>}> */
    public static function nonPublicRowShapes(): iterable
    {
        yield 'draft'                   => ['draft row', ['status' => 'draft']];
        yield 'scheduled (future)'      => ['future row', ['status' => 'future', 'dateGmt' => '2099-01-01 00:00:00']];
        yield 'published but not due'   => ['not due', ['dateGmt' => '2099-01-01 00:00:00']];
        yield 'no marker at all'        => ['no marker', ['authorizedAt' => null, 'authorizedUserId' => null]];
        yield 'marker date only'        => ['half marker', ['authorizedUserId' => null]];
        yield 'marker user only'        => ['other half', ['authorizedAt' => null]];
        yield 'marker dated future'     => ['future marker', ['authorizedAt' => '2099-01-01 00:00:00']];
        yield 'marker names another'    => ['wrong user', ['authorizedUserId' => '8']];
        yield 'marker empty string'     => ['empty marker', ['authorizedAt' => '']];
        yield 'marker user empty'       => ['empty user', ['authorizedUserId' => '']];
        yield 'marker user zero'        => ['zero user', ['authorizedUserId' => '0']];
        yield 'marker user non-numeric' => ['text user', ['authorizedUserId' => 'seven']];
    }

    /** §4.32.6: archival keeps the permalink, so the finder must still resolve it. */
    public function testFindPublicStillResolvesAnArchivedRow(): void
    {
        $id = $this->seed('archived', '2026-01-01 00:00:00', 'publish', self::OPERATOR, self::PAGE_ID,
            AnnouncementPostType::POST_TYPE, '2026-01-01 00:00:00', '7', '2026-02-01 00:00:00');

        $row = $this->repo->findPublic(self::PAGE_ID, $id);
        self::assertNotNull($row, 'an archived announcement keeps its permalink');
    }

    /** ⚠ No cross-page leak: the id alone must not be enough. */
    public function testNeitherFinderCrossesPageBoundaries(): void
    {
        $id = $this->seed('on another page', '2026-01-01 00:00:00', 'publish', self::OPERATOR, self::OTHER_PAGE_ID);

        self::assertNull($this->repo->findPublic(self::PAGE_ID, $id));
        self::assertNull($this->repo->findForOwner(self::PAGE_ID, self::operator(), $id));
        self::assertNull($this->repo->findPublishedEvenOffline(self::PAGE_ID, $id));
        self::assertNotNull($this->repo->findPublic(self::OTHER_PAGE_ID, $id), 'and it IS findable on its own page');
    }

    /**
     * F-307 B2 — the owner reads carry the takedown marker as
     * `moderation_hidden_at`, via a scalar subquery: a DUPLICATED marker must
     * neither multiply the row nor break the page's `limit + 1` over-fetch,
     * and the newest write wins. Every other read still runs (the column is
     * simply NULL there).
     */
    public function testTheOwnerReadsCarryTheTakedownMarkerWithoutMultiplyingRows(): void
    {
        global $wpdb;

        $down = $this->seed('taken down', '2026-01-02 00:00:00');
        $up   = $this->seed('still up', '2026-01-01 00:00:00');
        $blank = $this->seed('blank marker', '2026-01-03 00:00:00');
        foreach ([[$down, '2026-11-12 08:00:00'], [$down, '2026-11-12 09:00:00'], [$blank, '']] as [$id, $v]) {
            self::assertNotFalse($wpdb->insert(self::META, [
                'post_id'    => $id,
                'meta_key'   => Vis::META_MODERATION_HIDDEN_AT,
                'meta_value' => $v,
            ]), $wpdb->last_error);
        }

        $row = $this->repo->findForOwner(self::PAGE_ID, self::operator(), $down);
        self::assertNotNull($row);
        self::assertSame('2026-11-12 09:00:00', $row->moderation_hidden_at, 'the newest marker wins');

        $row = $this->repo->findForOwner(self::PAGE_ID, self::operator(), $up);
        self::assertNotNull($row);
        self::assertNull($row->moderation_hidden_at);

        $row = $this->repo->findForOwner(self::PAGE_ID, self::operator(), $blank);
        self::assertNotNull($row);
        self::assertNull($row->moderation_hidden_at, 'an empty marker reads as NULL');

        $page = $this->repo->listForOwner(self::PAGE_ID, self::operator(), [Caps::STATUS_PUBLISHED], 2, null);
        self::assertSame(['blank marker', 'taken down'], $this->titles($page), 'one row each, no duplicates');
        self::assertTrue($page['has_more'], 'the limit + 1 over-fetch is not inflated by the duplicate marker');

        // The public reads still run and still refuse the taken-down row.
        self::assertNull($this->repo->findPublic(self::PAGE_ID, $down));
        $public = $this->repo->findPublic(self::PAGE_ID, $up);
        self::assertNotNull($public);
        self::assertNull($public->moderation_hidden_at);
    }

    public function testFindForOwnerReturnsTheOperatorsOwnUnpublishedRow(): void
    {
        $draft = $this->seed('my draft', '2026-01-01 00:00:00', 'draft');

        $row = $this->repo->findForOwner(self::PAGE_ID, self::operator(), $draft);
        self::assertNotNull($row);
        self::assertSame('my draft', (string) $row->post_title);
    }

    /** @param array{decision: string, reason: string|null, operator_user_id: int|null} $decision */
    #[DataProvider('nonOperatorDecisions')]
    public function testFindForOwnerRefusesEveryNonOperatorDecision(string $label, array $decision): void
    {
        $draft = $this->seed('someone draft', '2026-01-01 00:00:00', 'draft');

        self::assertNull(
            $this->repo->findForOwner(self::PAGE_ID, $decision, $draft),
            $label . ' must not reach an unpublished row'
        );
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function nonOperatorDecisions(): iterable
    {
        yield 'denied' => ['a denial', ['decision' => 'denied', 'reason' => 'not_claimer', 'operator_user_id' => null]];
        yield 'operator decision with no id' => ['half a decision', ['decision' => Authority::DECISION_OPERATOR, 'reason' => null, 'operator_user_id' => null]];
        yield 'operator decision with id 0'  => ['a zero id', ['decision' => Authority::DECISION_OPERATOR, 'reason' => null, 'operator_user_id' => 0]];
        yield 'empty decision'               => ['an empty array', []];
    }

    /** Another operator's draft on the same page is not the viewer's to read. */
    public function testFindForOwnerRefusesAnotherOperatorsDraft(): void
    {
        $theirs = $this->seed('their draft', '2026-01-01 00:00:00', 'draft', self::OTHER_OPERATOR);

        self::assertNull($this->repo->findForOwner(self::PAGE_ID, self::operator(), $theirs));
        self::assertNotNull(
            $this->repo->findForOwner(self::PAGE_ID, self::operator(self::OTHER_OPERATOR), $theirs),
            'and it IS theirs to read'
        );
    }

    /** @param int $id a value that cannot name a row */
    #[DataProvider('impossibleFinderArguments')]
    public function testBothFindersRefuseImpossibleArgumentsWithoutQuerying(int $pageId, int $annId): void
    {
        self::assertNull($this->repo->findPublic($pageId, $annId));
        self::assertNull($this->repo->findForOwner($pageId, self::operator(), $annId));
    }

    /** @return iterable<string, array{int, int}> */
    public static function impossibleFinderArguments(): iterable
    {
        yield 'zero page'        => [0, 1];
        yield 'zero id'          => [self::PAGE_ID, 0];
        yield 'negative page'    => [-1, 1];
        yield 'negative id'      => [self::PAGE_ID, -1];
        yield 'both impossible'  => [0, 0];
    }

    /**
     * ⚠⚠ MUST-NOT-HAPPEN #2 for the single-row path. `null` is the finder's
     * ORDINARY answer — it is what "not public" looks like — so a failed
     * query that returned null would be indistinguishable from a correct
     * refusal, and the detail route would answer 404 for a database fault.
     * Hence the throw.
     */
    public function testAFailedFinderThrowsRatherThanLookingLikeNotFound(): void
    {
        $id   = $this->seed('present');
        $repo = new AnnouncementRepository(self::POSTS, self::META . '_missing', self::COMMENTS);

        $this->expectException(RepositoryException::class);
        $repo->findPublic(self::PAGE_ID, $id);
    }

    public function testAFailedOwnerFinderAlsoThrows(): void
    {
        $id   = $this->seed('present too', '2026-01-01 00:00:00', 'draft');
        $repo = new AnnouncementRepository(self::POSTS, self::META . '_missing', self::COMMENTS);

        $this->expectException(RepositoryException::class);
        $repo->findForOwner(self::PAGE_ID, self::operator(), $id);
    }

    /**
     * ⚠ A non-announcement post with the same id space must not resolve.
     * The finders bind `post_type`, and without it any post id under the
     * page would be readable through the announcement route.
     */
    public function testNeitherFinderReturnsANonAnnouncementPost(): void
    {
        $alien = $this->seed('an ordinary post', '2026-01-01 00:00:00', 'publish', self::OPERATOR, self::PAGE_ID, 'post');

        self::assertNull($this->repo->findPublic(self::PAGE_ID, $alien));
        self::assertNull($this->repo->findForOwner(self::PAGE_ID, self::operator(), $alien));
    }

    // ── 7. Identifier validation ─────────────────────────────────────────

    /**
     * Table names reach SQL as identifiers and cannot be bound, so they are
     * validated. A caller that threaded a request value through the
     * constructor would otherwise have an injection point.
     */
    public function testANonIdentifierTableNameIsRefused(): void
    {
        foreach (['wp_posts; DROP TABLE x', 'wp posts', '', '1posts', 'wp_posts`'] as $bad) {
            try {
                new AnnouncementRepository($bad, self::META, self::COMMENTS);
                self::fail('table name [' . $bad . '] should have been refused');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
