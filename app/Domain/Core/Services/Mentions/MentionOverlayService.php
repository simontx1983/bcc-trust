<?php
declare(strict_types=1);

/**
 * MentionOverlayService — read-side §3.3.12 Mention[] view-model
 * builder.
 *
 * Extracts wire-format @-mention tokens from a raw stored body
 * (status text, photo/gif caption, comment body) and returns the text to
 * send with the front-end overlay shape:
 *
 *   [{ user_id, handle, display_name, avatar_url, range: [start, end] }]
 *
 * §3.3.12 INVARIANT: range offsets reference the text as SENT. That is the
 * stored text with its mentions made current: the name stored in a token is
 * the one the member had that day, so the handle is sent in its place, and a
 * mention of a member whose account is gone has become the words "Deleted
 * member". Nothing else in the text changes. Future formatting layers
 * (markdown, emoji, embeds, contentEditable) MUST overlay AROUND these
 * ranges, never through them.
 *
 * **Offset units: UTF-16 code units** (matches JS String.prototype
 * indexing), never PHP's byte offsets, which are off by N any time the
 * text contains multi-byte UTF-8 characters BEFORE the mention.
 *
 * Privacy posture: the overlay does NOT enforce viewer-side privacy.
 * Mentions on already-published posts surface to all viewers who can
 * see the post itself — write-time MentionPolicy already filtered them
 * at publish, so any token in stored content is by-construction
 * mentionable. (Edge cases: a user becomes hidden AFTER the post is
 * published. The mention link still resolves — frontend may decline to
 * render it as clickable if `/u/:handle` 404s. V1d does not retro-strip
 * mentions on privacy state changes; that's V2 moderation tooling.)
 *
 * Output shape (`Mention`):
 *
 *   array{
 *     user_id:      int,
 *     handle:       string,
 *     display_name: string,
 *     avatar_url:   string,
 *     range:        array{int, int}    // [start, end] in UTF-16 code units
 *   }
 *
 * @package BCC\Trust\Core\Services\Mentions
 * @since v1.5 (Phase 1d)
 */

namespace BCC\Trust\Core\Services\Mentions;

use BCC\Trust\Core\Repositories\UserMiniRepository;
use BCC\Trust\Core\Support\PrivacySettings;
use BCC\Trust\Core\Support\PublicIdentity;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

final class MentionOverlayService
{
    /**
     * What stands in a text for a mention of a member whose account is gone.
     * The same words as bcc-core's PeepSoMemberEraser::DELETED_MEMBER, which
     * go into the stored text; not read from there, so that a feed doesn't
     * depend on bcc-core's version.
     */
    public const DELETED_MEMBER = 'Deleted member';

    /**
     * One text as readers get it; {@see forTexts()}.
     *
     * @return array{text: string, mentions: list<array{user_id: int, handle: string, display_name: string, avatar_url: string, range: array{int, int}}>}
     */
    public function forText(string $text): array
    {
        return $this->forTexts([0 => $text])[0];
    }

    /**
     * The texts of a page as readers get them, each with its overlay. Every
     * key given comes back; `mentions` is [] for a text without one.
     *
     * The members are looked up once for the whole page. A mention of a
     * member whose account is gone becomes the words DELETED_MEMBER: no "@",
     * no overlay entry, so no link. Every other member's mention stays a
     * token with an entry, whatever else is true of them: the words say "no
     * account" and nothing more. The token carries the handle, never the
     * stored name; `member-{id}` when the member could not be read. The
     * stored text is not touched.
     *
     * @param array<int, string> $textByKey
     * @return array<int, array{text: string, mentions: list<array{user_id: int, handle: string, display_name: string, avatar_url: string, range: array{int, int}}>}>
     */
    public function forTexts(array $textByKey): array
    {
        $tokens  = [];
        $userIds = [];
        foreach ($textByKey as $key => $text) {
            $tokens[$key] = MentionExtractor::extract($text);
            foreach ($tokens[$key] ?? [] as $token) {
                $userIds[$token['user_id']] = true;
            }
        }
        $members = self::resolveUsers(array_keys($userIds));

        $out = [];
        foreach ($textByKey as $key => $text) {
            // A text that could not be searched may hold stored names: it is
            // left out rather than sent as it is.
            $out[$key] = $tokens[$key] === null
                ? ['text' => '', 'mentions' => []]
                : self::compose($text, $tokens[$key], $members);
        }
        return $out;
    }

