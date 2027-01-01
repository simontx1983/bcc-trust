<?php
/**
 * PublicIndexRepository — the SQL half of the public index (F-518, the app
 * sitemap): which members and pages a signed-out visitor may see listed.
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

use BCC\Core\Repositories\PeepSoPageRepository;
use BCC\Core\Repositories\ProbesReads;
use BCC\Trust\Core\Announcements\AnnouncementPostType;
use BCC\Trust\Core\Announcements\AnnouncementVisibility;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Onchain\Support\StoppedNetworks;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type PublicPageRow array{id: int, slug: string, page_type: string, updated_gmt: string}
 * @phpstan-type PublicAnnouncementRow array{id: int, page_slug: string, updated_gmt: string}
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
    private const META_VALIDATOR = '_bcc_onchain_validator_id';

    /** `_bcc_page_type` values the page rule judges (PageTypeMap::KIND_TO_PAGE_TYPE). */
    private const TYPE_VALIDATOR = 'validator';
    private const TYPE_PROJECT   = 'builder';

    /**
     * A project's description counts as real from this many characters of
     * plain text (tags removed, ends trimmed). The card's `bio` reads the
     * same text: the excerpt, else the page content.
     */
    public const REAL_DESCRIPTION_MIN_CHARS = 40;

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
        $rmTable  = TableRegistry::pageReadModel();

        // The page rule, the SAME expression the card's `indexable` flag
        // reads ({@see self::pageIsIndexable()}): a page it keeps out of
        // search is not listed. Its placeholders bind after `p.ID > %d`.
        $ruleParams = [];
        $notIndexed = self::notIndexableSql($ruleParams);

        $rows = self::trustedRowsAssoc((string) $wpdb->prepare(
            "SELECT p.ID AS id,
                    p.post_name AS slug,
                    COALESCE({$pageType}, '') AS page_type,
                    {$updated} AS updated_gmt
               FROM {$wpdb->posts} p
               LEFT JOIN {$rmTable} rm ON rm.page_id = p.ID
              WHERE {$listable}
                AND p.ID > %d
                AND ({$notIndexed}) = 0
              ORDER BY p.ID ASC
              LIMIT %d",
            ...array_merge([$afterId], $ruleParams, [$limit])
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
     * Does search index this page? The page's own answer, from the rule the
     * sitemap lists by ({@see self::notIndexableSql()}), so the card's
     * `indexable` flag and the sitemap cannot disagree.
     *
     * Only a validator page and a project page are judged. For any other
     * page this answers true: no rule keeps it out.
     *
     * @return bool|null null = the read could not be trusted (or the page
     *                   does not exist). Never false on a failed read: a
     *                   page is hidden from search only on an exact false.
     */
    public function pageIsIndexable(int $pageId): ?bool
    {
        if ($pageId <= 0) {
            return null;
        }

        global $wpdb;

        $rmTable    = TableRegistry::pageReadModel();
        $ruleParams = [];
        $notIndexed = self::notIndexableSql($ruleParams);

        // A page the sitemap cannot list at all (not published, secret) is
        // not indexable either. The author and members of a secret page are
        // served its card.
        $listable = PeepSoPageRepository::listablePageSql('p.ID');

        $rows = self::trustedRowsAssoc((string) $wpdb->prepare(
            "SELECT CASE WHEN p.post_status = %s AND {$listable}
                         THEN ({$notIndexed})
                         ELSE 1 END AS kept_out
               FROM {$wpdb->posts} p
               LEFT JOIN {$rmTable} rm ON rm.page_id = p.ID
              WHERE p.ID = %d
              LIMIT 1",
            ...array_merge([self::POST_STATUS], $ruleParams, [$pageId])
        ));
        if ($rows === null || !isset($rows[0]['kept_out'])) {
            return null;
        }

        return (int) $rows[0]['kept_out'] === 0;
    }

    /**
     * 1 for a page the sitemap does not list and the card calls not
     * indexable, 0 for every other page. A CASE that never yields NULL, so it
     * can sit in a WHERE as `= 0`. A page with no read-model row counts as
     * one nothing has happened on: no review, no follower, no moved score.
     *
     * A page is kept out only when:
     *   0. it is a VALIDATOR page on a STOPPED network
     *      ({@see StoppedNetworks}), whatever has happened on it: the card's
     *      validator is a stopped one and none of its wallet-linked validators
     *      is on a running network;
     *   1. it is a VALIDATOR page, nothing has happened on it (quiet) and
     *      EITHER the validator has no real name OR the page has no chain
     *      record (the validator or its chain row is missing);
     *   2. it is a PROJECT page (a page with no type is one, as the sitemap
     *      reads it) with no review and no real description.
     *
     * "Nothing has happened" and "no real name" are the discovery list's own
     * rules, not copies: {@see PageDiscoveryRepository::quietSql()} (a moved
     * score, a verified owner claim or a follower) and
     * {@see PageDiscoveryRepository::unnamedValidatorSql()}. A review, a
     * vouch, a watcher, a claim or a real name each bring the page back.
     *
     * The stopped list is kept by hand and never derived from a failed read.
     *
     * ⚠ NEVER THE VALIDATOR'S STATUS. A chain that stops answering reads
     * every one of its validators `unknown`; that must not drop a page from
     * search. The page stays up and returns by itself when the rule stops
     * being true.
     *
     * Needs the aliases `p` (the page's post) and `rm` (the read model,
     * LEFT JOINed). Appends its placeholders' values to $params in the order
     * they appear.
     *
     * @param array<int|float|string> $params the statement's values so far, in placeholder order
     */
    private static function notIndexableSql(array &$params): string
    {
        global $wpdb;

        $validators = \BCC\Core\DB\DB::table('onchain_validators');
        $chains     = \BCC\Core\DB\DB::table('chains');
        $wallets    = \BCC\Core\DB\DB::table('wallet_links');
        $stopped    = StoppedNetworks::stoppedSql('v_stop.operator_address');
        $running    = 'NOT ' . StoppedNetworks::stoppedSql('v_run.operator_address');

        // The page's type: the FIRST `_bcc_page_type`, as the select list reads it.
        $type = "COALESCE((SELECT pt_rule.meta_value
                             FROM {$wpdb->postmeta} pt_rule
                            WHERE pt_rule.post_id  = p.ID
                              AND pt_rule.meta_key = '" . self::META_PAGE_TYPE . "'
                            ORDER BY pt_rule.meta_id ASC
                            LIMIT 1), '')";

        $params[] = self::TYPE_VALIDATOR;
        $params[] = self::TYPE_VALIDATOR;
        $quiet    = PageDiscoveryRepository::quietSql($params);
        $unnamed  = PageDiscoveryRepository::unnamedValidatorSql();

        $params[] = self::TYPE_PROJECT;
        $params[] = self::REAL_DESCRIPTION_MIN_CHARS;

        // A description as a reader sees it: no tags, and a run of spaces,
        // line breaks or `&nbsp;` counts once. An excerpt with no text left
        // gives way to the content, as the card's `bio` does.
        $text    = static fn (string $column): string => "TRIM(REGEXP_REPLACE(
                             REGEXP_REPLACE({$column}, '<[^>]*>', ''),
                             '(&nbsp;|[[:space:]])+', ' '))";
        $excerpt = $text('p.post_excerpt');
        $content = $text('p.post_content');

        return "CASE
                WHEN {$type} = %s
                     AND (EXISTS (
                              SELECT 1
                                FROM {$wpdb->postmeta} pm_stop
                                INNER JOIN {$validators} v_stop
                                        ON v_stop.id = CAST(pm_stop.meta_value AS UNSIGNED)
                               WHERE pm_stop.post_id  = p.ID
                                 AND pm_stop.meta_key = '" . self::META_VALIDATOR . "'
                                 AND {$stopped}
                          )
                          OR EXISTS (
                              SELECT 1
                                FROM {$wallets} w_stop
                                INNER JOIN {$validators} v_stop ON v_stop.wallet_link_id = w_stop.id
                                INNER JOIN {$chains} c_stop ON c_stop.id = v_stop.chain_id
                               WHERE w_stop.post_id = p.ID
                                 AND {$stopped}
                          ))
                     AND NOT EXISTS (
                              SELECT 1
                                FROM {$wallets} w_run
                                INNER JOIN {$validators} v_run ON v_run.wallet_link_id = w_run.id
                                INNER JOIN {$chains} c_run ON c_run.id = v_run.chain_id
                               WHERE w_run.post_id = p.ID
                                 AND {$running}
                          )
                    THEN 1
                WHEN {$type} = %s
                     AND ({$quiet}) = 1
                     AND ({$unnamed} = 1
                          OR NOT EXISTS (
                              SELECT 1
                                FROM {$wpdb->postmeta} pm_chain
                                INNER JOIN {$validators} v_rule
                                        ON v_rule.id = CAST(pm_chain.meta_value AS UNSIGNED)
                                INNER JOIN {$chains} c_rule
                                        ON c_rule.id = v_rule.chain_id
                               WHERE pm_chain.post_id  = p.ID
                                 AND pm_chain.meta_key = '" . self::META_VALIDATOR . "'
                          ))
                    THEN 1
                WHEN {$type} IN (%s, '')
                     AND COALESCE(rm.vote_count, 0) = 0
                     AND CHAR_LENGTH(COALESCE(NULLIF({$excerpt}, ''), {$content}, '')) < %d
                    THEN 1
                ELSE 0
            END";
    }

    /**
     * Public validator-page announcements after `$afterId`, ascending by
     * announcement id (F-678). A row is listed only when BOTH hold:
     *
     *   - the announcement passes {@see AnnouncementVisibility::publicPredicateSql()},
     *     the ONE producer every announcement read path uses (published,
     *     date reached, valid publication marker, not taken down). Archived
     *     announcements stay public there, so they are listed too;
     *   - its parent page passes {@see listablePageWhere()} and the page rule
     *     {@see self::notIndexableSql()}, the two the pages section lists by,
     *     AND its first `_bcc_page_type` is `validator`. So an announcement
     *     is listed only when its page is listed at /v/{slug}, the prefix of
     *     its permalink.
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
        $listable = $this->listablePageWhere('p');
        $pageType = $this->firstPageTypeSql('p');
        $updated  = self::updatedGmtSql('a');
        $rmTable  = TableRegistry::pageReadModel();

        // The page rule needs the aliases `p` and `rm`. Its placeholders bind
        // after the page type.
        $ruleParams = [];
        $notIndexed = self::notIndexableSql($ruleParams);

        // The outer type / status conditions repeat part of the predicate so
        // the id-ordered scan stays on the type_status index.
        $rows = self::trustedRowsAssoc((string) $wpdb->prepare(
            "SELECT a.ID AS id,
                    p.post_name AS page_slug,
                    {$updated} AS updated_gmt
               FROM {$wpdb->posts} a
              INNER JOIN {$wpdb->posts} p ON p.ID = a.post_parent
               LEFT JOIN {$rmTable} rm ON rm.page_id = p.ID
              WHERE a.post_type   = %s
                AND a.post_status = %s
                AND a.ID > %d
                AND {$public}
                AND {$listable}
                AND {$pageType} = %s
                AND ({$notIndexed}) = 0
              ORDER BY a.ID ASC
              LIMIT %d",
            ...array_merge(
                [AnnouncementPostType::POST_TYPE, self::POST_STATUS, $afterId, self::TYPE_VALIDATOR],
                $ruleParams,
                [$limit]
            )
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
