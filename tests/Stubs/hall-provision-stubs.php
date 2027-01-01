<?php
/**
 * Stubs for HallProvisioningServiceTest.
 *
 * Loaded ONLY inside a #[RunTestsInSeparateProcesses] subprocess, so the main
 * process never sees these definitions and a test that needs `\PeepSoGroup`
 * ABSENT can simply not require this file.
 *
 * ── WHY THE WRITERS ARE FAKED AND THE SERVICE IS NOT ────────────────────
 * The behaviour under test is the ORDER and the POSTCONDITION CHECK: join →
 * transfer → leave, then ask the membership ledger what it actually says. A
 * fake that always succeeds could not distinguish "the service verified the
 * ledger" from "the service trusted three return values", which is precisely
 * the defect the postcondition guard exists to prevent. So every writer can
 * be made to fail independently, and the ledger is a separate piece of state
 * that a writer only changes when the test says it does.
 *
 * WP functions are declared in the SERVICE's namespace: PHP resolves an
 * unqualified call to the current namespace first and falls back to global,
 * so this intercepts without touching global scope.
 */

declare(strict_types=1);

namespace {

    if (!class_exists('HallTestState', false)) {
        /** Control surface for the Hall provisioning fakes. */
        final class HallTestState
        {
            /** The acting administrator. 0 = nobody signed in (cron shape). */
            public static int $currentUserId = 7;

            /** Ids returned by get_users(role=administrator, ID ASC, number=1). */
            public static array $admins = [3];

            /** Ids that resolve via get_userdata(). null = every id resolves. */
            public static ?array $knownUserIds = null;

            /** Ids holding manage_options. null = everyone does. */
            public static ?array $capableUserIds = null;

            /** Next id handed out by the PeepSoGroup constructor. */
            public static int $nextGroupId = 900;

            /** Make `new PeepSoGroup(null, $data)` throw. */
            public static bool $createThrows = false;

            /** Make `new PeepSoGroup(null, $data)` yield a 0-id group. */
            public static bool $createReturnsZero = false;

            /** Every `new PeepSoGroup(null, ...)` payload, in order. */
            public static array $created = [];

            /** Hard-deleted post ids. */
            public static array $deletedPosts = [];

            /** do_action() calls: [name, args]. */
            public static array $actions = [];

            /**
             * Make `do_action()` throw for this action name.
             *
             * ⚠ WHY A do_action HOOK AND NOT `$createThrows`:
             * `createHallGroup()` CATCHES every Throwable and returns 0, so a
             * throwing PeepSoGroup constructor never escapes the service and
             * could not test a `finally` at all. A subscriber throwing out of
             * `do_action('bcc_hall_provisioned', ...)` is both realistic --
             * that fan-out is documented as a stable public hook -- and
             * genuinely uncaught, so it is the real test of the release path.
             */
            public static ?string $throwOnAction = null;
            /** Admin Halls: PeepSoGroup::update() calls, [groupId, data] */
            public static array $updates = [];
            public static bool $updateThrows = false;
            /** every delete_post_meta() call, [postId, key] */
            public static array $deletedMeta = [];

            public static function reset(): void
            {
                self::$currentUserId    = 7;
                self::$admins           = [3];
                self::$knownUserIds     = null;
                self::$capableUserIds   = null;
                self::$nextGroupId      = 900;
                self::$createThrows     = false;
                self::$createReturnsZero = false;
                self::$created          = [];
                self::$deletedPosts     = [];
                self::$actions          = [];
                self::$throwOnAction    = null;
                self::$updates          = [];
                self::$updateThrows     = false;
                self::$deletedMeta      = [];
            }

            /** @return list<string> action names, in order */
            public static function actionNames(): array
            {
                return array_map(static fn(array $a): string => (string) $a[0], self::$actions);
            }
        }
    }

