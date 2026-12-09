<?php
/**
 * PublicIndexRepository — the SQL half of the public index (F-518, the app
 * sitemap): which members, pages, announcements and blog posts a signed-out
 * visitor may see listed.
 *
 * Every read here answers for an ANONYMOUS viewer, whoever is signed in.
 * Nothing reads the current user, so a signed-in or admin request can never
 * widen what the public index lists.
 *
 * ⚠⚠ READ THROUGH bcc-core's ProbesReads, NEVER get_col() / get_results().
 * A failed read must be told apart from an empty one: an index that read a
 * failure as "nobody is suspended" or "no page is secret" would advertise
 * exactly the members and pages it must not. Every method answers null when
 * its read cannot be trusted, and the caller fails closed (lists nothing).
 *
 * The member predicate is built ONCE ({@see memberWhereSql()}) and used both
 * for the keyset list and for the single-member check behind the profile's
 * `indexable` flag, so the sitemap and the page's robots tag cannot disagree.
 * The handle is usermeta, read afterwards by
 * {@see \BCC\Trust\Core\Services\PublicProfileIndex} through bcc-core's
 * UserMetaRepository. (It used to read three moderation flags there too;
 * F-582 retired them, and suspension was never among them — that is this
 * class's own listing clause.)
 *
 * @package BCC\Trust\Core\Repositories
 */

namespace BCC\Trust\Core\Repositories;

use BCC\Core\Feed\PostVisibilityLevel;
use BCC\Core\Repositories\PeepSoPageRepository;
use BCC\Core\Repositories\ProbesReads;
use BCC\Trust\Core\Announcements\AnnouncementPostType;
use BCC\Trust\Core\Announcements\AnnouncementVisibility;
use BCC\Trust\Core\Database\TableRegistry;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type PublicPageRow array{id: int, slug: string, page_type: string, updated_gmt: string}
 * @phpstan-type PublicAnnouncementRow array{id: int, page_slug: string, updated_gmt: string}
 * @phpstan-type PublicBlogRow array{id: int, code: string, author_id: int, updated_gmt: string}
 */
final class PublicIndexRepository
{
    use ProbesReads;

    /** Largest page any keyset read here answers. */
    public const PAGE_MAX = 1000;

    /**
     * PeepSo roles that never appear in a public listing: awaiting email
     * validation ('register'), awaiting admin approval ('verified', PeepSo's
     * own name for it) and banned ('ban'). The same set PeepSo's own user
     * search excludes (peepso/classes/usersearch.php).
     */
    public const UNLISTED_ROLES = ['register', 'verified', 'ban'];

    /**
     * The highest `usr_profile_acc` an anonymous viewer may read. ProfileAccess
     * snaps a raw value to the nearest STRICTER rung before PeepSo's gate, and
     * only the `<= 10` rung (0, 10 and the −1 force-public value) passes for a
     * signed-out viewer. 20 (members), 30 (friends) and 40 (owner) do not.
     */
    private const PUBLIC_PROFILE_ACC_MAX = 10;

    private const PAGE_POST_TYPE = 'peepso-page';
    private const POST_STATUS    = 'publish';
    private const META_PAGE_TYPE = '_bcc_page_type';

    /** The `_bcc_page_type` whose pages live at /v/{slug}, the only ones with announcements. */
    private const VALIDATOR_PAGE_TYPE = 'validator';

    /**
     * Largest page the blogs section reads (F-680). Smaller than PAGE_MAX
     * because every candidate then costs a permalink check; keyset paging
     * carries the rest to the next page.
     */
    public const BLOGS_PAGE_MAX = 200;

    /** The module a member's blog post is written under (PeepSoActivityWriter's `blog`, 204). */
    private const BLOG_MODULE = 'blog';

    /** The post type behind a blog activity (PeepSoStatusWriter::createSelfBlogPost). */
    private const BLOG_POST_TYPE = 'peepso-post';

