<?php
/**
 * Fixture-backed stubs for the claim tests (PageClaimWatchesTest,
 * PageClaimOwnerMembershipTest, PageClaimReleaseTest).
 *
 * Loaded ONLY inside a PHPUnit subprocess (RunTestsInSeparateProcesses).
 * Fakes the repositories, PeepSo's page members and the logger at their FQNs,
 * so the REAL PeepSoIntegration runs against an in-memory page.
 *
 * Fixture shape ($GLOBALS['__bcc_drain']):
 *   ended          list<array{int, int}> deleteForNewOwner() calls [page, owner]
 *   fail_delete    bool                  that DELETE fails
 *   delete_matches int                   rows it removes
 *   queued         list<int>             pages put in the queue that counts them again
 *   author_reads   int                   post_author reads
 *   errors, warnings                     Logger calls [message, ctx]
 */

declare(strict_types=1);

namespace {
    if (!class_exists('WP_Post', false)) {
        class WP_Post
        {
            public string $post_type = 'peepso-page';

            public function __construct(public int $post_author)
            {
            }
        }
    }

    // F-334: what a failed wp_update_post(..., true) returns.
    if (!class_exists('WP_Error', false)) {
        class WP_Error
        {
            public function __construct(private string $code = '', private string $message = '')
            {
            }

            public function get_error_code(): string
            {
                return $this->code;
            }

            public function get_error_message(): string
            {
                return $this->message;
            }
        }
    }

    if (!function_exists('__bcc_drain_state')) {
        function __bcc_drain_state(): array { return $GLOBALS['__bcc_drain']; }
    }

