<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Core\DB\AdvisoryLock;
use BCC\Core\Log\Logger;
use BCC\Core\PeepSo\PeepSoAddPostGuard;
use BCC\Core\Security\Throttle;
use BCC\Trust\Core\Repositories\CommentRepository;
use BCC\Trust\Core\Repositories\PeepSoActivityWriter;
use BCC\Trust\Core\Repositories\ProfilePostRepository;
use BCC\Trust\Core\Repositories\StokeRepository;
use BCC\Trust\Core\Repositories\UserMiniRepository;
use BCC\Trust\Core\Support\GroupInteractionGate;
use BCC\Trust\Core\Support\MemberSummaryPrefetcher;
use BCC\Trust\Core\Support\ProfilePostAccess;
use BCC\Trust\Core\Support\ProfilePostSettings;
use BCC\Trust\Core\Support\PublicIdentity;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Posts from others": what members write on each other's profiles.
 *
 * Owner decisions (2026-12-24):
 *   - every signed-in member who can open a profile may write there, until
 *     its owner switches it off. Older posts then stay;
 *   - text only, 1,000 characters; three on one profile and ten in all
 *     within 24 hours;
 *   - shown in this section only: in no feed, not on the writer's profile;
 *   - the writer, the profile's owner and site administrators can delete.
 *     The writer isn't told;
 *   - a block between writer and owner hides the posts;
 *   - comments and stokes, on the routes every post has. What is special
 *     about them here is in ProfilePostAccess too.
 *
 * Who sees and who may write is ProfilePostAccess, never decided here.
 *
 * ⚠ Writing doesn't send `bcc_post_created`, and deleting doesn't send
 * `bcc_post_deleted`: points, streaks, celebrations and feed bells listen
 * there, and these posts earn nothing.
 *
 * @phpstan-import-type ProfilePost from ProfilePostRepository
 * @phpstan-type Permission array{allowed: bool, unlock_hint: string|null, reason_code: string|null}
 * @phpstan-type ShownPost array{id: int, body: string, author: array<string, mixed>, posted_at: string, feed_id: string, comment_count: int, stoke_count: int, viewer_has_stoked: bool, permissions: array{can_delete: Permission, can_report: Permission, can_comment: Permission, can_stoke: Permission}}
 * @phpstan-type Refusal array{error: string, message: string, data?: array{reason_code: string}}
 */
final class ProfilePostService
{
    public const PAGE_DEFAULT = 10;
    public const PAGE_MAX     = 50;

    public const REFUSED_PROFILE_LIMIT = 'profile_limit';
    public const REFUSED_DAILY_LIMIT   = 'daily_limit';

    /** Seconds a write waits for another write by the same member. */
    private const WRITE_LOCK_WAIT = 5;

    /** Reads for one page, when everything on the pages before is not for this viewer. */
    private const MAX_READS = 3;

    public function __construct(
        private readonly ProfilePostRepository $posts,
        private readonly PeepSoActivityWriter $activities,
        private readonly UserMiniRepository $accounts,
        private readonly UserViewService $members,
        private readonly CommentRepository $comments,
        private readonly StokeRepository $stokes,
    ) {
    }

    // ── reading ──────────────────────────────────────────────────────────

    /**
     * Does this viewer's page of the profile have the section at all? While
     * the switch is off, only where older posts are there to read.
     *
     * A read that fails says yes: the list then answers for itself, and a
     * failed read doesn't pass for "no section".
     */
    public function showsOn(int $viewerId, int $ownerId): bool
    {
        if ($viewerId <= 0 || !ProfilePostSettings::wasEverSaved() || !ProfilePostAccess::mayOpen($viewerId, $ownerId)) {
            return false;
        }
        if (ProfilePostSettings::isOn()) {
            return true;
        }

        try {
            return $this->posts->pageOn($ownerId, 1) !== [];
        } catch (RepositoryReadFailure) {
            return true;
        }
    }

