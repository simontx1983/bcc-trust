<?php

declare(strict_types=1);

/**
 * F-345 ReviewReplyServiceTest: a driven world for ReviewReplyService.
 * Load only in a separate process, BEFORE the service is autoloaded, so these
 * declarations win over the real (final) collaborators.
 */

namespace {
    if (!defined('ABSPATH')) {
        define('ABSPATH', sys_get_temp_dir() . '/');
    }

    final class ReplyWorld
    {
        /** @var array<int, array{voter: int, page: int}> active, not-hidden reviews by vote id */
        public static array $reviews = [];
        /** @var array<int, list<array{vote_id: int, post_id: int, act_id: int, author_id: int, body: string, posted_at: string, edited_at: string|null, hidden: bool}>> replies per vote id, oldest first */
        public static array $replies = [];
        /** @var array<int, int> page id => PeepSo/post owner (0 = an unowned placeholder) */
        public static array $owners = [];
        /** @var array<int, int> validator page id => verified operator (0 = ambiguous / unclaimed) */
        public static array $validatorOperators = [];
        /** @var array<int,true> bound validator pages which are not published */
        public static array $unpublishedPages = [];
        /** @var array<int, array<int, string>> page => active team actor => role */
        public static array $teamRoles = [];
        /** @var array<mixed>|null */
        public static ?array $teamSettings = [];
        public static int $livePlaceReads = 0;
        /** @var list<string> */
        public static array $powerBatchCalls = [];
        /** @var array<int, true> */
        public static array $suspended = [];
        public static bool $readFails = false;
        public static bool $scopeReadFails = false;
        public static bool $throttled = false;
        public static bool $writeFails = false;
        public static bool $restampFails = false;
        public static bool $readFailsAfterPublish = false;
        public static bool $lockBusy = false;
        public static bool $identityUnavailable = false;
        public static bool $directIdentityUnavailable = false;
        public static bool $directIdentityReadFails = false;
        public static bool $posterReadFails = false;
        public static int $identityBatchCalls = 0;
        public static int $directIdentityReads = 0;
        public static int $summaryReads = 0;
        public static int $posterBatchCalls = 0;
        public static ?\Closure $onPageLock = null;
        /** @var list<string> */
        public static array $locks = [];
        /** @var list<array{string, array<int, mixed>}> */
        public static array $actions = [];
        /** @var list<array<string, mixed>> */
        public static array $published = [];
        /** @var list<array{int, int}> */
        public static array $deleted = [];
        /** @var array<int, array<string, mixed>> */
        public static array $postMeta = [];
        /** @var array<int, string> */
        public static array $postContent = [];

        private static int $nextPost = 5000;

        public static function reset(): void
        {
            foreach (['reviews', 'replies', 'owners', 'validatorOperators', 'unpublishedPages', 'teamRoles', 'suspended', 'locks', 'actions', 'published', 'deleted', 'postMeta', 'postContent'] as $p) {
                self::${$p} = [];
            }
            self::$readFails  = false;
            self::$scopeReadFails = false;
            self::$throttled  = false;
            self::$writeFails = false;
            self::$restampFails = false;
            self::$readFailsAfterPublish = false;
            self::$lockBusy   = false;
            self::$identityUnavailable = false;
            self::$directIdentityUnavailable = false;
            self::$directIdentityReadFails = false;
            self::$posterReadFails = false;
            self::$identityBatchCalls = 0;
            self::$directIdentityReads = 0;
            self::$summaryReads = 0;
            self::$posterBatchCalls = 0;
            self::$onPageLock = null;
            self::$teamSettings = [];
            self::$livePlaceReads = 0;
            self::$powerBatchCalls = [];
            self::$nextPost   = 5000;
        }

        public static function maybeFail(): void
        {
            if (self::$readFails) {
                throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure('Stub', 'read', 'injected');
            }
        }

        public static function nextPostId(): int
        {
            return ++self::$nextPost;
        }

        /** Apply $fn to every stored reply row (in place). */
        public static function eachReply(callable $fn): void
        {
            foreach (self::$replies as $voteId => $rows) {
                foreach ($rows as $i => $row) {
                    self::$replies[$voteId][$i] = $fn($row);
                }
            }
        }