    // A test that needs the PeepSo-ABSENT branch defines this before
    // requiring the file: the WP-function fakes still load, so the
    // service's own guard is what stops it, not a missing stub.
    if (!defined('HALL_STUBS_NO_PEEPSO') && !class_exists('PeepSoGroup', false)) {
        class PeepSoGroup
        {
            private int $id = 0;

            /** @param array<string, mixed>|null $data */
            public function __construct($id = null, $data = null)
            {
                if ($id === null && is_array($data)) {
                    if (\HallTestState::$createThrows) {
                        throw new \RuntimeException('PeepSo exploded');
                    }
                    // Kept as WordPress stores it: one level of backslashes off.
                    foreach (['name', 'description'] as $text) {
                        $data[$text] = stripslashes((string) $data[$text]);
                    }
                    \HallTestState::$created[] = $data;
                    if (\HallTestState::$createReturnsZero) {
                        $this->id = 0;
                        return;
                    }
                    $this->id = \HallTestState::$nextGroupId++;
                    // Topic Halls: the address the create kept (a test can make it differ).
                    if (isset($data['slug'])) {
                        \BCC\Trust\Onchain\Repositories\HallRepository::$slugs[$this->id] =
                            \BCC\Trust\Onchain\Repositories\HallRepository::$slugOverride ?? (string) $data['slug'];
                    }

                    // PeepSo's create() joins and OWNS the current user,
                    // whatever owner_id says. Reproducing that is the whole
                    // reason the reconcile exists.
                    \FakePeepSoLedger::set(\HallTestState::$currentUserId, $this->id, 'member_owner');
                    \FakePeepSoLedger::$owners[$this->id] = \HallTestState::$currentUserId;
                    return;
                }

                $this->id = (int) $id;
            }

            /** Admin Halls: a name/description edit, kept as WordPress stores it: one level of backslashes off. */
            public function update(array $data): void
            {
                if (\HallTestState::$updateThrows) {
                    throw new \RuntimeException('PeepSo update exploded');
                }
                \HallTestState::$updates[] = [$this->id, array_map('stripslashes', $data)];
            }

            public function get(string $key): int
            {
                if ($key === 'owner_id') {
                    return (int) (\FakePeepSoLedger::$owners[$this->id] ?? 0);
                }

                return $this->id;
            }
        }
    }

    if (!defined('HALL_STUBS_NO_PEEPSO') && !class_exists('PeepSoGroupUser', false)) {
        class PeepSoGroupUser
        {
            public function __construct(private int $groupId, private ?int $userId = null)
            {
                if ($this->userId === null) {
                    $this->userId = \HallTestState::$currentUserId;
                }
            }

            public function member_leave(): bool
            {
                \FakePeepSoLedger::remove((int) $this->userId, $this->groupId);

                return true;
            }
        }
    }

    if (!defined('HALL_STUBS_NO_PEEPSO') && !class_exists('PeepSo', false)) {
        class PeepSo
        {
            public static function get_option(string $key, $default = null)
            {
                return $default;
            }
        }
    }

    if (!class_exists('FakePeepSoLedger', false)) {
        /**
         * The membership ledger, as a plain map — the thing
         * `getMembershipStatus()` reads and the writers mutate.
         *
         * Separate from the writer fakes ON PURPOSE: a test can make a writer
         * return true while leaving the ledger untouched, which is exactly the
         * shape of the bug the postcondition re-read has to catch.
         */
        final class FakePeepSoLedger
        {
            /** "userId:groupId" => status */
            public static array $rows = [];

            /** groupId => owner user id (PeepSo's post_author pointer) */
            public static array $owners = [];

            public static function set(int $userId, int $groupId, string $status): void
            {
                self::$rows[$userId . ':' . $groupId] = $status;
            }

            public static function remove(int $userId, int $groupId): void
            {
                unset(self::$rows[$userId . ':' . $groupId]);
            }

            public static function status(int $userId, int $groupId): ?string
            {
                return self::$rows[$userId . ':' . $groupId] ?? null;
            }

            public static function reset(): void
            {
                self::$rows   = [];
                self::$owners = [];
            }
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            public static array $lines = [];

            public static function info(string $m, array $c = []): void    { self::$lines[] = ['info', $m, $c]; }
            public static function warning(string $m, array $c = []): void { self::$lines[] = ['warning', $m, $c]; }
            public static function error(string $m, array $c = []): void   { self::$lines[] = ['error', $m, $c]; }

            public static function reset(): void { self::$lines = []; }
        }
    }
}

