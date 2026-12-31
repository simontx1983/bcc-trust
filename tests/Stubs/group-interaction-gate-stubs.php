<?php
/**
 * Stubs for GroupInteractionGateTest (subprocess-only).
 *
 * The gate touches four collaborators, each doubled at its REAL FQCN so the
 * production class resolves them unchanged:
 *   - BCC\Core\Repositories\PeepSoActivityRepository::getById (bcc-core is
 *     not autoloadable in the unit suite);
 *   - BCC\Trust\Core\Plugin, exposing commentRepository() + groupsService();
 *   - the comment repository's getCommentMeta();
 *   - get_post_meta() / get_post_type().
 *
 * ⚠ Faithful shapes, on purpose. getCommentMeta() answers ONLY for acts that
 * are published comments with a parent (as the real query's
 * `act_comment_object_id > 0 AND post_status = 'publish'` does), and a
 * comment's own wp_post carries NO `peepso_group_id`, as in production. A
 * double that put the group id on the comment post would make the bypass
 * case pass without the fix.
 *
 * Fixture ($GLOBALS['__bcc_gig']):
 *   acts        array<int, array{external_id:int, author?:int}> act_id → activity row
 *   post_author array<int, int>                           post_id → post_author
 *   comments    array<int, array{parent_post_id:int, parent_act_id?:int, author?:int}> act_id → published comment meta
 *   post_status array<int, string>                        post_id → post_status (default publish);
 *                                                         getById's act_status reads it, as the
 *                                                         real `p.post_status AS act_status` does
 *   hidden      list<int>                                 moderation-hidden act_ids (F-265)
 *   post_type   array<int, string>                        post_id → post_type
 *   group_of    array<int, int>                           post_id → peepso_group_id
 *   members     array<string, bool>                       "user:group" → isMember
 *   access_calls list<array{int,int}>                     [userId, groupId] per lookup
 */

declare(strict_types=1);

namespace BCC\Core\Repositories {

    class PeepSoActivityRepository
    {
        /**
         * ⚠⚠ THE §F-02 PARAMETERS ARE LOAD-BEARING. PHP silently DISCARDS
         * extra positional arguments to a user-defined method, so while
         * this took only ($actId, $allowedModuleIds) the audience read —
         * `getById($actId, null, $friends, true, $viewer)` — was accepted
         * and its enforcement thrown away. The gate was INERT in this
         * suite: it could never refuse, so every "a non-group post
         * passes" test passed whether the gate worked or not.
         *
         * ⚠ The predicate is MODELLED here (a list of act ids the viewer
         * may not see). bcc-core owns and tests the real one.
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
            $row = $GLOBALS['__bcc_gig']['acts'][$actId] ?? null;
            if ($row === null) {
                return null;
            }
            // Faithful to the real query: an allowlist is a SQL `IN (...)` on
            // act_module_id, and an empty list matches nothing.
            $module = (int) ($row['module'] ?? 1);
            if ($allowedModuleIds !== null && !in_array($module, $allowedModuleIds, true)) {
                return null;
            }
            if ($enforcePostVisibility) {
                $GLOBALS['__bcc_gig']['f02_reads'][] = ['act_id' => $actId, 'viewer' => $viewerId];
                if (in_array($actId, $GLOBALS['__bcc_gig']['f02_hidden'] ?? [], true)) {
                    return null;
                }
            }
            $GLOBALS['__bcc_gig']['allowlists'][] = $allowedModuleIds;
            return (object) [
                'act_id'          => $actId,
                'act_external_id' => $row['external_id'],
                'act_module_id'   => $module,
                'act_user_id'     => $row['author'] ?? 0,
                'act_status'      => $GLOBALS['__bcc_gig']['post_status'][(int) $row['external_id']] ?? 'publish',
            ];
        }

        public static function getModuleIdByActId(int $actId): ?string
        {
            $row = $GLOBALS['__bcc_gig']['acts'][$actId] ?? null;

            return $row === null ? null : (string) ($row['module'] ?? 1);
        }

        /** As the real one: an unfiltered getById() for the act's author. */
        public static function getAuthorId(int $actId): int
        {
            return (int) ($GLOBALS['__bcc_gig']['acts'][$actId]['author'] ?? 0);
        }
    }
}

namespace BCC\Trust\Core\Tests\Stubs {

    final class GigCommentRepository
    {
        public function getCommentMeta(int $commentActId): ?object
        {
            $c = $GLOBALS['__bcc_gig']['comments'][$commentActId] ?? null;
            if ($c === null) {
                return null;
            }
            return (object) [
                'act_id'         => $commentActId,
                'parent_post_id' => $c['parent_post_id'],
                'parent_act_id'  => $c['parent_act_id'] ?? 0,
                'author_id'      => $c['author'] ?? 0,
            ];
        }
    }

    /** The stoke and the helpful-mark tables: "act:user" in $GLOBALS['__bcc_gig']['reactions']. */
    final class GigReactions
    {
        public function __construct(private string $table)
        {
        }