    // F-299: PeepSo Pages' membership model, backed by
    // $GLOBALS['__bcc_drain']['page_members'][pageId][userId] = status.
    // Mirrors the real one: member_join() inserts `member` only when there is
    // no row (an existing row is re-set to `member`); member_modify() updates
    // an EXISTING row only (an UPDATE that matches nothing still "succeeds");
    // both re-read the flags. Knobs: `fail_join`, `fail_modify` (bool).
    //
    // F-360: a pair may hold SEVERAL rows (no unique (page, user) key): give
    // `page_members[pageId][userId]` a list of statuses in pm_id order. Like
    // the real model, init() then reads ONE row (`LIMIT 1`, no ORDER BY —
    // modelled as the first), and member_modify() rewrites EVERY row of the
    // pair (its UPDATE matches on page + user only).
    if (!function_exists('__bcc_pm_rows')) {
        /** @return list<string> the pair's statuses in pm_id order */
        function __bcc_pm_rows(int $pageId, int $userId): array
        {
            $rows = $GLOBALS['__bcc_drain']['page_members'][$pageId][$userId] ?? [];

            return is_array($rows) ? array_values($rows) : [$rows];
        }
    }
    if (!class_exists('PeepSoPageUser', false)) {
        class PeepSoPageUser
        {
            /** @var string|false */
            public $role = false;
            public bool $is_member = false;
            public bool $is_owner  = false;

            public function __construct(private int $page_id, private ?int $user_id = null)
            {
                $this->init();
            }

            private function init(): void
            {
                $role            = __bcc_pm_rows($this->page_id, (int) $this->user_id)[0] ?? false;
                $this->role      = $role;
                $this->is_member = is_string($role) && str_starts_with($role, 'member');
                $this->is_owner  = $role === 'member_owner';
            }

            public function member_join(): bool
            {
                $GLOBALS['__bcc_drain']['page_writes'][] = ['join', $this->page_id, (int) $this->user_id];
                if (!empty($GLOBALS['__bcc_drain']['fail_join'])) {
                    return false;
                }
                if (__bcc_pm_rows($this->page_id, (int) $this->user_id) !== []) {
                    return $this->member_modify('member'); // the real join on an existing row
                }
                $GLOBALS['__bcc_drain']['page_members'][$this->page_id][(int) $this->user_id] = 'member';
                $this->init();
                return true;
            }

            public function member_modify(string $role): bool
            {
                $GLOBALS['__bcc_drain']['page_writes'][] = ['modify', $this->page_id, (int) $this->user_id, $role];
                if (!empty($GLOBALS['__bcc_drain']['fail_modify'])) {
                    return false;
                }
                $current = $GLOBALS['__bcc_drain']['page_members'][$this->page_id][(int) $this->user_id] ?? null;
                if (is_array($current)) {
                    $GLOBALS['__bcc_drain']['page_members'][$this->page_id][(int) $this->user_id] = array_fill(0, count($current), $role);
                } elseif ($current !== null) {
                    $GLOBALS['__bcc_drain']['page_members'][$this->page_id][(int) $this->user_id] = $role;
                }
                $this->init();
                return true;
            }
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    if (!class_exists(PageFollowRepository::class, false)) {
        final class PageFollowRepository
        {
            /** The rows a new owner ends; `fail_delete` makes the DELETE fail. */
            public function deleteForNewOwner(int $pageId, int $ownerId): int|false
            {
                $GLOBALS['__bcc_drain']['ended'][] = [$pageId, $ownerId];
                if (!empty($GLOBALS['__bcc_drain']['fail_delete'])) {
                    return false;
                }

                return (int) ($GLOBALS['__bcc_drain']['delete_matches'] ?? 0);
            }
        }
    }

    // F-299: onPageClaimed() counts the transferred page; recorded only.
    if (!class_exists('BCC\Trust\Core\Repositories\UserInfoRepository', false)) {
        final class UserInfoRepository
        {
            public function incrementPageCount(int $userId, int $pageId): void
            {
                $GLOBALS['__bcc_drain']['page_counts'][] = [$userId, $pageId];
            }

            // F-334: a released page no longer counts for its old owner.
            public function transferPageOwnership(int $oldOwnerId, int $newOwnerId, int $pageId): bool
            {
                $GLOBALS['__bcc_drain']['page_count_drops'][] = [$oldOwnerId, $pageId];
                $GLOBALS['__bcc_drain']['page_counts'][]      = [$newOwnerId, $pageId];
                return true;
            }

            public function decrementPageCount(int $userId, int $pageId): void
            {
                $GLOBALS['__bcc_drain']['page_count_drops'][] = [$userId, $pageId];
            }
        }
    }

    // F-334: the owner-keyed score rows, as `page_id => page_owner_id`
    // ($GLOBALS['__bcc_drain']['score_owner']; absent = no score row).
    if (!class_exists('BCC\Trust\Core\Repositories\ScoreRepository', false)) {
        final class ScoreRepository
        {
            public function getPageOwnerId(int $pageId): int
            {
                return (int) ($GLOBALS['__bcc_drain']['score_owner'][$pageId] ?? 0);
            }

            public function updateOwner(int $pageId, int $ownerId): void
            {
                $GLOBALS['__bcc_drain']['score_owner'][$pageId] = $ownerId;
            }

            public function existsForPage(int $pageId): bool
            {
                return array_key_exists($pageId, $GLOBALS['__bcc_drain']['score_owner'] ?? []);
            }

            /** The guarded UPDATE: only rows still keyed to $fromOwner move (`release_owner_fails` = throw). */
            public function releaseOwner(int $pageId, int $fromOwner, int $toOwner): int
            {
                $GLOBALS['__bcc_drain']['release_owner_calls'][] = [$pageId, $fromOwner, $toOwner];
                if (!empty($GLOBALS['__bcc_drain']['release_owner_fails'])) {
                    throw new \RuntimeException('update failed');
                }
                if (($GLOBALS['__bcc_drain']['score_owner'][$pageId] ?? null) !== $fromOwner) {
                    return 0;
                }
                $GLOBALS['__bcc_drain']['score_owner'][$pageId] = $toOwner;
                return 1;
            }
        }
    }
}

// F-334: whether ANY verified claim still binds a page
// ($GLOBALS['__bcc_drain']['page_held'][pageId] = true; `held_read_fails`
// = throw, as the real fail-closed read does).
namespace BCC\Trust\Onchain\Repositories {
    if (!class_exists(__NAMESPACE__ . '\\ClaimRepository', false)) {
        final class ClaimRepository
        {
            public static function deleteRowsOfFormerAuthors(?int $pageId = null): void
            {
                $GLOBALS['__bcc_drain']['rows_settled'][] = $pageId;
            }

            public static function anyPrimaryClaimBoundToPage(int $pageId): bool
            {
                if (!empty($GLOBALS['__bcc_drain']['held_read_fails'])) {
                    throw new \RuntimeException('read failed');
                }
                return !empty($GLOBALS['__bcc_drain']['page_held'][$pageId]);
            }

            /**
             * The claim behind a hand-over. It stands unless the fixture says
             * otherwise: `claim_gone` = true, `claim_read_fails` = throw.
             * With an int N instead of true, only from the Nth look on.
             */
            public static function userOwnsPageThroughClaim(int $userId, int $pageId): bool
            {
                $look = $GLOBALS['__bcc_drain']['claim_looks'] = ($GLOBALS['__bcc_drain']['claim_looks'] ?? 0) + 1;
                $now  = static fn (string $knob): bool => ($GLOBALS['__bcc_drain'][$knob] ?? false) !== false && $look >= (int) $GLOBALS['__bcc_drain'][$knob];
                if ($now('claim_read_fails')) {
                    throw new \RuntimeException('read failed');
                }
                return !$now('claim_gone');
            }
        }
    }
}

namespace BCC\Trust\Core {
    if (!class_exists(Plugin::class, false)) {
        final class Plugin
        {
            private static ?self $instance = null;

            public static function instance(): self
            {
                return self::$instance ??= new self();
            }

            public function pageFollowRepository(): \BCC\Trust\Core\Repositories\PageFollowRepository
            {
                return new \BCC\Trust\Core\Repositories\PageFollowRepository();
            }
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    // F-299 live guard's other-owner read, from the in-memory page members.
    // `owner_read_fails` makes it answer "unreadable" (null).
    //
    // F-360 claimerPageStatus(): the ranked read (a ban first, then an owner
    // row, then the oldest). The real SQL ordering is proved against MySQL
    // and MariaDB in PageOwnerBackfillCandidatesIntegrationTest; this fake
    // lets the unit tests prove the CALLERS decide on it and not on
    // PeepSoPageUser's one-row flags. `status_read_fails` = unreadable (null).
    if (!class_exists(PeepSoQueryRepository::class, false)) {
        final class PeepSoQueryRepository
        {
            public static function otherPageOwnerId(int $pageId, int $userId): ?int
            {
                if (!empty($GLOBALS['__bcc_drain']['owner_read_fails'])) {
                    return null;
                }
                foreach (array_keys($GLOBALS['__bcc_drain']['page_members'][$pageId] ?? []) as $uid) {
                    if ((int) $uid !== $userId && in_array('member_owner', __bcc_pm_rows($pageId, (int) $uid), true)) {
                        return (int) $uid;
                    }
                }

                return 0;
            }

            /** The compare-and-set author move (`cas_fails` = the write fails). */
            public static function compareAndSetPageAuthor(int $pageId, int $fromUserId, int $toUserId): ?bool
            {
                if (!empty($GLOBALS['__bcc_drain']['cas_fails'])) {
                    return null;
                }
                if (($GLOBALS['__bcc_drain']['post_author'][$pageId] ?? 0) !== $fromUserId) {
                    return false;
                }
                $GLOBALS['__bcc_drain']['post_author'][$pageId] = $toUserId;
                return true;
            }

            /** @return array{status: ?string}|null */
            public static function claimerPageStatus(int $pageId, int $userId): ?array
            {
                if (!empty($GLOBALS['__bcc_drain']['status_read_fails'])) {
                    return null;
                }
                $rows = __bcc_pm_rows($pageId, $userId);
                foreach (['banned', 'member_owner'] as $ranked) {
                    if (in_array($ranked, $rows, true)) {
                        return ['status' => $ranked];
                    }
                }

                return ['status' => $rows[0] ?? null];
            }
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    if (!class_exists(BonusService::class, false)) {
        final class BonusService
        {
            public static function clearForUnownedPage(int $pageId): void
            {
                $GLOBALS['__bcc_drain']['bonus_cleared'][] = $pageId;
            }
        }
    }
}

namespace {
    if (!function_exists('clean_post_cache')) {
        function clean_post_cache(int $postId): void
        {
        }
    }
}

namespace BCC\Trust\Core\Services {
    if (!class_exists(PageReadModelSync::class, false)) {
        final class PageReadModelSync
        {
            public static function markDirty(int $pageId): void
            {
                $GLOBALS['__bcc_drain']['queued'][] = $pageId;
            }
        }
    }
}

namespace BCC\Trust\Core\Security {
    // The admin audit log, recorded instead of written.
    if (!class_exists(AuditLogger::class, false)) {
        final class AuditLogger
        {
            /** @param array<string, mixed> $meta */
            public static function log(string $action, ?int $targetId = null, array $meta = [], ?string $targetType = null, ?int $userId = null): void
            {
                $GLOBALS['__bcc_drain']['audits'][] = ['action' => $action, 'target' => $targetId, 'meta' => $meta];
            }
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @param array<string, mixed> $ctx */
            public static function error(string $m, array $ctx = []): void
            {
                $GLOBALS['__bcc_drain']['errors'][] = ['message' => $m, 'ctx' => $ctx];
            }
            /** @param array<string, mixed> $ctx */
            public static function warning(string $m, array $ctx = []): void
            {
                $GLOBALS['__bcc_drain']['warnings'][] = ['message' => $m, 'ctx' => $ctx];
            }
            /** @param array<string, mixed> $ctx */
            public static function info(string $m, array $ctx = []): void
            {
                $GLOBALS['__bcc_drain']['info'][] = $ctx;
            }
        }
    }
}

/**
 * Defined in PeepSoIntegration's own namespace, which is where PHP resolves
 * an unqualified call before falling back to global - the same convention
 * page-claim-dispatch-stubs.php uses for PagesEndpoint.
 */
namespace BCC\Trust\Core\Integration {
    function current_user_can(string $capability, int $postId): bool
    {
        return $capability === 'edit_post' && isset($GLOBALS['__bcc_drain']['on_post_update']);
    }

    function get_post_meta(int $postId, string $key, bool $single): int
    {
        return $GLOBALS['__bcc_drain']['page_owner_meta'][$postId] ?? 0;
    }

    if (!function_exists('BCC\Trust\Core\Integration\get_post_field')) {
        /**
         * @param  int|string $postId
         * @return mixed
         */
        function get_post_field(string $field, $postId = 0)
        {
            $GLOBALS['__bcc_drain']['author_reads']++;

            return $GLOBALS['__bcc_drain']['post_author'][(int) $postId] ?? 0;
        }
    }

    // F-299: onPageClaimed()'s ownership transfer on an author-0 page.
    // Knob `fail_author_write` (bool): it fails the way the real one does
    // with $wpError = true, returning a WP_Error and writing NOTHING.
    if (!function_exists('BCC\Trust\Core\Integration\wp_update_post')) {
        /**
         * @param array<string, mixed> $post
         * @return int|\WP_Error
         */
        function wp_update_post(array $post, bool $wpError = false)
        {
            if (!empty($GLOBALS['__bcc_drain']['fail_author_write'])) {
                return new \WP_Error('db_update_error', 'Could not update post in the database.');
            }
            $id = (int) ($post['ID'] ?? 0);
            $GLOBALS['__bcc_drain']['post_author'][$id] = (int) ($post['post_author'] ?? 0);
            if (isset($GLOBALS['__bcc_drain']['on_post_update'])) {
                ($GLOBALS['__bcc_drain']['on_post_update'])($id, new \WP_Post((int) ($post['post_author'] ?? 0)), true);
            }

            return $id;
        }
    }
    if (!function_exists('BCC\Trust\Core\Integration\is_wp_error')) {
        /** @param mixed $thing */
        function is_wp_error($thing): bool
        {
            return $thing instanceof \WP_Error;
        }
    }
}