namespace BCC\Core\PeepSo {
    if (!class_exists(PeepSoGroupWriter::class, false)) {
        /**
         * Recording writer. Each step can be forced to fail independently, and
         * a forced failure does NOT touch the ledger — so the service cannot
         * pass by accident.
         */
        final class PeepSoGroupWriter
        {
            public static bool $joinResult     = true;
            public static bool $transferResult = true;
            public static bool $leaveResult    = true;

            /**
             * Return true from every writer while changing NOTHING.
             *
             * This is what a silently-dropped PeepSo write looks like, and it
             * is the only way to prove the service asks the ledger instead of
             * trusting three cooperative return values.
             */
            public static bool $silentSuccess = false;

            /** leave() alone reports success and removes nothing. */
            public static bool $leaveSilent = false;

            /** Ordered log of "join:u:g" / "transfer:g:from:to" / "leave:u:g". */
            public static array $calls = [];

            public static function join(int $userId, int $groupId): bool
            {
                self::$calls[] = "join:{$userId}:{$groupId}";
                if (!self::$joinResult) {
                    return false;
                }
                if (self::$silentSuccess) {
                    return true;
                }
                \FakePeepSoLedger::set($userId, $groupId, 'member');
                return true;
            }

            public static function transferOwnership(int $groupId, int $fromUserId, int $toUserId): bool
            {
                self::$calls[] = "transfer:{$groupId}:{$fromUserId}:{$toUserId}";
                if (!self::$transferResult) {
                    return false;
                }
                if (self::$silentSuccess) {
                    return true;
                }
                \FakePeepSoLedger::set($toUserId, $groupId, 'member_owner');
                // The real writer demotes the previous owner to member_manager,
                // which is what makes the subsequent leave() legal.
                \FakePeepSoLedger::set($fromUserId, $groupId, 'member_manager');
                \FakePeepSoLedger::$owners[$groupId] = $toUserId;
                return true;
            }

            public static function leave(int $userId, int $groupId): bool
            {
                self::$calls[] = "leave:{$userId}:{$groupId}";
                if (!self::$leaveResult) {
                    return false;
                }
                if (self::$silentSuccess || self::$leaveSilent) {
                    return true;
                }
                if (\FakePeepSoLedger::status($userId, $groupId) === 'member_owner') {
                    return false;
                }
                \FakePeepSoLedger::remove($userId, $groupId);
                return true;
            }

            public static function reset(): void
            {
                self::$joinResult     = true;
                self::$transferResult = true;
                self::$leaveResult    = true;
                self::$silentSuccess  = false;
                self::$leaveSilent    = false;
                self::$calls          = [];
            }
        }
    }
}

namespace BCC\Core\Repositories {
    if (!class_exists(PeepSoGroupRepository::class, false)) {
        final class PeepSoGroupRepository
        {
            /** Admin Halls: groupId => object{id, post_name, post_title, post_content, member_count} */
            public static array $groups = [];
            /** The read of $groups does not run. */
            public static bool $groupsFail = false;

            public static function findManyByIdsOrUnknown(array $groupIds): ?array
            {
                return self::$groupsFail ? null : array_intersect_key(self::$groups, array_flip($groupIds));
            }

            public const OWNERS_BATCH_MAX = 100;

            /** Admin Halls: groupId => the owner's account number; absent = no owner. Null models a failed read. */
            public static ?array $owners = [];

            public static function ownersOrUnknown(array $groupIds): ?array
            {
                if (self::$owners === null) {
                    return null;
                }
                $out = [];
                foreach (array_intersect($groupIds, array_keys(self::$groups)) as $id) {
                    $owner    = self::$owners[$id] ?? null;
                    $out[$id] = ['owner_id' => $owner, 'living_rows' => $owner === null ? [] : [$owner], 'gone_rows' => []];
                }
                return $out;
            }

            public static function getMembershipStatus(int $userId, int $groupId): ?string
            {
                return \FakePeepSoLedger::status($userId, $groupId);
            }

            /** Topic Halls 3b (RestrictedGroups): the deny list; null models "cannot answer" */
            public static ?array $nonOpen = [];

            /** Topic Halls 3b (RestrictedGroups): userId => the groups they belong to */
            public static array $memberGroups = [];

            public static function getNonOpenGroupIdsStrict(int $limit = 500): ?array
            {
                return self::$nonOpen;
            }

            public static function getActiveMemberGroupIdsOrFail(int $userId, int $limit = 200): ?array
            {
                return self::$memberGroups[$userId] ?? [];
            }
        }
    }
}