        public function addStoke(int $actId, int $userId): bool
        {
            $GLOBALS['__bcc_gig']['reactions'][$this->table]["{$actId}:{$userId}"] = true;
            return true;
        }

        public function removeStoke(int $actId, int $userId): bool
        {
            unset($GLOBALS['__bcc_gig']['reactions'][$this->table]["{$actId}:{$userId}"]);
            return true;
        }

        public function viewerHasStoked(int $actId, int $userId): bool
        {
            return isset($GLOBALS['__bcc_gig']['reactions'][$this->table]["{$actId}:{$userId}"]);
        }

        public function addMark(int $actId, int $userId): int
        {
            return (int) $this->addStoke($actId, $userId);
        }

        public function removeMark(int $actId, int $userId): int
        {
            $had = $this->viewerHasStoked($actId, $userId);
            $this->removeStoke($actId, $userId);
            return (int) $had;
        }

        public function viewerHasMarked(int $actId, int $userId): bool
        {
            return $this->viewerHasStoked($actId, $userId);
        }

        public function countForActivity(int $actId): int
        {
            return count(array_filter(
                array_keys($GLOBALS['__bcc_gig']['reactions'][$this->table] ?? []),
                static fn (string $key): bool => str_starts_with($key, $actId . ':')
            ));
        }

        /** @return array<int, int> */
        public function heatByActIds(array $actIds): array
        {
            return [];
        }
    }

    final class GigGroupsService
    {
        /** @return array{isMember: bool}|null */
        public function resolveGroupAccess(int $userId, int $groupId): ?array
        {
            $GLOBALS['__bcc_gig']['access_calls'][] = [$userId, $groupId];
            $key = $userId . ':' . $groupId;
            if (!array_key_exists($key, $GLOBALS['__bcc_gig']['members'])) {
                return null;
            }
            return ['isMember' => $GLOBALS['__bcc_gig']['members'][$key]];
        }
    }
}

namespace BCC\Trust\Core\Repositories {

    /**
     * Double at the REAL FQCN: the class is final, and the gate passes it
     * to FeedItemReportVisibility::isLiveWith(), which is typed on it.
     */
    final class HiddenActivityRepository
    {
        public function exists(int $actId): bool
        {
            return in_array($actId, $GLOBALS['__bcc_gig']['hidden'] ?? [], true);
        }
    }
}

namespace BCC\Trust\Core {

    final class Plugin
    {
        private static ?self $instance = null;

        public static function instance(): self
        {
            return self::$instance ??= new self();
        }

        public function commentRepository(): Tests\Stubs\GigCommentRepository
        {
            return new Tests\Stubs\GigCommentRepository();
        }

        public function hiddenActivityRepository(): Repositories\HiddenActivityRepository
        {
            return new Repositories\HiddenActivityRepository();
        }

        public function stokeRepository(): Tests\Stubs\GigReactions
        {
            return new Tests\Stubs\GigReactions('stokes');
        }

        public function helpfulMarkRepository(): Tests\Stubs\GigReactions
        {
            return new Tests\Stubs\GigReactions('marks');
        }

        public function userInfoRepository(): \BCC\Trust\Tests\Support\SuspendedMembers
        {
            return new \BCC\Trust\Tests\Support\SuspendedMembers();
        }

        public function groupsService(): Tests\Stubs\GigGroupsService
        {
            return new Tests\Stubs\GigGroupsService();
        }
    }
}

namespace {

    if (!class_exists('WP_REST_Response')) {
        class WP_REST_Response
        {
            /** @var mixed */
            public $data;
            public int $status;

            /** @param mixed $data */
            public function __construct($data = null, int $status = 200)
            {
                $this->data   = $data;
                $this->status = $status;
            }

            /** @return mixed */
            public function get_data()
            {
                return $this->data;
            }

            public function get_status(): int
            {
                return $this->status;
            }
        }
    }

    if (!function_exists('get_post_meta')) {
        /** @return mixed */
        function get_post_meta($postId, $key = '', $single = false)
        {
            if ($key !== 'peepso_group_id') {
                return '';
            }
            $g = $GLOBALS['__bcc_gig']['group_of'][(int) $postId] ?? null;
            return $g === null ? '' : (string) $g;
        }
    }

    if (!function_exists('get_post_field')) {
        function get_post_field(string $field, int $postId): string
        {
            return $field === 'post_author' ? (string) ($GLOBALS['__bcc_gig']['post_author'][$postId] ?? '') : '';
        }
    }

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
        /** Nobody: the gate asks about the member it is given, never the request's user. */
        function get_current_user_id(): int
        {
            return 0;
        }
    }

    if (!function_exists('get_post_type')) {
        /** @return string|false */
        function get_post_type($post = null)
        {
            return $GLOBALS['__bcc_gig']['post_type'][(int) $post] ?? false;
        }
    }

    if (!function_exists('get_post_status')) {
        /** @return string|false */
        function get_post_status($post = null)
        {
            return $GLOBALS['__bcc_gig']['post_status'][(int) $post] ?? 'publish';
        }
    }
}
