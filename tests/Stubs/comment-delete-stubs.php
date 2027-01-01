<?php
/**
 * Stubs for CommentDeleteEvidenceEventTest (subprocess-only).
 *
 * Fakes, per the house "fake-at-FQN, guarded" convention:
 *   - `do_action` in the CommentService namespace (capture-only), so the
 *     test can assert the exact `bcc_comment_deleted` arg tuple.
 *   - bcc-core's static PeepSoCommentWriter at its FQN (configurable
 *     success/failure, records the wp_post id it was asked to trash).
 *   - The final CommentRepository at its FQN — a registry-backed
 *     getCommentMeta so the test seeds the CommentMetaRow shape without
 *     a DB. Safe to define at FQN because the consuming test is
 *     #[RunTestsInSeparateProcesses]: the real class is never loaded in
 *     that subprocess (same isolation contract as
 *     feed-comment-gating-stubs.php).
 *
 * @package BCC\Trust\Tests
 */

declare(strict_types=1);

namespace {
    require_once dirname(__DIR__) . '/Support/SuspendedMembers.php';
    require_once __DIR__ . '/blocked-pairs-stubs.php';

    if (!function_exists('user_can')) {
        function user_can(int $userId, string $capability): bool
        {
            return $capability === 'manage_options'
                && in_array($userId, \BCC\Trust\Tests\Support\SuspendedMembers::$admins, true);
        }
    }

    if (!function_exists('get_current_user_id')) {
        /** Nobody: the rules ask about the member they are given, never the request's user. */
        function get_current_user_id(): int
        {
            return 0;
        }
    }
}

namespace BCC\Trust\Core\Services {
    if (!function_exists(__NAMESPACE__ . '\\do_action')) {
        /** Capture-only action fake (namespace-first resolution). */
        function do_action(string $hook, mixed ...$args): void
        {
            \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$actions[] = [$hook, $args];
        }
    }

    // F-47: CommentService::gateForParent() reads the parent's group tag.
    if (!function_exists(__NAMESPACE__ . '\\get_post_meta')) {
        /** @return mixed */
        function get_post_meta(int $postId, string $key = '', bool $single = false)
        {
            return \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$postMeta[$postId][$key] ?? '';
        }
    }
}

namespace BCC\Core\Repositories {
    // F-47: the parent activity a comment route resolves from its feed_id.
    if (!class_exists(PeepSoActivityRepository::class, false)) {
        final class PeepSoActivityRepository
        {
            /**
             * ⚠⚠ THE FULL SIGNATURE MATTERS, and a short one is worse than
             * useless here. PHP silently DISCARDS extra positional
             * arguments to a user-defined method, so while this took only
             * `$actId` the §F-02 audience read — `getById($actId, null,
             * $friends, true, $viewer)` — was accepted and ignored. The
             * gate was inert on this harness and every refusal test would
             * have passed for the wrong reason: exactly the bug a stubbed
             * collaborator hides.
             *
             * ⚠ The §F-02 behaviour below is MODELLED, not real. bcc-core
             * owns the predicate (the STRICTER of the post's `act_access`
             * and its author's `usr_profile_acc`, over ranges) and tests it
             * against rendered SQL in ActivityPerPostVisibilityTest. What
             * is reproduced here is only its observable contract: with
             * enforcement on, an act this viewer may not see does not come
             * back. That is all a bcc-trust test can honestly assert.
             *
             * @param list<int>|null $allowedModuleIds
             * @param list<int>|null $viewerFriendIds
             */
            public static function getById(
                int $actId,
                ?array $allowedModuleIds = null,
                ?array $viewerFriendIds = null,
                bool $enforcePostVisibility = false,
                int $viewerId = 0
            ): ?object {
                \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$getByIdCalls[] = [
                    'act_id'  => $actId,
                    'enforce' => $enforcePostVisibility,
                    'viewer'  => $viewerId,
                    'friends' => $viewerFriendIds,
                    'modules' => $allowedModuleIds,
                ];

                $row = \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$activities[$actId] ?? null;
                if ($row === null) {
                    return null;
                }

                if ($enforcePostVisibility
                    && in_array(
                        $actId,
                        \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$f02Hidden,
                        true
                    )
                ) {
                    return null;
                }

                return $row;
            }
        }
    }