    /**
     * One page of the section, newest first. The caller has checked that the
     * viewer may open it (ProfilePostAccess::mayOpen()).
     *
     * $linkedId is a post the viewer came for, from a bell. It is answered
     * apart, as `linked_post`, and left out of `items`, so it can stand
     * first however old it is. Null when it isn't on this profile, is gone,
     * or isn't for this viewer: the three look the same.
     *
     * @return array{items: list<ShownPost>, linked_post: ShownPost|null, pagination: array{next_cursor: string|null}, posting_enabled: bool, owner_allows: bool|null, max_length: int, permissions: array{can_write: Permission}}|Refusal
     */
    public function page(int $viewerId, int $ownerId, int $limit, int $beforeId = 0, int $linkedId = 0): array
    {
        $limit = max(1, min(self::PAGE_MAX, $limit));

        try {
            $linked = $linkedId > 0 ? $this->posts->findShown($linkedId) : null;
            if ($linked !== null && $linked['owner_id'] !== $ownerId) {
                $linked = null;
            }

            $shown = [];
            $next  = null;
            for ($read = 0; $read < self::MAX_READS; $read++) {
                $rows     = $this->posts->pageOn($ownerId, $limit + 1, $beforeId);
                $more     = count($rows) > $limit;
                $rows     = array_slice($rows, 0, $limit);
                $beforeId = $rows === [] ? 0 : $rows[count($rows) - 1]['act_id'];
                $next     = $more ? (string) $beforeId : null;

                $asked   = $read === 0 && $linked !== null ? [$linked, ...$rows] : $rows;
                $authors = ProfilePostAccess::visibleAuthors($viewerId, $ownerId, array_column($asked, 'author_id'));
                if ($authors === null) {
                    return self::unavailable();
                }
                if ($read === 0 && $linked !== null && !isset($authors[$linked['author_id']])) {
                    $linked = null;
                }

                $shown = array_values(array_filter(
                    $rows,
                    static fn (array $row): bool => isset($authors[$row['author_id']]) && $row['act_id'] !== $linkedId
                ));
                if ($shown !== [] || !$more) {
                    break;
                }
            }
        } catch (RepositoryReadFailure) {
            return self::unavailable();
        }

        $all        = $linked !== null ? [$linked, ...$shown] : $shown;
        $prefetched = $all === []
            ? null
            : MemberSummaryPrefetcher::primeFor(array_values(array_unique(array_column($all, 'author_id'))), $viewerId);

        $canWrite   = $this->canWrite($viewerId, $ownerId);
        $canComment = self::canCommentFrom($canWrite);

        $items      = $this->shapeAll($all, $viewerId, $ownerId, $canComment, $prefetched);
        $linkedPost = null;
        if ($linked !== null && ($items[0]['id'] ?? 0) === $linkedId) {
            $linkedPost = array_shift($items);
        }

        return [
            'items'           => $items,
            'linked_post'     => $linkedPost,
            'pagination'      => ['next_cursor' => $next],
            'posting_enabled' => ProfilePostSettings::isOn(),
            'owner_allows'    => ProfilePostAccess::ownerAllows($viewerId, $ownerId),
            'max_length'      => (int) BCC_TRUST_PROFILE_POST_MAX_LENGTH,
            'permissions'     => ['can_write' => $canWrite],
        ];
    }

    // ── writing ──────────────────────────────────────────────────────────

    /** @return array{post: ShownPost}|Refusal */
    public function create(int $writerId, int $ownerId, string $body): array
    {
        if ($writerId <= 0) {
            return self::error('bcc_unauthorized', 'Sign in required.');
        }
        // First, so that every attempt counts, refused ones included.
        if (!Throttle::allow(
            'profile_post',
            (int) BCC_TRUST_RATE_LIMIT_PROFILE_POST,
            (int) BCC_TRUST_RATE_WINDOW_PROFILE_POST,
            'profile_post:' . $writerId . ':burst'
        )) {
            return self::error('bcc_rate_limited', 'You are posting too fast. Try again in a few minutes.');
        }

        $clean = trim(wp_check_invalid_utf8($body));
        if ($clean === '') {
            return self::error('bcc_invalid_request', 'A post cannot be empty.');
        }
        if (mb_strlen($clean) > (int) BCC_TRUST_PROFILE_POST_MAX_LENGTH) {
            return self::error('bcc_invalid_request', sprintf('Posts cap at %d characters.', (int) BCC_TRUST_PROFILE_POST_MAX_LENGTH));
        }

        // One write per member at a time, so that two requests at once can't
        // both be the last one the limits allow. The rule is asked inside:
        // nothing that takes time stands between the answer and the write.
        $lock = 'bcc_profile_post_' . $writerId;
        if (!AdvisoryLock::acquire($lock, self::WRITE_LOCK_WAIT)) {
            return self::unavailable();
        }
        try {
            $refused = $this->writeRefusal($writerId, $ownerId, true);
            if ($refused !== null) {
                return self::refusal($refused, $writerId, $ownerId);
            }
            $row = $this->write($writerId, $ownerId, self::bodyToStore($clean));
        } finally {
            AdvisoryLock::release($lock);
        }
        if ($row === null) {
            return self::unavailable();
        }

        do_action('bcc_profile_post_created', $writerId, $ownerId, $row['act_id']);

        $post = $this->shapeAll([$row], $writerId, $ownerId, self::allowed(), null)[0] ?? null;

        return $post === null ? self::unavailable() : ['post' => $post];
    }

