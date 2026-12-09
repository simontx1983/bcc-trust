<?php
/**
 * PublicProfileIndex — the ONE owner of "may this be listed publicly"
 * (F-518): which member profiles, entity pages and groups the app sitemap
 * lists, and whether a profile page may be indexed (its `indexable` flag).
 *
 * The sitemap and the page's robots tag ask the same question, so both come
 * from here. A member is listed — and their page indexable — only when ALL of
 * the following hold:
 *
 *   1. a PeepSo user row exists, the role is not register / verified / ban,
 *      the profile access is public (≤ 10), the account is not suspended, and
 *      the member has not opted out of listings (PublicIndexRepository's SQL,
 *      through the fragment the directory shares). The legacy opt-out counts
 *      only while PrivacySettings::legacyOptOutStillRead(), read once per
 *      call here and handed down, so the list and `indexable` always agree;
 *   2. a current handle exists and has the current handle shape: runs of
 *      [a-z0-9] joined by single hyphens, and not the `member-{id}` fallback.
 *      Legacy handles (an email address, say) are never advertised.
 *
 * ⚠⚠ FAIL CLOSED, NEVER PARTIAL. Every read goes through ProbesReads or
 * bcc-core's UserMetaRepository, which answer null for a read that cannot be
 * trusted. Any null makes the WHOLE page null (the endpoint answers 503), so
 * an unknown member is never listed and a failure never silently drops part
 * of the index. For one profile, an unknown read means "not indexable".
 *
 * ⚠ VIEWER-INDEPENDENT. Nothing here reads the current user: the answer is
 * the anonymous one for every caller, an admin included.
 *
 * Paths come from CardUrlMap (announcements: AnnouncementViewService's
 * permalink composer), the composers every other link goes through, so an
 * entry is byte-for-byte the canonical the page itself declares.
 *
 * Member blog posts (F-680) are listed by {@see blogsAfter()}: the members
 * section's predicate for the author, the author's Blogs-section switch,
 * and each post's own permalink gate for a signed-out viewer.
 *
 * `updated_at` (F-678, for the sitemap's `<lastmod>`): ISO 8601 UTC, the
 * later of the post's GMT date and GMT modified time, on pages, groups and
 * announcements. Members carry none: no stored timestamp records a profile
 * change, so nothing trustworthy exists to send. An item whose timestamp
 * is unset carries no key rather than an invented date.
 *
 * @package BCC\Trust\Core\Services
 */

namespace BCC\Trust\Core\Services;

use BCC\Core\Contracts\ActivityReadFailedException;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Core\Repositories\UserMetaRepository;
use BCC\Trust\Core\Announcements\AnnouncementFeature;
use BCC\Trust\Core\Repositories\PublicIndexRepository;
use BCC\Trust\Core\Support\CardUrlMap;
use BCC\Trust\Core\Support\PageTypeMap;
use BCC\Trust\Core\Support\PrivacySettings;
use BCC\Trust\Core\Support\ProfileSectionVisibility;
use BCC\Trust\Core\ValueObjects\PeepSoPrivacy;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type IndexItem array{path: string, updated_at?: string}
 * @phpstan-type IndexPage array{items: list<IndexItem>, next_after: int|null}
 */
final class PublicProfileIndex
{
    /** The current handle shape (HandleService::validate()'s character rules). */
    private const HANDLE_PATTERN = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    /** The system fallback handle (PublicIdentity), never chosen by a member. */
    private const FALLBACK_HANDLE_PATTERN = '/\Amember-\d+\z/';

    /**
     * The usermeta keys read per member after the SQL pass.
     *
     * ⚠ F-582 retired `bcc_hidden`, `bcc_shadow_limited` and
     * `bcc_under_review`, which were read here to drop a flagged member
     * from the index. NOTHING IN THE CODEBASE EVER WROTE THEM, so no member
     * was being dropped by that check and removing it changes no listing.
     *
     * ⚠⚠ SUSPENSION IS NOT AFFECTED and never came through these keys:
     * a suspended member is excluded by the SQL pass itself
     * (UserInfoRepository's listing clause), which still runs.
     */
    private const MEMBER_META_KEYS = [
        HandleService::META_HANDLE,
    ];