    // F-47: the membership read behind the comment gate. No row → not a member.
    if (!class_exists(PeepSoGroupRepository::class, false)) {
        final class PeepSoGroupRepository
        {
            public static function getMembershipStatus(int $userId, int $groupId): ?string
            {
                \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$membershipReads[] = [$userId, $groupId];

                return \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$memberships[$userId][$groupId] ?? null;
            }

            /** @param list<int> $groupIds */
            public static function allPublishedOrUnknown(array $groupIds): ?bool
            {
                return array_diff($groupIds, \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$publishedGroups) === [];
            }
        }
    }
}

namespace BCC\Trust\Tests\Stubs {
    final class CommentDeleteFakes
    {
        /** @var list<array{0: string, 1: array<int, mixed>}> */
        public static array $actions = [];

        /** @var list<int> wp_post ids PeepSoCommentWriter::deleteComment received */
        public static array $writerCalls = [];

        public static bool $writerResult = true;

        /** @var list<array{0: string, 1: int|null, 2: array<string, mixed>, 3: string|null, 4: int|null}> every AuditLogger::log() */
        public static array $audit = [];

        /** What PeepSoCommentWriter::addComment() answers: the new comment's wp_post id (0 = refused). */
        public static int $newCommentPostId = 0;

        /** @var list<int> the post each addComment() was asked to comment on */
        public static array $commentedOn = [];

        /** @var array<int, object> act_id => PeepSoActivityRepository::getById() row */
        public static array $activities = [];

        /** @var array<int, array<string, mixed>> post_id => meta key => value */
        public static array $postMeta = [];

        /**
         * Act ids the repository reports as PUBLISHED COMMENTS — what
         * FeedItemGate::isCommentAct() asks.
         *
         * ⚠ Read by BOTH paths: the instance `metaByActId` (a caller that
         * injects the repository) and the container's repository (a static
         * gate that does not). They must not be able to disagree.
         */
        public static array $commentActs = [];

        /** @var array<int, array<int, string>> user_id => group_id => gm_user_status */
        public static array $memberships = [];

        /** @var list<array{0: int, 1: int}> every membership read: user_id, group_id */
        public static array $membershipReads = [];

        /**
         * The communities that are published. A community that is not here has
         * no context, as in production, and nobody reads or writes in it.
         *
         * @var list<int>
         */
        public static array $publishedGroups = [];

        /** The container's groupsService(); null = CommentFakeGroupsService. */
        public static ?object $groupsService = null;

        /**
         * Act ids the §F-02 predicate refuses when enforcement is ON — i.e.
         * posts whose audience excludes the viewer.
         *
         * @var list<int>
         */
        public static array $f02Hidden = [];

        /**
         * Every PeepSoActivityRepository::getById() call, in order, so a
         * test can assert the audience read actually carried
         * `enforce = true` for the RIGHT viewer — not merely that a
         * refusal happened, which a broken gate could also produce.
         *
         * @var list<array{act_id: int, enforce: bool, viewer: int, friends: list<int>|null, modules: list<int>|null}>
         */
        public static array $getByIdCalls = [];

        /**
         * Permissions::is_admin(), for the §F-02 exemption. Fixture-driven
         * rather than a hard-coded false, because "an admin is NOT
         * filtered" is a control the audience gate needs: without it, a
         * gate that refused everybody would satisfy every refusal
         * assertion in the suite.
         */
        public static bool $isAdmin = false;

        /**
         * Parent post ids the comment LIST read was reached for. A gate
         * that refuses leaves this empty, so a test can assert the thread
         * was never even queried rather than only that the response had
         * no items.
         *
         * @var list<int>
         */
        public static array $listReads = [];

        /** @var list<int> whose blocks each of those reads applied (0 = nobody's) */
        public static array $listHidesFor = [];

        /** @var list<int>|null act ids moderation has hidden; null = that read does not run */
        public static ?array $hiddenByModeration = [];

        /** The comment list cannot be read. */
        public static bool $listUnreadable = false;

        public static function reset(): void
        {
            self::$actions      = [];
            self::$writerCalls  = [];
            self::$writerResult = true;
            self::$audit        = [];
            self::$newCommentPostId = 0;
            self::$commentedOn  = [];
            \BCC\Trust\Tests\Support\SuspendedMembers::reset();
            \BCC\Trust\Tests\Support\BlockedPairs::reset();
            self::$activities   = [];
            self::$postMeta     = [];
            self::$memberships  = [];
            self::$membershipReads = [];
            self::$publishedGroups = [];
            self::$groupsService   = null;
            self::$f02Hidden    = [];
            self::$getByIdCalls = [];
            self::$isAdmin      = false;
            self::$listReads    = [];
            self::$listHidesFor = [];
            self::$listUnreadable = false;
            self::$hiddenByModeration = [];
            self::$commentActs  = [];

            // F-461: the comment gate reads a post's group facts from the
            // database (PostGroupFactsRepository), never get_post_meta().
            // By default the "database" answers from $postMeta, so a test's
            // meta fixture keeps its meaning; wpdb()->dbRows overrides it.
            $GLOBALS['wpdb'] = new \BCC\Trust\Tests\Support\PostGroupFactsWpdb(
                static fn (int $postId, string $key): mixed => self::$postMeta[$postId][$key] ?? ''
            );
        }