    /**
     * Into the trash, like a post in a feed. The comments and stokes of a
     * trashed post are out of reach with it.
     *
     * A member with no right to delete gets 403 for a post they can see and
     * 404 for any other, so the answer never says that a post they may not
     * see exists.
     *
     * No suspension check here: SuspendedWriteGate refuses a suspended
     * member's request before it reaches any route.
     *
     * @return array{deleted: true}|Refusal
     */
    public function delete(int $viewerId, int $actId): array
    {
        if ($viewerId <= 0) {
            return self::error('bcc_unauthorized', 'Sign in required.');
        }
        // The same switch and the same budget as every other post.
        if (!(bool) get_option('bcc_post_delete_enabled', true)) {
            return self::error('bcc_feature_disabled', 'Deleting posts is not available right now.');
        }
        if (!Throttle::allow('post_delete_' . $viewerId, (int) BCC_TRUST_RATE_LIMIT_POST_DELETE, (int) BCC_TRUST_RATE_WINDOW_POST_DELETE)) {
            return self::error('bcc_rate_limited', 'Too many deletions — try again in a few minutes.');
        }

        try {
            $row = $this->posts->findUndeleted($actId);
            if ($row === null) {
                return self::notFound();
            }
            $as = self::deletesAs($row, $viewerId);
            if ($as === null) {
                return $this->isShownTo($viewerId, $row)
                    ? self::error('bcc_forbidden', 'You can only delete your own posts, and posts on your own profile.')
                    : self::notFound();
            }
        } catch (RepositoryReadFailure) {
            return self::unavailable();
        }

        $postId  = $row['post_id'];
        $trashed = PeepSoAddPostGuard::pinOnly([], static fn () => wp_trash_post($postId));
        if (!$trashed instanceof \WP_Post) {
            Logger::error('[ProfilePostService] trashing a profile post failed', ['act_id' => $actId, 'post_id' => $postId]);
            return self::unavailable();
        }

        if ($as !== 'author') {
            Logger::audit('[ProfilePostService] a member\'s profile post was deleted by someone else', [
                'act_id'     => $actId,
                'post_id'    => $postId,
                'author_id'  => $row['author_id'],
                'profile_id' => $row['owner_id'],
                'deleted_by' => $viewerId,
                'deleted_as' => $as,
            ]);
        }

        return ['deleted' => true];
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * With `&`, `<` and `>` coded, WordPress's cleaning finds no tag to take
     * out and keeps every word as it was typed. Read like the text of every
     * other post: decoded once, and shown as plain text.
     */
    private static function bodyToStore(string $typed): string
    {
        return htmlspecialchars($typed, ENT_NOQUOTES, 'UTF-8');
    }

    /**
     * The post, then its activity row: readers go by the row, so they never
     * see half a post. If the row fails, the post goes again.
     *
     * Both accounts are looked up once more AFTER the write. An account that
     * was deleted in between has already been cleaned up, and nothing would
     * ever remove a post that arrived later; one deleted after this look
     * finds the post there and takes it along.
     *
     * @return ProfilePost|null
     */
    private function write(int $writerId, int $ownerId, string $body): ?array
    {
        // A title of its own: WordPress makes the address from it, and equal
        // ones cost one more query for every post that came before.
        $title  = sprintf('%s-%d-%s', ProfilePostRepository::MODULE_NAME, $writerId, bin2hex(random_bytes(8)));
        $postId = PeepSoAddPostGuard::pinOnly([], static fn () => wp_insert_post(wp_slash([
            'post_type'    => 'peepso-post',
            'post_status'  => 'publish',
            'post_author'  => $writerId,
            'post_title'   => $title,
            'post_content' => $body,
        ]), true));
        if (is_wp_error($postId) || (int) $postId <= 0) {
            return null;
        }
        $postId = (int) $postId;

        $actId = $this->activities->insert(
            $writerId,
            $ownerId,
            ProfilePostRepository::MODULE_NAME,
            $postId,
            PeepSoActivityWriter::ACCESS_MEMBERS
        );
        if ($actId <= 0 || !$this->bothExist($writerId, $ownerId)) {
            if ($actId > 0) {
                $this->activities->deleteByActId($actId);
            }
            wp_delete_post($postId, true);
            return null;
        }

        return [
            'act_id'    => $actId,
            'post_id'   => $postId,
            'author_id' => $writerId,
            'owner_id'  => $ownerId,
            'body'      => $body,
            'posted_at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    /** From the database, not WordPress's cache. A read that didn't run is "no". */
    private function bothExist(int $writerId, int $ownerId): bool
    {
        try {
            return count($this->accounts->existingIdsStrict([$writerId, $ownerId])) === 2;
        } catch (RepositoryReadFailure) {
            return false;
        }
    }

    /** The access rule, then the accounts, then the two limits. Null = may write. */
    private function writeRefusal(int $writerId, int $ownerId, bool $rightBeforeWriting): ?string
    {
        $refused = ProfilePostAccess::writeRefusal($writerId, $ownerId, $rightBeforeWriting);
        if ($refused !== null) {
            return $refused;
        }
        if ($rightBeforeWriting && !$this->bothExist($writerId, $ownerId)) {
            return ProfilePostAccess::REFUSED_UNKNOWN;
        }

        try {
            $written = $this->posts->writtenSince($writerId, $ownerId, gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS));
        } catch (RepositoryReadFailure) {
            return ProfilePostAccess::REFUSED_UNKNOWN;
        }
        if ($written['total'] >= (int) BCC_TRUST_PROFILE_POSTS_DAILY) {
            return self::REFUSED_DAILY_LIMIT;
        }

        return $written['on_profile'] >= (int) BCC_TRUST_PROFILE_POSTS_ON_ONE_PROFILE_DAILY
            ? self::REFUSED_PROFILE_LIMIT
            : null;
    }

    /** @return Permission */
    private function canWrite(int $viewerId, int $ownerId): array
    {
        $refused = $this->writeRefusal($viewerId, $ownerId, false);
        if ($refused === null) {
            return self::allowed();
        }

        return [
            'allowed'     => false,
            'unlock_hint' => self::refusal($refused, $viewerId, $ownerId)['message'],
            'reason_code' => $refused,
        ];
    }

    /**
     * May somebody who sees the posts here comment under them? From the
     * answer about writing one, so that it costs no read: whatever refuses a
     * comment ({@see ProfilePostAccess::commentRefusal()}) refuses a post as
     * well, and is asked first. What only a post needs, its limits among
     * them, doesn't stop a comment.
     *
     * @param Permission $canWrite
     * @return Permission
     */
    private static function canCommentFrom(array $canWrite): array
    {
        return in_array($canWrite['reason_code'], [
            ProfilePostAccess::REFUSED_OFF,
            ProfilePostAccess::REFUSED_RESTRICTED,
            ProfilePostAccess::REFUSED_OWNER_CLOSED,
            ProfilePostAccess::REFUSED_UNKNOWN,
        ], true) ? $canWrite : self::allowed();
    }

    /** @return Permission */
    private static function allowed(): array
    {
        return ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null];
    }

    /**
     * What a member is told who may not write here. Comments answer with it
     * too ({@see CommentService::createComment()}).
     *
     * @return Refusal
     */
    public static function refusal(string $reason, int $writerId, int $ownerId): array
    {
        if ($reason === ProfilePostAccess::REFUSED_UNKNOWN) {
            return self::unavailable();
        }
        [$code, $message] = match ($reason) {
            ProfilePostAccess::REFUSED_OFF            => ['bcc_feature_disabled', 'Posting on profiles is not available right now.'],
            ProfilePostAccess::REFUSED_OWN_PROFILE    => ['bcc_forbidden', 'This section is for posts from others.'],
            ProfilePostAccess::REFUSED_RESTRICTED     => ['bcc_forbidden', 'Your account is currently restricted.'],
            ProfilePostAccess::REFUSED_OWNER_CLOSED   => ['bcc_forbidden', self::nameOf($ownerId, $writerId) . ' doesn’t take posts from others right now.'],
            ProfilePostAccess::REFUSED_WRITER_PRIVATE => ['bcc_forbidden', 'Your profile is set to “Only me”, so others couldn’t see who wrote. Change it in Privacy to write here.'],
            self::REFUSED_PROFILE_LIMIT               => ['bcc_rate_limited', 'You can write to the same member 3 times a day. Try again tomorrow.'],
            self::REFUSED_DAILY_LIMIT                 => ['bcc_rate_limited', 'You can write 10 posts a day on other profiles. Try again tomorrow.'],
            default                                   => ['bcc_forbidden', 'This profile is private.'],
        };

        return ['error' => $code, 'message' => $message, 'data' => ['reason_code' => $reason]];
    }

    private static function nameOf(int $memberId, int $viewerId): string
    {
        $user = get_userdata($memberId);

        return $user === false ? 'This member' : PublicIdentity::forUser($user, $viewerId)['display_name'];
    }

    /**
     * @param ProfilePost $row
     * @throws RepositoryReadFailure
     */
    private function isShownTo(int $viewerId, array $row): bool
    {
        if (!ProfilePostAccess::mayOpen($viewerId, $row['owner_id']) || $this->posts->findShown($row['act_id']) === null) {
            return false;
        }
        $authors = ProfilePostAccess::visibleAuthors($viewerId, $row['owner_id'], [$row['author_id']]);

        return isset($authors[$row['author_id']]);
    }

    /**
     * In whose right this member deletes the post, or null for none.
     *
     * @param ProfilePost $row
     */
    private static function deletesAs(array $row, int $viewerId): ?string
    {
        return match (true) {
            $row['author_id'] === $viewerId     => 'author',
            $row['owner_id'] === $viewerId      => 'profile_owner',
            current_user_can('manage_options')  => 'admin',
            default                             => null,
        };
    }

    /**
     * A post whose author has no account any more is left out. The counts are
     * one read each for all rows, and this reader's, as on a post in a feed.
     *
     * @param list<ProfilePost>         $rows       all on $ownerId's profile
     * @param Permission                $canComment
     * @param array<string, mixed>|null $prefetched a MemberSummaryPrefetcher bundle for the authors
     * @return list<ShownPost>
     */
    private function shapeAll(array $rows, int $viewerId, int $ownerId, array $canComment, ?array $prefetched): array
    {
        if ($rows === []) {
            return [];
        }
        $actIds   = array_column($rows, 'act_id');
        $comments = $this->comments->countsByParentPostIds(array_column($rows, 'post_id'), GroupInteractionGate::hideBlockedFor($viewerId), $ownerId);
        $stokes   = $this->stokes->countsByActIds($actIds);
        $stoked   = $this->stokes->viewerStokedActIds($viewerId, $actIds);

        $out = [];
        foreach ($rows as $row) {
            $author = $this->members->getSummary($row['author_id'], $viewerId, $prefetched);
            if ($author === null) {
                continue;
            }
            $actId  = $row['act_id'];
            $posted = strtotime($row['posted_at'] . ' UTC');
            $out[]  = [
                'id'                => $actId,
                'body'              => $row['body'],
                'author'            => $author,
                'posted_at'         => gmdate('c', $posted === false ? 0 : $posted),
                'feed_id'           => 'feed_' . $actId,
                'comment_count'     => $comments[$row['post_id']] ?? 0,
                'stoke_count'       => $stokes[$actId] ?? 0,
                'viewer_has_stoked' => $stoked[$actId] ?? false,
                'permissions'       => [
                    'can_delete'  => self::deletesAs($row, $viewerId) !== null ? self::allowed() : self::withheld('not_yours'),
                    'can_report'  => $row['author_id'] !== $viewerId ? self::allowed() : self::withheld('own_post'),
                    'can_comment' => $canComment,
                    'can_stoke'   => self::allowed(),
                ],
            ];
        }

        return $out;
    }

    /** @return Permission */
    private static function withheld(string $reason): array
    {
        return ['allowed' => false, 'unlock_hint' => null, 'reason_code' => $reason];
    }

    /** @return array{error: string, message: string} */
    private static function error(string $code, string $message): array
    {
        return ['error' => $code, 'message' => $message];
    }

    /** @return array{error: string, message: string} */
    private static function notFound(): array
    {
        return self::error('bcc_not_found', 'Post not found.');
    }

    /** @return array{error: string, message: string} */
    private static function unavailable(): array
    {
        return self::error('bcc_unavailable', 'Posts from others are temporarily unavailable. Please try again.');
    }
}
