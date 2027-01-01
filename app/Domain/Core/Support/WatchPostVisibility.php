<?php
/**
 * WatchPostVisibility — an automatic "Started watching N cards" post
 * (`watch_batch`) follows its author's "Hide my watchlist" switch.
 *
 * While the switch is on, the post is for its author and for site admins,
 * the same two readers every other §K2 switch keeps
 * ({@see ProfileSectionVisibility}). For anyone else it is answered like a
 * post that does not exist, on every surface: the feeds, the post's own page,
 * its thread, its buttons, a repost of it, and the profile's recent activity.
 *
 * A READ-TIME rule: no row is deleted, so the posts come back when the member
 * switches it off. (What is watched WHILE the switch is on is never posted:
 * ActivityStreamWriter::handleWatchBatchEmitted().)
 *
 * ⚠ ONE predicate for every surface, like {@see PageClaimVisibility}. The
 * feeds and the single post ask {@see keepVisible()}; a path that holds a raw
 * activity row asks {@see hiddenFromRow()}. Add no second copy of the rule.
 *
 * @package BCC\Trust\Core\Support
 */

declare(strict_types=1);

namespace BCC\Trust\Core\Support;

if (!defined('ABSPATH')) {
    exit;
}

final class WatchPostVisibility
{
    /** The one kind this governs. */
    public const KIND = 'watch_batch';

    /**
     * The activity module that carries {@see KIND}, for a raw row. A local
     * copy of bcc-core's number for the reason
     * {@see PageClaimVisibility::MODULE_ID} gives; WatchPostsFollowTheSwitchTest
     * asserts the two agree.
     */
    public const MODULE_ID = '200';

    /** The switch it follows. */
    private const SWITCH_KEY = 'watching_hidden';

    /** Are $ownerId's watch posts withheld from $viewerId? */
    public static function hides(int $ownerId, int $viewerId): bool
    {
        return self::withheldAuthors([$ownerId], $viewerId) !== [];
    }

    /**
     * Drop the watch posts this viewer may not see. A `callable` for
     * FeedRankingService::pageFilters(), and it never fails a whole page: a
     * switch that cannot be read hides the watch posts only.
     *
     * @param list<array<string, mixed>> $items
     * @param callable(array<string, mixed>): (array<string, mixed>|null) $withoutRoot
     *        what is left of a repost whose original is withheld (null: nothing)
     * @return list<array<string, mixed>>
     */
    public static function keepVisible(array $items, int $viewerId, callable $withoutRoot): array
    {
        $rootOf  = static fn (array $item): array => is_array($item['repost_of'] ?? null) ? $item['repost_of'] : [];
        $authors = [];
        foreach ($items as $item) {
            foreach ([$item, $rootOf($item)] as $post) {
                if (self::isWatchPost($post)) {
                    $authors[] = self::authorIdOf($post);
                }
            }
        }
        if ($authors === []) {
            return $items;
        }

        $withheld = self::withheldAuthors($authors, $viewerId);
        if ($withheld === []) {
            return $items;
        }
        $isWithheld = static fn (array $post): bool => self::isWatchPost($post) && isset($withheld[self::authorIdOf($post)]);

        $kept = [];
        foreach ($items as $item) {
            if ($isWithheld($item)) {
                continue;
            }
            if ($isWithheld($rootOf($item))) {
                $item = $withoutRoot($item);
                if ($item === null) {
                    continue;
                }
            }
            $kept[] = $item;
        }

        return $kept;
    }

    /**
     * The same question for a RAW activity row, for a caller that reads rows
     * without the feed's page filters.
     *
     * @param object $row a row as `PeepSoActivityRepository` returns it
     */
    public static function hiddenFromRow(object $row, int $viewerId): bool
    {
        return self::hiddenAmongRows([$row], $viewerId) !== [];
    }

    /**
     * {@see hiddenFromRow()} for several rows, with one read of their
     * authors' switches: the act ids of the watch posts withheld from
     * $viewerId.
     *
     * @param list<object> $rows
     * @return array<int, true>
     */
    public static function hiddenAmongRows(array $rows, int $viewerId): array
    {
        $authorOf = [];
        foreach ($rows as $row) {
            if ((string) ($row->act_module_id ?? '') === self::MODULE_ID) {
                $authorOf[(int) ($row->act_id ?? 0)] = (int) ($row->act_user_id ?? 0);
            }
        }
        $withheld = $authorOf === [] ? [] : self::withheldAuthors(array_values($authorOf), $viewerId);

        return array_fill_keys(
            array_keys(array_filter($authorOf, static fn (int $author): bool => isset($withheld[$author]))),
            true
        );
    }

    /**
     * Which of these authors' watch posts are withheld from $viewerId.
     *
     * ONE read of the switches for all of them. An unreadable switch counts
     * as on, and then for every author asked: no second try per author. An
     * author who cannot be named (id 0) is withheld too, because nobody can
     * say what they chose.
     *
     * @param list<int> $authorIds
     * @return array<int, true>
     */
    private static function withheldAuthors(array $authorIds, int $viewerId): array
    {
        $others = [];
        foreach ($authorIds as $id) {
            if ($id <= 0 || $id !== $viewerId) {
                $others[$id] = true;
            }
        }
        // The exemption is the VIEWER's own: the reader asked about is not
        // always the request's user (a mention bell asks for someone else).
        if ($others === [] || ProfileAccess::exemptFor($viewerId)) {
            return [];
        }

        PrivacySettings::prime(array_keys($others));

        $unread   = PrivacySettings::unreadReads();
        $withheld = [];
        foreach (array_keys($others) as $id) {
            if ($id <= 0 || PrivacySettings::flag($id, self::SWITCH_KEY)) {
                $withheld[$id] = true;
            }
            if (PrivacySettings::unreadReads() !== $unread) {
                return $others;
            }
        }

        return $withheld;
    }

    /** @param array<string, mixed> $post */
    private static function isWatchPost(array $post): bool
    {
        return ($post['post_kind'] ?? null) === self::KIND;
    }

    /**
     * An int or a numeric string (a page can come back from the object
     * cache); anything else is 0, which is withheld.
     *
     * @param array<string, mixed> $post
     */
    private static function authorIdOf(array $post): int
    {
        $id = is_array($post['author'] ?? null) ? ($post['author']['id'] ?? null) : null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : 0;
    }
}
