<?php

declare(strict_types=1);

/**
 * PR 7.14 doubles: drive the ownership evaluator, the holder-group join and
 * the revoke sweep end to end, with every read able to FAIL.
 *
 * ── WHAT IS REAL ────────────────────────────────────────────────────────
 * `HoldingsService`, `NftGroupGateService`, `NftGroupRevokeService`,
 * `EligibilityVerdict`, `HoldingsCount`, `JoinResult`, `GatedGroupConfig`,
 * `GateIdentity`, `NftCollectionIdentifier` and `ProviderRequestBudget`. Nothing
 * that decides is faked.
 *
 * ── WHAT IS FAKED, AND WHY ──────────────────────────────────────────────
 * Every repository the evaluator reads, because the defects under test are
 * what happens when one of those reads FAILS — a branch a healthy database
 * never takes. Each fake offers BOTH readers where production has both: the
 * fail-safe one folds a failure to `[]` / `null` exactly as `$rows ?: []`
 * does, and the fail-closed `*OrThrow` sibling throws the REAL
 * {@see \BCC\Trust\Onchain\Repositories\RepositoryReadFailure}. A test that
 * passes can therefore only pass by consulting the fail-closed reader.
 *
 * PeepSo membership is a real paging list: `listGroupMembers()` applies
 * LIMIT/OFFSET to the rows as they exist AT CALL TIME and `leave()` deletes
 * the row, so the offset-shift defect reproduces exactly as it does against
 * `wp_peepso_group_members`.
 *
 * ⚠ The doubles RECORD calls, removals and writes rather than asserting on
 * them. "No provider was asked" and "nobody was removed" are the claims.
 */

namespace {
    // H7: the opt-out map is read through bcc-core's UserMetaRepository and
    // written through UserMetaSwapRepository; this world's stand-ins use
    // the user-meta fixture below.
    require_once __DIR__ . '/user-meta-fixture-stand-ins.php';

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