    private const ACTIVITIES_TABLE = 'peepso_activities';

    public function __construct(private readonly UserInfoRepository $userInfo)
    {
    }

    /**
     * Member ids after `$afterId`, ascending, that pass the SQL half of the
     * public predicate. At most `$limit`.
     *
     * @param bool $withLegacyOptOut also honour the legacy listing opt-out: PrivacySettings::legacyOptOutStillRead()
     * @return list<int>|null null = the read failed, or the arguments are out of range
     */
    public function memberIdsAfter(int $afterId, int $limit, bool $withLegacyOptOut): ?array
    {
        if ($afterId < 0 || $limit < 1 || $limit > self::PAGE_MAX) {
            return null;
        }

        global $wpdb;

        [$from, $where] = $this->memberClauses($withLegacyOptOut);

        $rows = self::trustedRows((string) $wpdb->prepare(
            "SELECT {$wpdb->users}.ID AS id
               FROM {$wpdb->users}{$from}
              WHERE {$where}
                AND {$wpdb->users}.ID > %d
              ORDER BY {$wpdb->users}.ID ASC
              LIMIT %d",
            $afterId,
            $limit
        ));
        if ($rows === null) {
            return null;
        }

        $ids = [];
        foreach ($rows as $row) {
            $id = (int) ($row->id ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Does this one member pass the SQL half of the public predicate? The
     * same clauses as {@see memberIdsAfter()}, constrained to one id.
     *
     * @param bool $withLegacyOptOut also honour the legacy listing opt-out: PrivacySettings::legacyOptOutStillRead()
     * @return bool|null null = the read failed
     */
    public function memberIsCandidate(int $userId, bool $withLegacyOptOut): ?bool
    {
        if ($userId <= 0) {
            return false;
        }

        global $wpdb;

        [$from, $where] = $this->memberClauses($withLegacyOptOut);

        $rows = self::trustedRows((string) $wpdb->prepare(
            "SELECT {$wpdb->users}.ID AS id
               FROM {$wpdb->users}{$from}
              WHERE {$where}
                AND {$wpdb->users}.ID = %d
              LIMIT 1",
            $userId
        ));
        if ($rows === null) {
            return null;
        }

        return $rows !== [];
    }

    /**
     * Published, non-secret peepso-pages with a slug, after `$afterId`,
     * ascending. `page_type` is the FIRST `_bcc_page_type` value (what
     * get_post_meta(…, true) answers), '' when the page has none.
     * `updated_gmt` is the later of the post's GMT date and GMT modified
     * time, as MySQL returns it ('' when neither is set).
     *
     * "Listable" is {@see listablePageWhere()}: bcc-core's
     * PeepSoPageRepository::listablePageSql(), the rule every page count and
     * owner list uses, so the sitemap lists exactly the pages those surfaces
     * count. The announcements section applies the same clause to an
     * announcement's parent page.
     *
     * @return list<PublicPageRow>|null null = the read failed, or the arguments are out of range
     */
    public function pagesAfter(int $afterId, int $limit): ?array
    {
        if ($afterId < 0 || $limit < 1 || $limit > self::PAGE_MAX) {
            return null;
        }

        global $wpdb;

        $listable = $this->listablePageWhere('p');
        $pageType = $this->firstPageTypeSql('p');
        $updated  = self::updatedGmtSql('p');

        $rows = self::trustedRowsAssoc((string) $wpdb->prepare(
            "SELECT p.ID AS id,
                    p.post_name AS slug,
                    COALESCE({$pageType}, '') AS page_type,
                    {$updated} AS updated_gmt
               FROM {$wpdb->posts} p
              WHERE {$listable}
                AND p.ID > %d
              ORDER BY p.ID ASC
              LIMIT %d",
            $afterId,
            $limit
        ));
        if ($rows === null) {
            return null;
        }

        $out = [];
        foreach ($rows as $row) {
            $id   = (int) ($row['id'] ?? 0);
            $slug = (string) ($row['slug'] ?? '');
            if ($id <= 0 || $slug === '') {
                continue;
            }
            $out[] = [
                'id'          => $id,
                'slug'        => $slug,
                'page_type'   => (string) ($row['page_type'] ?? ''),
                'updated_gmt' => (string) ($row['updated_gmt'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Public validator-page announcements after `$afterId`, ascending by
     * announcement id (F-678). A row is listed only when BOTH hold:
     *
     *   - the announcement passes {@see AnnouncementVisibility::publicPredicateSql()},
     *     the ONE producer every announcement read path uses (published,
     *     date reached, valid publication marker, not taken down). Archived
     *     announcements stay public there, so they are listed too;
     *   - its parent page passes {@see listablePageWhere()}, the clause the
     *     pages section lists by, AND its first `_bcc_page_type` is
     *     `validator`. So an announcement is listed exactly when its page is
     *     listed at /v/{slug}, the prefix of its permalink.
     *
     * The feature switch is the caller's: this class reads no option.
     *
     * @return list<PublicAnnouncementRow>|null null = the read failed, or the arguments are out of range
     */
    public function announcementsAfter(int $afterId, int $limit): ?array
    {
        if ($afterId < 0 || $limit < 1 || $limit > self::PAGE_MAX) {
            return null;
        }

        global $wpdb;

        $public   = AnnouncementVisibility::publicPredicateSql($wpdb->postmeta, 'a');
        $listable = $this->listablePageWhere('pg');
        $pageType = $this->firstPageTypeSql('pg');
        $updated  = self::updatedGmtSql('a');

        // The outer type / status conditions repeat part of the predicate so
        // the id-ordered scan stays on the type_status index.
        $rows = self::trustedRowsAssoc((string) $wpdb->prepare(
            "SELECT a.ID AS id,
                    pg.post_name AS page_slug,
                    {$updated} AS updated_gmt
               FROM {$wpdb->posts} a
              INNER JOIN {$wpdb->posts} pg ON pg.ID = a.post_parent
              WHERE a.post_type   = %s
                AND a.post_status = %s
                AND a.ID > %d
                AND {$public}
                AND {$listable}
                AND {$pageType} = %s
              ORDER BY a.ID ASC
              LIMIT %d",
            AnnouncementPostType::POST_TYPE,
            self::POST_STATUS,
            $afterId,
            self::VALIDATOR_PAGE_TYPE,
            $limit
        ));
        if ($rows === null) {
            return null;
        }

        $out = [];
        foreach ($rows as $row) {
            $id   = (int) ($row['id'] ?? 0);
            $slug = (string) ($row['page_slug'] ?? '');
            if ($id <= 0 || $slug === '') {
                continue;
            }
            $out[] = [
                'id'          => $id,
                'page_slug'   => $slug,
                'updated_gmt' => (string) ($row['updated_gmt'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * Member blog posts after `$afterId`, ascending by activity id (F-680):
     * the SQL half of the blogs section. A row is a candidate only when ALL
     * of these hold:
     *
     *   - it is a blog activity (the numeric `blog` module the writer stamps,
     *     the one BlogService reads) on a published `peepso-post`. A comment's
     *     activity carries its parent's module but not that post type, so it
     *     never matches;
     *   - it already has a short code: the code table is INNER JOINed and
     *     drives the scan. A code is minted the first time a post is
     *     rendered, so a blog without one has never been shown, and the
     *     index lists only the canonical /u/{handle}/post/{code} link;
     *   - its audience is public: PostVisibilityLevel::sqlEffective() of the
     *     post's `act_access` and the author's profile access, at the PUBLIC
     *     rung, as public trending reads it;
     *   - its author passes {@see memberClauses()}, the members section's own
     *     predicate, so no post is listed for an author that section would
     *     not list.
     *
     * The caller applies the rest: the author's handle and Blogs-section
     * switch, and the post's own permalink gate.
     *
     * @param bool $withLegacyOptOut also honour the legacy listing opt-out: PrivacySettings::legacyOptOutStillRead()
     * @return list<PublicBlogRow>|null null = the read failed, or the arguments are out of range
     */
    public function blogsAfter(int $afterId, int $limit, bool $withLegacyOptOut): ?array
    {
        if ($afterId < 0 || $limit < 1 || $limit > self::BLOGS_PAGE_MAX) {
            return null;
        }

        $blogModule = PeepSoActivityWriter::getNumericId(self::BLOG_MODULE);
        if ($blogModule === null) {
            return [];
        }

        global $wpdb;

        [$from, $where] = $this->memberClauses($withLegacyOptOut);
        $public     = PostVisibilityLevel::sqlEffective('act.act_access', 'bcc_pub_acc.usr_profile_acc');
        $updated    = self::updatedGmtSql('bp');
        $codes      = TableRegistry::postShortcodes();
        $activities = $wpdb->prefix . self::ACTIVITIES_TABLE;

        $rows = self::trustedRowsAssoc((string) $wpdb->prepare(
            "SELECT sc.act_id AS id,
                    sc.short_id AS code,
                    bp.post_author AS author_id,
                    {$updated} AS updated_gmt
               FROM {$codes} sc
              INNER JOIN {$activities} act ON act.act_id = sc.act_id
              INNER JOIN {$wpdb->posts} bp ON bp.ID = act.act_external_id
              INNER JOIN {$wpdb->users} ON {$wpdb->users}.ID = bp.post_author{$from}
              WHERE sc.act_id > %d
                AND act.act_module_id = %d
                AND bp.post_type   = %s
                AND bp.post_status = %s
                AND {$public} <= %d
                AND {$where}
              ORDER BY sc.act_id ASC
              LIMIT %d",
            $afterId,
            $blogModule,
            self::BLOG_POST_TYPE,
            self::POST_STATUS,
            PostVisibilityLevel::PUBLIC,
            $limit
        ));
        if ($rows === null) {
            return null;
        }

        $out = [];
        foreach ($rows as $row) {
            $id       = (int) ($row['id'] ?? 0);
            $code     = (string) ($row['code'] ?? '');
            $authorId = (int) ($row['author_id'] ?? 0);
            if ($id <= 0 || $code === '' || $authorId <= 0) {
                continue;
            }
            $out[] = [
                'id'          => $id,
                'code'        => $code,
                'author_id'   => $authorId,
                'updated_gmt' => (string) ($row['updated_gmt'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * The later of each post's GMT date and GMT modified time (F-678: the
     * groups section's `updated_at`), keyed by id. Ids with no row are
     * absent. At most PAGE_MAX ids, one bounded IN read on the primary key.
     *
     * @param list<int> $postIds
     * @return array<int, string>|null null = the read failed, or too many ids
     */
    public function updatedGmtFor(array $postIds): ?array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        if (count($ids) > self::PAGE_MAX) {
            return null;
        }

        global $wpdb;

        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));
        $updated      = self::updatedGmtSql('p');

        $rows = self::trustedRowsAssoc((string) $wpdb->prepare(
            "SELECT p.ID AS id, {$updated} AS updated_gmt
               FROM {$wpdb->posts} p
              WHERE p.ID IN ({$placeholders})
              LIMIT %d",
            ...[...$ids, count($ids)]
        ));
        if ($rows === null) {
            return null;
        }

        $out = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $out[$id] = (string) ($row['updated_gmt'] ?? '');
            }
        }

        return $out;
    }

    /**
     * "This peepso-page is listed": published, a slug, and bcc-core's
     * listable rule. Written once and used by the pages section and by the
     * announcements section's parent page, so the two cannot disagree.
     * The type / status conditions repeat part of listablePageSql() so an
     * id-ordered scan stays on the type_status index.
     *
     * Constants only; `$alias` is a fixed literal at every call site.
     */
    private function listablePageWhere(string $alias): string
    {
        $listable = PeepSoPageRepository::listablePageSql($alias . '.ID');

        return "{$alias}.post_type = '" . self::PAGE_POST_TYPE . "'"
            . " AND {$alias}.post_status = '" . self::POST_STATUS . "'"
            . " AND {$alias}.post_name <> ''"
            . " AND {$listable}";
    }

    /**
     * The page's FIRST `_bcc_page_type` value, as get_post_meta(…, true)
     * reads it; NULL when it has none. Constants only.
     */
    private function firstPageTypeSql(string $alias): string
    {
        global $wpdb;

        return "(SELECT pt.meta_value
                   FROM {$wpdb->postmeta} pt
                  WHERE pt.post_id  = {$alias}.ID
                    AND pt.meta_key = '" . self::META_PAGE_TYPE . "'
                  ORDER BY pt.meta_id ASC
                  LIMIT 1)";
    }

    /** The later of a post's GMT date and GMT modified time. */
    private static function updatedGmtSql(string $alias): string
    {
        return "GREATEST({$alias}.post_date_gmt, {$alias}.post_modified_gmt)";
    }

    /**
     * The FROM additions and the WHERE condition of the member predicate,
     * for an anonymous viewer. `{$wpdb->users}` is the base table.
     *
     *   - a PeepSo user row exists (INNER JOIN: no row, no listing — PeepSo
     *     never wrote one, so nothing can say the profile is public);
     *   - the role is not register / verified / ban;
     *   - the profile access is public (≤ 10);
     *   - not suspended: UserInfoRepository's own listing clause, the one the
     *     member directory uses, for viewer 0 (so no self-exemption applies);
     *   - not opted out of listings: UserSyncRepository::listingOptOutSql(),
     *     the ONE fragment the member directory shares (F-519): no truthy row
     *     on the hide-from-listings key, nor on its legacy predecessor while
     *     `$withLegacyOptOut` (the fold is not done). The caller decides it;
     *     this class reads no option.
     *
     * @return array{0: string, 1: string}
     */
    private function memberClauses(bool $withLegacyOptOut): array
    {
        global $wpdb;

        $suspension = $this->userInfo->listingSuspensionClause(0);

        // Constants of [a-z] only, so quoting them inline is safe; the
        // dynamic values all go through prepare() in the callers.
        $roles = "'" . implode("', '", self::UNLISTED_ROLES) . "'";

        $from = " INNER JOIN {$wpdb->prefix}peepso_users bcc_pub_acc"
            . " ON bcc_pub_acc.usr_id = {$wpdb->users}.ID"
            . $suspension['from'];

        $where = "bcc_pub_acc.usr_role NOT IN ({$roles})"
            . ' AND bcc_pub_acc.usr_profile_acc <= ' . self::PUBLIC_PROFILE_ACC_MAX
            . $suspension['where']
            . ' AND ' . UserSyncRepository::listingOptOutSql("{$wpdb->users}.ID", $withLegacyOptOut)
            // Accounts staff marked as not-for-public-surfaces. A SEPARATE
            // clause from the member's own opt-out above, ANDed with it, so
            // neither setting can mask the other — see
            // UserSyncRepository::publicExclusionSql().
            //
            // ⚠ This predicate is built ONCE and serves both the sitemap
            // list and the single-member check behind the profile's
            // `indexable` flag, so the sitemap and a page's robots tag
            // cannot disagree about a flagged account. That is the whole
            // reason this method exists.
            //
            // ⚠ NO ADMIN EXEMPTION here, unlike the directory and search:
            // the public index never exempts anyone (see the class
            // docblock). An administrator's own view of a sitemap is not a
            // reason to publish a test account to search engines.
            . ' AND ' . UserSyncRepository::publicExclusionSql("{$wpdb->users}.ID");

        return [$from, $where];
    }
}