        /** The F-461 group-facts read's `$wpdb` (installed by reset()). */
        public static function wpdb(): \BCC\Trust\Tests\Support\PostGroupFactsWpdb
        {
            $wpdb = $GLOBALS['wpdb'] ?? null;
            \PHPUnit\Framework\Assert::assertInstanceOf(\BCC\Trust\Tests\Support\PostGroupFactsWpdb::class, $wpdb);
            return $wpdb;
        }
    }
}

namespace BCC\Trust\Tests\Stubs {
    /** The community rule, from the fixtures above: GroupsService's own answers. */
    final class CommentFakeGroupsService
    {
        /** @return array{isMember: bool}|null */
        public function resolveGroupAccess(int $viewerId, int $groupId): ?array
        {
            if (!in_array($groupId, CommentDeleteFakes::$publishedGroups, true)) {
                return null;
            }

            return ['isMember' => $this->status($viewerId, $groupId, \BCC\Trust\Core\Services\CommentService::READ_ALLOWED_STATUSES)];
        }

        public function viewerCanAuthorInGroup(int $viewerId, int $groupId): bool
        {
            return $this->status($viewerId, $groupId, \BCC\Trust\Core\Support\PublicAllPolicy::POSTING_CAPABLE_STATUSES);
        }

        /** @param list<string> $allowed */
        private function status(int $viewerId, int $groupId, array $allowed): bool
        {
            return in_array(CommentDeleteFakes::$memberships[$viewerId][$groupId] ?? null, $allowed, true);
        }
    }
}

namespace BCC\Core\Permissions {
    // createComment()'s suspension gate (bcc-core is not autoloadable in
    // the unit suite). Not suspended: the F-265 cases test what follows it.
    if (!class_exists(Permissions::class, false)) {
        final class Permissions
        {
            public static function is_not_suspended(int $userId, bool $allowAdminBypass = true): bool
            {
                return true;
            }

            /**
             * ⚠ REQUIRED since the §F-02 audience gate reached these
             * paths: ProfileAccess::viewerIsExemptFromVisibility() guards
             * on class_exists() and then calls this. The class EXISTS here
             * (that is the point of the stub), so a missing method is a
             * FATAL — "Call to undefined method …::is_admin()" — rather
             * than a failed assertion, which reads like a broken test
             * instead of an incomplete stub.
             *
             * false = an ordinary viewer, which is what these suites are
             * about; the admin exemption has its own coverage.
             */
            public static function is_admin(): bool
            {
                return \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$isAdmin;
            }
        }
    }
}

namespace BCC\Trust\Core\Security {
    if (!class_exists(AuditLogger::class, false)) {
        final class AuditLogger
        {
            /** @param array<string, mixed> $meta */
            public static function log(string $action, ?int $targetId = null, array $meta = [], ?string $targetType = null, ?int $userId = null): void
            {
                \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$audit[] = [$action, $targetId, $meta, $targetType, $userId];
            }
        }
    }
}