    /**
     * Ranges count in the text built here, so words that replace an earlier
     * token cannot shift a later mention.
     *
     * @param list<array{user_id: int, range_start: int, name_start: int, range_end: int}> $tokens
     * @param array<int, array{user_id: int, handle: string, display_name: string, avatar_url: string}|null> $members {@see resolveUsers()}
     * @return array{text: string, mentions: list<array{user_id: int, handle: string, display_name: string, avatar_url: string, range: array{int, int}}>}
     */
    private static function compose(string $text, array $tokens, array $members): array
    {
        $shown    = '';
        $mentions = [];
        $cursor   = 0;
        foreach ($tokens as $token) {
            $shown .= substr($text, $cursor, $token['range_start'] - $cursor);
            $cursor = $token['range_end'];
            $id     = $token['user_id'];
            if (array_key_exists($id, $members) && $members[$id] === null) {
                $shown .= self::DELETED_MEMBER;
                continue;
            }

            $start  = self::utf16Length($shown);
            $handle = $members[$id]['handle'] ?? PublicIdentity::HANDLE_PREFIX . $id;
            $shown .= substr($text, $token['range_start'], $token['name_start'] - $token['range_start']) . '(' . $handle . ')';
            if (isset($members[$id])) {
                $mentions[] = $members[$id] + ['range' => [$start, self::utf16Length($shown)]];
            }
        }

        return ['text' => $shown . substr($text, $cursor), 'mentions' => $mentions];
    }

    /**
     * The members behind the ids, looked up in one go. null = the account is
     * gone, proven by a read that ran. An id that could not be read is
     * absent, and its token stays a token: a living member never reads as
     * deleted because a query failed.
     *
     * @param list<int> $userIds
     * @return array<int, array{user_id: int, handle: string, display_name: string, avatar_url: string}|null>
     */
    private static function resolveUsers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        // The user rows and their meta (`bcc_handle`), one query each.
        cache_users($userIds);
        update_meta_cache('user', $userIds);

        // Only the ids that prime did not find cost the extra read. After it
        // nothing asks WordPress for an account that is gone, which would be
        // one query per person.
        $missing = array_values(array_filter(
            $userIds,
            static fn (int $id): bool => wp_cache_get($id, 'users') === false
        ));
        $existing = [];
        $unread   = false;
        if ($missing !== []) {
            try {
                $existing = (new UserMiniRepository())->existingIdsStrict($missing);
            } catch (RepositoryReadFailure) {
                $unread = true;
            }
        }

        $out    = [];
        $living = [];
        foreach ($userIds as $id) {
            if (!in_array($id, $missing, true) || isset($existing[$id])) {
                $living[] = $id;
            } elseif (!$unread) {
                $out[$id] = null;
            }
        }

        // "Hide my real name" and the avatars, in one go each.
        PrivacySettings::prime($living);
        $avatars = $living === [] ? [] : \BCC\Core\PeepSo\PeepSoMediaCache::avatarUrlBulk($living);
        foreach ($living as $id) {
            $member = self::resolveUser($id, $avatars[$id] ?? '');
            if ($member !== null) {
                $out[$id] = $member;
            }
        }
        return $out;
    }

    /**
     * Resolve a user_id to the §3.3.12 view-model fields. Handle and
     * display name come from PublicIdentity: `bcc_handle` user-meta, else
     * the `member-{id}` fallback. Never `user_login`.
     *
     * @return array{user_id: int, handle: string, display_name: string, avatar_url: string}|null
     */
    private static function resolveUser(int $userId, string $avatarUrl): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $user = get_user_by('id', $userId);
        if (!$user instanceof \WP_User) {
            return null;
        }

        $identity    = PublicIdentity::forUser($user);
        $handle      = $identity['handle'];
        $displayName = $identity['display_name'];

        return [
            'user_id'      => $userId,
            'handle'       => $handle,
            'display_name' => $displayName,
            'avatar_url'   => $avatarUrl,
        ];
    }

    /**
     * Length in UTF-16 code units.
     *
     * Frontends overlay mentions[] via JS String.prototype.substring
     * which is UTF-16 code-unit indexed. Emitting byte offsets would
     * drift any time the prefix contains multi-byte UTF-8 (CJK, emoji,
     * accented Latin): silent off-by-N. Non-BMP chars (e.g. some emoji)
     * take 2 code units (surrogate pair), which converting to UTF-16
     * captures for free.
     */
    private static function utf16Length(string $text): int
    {
        if ($text === '') {
            return 0;
        }
        $utf16 = mb_convert_encoding($text, 'UTF-16', 'UTF-8');
        if (!is_string($utf16)) {
            // Fallback: code-point count (off by 1 per non-BMP char,
            // which is rare enough we accept the soft drift).
            return mb_strlen($text, 'UTF-8');
        }
        return intdiv(strlen($utf16), 2);
    }
}