        /** Mark a stored reply hidden (by vote and author). */
        public static function hide(int $voteId, int $authorId): void
        {
            self::eachReply(static function (array $r) use ($voteId, $authorId): array {
                if ($r['vote_id'] === $voteId && $r['author_id'] === $authorId) {
                    $r['hidden'] = true;
                }
                return $r;
            });
        }
    }

    if (!function_exists('do_action')) {
        function do_action(string $hook, ...$args): void
        {
            ReplyWorld::$actions[] = [$hook, $args];
        }
    }
    // The REAL success envelope reads ReactionTypeRegistry's optional map.
    if (!function_exists('get_option')) {
        function get_option(string $key, mixed $default = false): mixed { return $default; }
    }
    if (!function_exists('sanitize_textarea_field')) {
        function sanitize_textarea_field(string $s): string
        {
            return trim(strip_tags($s));
        }
    }
    if (!function_exists('is_wp_error')) {
        /** @param mixed $thing */
        function is_wp_error($thing): bool
        {
            return false;
        }
    }
    if (!function_exists('wp_update_post')) {
        /** @param array<string, mixed> $post */
        function wp_update_post(array $post, bool $wpError = false): int
        {
            $id = (int) $post['ID'];
            // F-361 — the superglobals AT the write. The guard restores
            // them in a `finally`, so a check after the call sees the
            // original whether the pin ran or not.
            $GLOBALS['__bcc_pin_at_write'][] = [
                'fn'   => 'wp_update_post',
                'get'  => $_GET,
                'post' => $_POST,
            ];

            ReplyWorld::$postContent[$id] = (string) $post['post_content'];
            ReplyWorld::eachReply(static function (array $r) use ($id, $post): array {
                if ($r['post_id'] === $id) {
                    $r['body'] = (string) $post['post_content'];
                }
                return $r;
            });
            return $id;
        }
    }
    if (!function_exists('update_post_meta')) {
        /** @param mixed $value */
        function update_post_meta(int $postId, string $key, $value): bool
        {
            ReplyWorld::$postMeta[$postId][$key] = $value;
            if ($key === '_bcc_review_reply_edited_at') {
                ReplyWorld::eachReply(static function (array $r) use ($postId, $value): array {
                    if ($r['post_id'] === $postId) {
                        $r['edited_at'] = (string) $value;
                    }
                    return $r;
                });
            }
            return true;
        }
    }
}

namespace BCC\Core\Permissions {
    if (!class_exists(__NAMESPACE__ . '\\Permissions', false)) {
        final class Permissions
        {
            public static function is_not_suspended(?int $userId, bool $allowAdminBypass = true): bool
            {
                return !isset(\ReplyWorld::$suspended[(int) $userId]);
            }

            /** ProfileAccess::viewerIsExemptFromVisibility(): nobody here is a site admin. */
            public static function is_admin(): bool
            {
                return false;
            }

            /** ProfileAccess::hiddenOnlyByProfileLevel(): tri-state, from the same set. */
            public static function suspensionState(?int $userId = null, bool $allowAdminBypass = true): ?bool
            {
                return isset(\ReplyWorld::$suspended[(int) $userId]);
            }
        }
    }
}

namespace BCC\Core\Security {
    if (!class_exists(__NAMESPACE__ . '\\Throttle', false)) {
        final class Throttle
        {
            public static function allow(string $action, int $limit = 10, int $window = 60, ?string $key = null): bool
            {
                return !\ReplyWorld::$throttled;
            }
        }
    }
}