    /**
     * @param \Closure(list<int>, int): array<int, bool> $canViewActivities
     *        may this viewer open each activity's permalink?
     *        FeedRankingService::canViewEach(), the permalink's own gate,
     *        with the viewer's exclusion lists read once for the batch.
     *        Throws ActivityReadFailedException when a read did not run.
     *        Used by the blogs section (F-680), with viewer 0.
     */
    public function __construct(
        private readonly PublicIndexRepository $repository,
        private readonly GroupContextResolver $groups,
        private readonly \Closure $canViewActivities,
    ) {
    }

    /**
     * One keyset page of listable member profiles.
     *
     * `next_after` is the last SCANNED id: the SQL pass reads `$limit` rows,
     * and the meta checks may drop some, so a page can hold fewer than
     * `$limit` items (even none) and still have a next page. It is null only
     * when the scan reached the end.
     *
     * @return IndexPage|null null = a read failed, or the arguments are out of range
     */
    public function membersAfter(int $afterId, int $limit): ?array
    {
        $ids = $this->repository->memberIdsAfter($afterId, $limit, PrivacySettings::legacyOptOutStillRead());
        if ($ids === null) {
            return null;
        }

        $handles = $this->listableHandles($ids);
        if ($handles === null) {
            return null;
        }

        $items = [];
        foreach ($ids as $id) {
            if (isset($handles[$id])) {
                $items[] = ['path' => CardUrlMap::frontendUrl('member', $handles[$id])];
            }
        }

        return [
            'items'      => $items,
            'next_after' => self::nextAfter($ids, $limit),
        ];
    }

    /**
     * May this member's profile page be indexed? The same predicate as
     * {@see membersAfter()}, for one id. Any read that cannot be trusted
     * answers false: an unknown profile is never declared indexable.
     */
    public function isIndexable(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        if ($this->repository->memberIsCandidate($userId, PrivacySettings::legacyOptOutStillRead()) !== true) {
            return false;
        }

        $handles = $this->listableHandles([$userId]);

        return $handles !== null && isset($handles[$userId]);
    }

    /**
     * One keyset page of listable entity pages (validators, projects,
     * creators). A page whose `_bcc_page_type` maps to no card kind is not
     * listed; an empty type is a project (the PageTypeMap default).
     *
     * @return IndexPage|null
     */
    public function pagesAfter(int $afterId, int $limit): ?array
    {
        $rows = $this->repository->pagesAfter($afterId, $limit);
        if ($rows === null) {
            return null;
        }

        $items = [];
        foreach ($rows as $row) {
            $pageType = $row['page_type'] === '' ? 'builder' : $row['page_type'];
            $kind     = PageTypeMap::PAGE_TYPE_TO_KIND[$pageType] ?? null;
            if ($kind === null) {
                continue;
            }
            $items[] = self::item(CardUrlMap::frontendUrl($kind, $row['slug']), $row['updated_gmt']);
        }

        return [
            'items'      => $items,
            'next_after' => self::nextAfter(array_column($rows, 'id'), $limit),
        ];
    }