    if (!class_exists('BccRevokeWorld', false)) {
        final class BccRevokeWorld
        {
            // ── WP state ────────────────────────────────────────────────
            /** @var array<string, mixed> */
            public static array $transients = [];
            /** @var list<string> */
            public static array $transientWrites = [];
            /** @var array<string, mixed> */
            public static array $options = [];
            /** @var array<string, mixed> what this process read of an option earlier, until it is forgotten */
            public static array $cachedOptions = [];
            /** Options are not stored. */
            public static bool $failOptionWrite = false;
            /** @var array<string, mixed> hook => forced return */
            public static array $filters = [];
            public static int $now = 1_800_000_000;

            // ── Repositories ────────────────────────────────────────────
            /** @var array<int, list<object>> userId => wallet rows */
            public static array $wallets = [];
            public static bool $failWalletRead = false;
            /** @var (\Closure(list<int>, int): void)|null runs before each "who has a wallet" read */
            public static ?\Closure $onWalletPageRead = null;
            /** Only the two counts of a whole community fail ({@see \BCC\Trust\Onchain\Services\MissingWalletStop}). */
            public static bool $failWalletCount = false;
            /** The count over all communities fails. */
            public static bool $failWideCount = false;
            public static int $wideReads = 0;
            /** @var (\Closure(): void)|null runs while a provider is asked for evidence */
            public static ?\Closure $onProviderRead = null;
            /** The member's communities and statuses can't be read. */
            public static bool $failMembershipRead = false;
            /** What the communities need can't be read. */
            public static bool $failGateRead = false;
            /** @var list<int> members PeepSo refuses to remove */
            public static array $refusedLeaves = [];
            /** @var array<int, int> collection id => chain id, for the wallet rule */
            public static array $collectionChains = [];
            public static bool $failCollectionRead = false;

            /** @var array<int, object> chainId => chain row (incl. is_active) */
            public static array $chains = [];
            public static bool $failChainRead = false;

            /** @var array<string, bool> chain_type => has a driver */
            public static array $drivers = ['evm' => true, 'solana' => true, 'cosmos' => true];

            /** @var array<string, list<string>> chain_type => supports_feature list */
            public static array $features = [];

            /** @var array<string, ?string> "chainId|contract" => token standard */
            public static array $tokenStandards = [];
            public static bool $failTokenStandardRead = false;

            /** @var array<int, int> walletLinkId => indexed visible balance */
            public static array $index = [];
            public static bool $failIndexRead = false;

            /** @var array<int, object> chainId => checkpoint row */
            public static array $checkpoints = [];
            public static bool $failCheckpointRead = false;

            /**
             * Scripted provider answers keyed "wallet|contract":
             *   ['exact', N] | ['atLeast', N] | ['unknown'] | ['throw']
             *
             * @var array<string, array{0: string, 1?: int}>
             */
            public static array $answers = [];

            /** When true the factory builds a fetcher WITHOUT the evidence interface. */
            public static bool $legacyFetcher = false;
            /** F-278: the EVM driver can read current ERC-1155 holdings */
            public static bool $erc1155Capable = false;
            /** @var array<string, array{0: string, 1?: int}> "wallet|contract" => ['exact'|'atLeast'|'null'|'throw', n] */
            public static array $erc1155Answers = [];

            /** Worst-case requests the fake declares per evidence read. */
            public static int $maxRequestsPerRead = 1;

            /** @var list<string> "method:wallet|contract" for every fetcher call */
            public static array $fetcherCalls = [];

            /** @var list<array<string, mixed>> scripted list_holdings answers */
            public static array $listAnswers = [];

            // ── Gates + membership ──────────────────────────────────────
            /** @var array<int, \BCC\Trust\Onchain\ValueObjects\GatedGroupConfig> */
            public static array $gateConfigs = [];
            /** @var array<int, int> delegator community => chain */
            public static array $delegatorChains = [];
            /** @var array<int, \BCC\Trust\Onchain\ValueObjects\GateIdentity> */
            public static array $identities = [];
            /** @var array<int, object> collectionId => row, what the collection read finds */
            public static array $collections = [];
            /** @var list<list<int>> the ids of every collection read, in order */
            public static array $collectionReads = [];
            /** @var array<int, list<object>> groupId => ordered member rows {user_id, role} */
            public static array $members = [];
            /** @var array<int, true>|null groups that are not published; null = the read fails */
            public static ?array $notPublished = [];
            /** @var list<string> "groupId:userId" removals, in order */
            public static array $leaves = [];
            /** @var list<string> "groupId:userId" who was told of a removal from a delegator community */
            public static array $notices = [];
            /** @var list<string> "groupId:userId" joins */
            public static array $joins = [];
            /** @var list<array<string, mixed>> */
            public static array $audit = [];

            // ── Request surfaces (listing, profile, stance) ─────────────
            public static int $currentUser = 0;
            /** @var array<int, array<string, mixed>> userId => meta key => value */
            public static array $userMeta = [];
            /** @var list<string> "userId|chainId|contract|stance" */
            public static array $stanceWrites = [];
            /** @var list<string> "update|delete:userId:key" for every user-meta write */
            public static array $userMetaWrites = [];

            // ── Stored holdings index (the stance panel's evidence) ─────
            /** @var array<int, list<object>> walletLinkId => visible stored rows */
            public static array $storedRows = [];
            /** @var list<int> walletLinkIds whose stored rows were read */
            public static array $storedReads = [];

            /** F-69: make GatedGroupRepository's group walk throw mid-sweep. */
            public static bool $throwOnGroupList = false;

            /** F-278: walletLinkId => unix time the index last recorded a loss */
            public static array $losses = [];
            /** F-278: make the loss read fail */
            public static bool $failLossRead = false;
            /** @var list<int> walletLinkIds whose loss time was read */
            public static array $lossReads = [];

            public static function reset(): void
            {
                self::$onWalletPageRead   = self::$onProviderRead = null;
                self::$failMembershipRead = self::$failGateRead = false;
                self::$delegatorChains    = [];
                self::$failWalletCount    = self::$failWideCount = false;
                self::$wideReads          = 0;
                self::$refusedLeaves      = [];
                self::$collectionChains   = [];
                self::$failCollectionRead = false;
                self::$throwOnGroupList = false;
                self::$losses         = [];
                self::$failLossRead   = false;
                self::$lossReads      = [];
                self::$currentUser    = 0;
                self::$userMeta       = [];
                self::$stanceWrites   = [];
                self::$userMetaWrites = [];
                self::$storedRows     = [];
                self::$storedReads    = [];
                self::$transients = self::$options = self::$filters = self::$cachedOptions = [];
                self::$failOptionWrite = false;
                self::$transientWrites = [];
                self::$now = 1_800_000_000;
                self::$wallets = self::$chains = self::$checkpoints = self::$index = [];
                self::$failWalletRead = self::$failChainRead = self::$failTokenStandardRead = false;
                self::$failIndexRead = self::$failCheckpointRead = false;
                self::$drivers = ['evm' => true, 'solana' => true, 'cosmos' => true];
                self::$features = [
                    'evm'    => ['collection', 'top_collections', 'holdings_count'],
                    'solana' => ['collection', 'holdings_count', 'holdings_list'],
                    'cosmos' => ['validator', 'delegations', 'holdings_count', 'holdings_list'],
                ];
                self::$tokenStandards = self::$answers = self::$listAnswers = [];
                self::$legacyFetcher = false;
                self::$erc1155Capable = false;
                self::$erc1155Answers = [];
                self::$maxRequestsPerRead = 1;
                self::$fetcherCalls = [];
                self::$gateConfigs = self::$identities = self::$members = [];
                self::$collections = self::$collectionReads = [];
                self::$notPublished = [];
                self::$leaves = self::$joins = self::$audit = self::$notices = [];
                $GLOBALS['__bcc_sched'] = [];
            }

            public static function seedChain(int $id, string $slug, string $type, bool $active = true): void
            {
                self::$chains[$id] = (object) [
                    'id'         => $id,
                    'slug'       => $slug,
                    'chain_type' => $type,
                    'is_active'  => $active ? 1 : 0,
                    'bech32_prefix' => $type === 'cosmos' ? 'cosmos' : null,
                    'rest_url'   => 'https://cosmos-api.polkachu.com',
                    'rpc_url'    => 'https://rpc.invalid',
                ];
            }

            public static function linkWallet(int $userId, int $walletLinkId, int $chainId, string $address): void
            {
                self::$wallets[$userId][] = (object) [
                    'id'             => $walletLinkId,
                    'user_id'        => $userId,
                    'chain_id'       => $chainId,
                    'wallet_address' => $address,
                ];
            }

            /** Number of fetcher calls that could have reached a provider. */
            public static function providerCalls(): int
            {
                $n = 0;
                foreach (self::$fetcherCalls as $call) {
                    if (str_starts_with($call, 'count_holdings') || str_starts_with($call, 'list_holdings')) {
                        $n++;
                    }
                }

                return $n;
            }
        }
    }