namespace BCC\Trust\Core\Security {
    if (!class_exists(AuditLogger::class, false)) {
        final class AuditLogger
        {
            public static array $rows = [];

            /** Fail only the NAMED actions, so a fault can be aimed. */
            public static array $failCheckedActions = [];

            public static bool $failChecked = false;

            public static function logChecked(
                string $action,
                ?int $targetId = null,
                array $meta = [],
                ?string $targetType = null,
                ?int $userId = null
            ): ?int {
                if (self::$failChecked || in_array($action, self::$failCheckedActions, true)) {
                    return null;
                }

                self::$rows[] = [
                    'action'     => $action,
                    'targetId'   => $targetId,
                    'meta'       => $meta,
                    'targetType' => $targetType,
                    'userId'     => $userId,
                ];

                return count(self::$rows);
            }

            /** @return list<string> */
            public static function actions(): array
            {
                return array_map(static fn(array $r): string => (string) $r['action'], self::$rows);
            }

            public static function reset(): void
            {
                self::$rows               = [];
                self::$failChecked        = false;
                self::$failCheckedActions = [];
            }
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {

    if (!class_exists(ChainRepository::class, false)) {
        final class ChainRepository
        {
            /** chainId => row */
            public static array $chains = [];

            public static function seed(int $id, string $slug, string $name, string $isActive = '1'): void
            {
                self::$chains[$id] = (object) ['id' => $id, 'slug' => $slug, 'name' => $name, 'is_active' => $isActive];
            }

            /** Admin Halls: groupId => chain slug */
            public static array $slugsByGroup = [];

            /** Topic Halls 3b: make the fail-closed by-id read throw, as an untrusted read does */
            public static bool $strictThrows = false;

            /** @var list<int> every fail-closed by-id read, in order */
            public static array $strictReads = [];

            public static function resolveSlugsForGroups(array $groupIds): array
            {
                return array_intersect_key(self::$slugsByGroup, array_flip($groupIds));
            }

            public static function getById(int $id): ?object
            {
                return self::$chains[$id] ?? null;
            }

            public static function findByIdAnyStateStrict(int $id): ?object
            {
                self::$strictReads[] = $id;
                if (self::$strictThrows) {
                    throw new RepositoryReadFailure('ChainRepository', 'findByIdAnyStateStrict', 'read could not be verified');
                }

                return self::$chains[$id] ?? null;
            }

            /** The cached active chains (is_active = 1). */
            public static function getActive(?string $chainType = null): array
            {
                return array_values(array_filter(self::$chains, static fn (object $c): bool => (string) ($c->is_active ?? '1') === '1'));
            }

            public static function reset(): void
            {
                self::$chains       = [];
                self::$slugsByGroup = [];
                self::$strictThrows = false;
                self::$strictReads  = [];
            }
        }
    }

    if (!class_exists(HallRepository::class, false)) {
        final class HallRepository
        {
            public const META_KIND              = '_bcc_group_kind';
            public const META_CHAIN_TAG         = '_bcc_chain_tag';
            public const META_OWNER_INCOMPLETE  = '_bcc_hall_owner_incomplete';
            public const KIND_HALL              = 'hall';
            public const META_TOPIC             = '_bcc_hall_topic';
            public const META_TOPIC_LABEL       = '_bcc_hall_topic_label';
            public const STATUS_ARCHIVED        = 'private';

            /** Topic Halls 3b: groupId => post status; an id not set reads 'publish', a null value is no group */
            public static array $statuses = [];

            /** Topic Halls 3b: make postStatuses() throw, as an untrusted read does */
            public static bool $statusesThrow = false;

            /** Topic Halls 3b: groupId => chain id; null models an untrusted read */
            public static ?array $chainIds = [];

            /** Topic Halls 3b: the archived list (by name); null = too many to list */
            public static ?array $archivedIds = [];

            /** Topic Halls 3b: make archivedHallIds() throw */
            public static bool $archivedThrows = false;

            /** chainId => groupId */
            public static array $halls = [];

            /** Topic Halls: topicSlug => groupId */
            public static array $topicHalls = [];

            /** Topic Halls: groupId => the address the group has */
            public static array $slugs = [];

            /** Topic Halls: addresses other groups already use */
            public static array $slugsInUse = [];

            /** Topic Halls: the address a create keeps instead of the one asked for */
            public static ?string $slugOverride = null;

            /** Topic Halls: make the verified topic reads throw, as an untrusted read does */
            public static bool $topicReadsThrow = false;

            /** groupId => true */
            public static array $incomplete = [];

            /** When false, writeHallMeta() records the call but does not link. */
            public static bool $writeMetaWorks = true;

            /**
             * Make writeHallMeta() throw, modelling a repository read/write
             * that fails closed. This escapes EARLIER than the do_action hook,
             * so the two together cover both ends of the critical section.
             */
            public static bool $writeMetaThrows = false;

            public static array $metaWrites = [];

            /** @var list<int> every existence read, in order */
            public static array $existenceReads = [];

            public static function findHallForChain(int $chainId): ?int
            {
                self::$existenceReads[] = $chainId;

                return self::$halls[$chainId] ?? null;
            }

            public static function writeHallMeta(int $groupId, int $chainId): void
            {
                self::$metaWrites[] = [$groupId, $chainId];
                if (self::$writeMetaThrows) {
                    throw new \RuntimeException('writeHallMeta failed closed');
                }
                if (self::$writeMetaWorks) {
                    self::$halls[$chainId] = $groupId;
                }
            }

            public static function markOwnerIncomplete(int $groupId): void
            {
                self::$incomplete[$groupId] = true;
            }

            public static function clearOwnerIncomplete(int $groupId): void
            {
                unset(self::$incomplete[$groupId]);
            }

            public static function isOwnerIncomplete(int $groupId): bool
            {
                return isset(self::$incomplete[$groupId]);
            }

            public static function findHallForTopic(string $topicSlug): ?int
            {
                if (self::$topicReadsThrow) {
                    throw new RepositoryReadFailure('HallRepository', 'findHallForTopic', 'read could not be verified');
                }
                self::$existenceReads[] = $topicSlug;

                return self::$topicHalls[$topicSlug] ?? null;
            }

            public static function groupSlugInUse(string $slug): bool
            {
                if (self::$topicReadsThrow) {
                    throw new RepositoryReadFailure('HallRepository', 'groupSlugInUse', 'read could not be verified');
                }

                return in_array($slug, self::$slugsInUse, true);
            }

            public static function groupSlug(int $groupId): ?string
            {
                return self::$slugs[$groupId] ?? null;
            }

            /** Admin Halls: groupId => true for a Hall; null models an untrusted read */
            public static ?array $isHall = [];

            /** Admin Halls: groupId => {hall_kind, topic}; null models an untrusted read */
            public static ?array $kindFacts = [];

            /** Admin Halls: [groupId, label] writes */
            public static array $labelWrites = [];

            public static function isHallOrUnknown(int $groupId): ?bool
            {
                return self::$isHall === null ? null : isset(self::$isHall[$groupId]);
            }

            public static function kindFactsForHalls(array $groupIds): ?array
            {
                if (self::$kindFacts === null) {
                    return null;
                }
                $out = [];
                foreach ($groupIds as $id) {
                    $out[$id] = self::$kindFacts[$id] ?? ['hall_kind' => null, 'topic' => null];
                }
                return $out;
            }

            public static function writeTopicLabel(int $groupId, string $topicLabel): void
            {
                self::$labelWrites[] = [$groupId, $topicLabel];
            }

            public static function postStatuses(array $groupIds): array
            {
                if (self::$statusesThrow) {
                    throw new RepositoryReadFailure('HallRepository', 'postStatuses', 'read could not be verified');
                }
                $out = [];
                foreach ($groupIds as $id) {
                    $status = array_key_exists($id, self::$statuses) ? self::$statuses[$id] : 'publish';
                    if ($status !== null) {
                        $out[$id] = $status;
                    }
                }
                return $out;
            }

            public static function chainIdsForHalls(array $groupIds): ?array
            {
                return self::$chainIds === null ? null : array_intersect_key(self::$chainIds, array_flip($groupIds));
            }

            /** Topic Halls 3b (RestrictedGroups): the unpublished Halls */
            public static array $unpublishedHalls = [];

            /** @var list<list<int>> every unpublishedHallIdsAmong() ask */
            public static array $unpublishedAsks = [];

            public static bool $unpublishedThrows = false;

            public static function unpublishedHallIdsAmong(array $groupIds): array
            {
                self::$unpublishedAsks[] = $groupIds;
                if (self::$unpublishedThrows) {
                    throw new RepositoryReadFailure('HallRepository', 'unpublishedHallIdsAmong', 'read could not be verified');
                }
                return array_values(array_intersect($groupIds, self::$unpublishedHalls));
            }

            public static function archivedHallIds(string $query, int $limit = 500): ?array
            {
                if (self::$archivedThrows) {
                    throw new RepositoryReadFailure('HallRepository', 'archivedHallIds', 'read could not be verified');
                }
                return self::$archivedIds;
            }

            public static function writeTopicHallMeta(int $groupId, string $topicSlug, string $topicLabel): void
            {
                self::$metaWrites[] = [$groupId, $topicSlug, $topicLabel];
                if (self::$writeMetaThrows) {
                    throw new \RuntimeException('writeTopicHallMeta failed closed');
                }
                if (self::$writeMetaWorks) {
                    self::$topicHalls[$topicSlug] = $groupId;
                }
            }

            public static function reset(): void
            {
                self::$topicHalls      = [];
                self::$isHall          = [];
                self::$kindFacts       = [];
                self::$labelWrites     = [];
                self::$slugs           = [];
                self::$slugsInUse      = [];
                self::$slugOverride    = null;
                self::$topicReadsThrow = false;
                self::$halls          = [];
                self::$incomplete     = [];
                self::$writeMetaWorks  = true;
                self::$writeMetaThrows = false;
                self::$metaWrites     = [];
                self::$existenceReads = [];
                self::$statuses       = [];
                self::$statusesThrow  = false;
                self::$chainIds       = [];
                self::$archivedIds    = [];
                self::$archivedThrows = false;
                self::$unpublishedHalls  = [];
                self::$unpublishedAsks   = [];
                self::$unpublishedThrows = false;
            }
        }
    }
}

namespace BCC\Core\DB {

    if (!class_exists(AdvisoryLock::class, false)) {
        /**
         * A SPY over the MySQL advisory lock, with REAL mutual exclusion.
         *
         * `acquire()` genuinely refuses a name that is already held, so
         * contention can be driven from one process: take the lock in the
         * test, then call the service and watch it fail closed. Every
         * acquire and every release is recorded in order, so "the lock was
         * released" is OBSERVED rather than inferred from a call that
         * happened to return.
         *
         * ⚠ IT DOES NOT MODEL WAITING. The real `GET_LOCK(name, 5)` blocks
         * for up to five seconds before refusing, which is what usually
         * turns a double-submit into `exists` rather than `busy`. That is a
         * property of MySQL and of `LOCK_WAIT_SECONDS`, and this suite does
         * not claim it -- it pins the two outcomes the service controls:
         * refused-and-created-nothing, and released-on-every-path.
         */
        final class AdvisoryLock
        {
            /** Global override: false makes every acquisition fail. */
            public static bool $acquirable = true;

            /** @var array<string, bool> name => held */
            public static array $held = [];

            /** @var list<string> every acquire attempt, in order */
            public static array $acquired = [];

            /** @var list<string> every release call, in order */
            public static array $released = [];

            /**
             * @var list<int> the timeout each acquire asked for
             *
             * Recorded because a non-zero wait is load-bearing behaviour, not
             * a detail: it is what turns the ordinary double-submit into
             * `exists` instead of `busy`. A mutation to 0 would still pass
             * every outcome assertion in this suite.
             */
            public static array $timeouts = [];

            public static function reset(): void
            {
                self::$acquirable = true;
                self::$held       = [];
                self::$acquired   = [];
                self::$released   = [];
                self::$timeouts   = [];
            }

            public static function acquire(string $key, int $timeout = 0): bool
            {
                self::$acquired[] = $key;
                self::$timeouts[] = $timeout;

                if (!self::$acquirable || isset(self::$held[$key])) {
                    return false;
                }
                self::$held[$key] = true;

                return true;
            }

            public static function release(string $key): void
            {
                self::$released[] = $key;
                unset(self::$held[$key]);
            }
        }
    }
}

namespace BCC\Trust\Onchain\Services {

    if (!function_exists('BCC\\Trust\\Onchain\\Services\\get_current_user_id')) {
        function get_current_user_id(): int
        {
            return \HallTestState::$currentUserId;
        }
    }

    if (!function_exists('BCC\\Trust\\Onchain\\Services\\get_users')) {
        /**
         * @param  array<string, mixed> $args
         * @return list<int>
         */
        function get_users(array $args = []): array
        {
            return \HallTestState::$admins;
        }
    }

    if (!function_exists('BCC\\Trust\\Onchain\\Services\\get_userdata')) {
        function get_userdata(int $userId)
        {
            if (\HallTestState::$knownUserIds === null) {
                return (object) ['ID' => $userId];
            }

            return in_array($userId, \HallTestState::$knownUserIds, true)
                ? (object) ['ID' => $userId]
                : false;
        }
    }

    if (!function_exists('BCC\\Trust\\Onchain\\Services\\user_can')) {
        function user_can($user, string $cap): bool
        {
            if (\HallTestState::$capableUserIds === null) {
                return true;
            }

            return in_array((int) $user, \HallTestState::$capableUserIds, true);
        }
    }

    if (!function_exists('BCC\\Trust\\Onchain\\Services\\delete_post_meta')) {
        function delete_post_meta(int $postId, string $key, $value = ''): bool
        {
            \HallTestState::$deletedMeta[] = [$postId, $key];
            return true;
        }
    }

    if (!function_exists('BCC\\Trust\\Onchain\\Services\\wp_delete_post')) {
        function wp_delete_post(int $postId, bool $force = false)
        {
            \HallTestState::$deletedPosts[] = $postId;
            return (object) ['ID' => $postId];
        }
    }

    if (!function_exists('BCC\\Trust\\Onchain\\Services\\wp_cache_delete')) {
        function wp_cache_delete($key, string $group = ''): bool
        {
            return true;
        }
    }

    if (!function_exists('BCC\\Trust\\Onchain\\Services\\wp_slash')) {
        function wp_slash(string $value): string
        {
            return addslashes($value);
        }
    }

    if (!function_exists('BCC\\Trust\\Onchain\\Services\\clean_post_cache')) {
        function clean_post_cache($post): void
        {
        }
    }

    if (!function_exists('BCC\\Trust\\Onchain\\Services\\do_action')) {
        function do_action(string $name, ...$args): void
        {
            \HallTestState::$actions[] = [$name, $args];

            if (\HallTestState::$throwOnAction === $name) {
                throw new \RuntimeException('a subscriber on ' . $name . ' threw');
            }
        }
    }
}

// Admin Halls (AdminHallsService, in BCC\Trust\Core\Services): the one WP
// call its edit makes. Namespace-scoped, as the provisioning fakes above are.
namespace BCC\Trust\Core\Services {
    if (!function_exists('BCC\Trust\Core\Services\wp_slash')) {
        /** @param array<string, string> $value */
        function wp_slash(array $value): array
        {
            return array_map('addslashes', $value);
        }
    }
    if (!function_exists('BCC\Trust\Core\Services\clean_post_cache')) {
        function clean_post_cache($post): void
        {
        }
    }
}