namespace BCC\Core\PeepSo {
    if (!class_exists(PeepSoCommentWriter::class, false)) {
        final class PeepSoCommentWriter
        {
            public static function addComment(int $parentPostId, int $authorId, string $content, int $parentModuleId, bool $hasMedia): int
            {
                \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$commentedOn[] = $parentPostId;

                return \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$newCommentPostId;
            }

            public static function deleteComment(int $commentPostId): bool
            {
                \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$writerCalls[] = $commentPostId;
                return \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$writerResult;
            }
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    if (!class_exists(CommentRepository::class, false)) {
        class CommentRepository
        {
            // Mirrors the real constants: CommentService::normalizeSort()
            // reads them on every list call (F-47 drives listByFeedId).
            public const SORT_NEW      = 'new';
            public const SORT_TOP      = 'top';
            public const SORT_RELEVANT = 'relevant';

            public const MEDIA_META_KEY  = 'comment_media_key';
            public const PARENT_META_KEY = 'comment_parent_key';

            /** @var array<int, object> act_id => CommentMetaRow-shaped object */
            public array $metaByActId = [];

            public function getCommentMeta(int $commentActId): ?object
            {
                if (in_array($commentActId, \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$commentActs, true)) {
                    return (object) [
                        'act_id'         => $commentActId,
                        'parent_post_id' => 4242,
                        'parent_act_id'  => 77,
                        'author_id'      => 9,
                    ];
                }

                return $this->metaByActId[$commentActId] ?? null;
            }

            /** The new comment's own row; only that it is there matters. */
            public function getCommentRowByPostId(int $commentPostId): object
            {
                return (object) ['act_id' => $commentPostId + 1];
            }

            /**
             * The list read, for the paths that get PAST the gate.
             *
             * ⚠ Returns an EMPTY page on purpose. With no rows,
             * CommentService never reaches the badge, vouch or handle
             * resolvers (it short-circuits on an empty author set), so an
             * "allowed" assertion needs no further doubles. The page's
             * CONTENTS are not what the audience gate is about — whether
             * the read happens at all is.
             *
             * @return list<object>
             */
            public function listByParentPostId(
                int $parentPostId,
                string $sort,
                ?string $cursorKey,
                ?int $cursorActId,
                int $limit,
                int $hideBlockedFor
            ): array {
                \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$listReads[]    = $parentPostId;
                \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$listHidesFor[] = $hideBlockedFor;
                if (\BCC\Trust\Tests\Stubs\CommentDeleteFakes::$listUnreadable) {
                    throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure(self::class, __FUNCTION__, 'gone');
                }

                return [];
            }
        }
    }
}

namespace BCC\Core\Feed {
    // F-345: FeedItemGate reads bcc-core's public-feed allowlist, and
    // bcc-core is not autoloadable in this suite. This double carries the
    // allowlist's shape; FeedItemGateTest pins the gate against the REAL
    // bcc-core FeedItemNormalizer.
    if (!class_exists(__NAMESPACE__ . '\FeedItemNormalizer', false)) {
        final class FeedItemNormalizer
        {
            public const PROFILE_POST_MODULE_ID = 209;

            /** @return list<int> */
            public static function publicFeedModuleIds(): array
            {
                return [1, 4, 200, 201, 202, 203, 204, 205];
            }
        }
    }
}

/*
 * The container seam. `FeedItemGate::isCommentAct()` reaches through it when
 * a caller hands in no repository — which is every static REST gate, and
 * PostsService::deletePost among them.
 *
 * ⚠ Guarded with `false` as the 2nd argument: the default AUTOLOADS the real
 * class and then skips the double, so the suite would silently run
 * production code.
 */
namespace BCC\Trust\Core {
    if (!class_exists(__NAMESPACE__ . '\\Plugin', false)) {
        final class Plugin
        {
            private static ?self $instance = null;

            public static function instance(): self
            {
                return self::$instance ??= new self();
            }

            public function commentRepository(): Repositories\CommentRepository
            {
                return new Repositories\CommentRepository();
            }

            /** Whether moderation has hidden a comment: HiddenActivityRepository's own answer shape. */
            public function hiddenActivityRepository(): object
            {
                return new class {
                    /**
                     * @param list<int> $actIds
                     * @return list<int>|null
                     */
                    public function hiddenAmong(array $actIds): ?array
                    {
                        $hidden = \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$hiddenByModeration;

                        return $hidden === null ? null : array_values(array_intersect($actIds, $hidden));
                    }
                };
            }

            /** No marks, in HelpfulMarkRepository's own answer shape. */
            public function helpfulMarkRepository(): object
            {
                return new class {
                    /**
                     * @param list<int> $actIds
                     * @return array<int, array{helpful_count: int, viewer_has_marked: bool}>
                     */
                    public function statesByActIds(array $actIds, int $viewerId): array
                    {
                        return array_fill_keys($actIds, ['helpful_count' => 0, 'viewer_has_marked' => false]);
                    }
                };
            }

            public function groupsService(): object
            {
                return \BCC\Trust\Tests\Stubs\CommentDeleteFakes::$groupsService
                    ?? new \BCC\Trust\Tests\Stubs\CommentFakeGroupsService();
            }

            public function userInfoRepository(): \BCC\Trust\Tests\Support\SuspendedMembers
            {
                return new \BCC\Trust\Tests\Support\SuspendedMembers();
            }
        }
    }
}