    if (!function_exists('get_transient')) {
        function get_transient(string $key)
        {
            return \BccRevokeWorld::$transients[$key] ?? false;
        }
    }
    if (!function_exists('set_transient')) {
        function set_transient(string $key, $value, int $ttl = 0): bool
        {
            \BccRevokeWorld::$transients[$key]  = $value;
            \BccRevokeWorld::$transientWrites[] = $key;

            return true;
        }
    }
    if (!function_exists('delete_transient')) {
        function delete_transient(string $key): bool
        {
            unset(\BccRevokeWorld::$transients[$key]);

            return true;
        }
    }
    if (!function_exists('get_option')) {
        function get_option(string $key, $default = false)
        {
            return \BccRevokeWorld::$cachedOptions[$key] ?? \BccRevokeWorld::$options[$key] ?? $default;
        }
    }
    // Another process's write is only seen after the cached copy is forgotten.
    if (!function_exists('wp_cache_delete')) {
        function wp_cache_delete($key, string $group = ''): bool
        {
            unset(\BccRevokeWorld::$cachedOptions[$key]);

            return true;
        }
        function wp_cache_get($key, string $group = '')
        {
            return false;
        }
        function wp_cache_set($key, $value, string $group = '', int $expire = 0): bool
        {
            return true;
        }
    }
    if (!function_exists('update_option')) {
        function update_option(string $key, $value, $autoload = null): bool
        {
            if (\BccRevokeWorld::$failOptionWrite) {
                return false;
            }
            \BccRevokeWorld::$options[$key] = $value;
            unset(\BccRevokeWorld::$cachedOptions[$key]);

            return true;
        }
    }
    // Same storage and shape as NftHoldingLostTest's doubles, so whichever
    // file defines them first, $GLOBALS['__bcc_sched'] means the same thing.
    if (!function_exists('wp_next_scheduled')) {
        /** @param array<int, mixed> $args */
        function wp_next_scheduled(string $hook, array $args = [])
        {
            foreach ($GLOBALS['__bcc_sched'] ?? [] as $e) {
                if ($e[1] === $hook && $e[2] === $args) {
                    return $e[0];
                }
            }

            return false;
        }
    }
    if (!function_exists('wp_schedule_single_event')) {
        /** @param array<int, mixed> $args */
        function wp_schedule_single_event(int $ts, string $hook, array $args = []): bool
        {
            $GLOBALS['__bcc_sched'][] = [$ts, $hook, $args];

            return true;
        }
    }
    if (!function_exists('apply_filters')) {
        function apply_filters(string $hook, $value, ...$args)
        {
            return array_key_exists($hook, \BccRevokeWorld::$filters) ? \BccRevokeWorld::$filters[$hook] : $value;
        }
    }
    if (!function_exists('do_action')) {
        function do_action(string $hook, ...$args): void
        {
        }
    }
    if (!function_exists('get_user_meta')) {
        function get_user_meta(int $userId, string $key = '', bool $single = false)
        {
            return \BccRevokeWorld::$userMeta[$userId][$key] ?? '';
        }
    }
    if (!function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return \BccRevokeWorld::$currentUser;
        }
    }
    if (!class_exists('WP_REST_Request', false)) {
        class WP_REST_Request
        {
            /** @return mixed */
            public function get_param(string $key)
            {
                return null;
            }
        }
    }
    if (!class_exists('WP_REST_Response', false)) {
        class WP_REST_Response
        {
            /** @var array<string, string> */
            public array $headers = [];

            /** @param mixed $data */
            public function __construct(public $data = null, public int $status = 200)
            {
            }

            public function header(string $name, string $value): void
            {
                $this->headers[$name] = $value;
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
    if (!function_exists('update_user_meta')) {
        function update_user_meta(int $userId, string $key, $value): bool
        {
            \BccRevokeWorld::$userMeta[$userId][$key] = $value;
            \BccRevokeWorld::$userMetaWrites[]        = 'update:' . $userId . ':' . $key;

            return true;
        }
    }
    if (!function_exists('delete_user_meta')) {
        function delete_user_meta(int $userId, string $key): bool
        {
            unset(\BccRevokeWorld::$userMeta[$userId][$key]);
            \BccRevokeWorld::$userMetaWrites[] = 'delete:' . $userId . ':' . $key;

            return true;
        }
    }
    if (!function_exists('is_wp_error')) {
        function is_wp_error($thing): bool
        {
            return $thing instanceof \WP_Error;
        }
    }
    if (!function_exists('current_time')) {
        function current_time(string $type, bool $gmt = false)
        {
            return $type === 'mysql' ? gmdate('Y-m-d H:i:s', \BccRevokeWorld::$now) : \BccRevokeWorld::$now;
        }
    }
    foreach (['DAY_IN_SECONDS' => 86400, 'HOUR_IN_SECONDS' => 3600, 'MINUTE_IN_SECONDS' => 60] as $c => $v) {
        if (!defined($c)) {
            define($c, $v);
        }
    }
}

namespace BCC\Core\DB {
    // F-69: NftGroupRevokeService::sweep() now runs under an advisory lock.
    // Records every acquire/release; a key in $heldElsewhere behaves as held
    // by another session (acquire returns false), as GET_LOCK(…, 0) would.
    if (!class_exists(__NAMESPACE__ . '\\AdvisoryLock', false)) {
        class AdvisoryLock
        {
            /** @var list<string> */
            public static array $heldElsewhere = [];

            /** @var list<string> "acquire:<key>" / "release:<key>", in order */
            public static array $calls = [];

            /** @var list<int> the wait each acquire asked for, in order */
            public static array $waits = [];

            public static function acquire(string $key, int $timeout = 0): bool
            {
                self::$calls[] = 'acquire:' . $key;
                self::$waits[] = $timeout;
                return !in_array($key, self::$heldElsewhere, true);
            }

            public static function release(string $key): void
            {
                self::$calls[] = 'release:' . $key;
            }

            public static function reset(): void
            {
                self::$heldElsewhere = [];
                self::$calls         = [];
                self::$waits         = [];
            }
        }
    }
}

namespace BCC\Core\Log {
    if (!class_exists(Logger::class, false)) {
        final class Logger
        {
            /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
            public static array $lines = [];

            public static function reset(): void
            {
                self::$lines = [];
            }

            public static function warning(string $m, array $c = []): void
            {
                self::$lines[] = ['level' => 'warning', 'message' => $m, 'context' => $c];
            }

            public static function error(string $m, array $c = []): void
            {
                self::$lines[] = ['level' => 'error', 'message' => $m, 'context' => $c];
            }

            public static function info(string $m, array $c = []): void
            {
                self::$lines[] = ['level' => 'info', 'message' => $m, 'context' => $c];
            }

            public static function debug(string $m, array $c = []): void
            {
                self::$lines[] = ['level' => 'debug', 'message' => $m, 'context' => $c];
            }
        }
    }
}

namespace BCC\Core\Security {
    if (!class_exists(Throttle::class, false)) {
        final class Throttle
        {
            public static function allow(string $action, int $limit = 10, int $window = 60, ?string $key = null): bool
            {
                return true;
            }
        }
    }
}

namespace BCC\Trust\Core\Support {
    if (!class_exists(ApiResponse::class, false)) {
        final class ApiResponse
        {
            /** @param mixed $data */
            public static function ok($data, int $status = 200): \WP_REST_Response
            {
                return new \WP_REST_Response(['data' => $data], $status);
            }

            public static function error(string $code, string $message, int $status): \WP_REST_Response
            {
                return new \WP_REST_Response(['error' => ['code' => $code]], $status);
            }
        }
    }
}

namespace BCC\Trust\Core {
    if (!class_exists(Plugin::class, false)) {
        /** Only what the holder-group listing reads: an activity block per group. */
        final class Plugin
        {
            public static function instance(): self
            {
                return new self();
            }

            public function groupActivityHeatService(): object
            {
                return new class {
                    /** @param list<int> $groupIds @return array<int, array<string, mixed>> */
                    public function forGroups(array $groupIds): array
                    {
                        return [];
                    }
                };
            }
        }
    }
}

namespace BCC\Trust\Onchain {
    if (!class_exists(OnchainPlugin::class, false)) {
        final class OnchainPlugin
        {
            public static function instance(): self
            {
                return new self();
            }

            public function nftGroupGateService(): \BCC\Trust\Onchain\Services\NftGroupGateService
            {
                return new \BCC\Trust\Onchain\Services\NftGroupGateService();
            }

            public function nftGroupRevokeService(): \BCC\Trust\Onchain\Services\NftGroupRevokeService
            {
                return new \BCC\Trust\Onchain\Services\NftGroupRevokeService();
            }

            public function validatorGroupRevokeService(): \BCC\Trust\Onchain\Services\ValidatorGroupRevokeService
            {
                return new \BCC\Trust\Onchain\Services\ValidatorGroupRevokeService(
                    new \BCC\Trust\Onchain\Services\DelegationEligibilityService(),
                    static function (int $userId, int $groupId): void {
                        \BccRevokeWorld::$notices[] = $groupId . ':' . $userId;
                    }
                );
            }
        }
    }
}

namespace BCC\Core\Permissions {
    if (!class_exists(Permissions::class, false)) {
        final class Permissions
        {
            public static function is_not_suspended(int $userId, bool $adminBypass = true): bool
            {
                return true;
            }

            /**
             * Tri-state mirror of bcc-core Permissions::suspensionState() (#84):
             * TRUE suspended, FALSE not, NULL unknown. Ids listed in
             * $GLOBALS['__bcc_suspension_unknown'] read as UNKNOWN.
             */
            public static function suspensionState(?int $userId = null, bool $allowAdminBypass = true): ?bool
            {
                if (in_array($userId, $GLOBALS['__bcc_suspension_unknown'] ?? [], true)) {
                    return null;
                }
                return !self::is_not_suspended((int) $userId, $allowAdminBypass);
            }
        }
    }
}

namespace BCC\Core\Repositories {
    if (!class_exists(PeepSoGroupRepository::class, false)) {
        final class PeepSoGroupRepository
        {
            /** @return list<object> rows as they exist NOW, LIMIT/OFFSET applied */
            public static function listGroupMembers(int $groupId, int $offset, int $limit): array
            {
                $rows = \BccRevokeWorld::$members[$groupId] ?? [];

                return array_values(array_slice($rows, max(0, $offset), min(100, max(0, $limit))));
            }

            /**
             * @param list<int> $groupIds
             * @return array<int, string>
             */
            public static function findUserMemberships(int $userId, array $groupIds): array
            {
                $out = [];
                foreach ($groupIds as $gid) {
                    foreach (\BccRevokeWorld::$members[$gid] ?? [] as $row) {
                        if ((int) $row->user_id === $userId) {
                            $out[$gid] = (string) $row->role;
                        }
                    }
                }

                return $out;
            }

            /**
             * @param list<int> $groupIds
             * @return array<int, object>
             */
            public static function findManyByIds(array $groupIds): array
            {
                return [];
            }

            /**
             * The join gate's status read: published groups only, null when
             * it cannot be read.
             *
             * @param list<int> $groupIds
             * @return array<int, array{id: int, slug: string, title: string}>|null
             */
            public static function findPublishedIdentitiesOrUnknown(array $groupIds): ?array
            {
                if (\BccRevokeWorld::$notPublished === null) {
                    return null;
                }
                $out = [];
                foreach ($groupIds as $gid) {
                    if (!isset(\BccRevokeWorld::$notPublished[$gid])) {
                        $out[$gid] = ['id' => $gid, 'slug' => "group-{$gid}", 'title' => "Group {$gid}"];
                    }
                }

                return $out;
            }

            /** F-271: the join gate's ban check. Banned rows carry role 'banned'. */
            public static function getMembershipStatus(int $userId, int $groupId): ?string
            {
                foreach (\BccRevokeWorld::$members[$groupId] ?? [] as $row) {
                    if ((int) $row->user_id === $userId) {
                        return (string) $row->role;
                    }
                }
                return null;
            }

            /**
             * @param list<int> $groupIds
             * @return array<int, string>|null
             */
            public static function findUserMembershipStatuses(int $userId, array $groupIds): ?array
            {
                return \BccRevokeWorld::$failMembershipRead ? null : self::findUserMemberships($userId, $groupIds);
            }

            /** Published communities the member is in. @return list<int>|null */
            public static function getActiveMemberGroupIdsOrFail(int $userId, int $limit = 200): ?array
            {
                if (\BccRevokeWorld::$failMembershipRead || \BccRevokeWorld::$notPublished === null) {
                    return null;
                }
                $all = self::findUserMemberships($userId, array_keys(\BccRevokeWorld::$members));
                $in  = array_filter($all, static fn (string $role): bool => str_starts_with($role, 'member'));

                return array_slice(array_keys(array_diff_key($in, \BccRevokeWorld::$notPublished)), 0, $limit);
            }

            /**
             * F-271: discovery's banned set.
             *
             * @param int[] $groupIds
             * @return list<int>
             */
            public static function findUserBannedGroupIds(int $userId, array $groupIds): array
            {
                $out = [];
                foreach ($groupIds as $gid) {
                    if (self::getMembershipStatus($userId, (int) $gid) === 'banned') {
                        $out[] = (int) $gid;
                    }
                }
                return $out;
            }
        }
    }
}

namespace BCC\Core\PeepSo {
    if (!class_exists(PeepSoGroupWriter::class, false)) {
        final class PeepSoGroupWriter
        {
            public static function leave(int $userId, int $groupId): bool
            {
                foreach (\BccRevokeWorld::$members[$groupId] ?? [] as $i => $row) {
                    if ((int) $row->user_id !== $userId) {
                        continue;
                    }
                    if ((string) $row->role === 'member_owner') {
                        return false; // mirrors production: owners are never removed
                    }
                    if ((string) $row->role === 'banned') {
                        return true; // mirrors production: the row stays, and nobody was removed
                    }
                    if (in_array($userId, \BccRevokeWorld::$refusedLeaves, true)) {
                        return false;
                    }
                    unset(\BccRevokeWorld::$members[$groupId][$i]);
                    \BccRevokeWorld::$members[$groupId] = array_values(\BccRevokeWorld::$members[$groupId]);
                    \BccRevokeWorld::$leaves[] = $groupId . ':' . $userId;

                    return true;
                }

                return true; // mirrors production: nobody to remove counts as done
            }

            public static function join(int $userId, int $groupId): bool
            {
                \BccRevokeWorld::$joins[] = $groupId . ':' . $userId;
                \BccRevokeWorld::$members[$groupId][] = (object) ['user_id' => $userId, 'role' => 'member'];

                return true;
            }
        }
    }
}

namespace BCC\Trust\Core\Security {
    if (!class_exists(AuditLogger::class, false)) {
        final class AuditLogger
        {
            public static function log(string $action, int $targetId, array $meta = [], string $targetType = '', int $userId = 0): void
            {
                \BccRevokeWorld::$audit[] = [
                    'action'      => $action,
                    'target_id'   => $targetId,
                    'target_type' => $targetType,
                    'user_id'     => $userId,
                    'meta'        => $meta,
                ];
            }
        }
    }
}

namespace BCC\Trust\Onchain\Repositories {
    if (!class_exists(WalletRepository::class, false)) {
        final class WalletRepository
        {
            public const MEMBERS_WITHOUT_WALLET_MAX = 5000;

            /** @return list<object> */
            public static function getForUser(int $userId, ?string $walletType = null, bool $verifiedOnly = false): array
            {
                // Mirrors production's `return $rows ?: [];` on a failed query.
                return \BccRevokeWorld::$failWalletRead ? [] : (\BccRevokeWorld::$wallets[$userId] ?? []);
            }

            /** @return list<object> */
            public static function getForUserOrThrow(int $userId, ?string $walletType = null, bool $verifiedOnly = false): array
            {
                if (\BccRevokeWorld::$failWalletRead) {
                    throw new RepositoryReadFailure(self::class, 'getForUserOrThrow', 'injected fault');
                }

                return \BccRevokeWorld::$wallets[$userId] ?? [];
            }

            /**
             * @param list<int> $userIds
             * @return list<int>
             */
            public static function whichHaveVerifiedOnChainOrThrow(array $userIds, int $chainId): array
            {
                if (\BccRevokeWorld::$onWalletPageRead !== null) {
                    (\BccRevokeWorld::$onWalletPageRead)($userIds, $chainId);
                }
                if (\BccRevokeWorld::$failWalletRead) {
                    throw new RepositoryReadFailure(self::class, 'whichHaveVerifiedOnChainOrThrow', 'injected fault');
                }

                return array_values(array_filter($userIds, static function (int $id) use ($chainId): bool {
                    foreach (\BccRevokeWorld::$wallets[$id] ?? [] as $wallet) {
                        if ((int) $wallet->chain_id === $chainId) {
                            return true;
                        }
                    }
                    return false;
                }));
            }

            /**
             * As the real query: a wallet in another chain's form counts as none.
             *
             * @return list<int>
             */
            public static function removableMembersWithoutWalletOrThrow(int $groupId, int $chainId, ?object $chain): array
            {
                return array_values(array_filter(self::removable($groupId), static function (int $id) use ($chainId, $chain): bool {
                    foreach (\BccRevokeWorld::$wallets[$id] ?? [] as $wallet) {
                        if ((int) $wallet->chain_id === $chainId
                            && ($chain === null || \BCC\Trust\Core\Support\WalletAddressValidator::chainForm((string) $wallet->wallet_address, $chain) !== 'foreign')
                        ) {
                            return false;
                        }
                    }
                    return true;
                }));
            }

            public static function countRemovableMembersOrThrow(int $groupId): int
            {
                return count(self::removable($groupId));
            }

            /**
             * Every community with a gate. Which ones the real query leaves
             * out is proven on MariaDB.
             *
             * @param array<int, object|null> $chains
             * @return list<array{chain_id: int, group_id: int, user_id: int}>
             */
            public static function removableWithoutWalletOnChainsOrThrow(string $kind, array $chains): array
            {
                \BccRevokeWorld::$wideReads++;
                if (\BccRevokeWorld::$failWideCount) {
                    throw new RepositoryReadFailure(self::class, __FUNCTION__, 'injected fault');
                }
                $rows = [];
                foreach (self::checked($kind) as $groupId => $chainId) {
                    if (!array_key_exists($chainId, $chains)) {
                        continue;
                    }
                    foreach (self::removableMembersWithoutWalletOrThrow($groupId, $chainId, $chains[$chainId]) as $user) {
                        $rows[] = ['chain_id' => $chainId, 'group_id' => $groupId, 'user_id' => $user];
                    }
                }

                return array_slice($rows, 0, self::MEMBERS_WITHOUT_WALLET_MAX + 1);
            }

            /** @return array{all: int, chains: array<int, int>} */
            public static function countRemovablePeopleByChainOrThrow(string $kind): array
            {
                $people = [];
                $all    = [];
                foreach (self::checked($kind) as $groupId => $chainId) {
                    foreach (self::removable($groupId) as $user) {
                        $people[$chainId][$user] = $all[$user] = true;
                    }
                }

                return ['all' => count($all), 'chains' => array_map('count', $people)];
            }

            /** @return array<int, int> community => chain */
            private static function checked(string $kind): array
            {
                if ($kind === \BCC\Trust\Onchain\Services\MissingWalletStop::DELEGATORS) {
                    return \BccRevokeWorld::$delegatorChains;
                }

                return array_map(static fn (object $config): int => $config->chainId, \BccRevokeWorld::$gateConfigs);
            }

            /** @return list<int> active members except the owner */
            private static function removable(int $groupId): array
            {
                if (\BccRevokeWorld::$failWalletRead || \BccRevokeWorld::$failWalletCount) {
                    throw new RepositoryReadFailure(self::class, 'removable', 'injected fault');
                }
                $ids = [];
                foreach (\BccRevokeWorld::$members[$groupId] ?? [] as $row) {
                    if (str_starts_with((string) $row->role, 'member') && $row->role !== 'member_owner') {
                        $ids[] = (int) $row->user_id;
                    }
                }
                sort($ids);

                return $ids;
            }

            public static function markHoldingsRefreshed(int $walletLinkId): bool
            {
                return true;
            }
        }
    }

    if (!class_exists(ChainRepository::class, false)) {
        final class ChainRepository
        {
            /** For a test that runs the REAL CollectionRepository, which joins this table. */
            public static function table(): string
            {
                return 'wp_bcc_chains';
            }

            /** Mirrors production: ACTIVE chains only; a failed read looks like "none". */
            public static function getBySlug(string $slug): ?object
            {
                if (\BccRevokeWorld::$failChainRead) {
                    return null;
                }
                foreach (\BccRevokeWorld::$chains as $chain) {
                    if ($chain->slug === $slug && (int) $chain->is_active === 1) {
                        return $chain;
                    }
                }

                return null;
            }

            /** Any state, and a failed read throws. */
            public static function findByIdAnyStateStrict(int $chainId): ?object
            {
                if (\BccRevokeWorld::$failChainRead) {
                    throw new RepositoryReadFailure(self::class, 'findByIdAnyStateStrict', 'injected fault');
                }

                return \BccRevokeWorld::$chains[$chainId] ?? null;
            }

            /** Mirrors production: answers for inactive chains too. */
            public static function getById(int $chainId): ?object
            {
                return \BccRevokeWorld::$failChainRead ? null : (\BccRevokeWorld::$chains[$chainId] ?? null);
            }
        }
    }

    if (!class_exists(CollectionRepository::class, false)) {
        final class CollectionRepository
        {
            public static function findTokenStandard(int $chainId, string $contract): ?string
            {
                return \BccRevokeWorld::$failTokenStandardRead
                    ? null
                    : (\BccRevokeWorld::$tokenStandards[$chainId . '|' . $contract] ?? null);
            }

            public static function findTokenStandardOrThrow(int $chainId, string $contract): ?string
            {
                if (\BccRevokeWorld::$failTokenStandardRead) {
                    throw new RepositoryReadFailure(self::class, 'findTokenStandardOrThrow', 'injected fault');
                }

                return \BccRevokeWorld::$tokenStandards[$chainId . '|' . $contract] ?? null;
            }

            /** null = no such collection; a failed read throws. */
            public static function findForAdminDetail(int $collectionId): ?object
            {
                if (\BccRevokeWorld::$failCollectionRead) {
                    throw new RepositoryReadFailure(self::class, 'findForAdminDetail', 'injected fault');
                }
                $chainId = \BccRevokeWorld::$collectionChains[$collectionId] ?? null;

                return $chainId === null ? null : (object) ['id' => (string) $collectionId, 'chain_id' => (string) $chainId];
            }

            /** null = no such collection; a failed read throws. */
            public static function findByIdOrThrow(int $id): ?object
            {
                \BccRevokeWorld::$collectionReads[] = [$id];
                if (\BccRevokeWorld::$failCollectionRead) {
                    throw new RepositoryReadFailure(self::class, 'findByIdOrThrow', 'injected fault');
                }

                return \BccRevokeWorld::$collections[$id] ?? null;
            }

            /**
             * A failed read answers with no rows, like the real one.
             *
             * @param list<int> $ids
             * @return array<int, object>
             */
            public static function findManyByIds(array $ids): array
            {
                if ($ids === []) {
                    return [];
                }
                \BccRevokeWorld::$collectionReads[] = $ids;
                if (\BccRevokeWorld::$failCollectionRead) {
                    return [];
                }

                // The real query ends in LIMIT 200.
                return array_slice(array_intersect_key(\BccRevokeWorld::$collections, array_flip($ids)), 0, 200, true);
            }
        }
    }

    if (!class_exists(CollectionSignalRepository::class, false)) {
        final class CollectionSignalRepository
        {
            public const STANCE_WAITLIST = 'waitlist';
            public const STANCE_SPAM     = 'spam';
            public const STANCES         = [self::STANCE_WAITLIST, self::STANCE_SPAM];

            public static function setStance(int $userId, int $chainId, string $contract, string $stance): bool
            {
                \BccRevokeWorld::$stanceWrites[] = $userId . '|' . $chainId . '|' . $contract . '|' . $stance;

                return true;
            }
        }
    }

    if (!class_exists(NftHoldingsRepository::class, false)) {
        final class NftHoldingsRepository
        {
            public const MAX_BALANCE = 4294967295;

            /**
             * @param list<int> $walletLinkIds
             * @return array<int, int>
             */
            public static function countVisibleByContract(int $chainId, string $contract, array $walletLinkIds): array
            {
                if (\BccRevokeWorld::$failIndexRead) {
                    return []; // mirrors production's silent fold
                }

                return array_intersect_key(\BccRevokeWorld::$index, array_flip($walletLinkIds));
            }

            /**
             * @param list<int> $walletLinkIds
             * @return array<int, int>
             */
            public static function countVisibleByContractOrThrow(int $chainId, string $contract, array $walletLinkIds): array
            {
                if (\BccRevokeWorld::$failIndexRead) {
                    throw new RepositoryReadFailure(self::class, 'countVisibleByContractOrThrow', 'injected fault');
                }

                return array_intersect_key(\BccRevokeWorld::$index, array_flip($walletLinkIds));
            }

            /** F-278: when the index last recorded the wallet losing a holding. */
            public static function latestLossAtOrThrow(int $walletLinkId, string $contract): ?int
            {
                \BccRevokeWorld::$lossReads[] = $walletLinkId;
                if (\BccRevokeWorld::$failLossRead) {
                    throw new RepositoryReadFailure(self::class, 'latestLossAtOrThrow', 'injected fault');
                }

                return \BccRevokeWorld::$losses[$walletLinkId] ?? null;
            }

            /** The stance panel's stored-index lookup. Every read is recorded. @return list<object> */
            public static function findVisibleForWallet(int $walletLinkId, int $chainId): array
            {
                \BccRevokeWorld::$storedReads[] = $walletLinkId;

                return \BccRevokeWorld::$storedRows[$walletLinkId] ?? [];
            }
        }
    }

    if (!class_exists(ChainCheckpointRepository::class, false)) {
        final class ChainCheckpointRepository
        {
            public const STATE_HEALTHY      = 'healthy';
            public const STATE_DEGRADED     = 'degraded';
            public const STATE_BREAKER_OPEN = 'breaker_open';
            public const STATE_DISABLED     = 'disabled';

            public static function get(int $chainId): ?object
            {
                return \BccRevokeWorld::$failCheckpointRead ? null : (\BccRevokeWorld::$checkpoints[$chainId] ?? null);
            }
        }
    }

    if (!class_exists(GatedGroupRepository::class, false)) {
        final class GatedGroupRepository
        {
            public static function getGateConfig(int $groupId): ?\BCC\Trust\Onchain\ValueObjects\GatedGroupConfig
            {
                return \BccRevokeWorld::$gateConfigs[$groupId] ?? null;
            }

            /** F-278: the sweep's keyset walk. @return list<int> */
            public static function listGatedGroupIdsAfter(int $afterId, int $limit): array
            {
                if (\BccRevokeWorld::$throwOnGroupList) {
                    throw new \RuntimeException('scripted group-list failure');
                }
                $ids = array_values(array_filter(
                    array_keys(\BccRevokeWorld::$gateConfigs),
                    static fn (int $id): bool => $id > $afterId
                ));
                sort($ids);

                return array_slice($ids, 0, max(0, $limit));
            }

            /** @return list<int> */
            public static function listAllGatedGroupIds(int $limit = 500): array
            {
                if (\BccRevokeWorld::$throwOnGroupList) {
                    throw new \RuntimeException('scripted group-list failure');
                }
                $ids = array_keys(\BccRevokeWorld::$gateConfigs);
                sort($ids);

                return $ids;
            }

            /** @return list<\BCC\Trust\Onchain\ValueObjects\GatedGroupConfig> */
            public static function listAllGatedGroupConfigs(int $limit = 500): array
            {
                ksort(\BccRevokeWorld::$gateConfigs);

                return array_values(\BccRevokeWorld::$gateConfigs);
            }

            /**
             * @param int[] $groupIds
             * @return array<int, \BCC\Trust\Onchain\ValueObjects\GatedGroupConfig>
             */
            public static function findManyByGroupIds(array $groupIds): array
            {
                return array_intersect_key(\BccRevokeWorld::$gateConfigs, array_flip($groupIds));
            }

            /**
             * @param int[] $groupIds
             * @return array<int, \BCC\Trust\Onchain\ValueObjects\GatedGroupConfig>|null
             */
            public static function findManyByGroupIdsOrUnknown(array $groupIds): ?array
            {
                return \BccRevokeWorld::$failGateRead ? null : self::findManyByGroupIds($groupIds);
            }
        }
    }
}

namespace BCC\Trust\Onchain\Services {
    if (!class_exists(GateIdentityResolver::class, false)) {
        final class GateIdentityResolver
        {
            public static function resolve(\BCC\Trust\Onchain\ValueObjects\GatedGroupConfig $config): \BCC\Trust\Onchain\ValueObjects\GateIdentity
            {
                return \BccRevokeWorld::$identities[$config->groupId]
                    ?? \BCC\Trust\Onchain\ValueObjects\GateIdentity::unresolved();
            }

            /** @param array<int, object> $rowsById */
            public static function resolveFromRows(\BCC\Trust\Onchain\ValueObjects\GatedGroupConfig $config, array $rowsById): \BCC\Trust\Onchain\ValueObjects\GateIdentity
            {
                return self::resolve($config);
            }
        }
    }
}

namespace BCC\Trust\Onchain\Fetchers {
    if (!trait_exists(BccGateFetcherBody::class, false)) {
        /** Everything a scripted gate fetcher does, shared by both variants. */
        trait BccGateFetcherBody
        {
            public function __construct(private object $chain)
            {
            }

            public function fetch_validator(string $address): array { return []; }
            public function fetch_all_validators(?\BCC\Trust\Onchain\Support\ProviderOutcomeReceipt $outcome = null): array { return []; }
            public function enrich_validator(string $address, ?object $existingRow = null): array { return []; }
            public function fetch_delegations(string $delegatorAddress): array { return []; }
            public function fetch_collections(string $walletAddress, int $chainId = 0): array { return []; }
            public function fetch_top_collections(int $limit = 100): array { return []; }
            public function get_chain(): object { return $this->chain; }
            public function last_fetch_error(): ?string { return null; }

            public function supports_feature(string $feature): bool
            {
                return in_array($feature, \BccRevokeWorld::$features[(string) $this->chain->chain_type] ?? [], true);
            }

            public function list_holdings(string $wallet, ?string $cursor = null): array
            {
                \BccRevokeWorld::$fetcherCalls[] = 'list_holdings:' . $wallet;
                if (\BccRevokeWorld::$listAnswers === []) {
                    return ['items' => [], 'truncated' => false, 'cursor' => null, 'complete' => true, 'served_from_cache' => false];
                }

                return array_shift(\BccRevokeWorld::$listAnswers);
            }

            public function count_holdings(string $wallet, string $contract): ?int
            {
                \BccRevokeWorld::$fetcherCalls[] = 'count_holdings:' . $wallet . '|' . $contract;
                $answer = \BccRevokeWorld::$answers[$wallet . '|' . $contract] ?? ['unknown'];

                return match ($answer[0]) {
                    'exact', 'atLeast' => (int) ($answer[1] ?? 0),
                    'throw'            => throw new \RuntimeException('scripted provider exception'),
                    default            => null,
                };
            }

            private function evidenceAnswer(string $wallet, string $contract): ?\BCC\Trust\Onchain\ValueObjects\HoldingsCount
            {
                \BccRevokeWorld::$fetcherCalls[] = 'count_holdings_evidence:' . $wallet . '|' . $contract;
                if (\BccRevokeWorld::$onProviderRead !== null) {
                    (\BccRevokeWorld::$onProviderRead)();
                }
                $answer = \BccRevokeWorld::$answers[$wallet . '|' . $contract] ?? ['unknown'];

                return match ($answer[0]) {
                    'exact'   => \BCC\Trust\Onchain\ValueObjects\HoldingsCount::exact((int) ($answer[1] ?? 0)),
                    'atLeast' => \BCC\Trust\Onchain\ValueObjects\HoldingsCount::atLeast((int) ($answer[1] ?? 0)),
                    'throw'   => throw new \RuntimeException('scripted provider exception'),
                    default   => null,
                };
            }
        }
    }

    if (!class_exists(BccGateEvidenceFetcher::class, false)) {
        final class BccGateEvidenceFetcher implements
            \BCC\Trust\Onchain\Contracts\FetcherInterface,
            \BCC\Trust\Onchain\Contracts\CountsHoldingsWithCompleteness
        {
            use BccGateFetcherBody;

            public function count_holdings_evidence(string $wallet, string $contract): ?\BCC\Trust\Onchain\ValueObjects\HoldingsCount
            {
                return $this->evidenceAnswer($wallet, $contract);
            }

            public function max_requests_per_evidence_read(): int
            {
                return \BccRevokeWorld::$maxRequestsPerRead;
            }
        }
    }

    if (!class_exists(BccGateErc1155Fetcher::class, false)) {
        /** F-278: an evidence driver that can also read current ERC-1155 holdings. */
        final class BccGateErc1155Fetcher implements
            \BCC\Trust\Onchain\Contracts\FetcherInterface,
            \BCC\Trust\Onchain\Contracts\CountsHoldingsWithCompleteness,
            \BCC\Trust\Onchain\Contracts\CountsErc1155Holdings
        {
            use BccGateFetcherBody;

            public function count_holdings_evidence(string $wallet, string $contract): ?\BCC\Trust\Onchain\ValueObjects\HoldingsCount
            {
                return $this->evidenceAnswer($wallet, $contract);
            }

            public function max_requests_per_evidence_read(): int
            {
                return \BccRevokeWorld::$maxRequestsPerRead;
            }

            public function count_erc1155_holdings(string $wallet, string $contract): ?\BCC\Trust\Onchain\ValueObjects\HoldingsCount
            {
                \BccRevokeWorld::$fetcherCalls[] = 'count_erc1155_holdings:' . $wallet . '|' . $contract;
                $answer = \BccRevokeWorld::$erc1155Answers[$wallet . '|' . $contract] ?? ['null'];

                return match ($answer[0]) {
                    'exact'   => \BCC\Trust\Onchain\ValueObjects\HoldingsCount::exact((int) ($answer[1] ?? 0)),
                    'atLeast' => \BCC\Trust\Onchain\ValueObjects\HoldingsCount::atLeast((int) ($answer[1] ?? 0)),
                    'throw'   => throw new \RuntimeException('scripted provider exception'),
                    default   => null,
                };
            }
        }
    }

    if (!class_exists(BccGateLegacyFetcher::class, false)) {
        /** A driver that never vouched for completeness — integers only. */
        final class BccGateLegacyFetcher implements \BCC\Trust\Onchain\Contracts\FetcherInterface
        {
            use BccGateFetcherBody;
        }
    }
}

namespace BCC\Trust\Onchain\Factories {
    if (!class_exists(FetcherFactory::class, false)) {
        final class FetcherFactory
        {
            public static function has_driver(string $chainType): bool
            {
                return (\BccRevokeWorld::$drivers[$chainType] ?? false) === true;
            }

            public static function make_for_chain(object $chain): object
            {
                if (\BccRevokeWorld::$legacyFetcher) {
                    return new \BCC\Trust\Onchain\Fetchers\BccGateLegacyFetcher($chain);
                }

                return \BccRevokeWorld::$erc1155Capable
                    ? new \BCC\Trust\Onchain\Fetchers\BccGateErc1155Fetcher($chain)
                    : new \BCC\Trust\Onchain\Fetchers\BccGateEvidenceFetcher($chain);
            }
        }
    }
}