    /**
     * One keyset page of listable groups: bcc-core's explicitly OPEN groups,
     * kept only when GroupContextResolver can place them AND reads them open.
     *
     * The URL is built from the resolver's own type (every kind lives on
     * /communities/{slug}), so a group the app cannot route — disagreeing kind
     * rows, an unreadable kind — has no context and is not listed: every
     * advertised group URL is one the app serves.
     *
     * @return IndexPage|null
     */
    public function groupsAfter(int $afterId, int $limit): ?array
    {
        $rows = PeepSoGroupRepository::openGroupsAfter($afterId, $limit);
        if ($rows === null) {
            return null;
        }

        $contexts = $rows === [] ? [] : $this->groups->forManyGroups(array_column($rows, 'id'));

        $updated = $this->repository->updatedGmtFor(array_column($rows, 'id'));
        if ($updated === null) {
            return null;
        }

        $items = [];
        foreach ($rows as $row) {
            $ctx = $contexts[$row['id']] ?? null;
            if ($ctx === null || $ctx->privacy !== PeepSoPrivacy::Open) {
                continue;
            }
            $items[] = self::item(CardUrlMap::groupUrl($ctx->type->value, $row['slug']), $updated[$row['id']] ?? '');
        }

        return [
            'items'      => $items,
            'next_after' => self::nextAfter(array_column($rows, 'id'), $limit),
        ];
    }

    /**
     * One keyset page of public validator-page announcements (F-678), at
     * their canonical permalink /v/{slug}/a/{id}. Which rows qualify is
     * PublicIndexRepository::announcementsAfter(): the announcement public
     * predicate AND the parent page listed as a validator page.
     *
     * With the announcements feature switched off the section is empty and
     * reads nothing, as every announcement read path answers nothing then.
     *
     * @return IndexPage|null
     */
    public function announcementsAfter(int $afterId, int $limit): ?array
    {
        if ($afterId < 0 || $limit < 1 || $limit > PublicIndexRepository::PAGE_MAX) {
            return null;
        }
        if (!AnnouncementFeature::isEnabled()) {
            return ['items' => [], 'next_after' => null];
        }

        $rows = $this->repository->announcementsAfter($afterId, $limit);
        if ($rows === null) {
            return null;
        }

        $items = [];
        foreach ($rows as $row) {
            $items[] = self::item(
                AnnouncementViewService::permalinkFor($row['page_slug'], $row['id']),
                $row['updated_gmt']
            );
        }

        return [
            'items'      => $items,
            'next_after' => self::nextAfter(array_column($rows, 'id'), $limit),
        ];
    }

    /**
     * One keyset page of public member blog posts (F-680), at their
     * canonical permalink /u/{handle}/post/{code}. After the SQL half
     * (PublicIndexRepository::blogsAfter(): a blog with a short code, a
     * public audience, an author the members section lists), a post is
     * listed only when ALL of these hold:
     *
     *   1. its author has a listable handle, the members section's own
     *      check ({@see listableHandles()});
     *   2. its author shows Blogs on their profile to a signed-out visitor
     *      (ProfileSectionVisibility, the switch's one owner, which the blog
     *      tab also reads). The permalink does not read this switch, so this
     *      is what keeps a member who hid their Blogs section out of the
     *      index. Its batch prime makes it one read per page, and an
     *      unreadable switch counts as hidden;
     *   3. the post's own permalink gate shows it to a signed-out viewer
     *      ($canViewActivities with viewer 0): what /feed/{id} and the short
     *      link would serve an anonymous visitor. Asked ONCE per page, for
     *      the rows that passed 1 and 2, so the viewer's exclusion lists are
     *      read once per page rather than once per row. A row the gate gives
     *      no answer for is not listed.
     *
     * ⚠ A SMALLER PAGE. At most BLOGS_PAGE_MAX rows are scanned, whatever
     * `$limit` asks. That is a clamp, not a refusal: the app asks every
     * section for 1000. `next_after` is computed against the clamped size,
     * so a full page still says more may follow.
     *
     * ⚠ FAIL CLOSED: the SQL, the handle read, or a permalink check whose
     * read did not run fails the whole page.
     *
     * @return IndexPage|null
     */
    public function blogsAfter(int $afterId, int $limit): ?array
    {
        if ($afterId < 0 || $limit < 1 || $limit > PublicIndexRepository::PAGE_MAX) {
            return null;
        }
        $scan = min($limit, PublicIndexRepository::BLOGS_PAGE_MAX);

        $rows = $this->repository->blogsAfter($afterId, $scan, PrivacySettings::legacyOptOutStillRead());
        if ($rows === null) {
            return null;
        }

        $authorIds = array_values(array_unique(array_column($rows, 'author_id')));
        $handles   = $this->listableHandles($authorIds);
        if ($handles === null) {
            return null;
        }
        ProfileSectionVisibility::prime(array_keys($handles));

        // Rules 1 and 2 first, so only the rows that pass both reach the
        // permalink gate, and the gate is asked about them all at once.
        $candidates = [];
        foreach ($rows as $row) {
            $handle = $handles[$row['author_id']] ?? null;
            if ($handle === null) {
                continue;
            }
            if (ProfileSectionVisibility::hides(ProfileSectionVisibility::SECTION_BLOGS, $row['author_id'], 0)) {
                continue;
            }
            $candidates[] = ['row' => $row, 'handle' => $handle];
        }

        $visible = [];
        if ($candidates !== []) {
            try {
                $visible = ($this->canViewActivities)(
                    array_map(static fn (array $c): int => $c['row']['id'], $candidates),
                    0
                );
            } catch (ActivityReadFailedException) {
                return null;
            }
        }

        $items = [];
        foreach ($candidates as ['row' => $row, 'handle' => $handle]) {
            if (($visible[$row['id']] ?? false) !== true) {
                continue;
            }
            $items[] = self::item(CardUrlMap::postUrl($handle, $row['code']), $row['updated_gmt']);
        }

        return [
            'items'      => $items,
            'next_after' => self::nextAfter(array_column($rows, 'id'), $scan),
        ];
    }