namespace BCC\Core\DB {
    if (!class_exists(__NAMESPACE__ . '\\AdvisoryLock', false)) {
        final class AdvisoryLock
        {
            public static function acquire(string $key, int $timeout = 0): bool
            {
                if (\ReplyWorld::$lockBusy) {
                    return false;
                }
                \ReplyWorld::$locks[] = 'acquire:' . $key;
                if (str_starts_with($key, 'bcc_claim:page:') && \ReplyWorld::$onPageLock !== null) {
                    (\ReplyWorld::$onPageLock)();
                }
                return true;
            }

            public static function release(string $key): bool
            {
                \ReplyWorld::$locks[] = 'release:' . $key;
                return true;
            }
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(__NAMESPACE__ . '\\Logger', false)) {
        final class Logger
        {
            /** @param array<string, mixed> $c */
            public static function error(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function warning(string $m, array $c = []): void {}
            /** @param array<string, mixed> $c */
            public static function info(string $m, array $c = []): void {}
        }
    }
}

namespace BCC\Trust\Core\Repositories {
    if (!class_exists(__NAMESPACE__ . '\\VoteRepository', false)) {
        class VoteRepository
        {
            public function findReviewForReply(int $voteId): ?object
            {
                \ReplyWorld::maybeFail();
                $r = \ReplyWorld::$reviews[$voteId] ?? null;
                return $r === null ? null : (object) ['id' => $voteId, 'voter_user_id' => $r['voter'], 'page_id' => $r['page']];
            }
        }
    }

    if (!class_exists(__NAMESPACE__ . '\\ReviewReplyRepository', false)) {
        final class ReviewReplyRepository
        {
            public const MODULE_NAME    = 'review_reply';
            public const META_EDITED_AT = '_bcc_review_reply_edited_at';

            /** @param list<int> $voteIds @return array<int, list<array<string, mixed>>> */
            public function findByVoteIds(array $voteIds): array
            {
                \ReplyWorld::maybeFail();
                return array_intersect_key(\ReplyWorld::$replies, array_flip($voteIds));
            }

            /** @return array<string, mixed>|null */
            public function findForVoteByAuthor(int $voteId, int $authorId): ?array
            {
                \ReplyWorld::maybeFail();
                foreach (\ReplyWorld::$replies[$voteId] ?? [] as $row) {
                    if ($row['author_id'] === $authorId) {
                        return $row;
                    }
                }
                return null;
            }
        }
    }
}

namespace BCC\Trust\Core\Services\Feed {
    if (!class_exists(__NAMESPACE__ . '\\ActivityStreamWriter', false)) {
        final class ActivityStreamWriter
        {
            /** @return array{post_id: int, act_id: int}|null */
            public function publishReviewReply(int $replierId, int $voteId, string $body, ?\BCC\Trust\Onchain\Services\PagePowerContext $context = null): ?array
            {
                if (\ReplyWorld::$writeFails) {
                    return null;
                }
                $postId = \ReplyWorld::nextPostId();
                $actId  = $postId + 4000;
                \ReplyWorld::$published[] = ['replier' => $replierId, 'vote' => $voteId, 'body' => $body];
                \ReplyWorld::$replies[$voteId][] = [
                    'vote_id' => $voteId, 'post_id' => $postId, 'act_id' => $actId, 'author_id' => $replierId,
                    'body' => $body, 'posted_at' => '2026-11-12 10:00:00', 'edited_at' => null, 'hidden' => false,
                    'attribution' => $context === null ? null : [
                        'actor_user_id' => $context->actorId, 'page_id' => $context->pageId,
                        'owner_user_id' => $context->ownerUserId, 'role' => $context->postedRole(),
                        'links_unrestricted' => $context->may('links_unrestricted'),
                        'body_hash' => hash('sha256', $body),
                    ],
                ];
                \ReplyWorld::$readFails = \ReplyWorld::$readFailsAfterPublish;
                return ['post_id' => $postId, 'act_id' => $actId];
            }

            public function deleteReviewReply(int $postId, int $actId): bool
            {
                \ReplyWorld::$deleted[] = [$postId, $actId];
                foreach (\ReplyWorld::$replies as $voteId => $rows) {
                    \ReplyWorld::$replies[$voteId] = array_values(array_filter(
                        $rows,
                        static fn(array $r): bool => $r['post_id'] !== $postId
                    ));
                }
                return true;
            }
        }
    }
}

namespace BCC\Trust\Core\Support {
    final class MemberSummaryPrefetcher
    {
        public static function visibleUserRefs(array $ids, int $viewerId): array
        {
            ++\ReplyWorld::$posterBatchCalls;
            if (\ReplyWorld::$posterReadFails) { throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure('Stub', 'poster', 'injected'); }
            $out = [];
            foreach ($ids as $id) {
                ++\ReplyWorld::$summaryReads;
                $out[$id] = ['user_id' => $id, 'handle' => 'member-' . $id, 'display_name' => 'Example member', 'avatar_url' => null];
            }
            return $out;
        }
    }
    final class PageCardPrefetcher
    {
        public static function identitiesForPublishedPages(array $pages, int $viewerId): array
        {
            ++\ReplyWorld::$identityBatchCalls;
            if (\ReplyWorld::$identityUnavailable) { return []; }
            $out = [];
            foreach ($pages as $id => $_owner) {
                $out[$id] = ['id' => $id, 'card_kind' => 'validator', 'name' => 'Example validator', 'handle' => 'example-validator', 'avatar_url' => ''];
            }
            return $out;
        }
    }
    if (!class_exists(__NAMESPACE__ . '\\PageAccess', false)) {
        final class PageAccess
        {
            public static function viewerMaySeeId(int $pageId, int $viewerId, ?bool $viewerIsExempt = null): bool
            {
                return true;
            }

            /** @param list<array{page_id:int,user_id:int}> $pairs @param array<int,int> $authors @return array<string,bool> */
            public static function visiblePairs(array $pairs, array $authors): array
            {
                \ReplyWorld::$powerBatchCalls[] = 'visibility';
                $out = [];
                foreach ($pairs as $pair) { $out[$pair['page_id'] . ':' . $pair['user_id']] = true; }
                return $out;
            }
        }
    }
}

namespace BCC\Trust\Core {
    final class Plugin
    {
        public static function instance(): self { return new self(); }
        public function reviewReplyService(): \BCC\Trust\Core\Services\ReviewReplyService
        {
            return new \BCC\Trust\Core\Services\ReviewReplyService(
                new \BCC\Trust\Core\Repositories\VoteRepository(), new \BCC\Trust\Core\Repositories\ReviewReplyRepository(),
                new \BCC\Trust\Core\Services\Feed\ActivityStreamWriter(), new \BCC\Trust\Core\Services\PageOwnerResolver()
            );
        }
        public function userViewService(): object
        {
            return new class {
                public function getSummary(int $userId, int $viewerId, ?array $prefetched = null): array
                {
                    ++\ReplyWorld::$summaryReads;
                    return ['id' => $userId, 'handle' => 'member-' . $userId, 'display_name' => 'Example member', 'avatar_url' => null,
                        'email' => 'private@example.invalid', 'wallets' => ['private'], 'rank' => 77];
                }
            };
        }
        public function cardViewService(): object
        {
            return new class {
                public function getCard(string $kind, string $id, int $viewerId): ?array
                {
                    ++\ReplyWorld::$directIdentityReads;
                    if (\ReplyWorld::$directIdentityReadFails) { throw new \BCC\Trust\Onchain\Repositories\RepositoryReadFailure('Stub', 'identity', 'injected'); }
                    return \ReplyWorld::$directIdentityUnavailable ? null : ['id' => (int) $id, 'card_kind' => $kind,
                        'name' => 'Example validator', 'handle' => 'example-validator', 'crest' => ['image_url' => '']];
                }
            };
        }
    }
}

namespace BCC\Trust\Core\Services {
    if (!class_exists(__NAMESPACE__ . '\\PageOwnerResolver', false)) {
        final class PageOwnerResolver
        {
            public function getPageOwner(int $pageId): int
            {
                return \ReplyWorld::$owners[$pageId] ?? 0;
            }
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    final class ValidatorTeamService
    {
        /** @return array{role: string|null, reconfirmed: bool} */
        public static function placeOnPage(int $actorId, int $pageId): array
        {
            ++\ReplyWorld::$livePlaceReads;
            \ReplyWorld::maybeFail();
            $owner = \ReplyWorld::$validatorOperators[$pageId] ?? 0;
            return ['role' => $owner > 0 && $owner === $actorId ? 'operator' : (\ReplyWorld::$teamRoles[$pageId][$actorId] ?? null), 'reconfirmed' => true];
        }
    }

    final class ValidatorLinkTargetCheck
    {
        public static function eligible(int $actorId): bool
        {
            return !isset(\ReplyWorld::$suspended[$actorId]);
        }

        /** @param list<int> $ids @return array<int,bool> */
        public static function eligibleMany(array $ids): array
        {
            \ReplyWorld::$powerBatchCalls[] = 'eligible';
            $out = [];
            foreach ($ids as $id) { $out[$id] = self::eligible($id); }
            return $out;
        }
    }

    final class PageTeamSettings
    {
        /** @return array<mixed>|null */
        public static function read(int $pageId): ?array
        {
            return \ReplyWorld::$teamSettings;
        }

        /** @param list<int> $ids @return array<int,array<mixed>>|null */
        public static function readMany(array $ids): ?array
        {
            \ReplyWorld::$powerBatchCalls[] = 'settings';
            return \ReplyWorld::$teamSettings === null ? null : array_fill_keys($ids, \ReplyWorld::$teamSettings);
        }
    }

    if (!class_exists(__NAMESPACE__ . '\\ValidatorPageOperatorAuthority', false)) {
        final class ValidatorPageOperatorAuthority
        {
            public static function isValidatorPage(int $pageId): bool
            {
                return array_key_exists($pageId, \ReplyWorld::$validatorOperators);
            }

            public static function isOperator(int $pageId, int $viewerId): bool
            {
                $op = \ReplyWorld::$validatorOperators[$pageId] ?? 0;
                return $op > 0 && $op === $viewerId;
            }
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    final class ValidatorContentAttributionRepository
    {
        public static function restampBody(int $postId, \BCC\Trust\Onchain\Services\PagePowerContext $context): void
        {
            if (\ReplyWorld::$restampFails) {
                throw new \RuntimeException('Injected restamp failure.');
            }
            \ReplyWorld::eachReply(static function (array $row) use ($postId, $context): array {
                if ($row['post_id'] === $postId && ($row['attribution'] ?? null) !== null) {
                    $row['attribution']['body_hash'] = hash('sha256', $row['body']);
                    $row['attribution']['links_unrestricted'] = $context->may('links_unrestricted');
                }
                return $row;
            });
        }
    }

    final class PagePowerReadRepository
    {
        public const MAX_PAGES = 100;
        public const MAX_PAIRS = 500;

        /** @param list<int> $ids @return array<int,int> */
        public static function validatorPageAuthors(array $ids): array
        {
            $out = [];
            foreach (self::validatorPageFacts($ids) as $id => $fact) { $out[$id] = $fact['author_id']; }
            return $out;
        }

        /** @param list<int> $ids @return array<int,array{author_id:int,published:bool}> */
        public static function validatorPageFacts(array $ids): array
        {
            \ReplyWorld::maybeFail();
            if (\ReplyWorld::$scopeReadFails) {
                throw new RepositoryReadFailure(self::class, __FUNCTION__, 'Injected scope read failure.');
            }
            \ReplyWorld::$powerBatchCalls[] = 'pages';
            $out = [];
            foreach ($ids as $id) {
                if (array_key_exists($id, \ReplyWorld::$validatorOperators)) {
                    $out[$id] = ['author_id' => \ReplyWorld::$owners[$id] ?? \ReplyWorld::$validatorOperators[$id],
                        'published' => !isset(\ReplyWorld::$unpublishedPages[$id])];
                }
            }
            return $out;
        }
    }

    final class ClaimRepository
    {
        public const OPERATOR_RESOLVED = 'resolved';
        public const OPERATOR_UNCLAIMED = 'unclaimed';
        public const OPERATOR_AMBIGUOUS = 'ambiguous';

        /** @return array{state: string, user_id: int|null} */
        public static function resolveVerifiedOperatorForPageStrict(int $pageId): array
        {
            \ReplyWorld::maybeFail();
            $owner = \ReplyWorld::$validatorOperators[$pageId] ?? 0;
            return ['state' => $owner > 0 ? self::OPERATOR_RESOLVED : self::OPERATOR_UNCLAIMED, 'user_id' => $owner > 0 ? $owner : null];
        }

        /** @param list<int> $ids @return array<int,array{state:string,user_id:int|null}> */
        public static function resolveVerifiedOperatorForPagesStrict(array $ids): array
        {
            \ReplyWorld::$powerBatchCalls[] = 'owners';
            $out = [];
            foreach ($ids as $id) { $out[$id] = self::resolveVerifiedOperatorForPageStrict($id); }
            return $out;
        }

        /** @param list<array{page_id:int,user_id:int}> $pairs @return array<string,array{role:string,reconfirmed:bool}> */
        public static function activeTeamMembershipsForPairsStrict(array $pairs): array
        {
            \ReplyWorld::$powerBatchCalls[] = 'members';
            $out = [];
            foreach ($pairs as $pair) {
                $role = \ReplyWorld::$teamRoles[$pair['page_id']][$pair['user_id']] ?? null;
                if ($role !== null) { $out[$pair['page_id'] . ':' . $pair['user_id']] = ['role' => $role, 'reconfirmed' => true]; }
            }
            return $out;
        }
    }
}