    /**
     * One index item: the path, plus `updated_at` when the stored GMT
     * timestamp is set.
     *
     * @return IndexItem
     */
    private static function item(string $path, string $updatedGmt): array
    {
        $iso = self::isoUtc($updatedGmt);

        return $iso === null ? ['path' => $path] : ['path' => $path, 'updated_at' => $iso];
    }

    /**
     * MySQL GMT datetime → ISO 8601 UTC (`2026-01-02T03:04:05Z`). Null for
     * an empty, zero or unparseable value rather than an invented date.
     */
    private static function isoUtc(string $mysqlGmt): ?string
    {
        $mysqlGmt = trim($mysqlGmt);
        if ($mysqlGmt === '' || str_starts_with($mysqlGmt, '0000-00-00')) {
            return null;
        }

        $ts = strtotime($mysqlGmt . ' UTC');

        return $ts === false ? null : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    /**
     * Of these SQL-passing members, the ones the usermeta checks keep, with
     * their handle. Null when the meta read cannot be trusted.
     *
     * @param list<int> $ids
     * @return array<int, string>|null
     */
    private function listableHandles(array $ids): ?array
    {
        if ($ids === []) {
            return [];
        }

        $meta = UserMetaRepository::valuesOrUnknown($ids, self::MEMBER_META_KEYS);
        if ($meta === null) {
            return null;
        }

        $out = [];
        foreach ($ids as $id) {
            $values = $meta[$id] ?? [];

            // The handle is the first row, as get_user_meta(…, true) reads it.
            $handle = $values[HandleService::META_HANDLE][0] ?? '';
            if (!self::isListableHandle($handle)) {
                continue;
            }

            $out[$id] = $handle;
        }

        return $out;
    }

    private static function isListableHandle(string $handle): bool
    {
        return preg_match(self::HANDLE_PATTERN, $handle) === 1
            && preg_match(self::FALLBACK_HANDLE_PATTERN, $handle) !== 1;
    }

    /**
     * The cursor for the next page: the last id scanned when the scan filled
     * the page (more may follow), null when it came back short (the end).
     *
     * @param list<int> $scannedIds
     */
    private static function nextAfter(array $scannedIds, int $limit): ?int
    {
        if (count($scannedIds) < $limit || $scannedIds === []) {
            return null;
        }

        return (int) $scannedIds[count($scannedIds) - 1];
    }
}
