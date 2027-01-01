<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Services\Capability\CapabilityResolver;
use BCC\Trust\Core\Services\CommunityCustodyService;
use BCC\Trust\Core\ValueObjects\CapabilityDecision;
use BCC\Trust\Core\ValueObjects\GroupType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * F-511 / F-503: the §21.2 community-custody cap against the REAL owned-group
 * count on a real database — the behavioural half that
 * CustodyCountStrictReadWiringTest records as missing.
 *
 * What runs for real: CommunityCustodyService::transfer (the gate order, the
 * per-group and per-receiver GET_LOCK through bcc-core's AdvisoryLock, the
 * membership reads, the custody-ledger writes) and CapabilityResolver's
 * custodyState() — the rank_state row for the cap, the ledger for the
 * cooldown, and PeepSoGroupRepository::countOwnedUserGroupsOrFail() over
 * peepso_group_members JOIN wp_posts LEFT JOIN wp_postmeta. The harness's
 * $wpdb breaks THAT ONE statement in the fault tests, so a refusal there can
 * only come from the count read failing.
 *
 * What is stood in for, and why: the resolver's suspension atom (bcc-core
 * Permissions, wired through the ServiceLocator and covered by its own
 * suites; answering "not suspended" keeps every scenario about the count)
 * and, on the service, the PeepSo writer, the WP user lookup, the audit
 * trail and the group-kind read (GroupContextResolver needs get_post /
 * WP_Post, which the shared harness does not provide). The rank, tier and
 * recovery atoms run for real against the seeded rank_state row.
 *
 * Three verdicts, as the row asks:
 *   - owned count FAILING → `bcc_unavailable`, the retryable code
 *     MyGroupsEndpoint::postTransfer maps to 503 (that map is pinned by
 *     CustodyUnavailableIsRetryableWiringTest; this repo has no harness that
 *     drives the endpoint itself), and the same request SUCCEEDS once the
 *     fault clears;
 *   - AT the cap → `bcc_forbidden` with the generic `receiver_ineligible`,
 *     the true `cap_reached` kept server-side, nothing written;
 *   - UNDER the cap → allowed, the writer called, both ledger rows land.
 *
 * ⚠ The under-cap scenario owns cap-1 ≥ 1 REAL groups, and decoy rows the
 * count must NOT include (a Hall the receiver owns, a trashed group, plain
 * membership) are always present: a fixture the real SQL could not tell from
 * "no rows" would agree with the very bug this file exists to catch.
 */
#[Group('integration')]
#[CoversClass(CommunityCustodyService::class)]
#[CoversClass(CapabilityResolver::class)]
final class CommunityCustodyCapIntegrationTest extends TestCase
{
    private const GIVER    = 951101;
    private const RECEIVER = 951102;

    /** The community being handed over: GIVER owns it, RECEIVER is a plain member. */
    private const GROUP = 9511001;

    /** RECEIVER-owned User-kind groups are seeded at OWNED_BASE + 1 … */
    private const OWNED_BASE = 9511100;

    /** Decoys RECEIVER "owns" that the User-kind owner count must skip. */
    private const DECOY_HALL    = 9511201; // _bcc_group_kind = hall
    private const DECOY_TRASHED = 9511202; // post_status = trash

    /** Every fixture post id lives in this range; the purge is by range. */
    private const POST_ID_MIN = 9511000;
    private const POST_ID_MAX = 9511999;

    /** The ONE statement the fault targets: bcc-core's owned-group count. */
    private const OWNED_COUNT_SQL = '/SELECT COUNT\(\*\) AS owned_count/';

    /** And the read of the last ownership change, for the 30-day wait. */
    private const LAST_CHANGE_SQL = '/SELECT created_at FROM \S*community_ownership_log/';

    /** The receiver's per-rank cap, read from the real scoring config. */
    private int $cap;

    protected function setUp(): void
    {
        $wpdb = self::db();

        // PeepSo's membership table in the DelegatorGroup fixture form. The
        // real repository's SQL runs against it for the count AND for the
        // membership gates.
        self::assertNotFalse($wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_group_members` (
                gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                gm_user_id BIGINT UNSIGNED NOT NULL,
                gm_group_id BIGINT UNSIGNED NOT NULL,
                gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
                gm_joined DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (gm_id)
            )"
        ), $wpdb->last_error);

        // The custody ledger through its real installer. The shared
        // bootstrap does not create it — no custody suite needed it before
        // this one — and the dbDelta stub reports an existing table as a
        // schema error, so create it once.
        $ledger = TableRegistry::communityOwnershipLog();
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $ledger)) !== $ledger) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-community-ownership-log.php';
            bcc_trust_create_community_ownership_log_table();
        }

        $this->purge();
        $GLOBALS['__bcc_test_object_cache'] = [];

        $this->cap = Plugin::instance()->rankScoringConfig()->communityCaps['apprentice'];
        // Under the cap must still own a REAL, counted row (class docblock).
        self::assertGreaterThanOrEqual(2, $this->cap, 'the apprentice cap must leave room for a counted row under it');

        $now = gmdate('Y-m-d H:i:s');
        foreach ([self::GIVER, self::RECEIVER] as $userId) {
            self::assertNotFalse($wpdb->insert(TableRegistry::rankState(), [
                'user_id'               => $userId,
                'rank_slug'             => 'apprentice',
                'apprentice_awarded_at' => $now,
                'updated_at'            => $now,
            ]), $wpdb->last_error);
        }

        // The community under transfer.
        $this->seedGroup(self::GROUP, 'publish');
        $this->seedMember(self::GIVER, self::GROUP, 'member_owner');
        $this->seedMember(self::RECEIVER, self::GROUP, 'member');

        // Decoys the count must skip: a Hall the receiver owns, a trashed
        // group the receiver owns. (Plain membership of GROUP is the third.)
        $this->seedGroup(self::DECOY_HALL, 'publish');
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, [
            'post_id'    => self::DECOY_HALL,
            'meta_key'   => '_bcc_group_kind',
            'meta_value' => 'hall',
        ]), $wpdb->last_error);
        $this->seedMember(self::RECEIVER, self::DECOY_HALL, 'member_owner');
        $this->seedGroup(self::DECOY_TRASHED, 'trash');
        $this->seedMember(self::RECEIVER, self::DECOY_TRASHED, 'member_owner');
    }

    protected function tearDown(): void
    {
        self::db()->clearFaultInjection();
        $this->purge();
    }

    // ── fixture ─────────────────────────────────────────────────────────

    /** The harness's $wpdb, typed, so the fault-injection fields are reachable. */
    private static function db(): MysqliWpdb
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(MysqliWpdb::class, $wpdb);
        return $wpdb;
    }

    private function purge(): void
    {
        $wpdb = self::db();
        $wpdb->query('TRUNCATE TABLE `' . $wpdb->prefix . 'peepso_group_members`');
        $wpdb->query('TRUNCATE TABLE `' . TableRegistry::communityOwnershipLog() . '`');
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->posts}` WHERE ID BETWEEN %d AND %d", self::POST_ID_MIN, self::POST_ID_MAX));
        $wpdb->query($wpdb->prepare("DELETE FROM `{$wpdb->postmeta}` WHERE post_id BETWEEN %d AND %d", self::POST_ID_MIN, self::POST_ID_MAX));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . TableRegistry::rankState() . '` WHERE user_id IN (%d, %d)', self::GIVER, self::RECEIVER));
    }

    private function seedGroup(int $postId, string $status): void
    {
        $wpdb = self::db();
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID'          => $postId,
            'post_title'  => 'Custody cap fixture ' . $postId,
            'post_name'   => 'custody-cap-fixture-' . $postId,
            'post_type'   => 'peepso-group',
            'post_status' => $status,
        ]), $wpdb->last_error);
    }

    private function seedMember(int $userId, int $groupId, string $status): void
    {
        $wpdb = self::db();
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_group_members', [
            'gm_user_id'     => $userId,
            'gm_group_id'    => $groupId,
            'gm_user_status' => $status,
        ]), $wpdb->last_error);
    }

    /** RECEIVER owns $n published, User-kind (no kind meta) communities. */
    private function seedOwnedGroups(int $n): void
    {
        for ($i = 1; $i <= $n; $i++) {
            $this->seedGroup(self::OWNED_BASE + $i, 'publish');
            $this->seedMember(self::RECEIVER, self::OWNED_BASE + $i, 'member_owner');
        }
    }

    /** @return list<array{user_id: int, event: string, counterparty_user_id: int|null}> */
    private static function ledgerRows(): array
    {
        $rows = self::db()->get_results(
            'SELECT user_id, event, counterparty_user_id FROM `' . TableRegistry::communityOwnershipLog() . '` ORDER BY id ASC',
            ARRAY_A
        );

        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            self::assertIsArray($row);
            $out[] = [
                'user_id'              => (int) $row['user_id'],
                'event'                => (string) $row['event'],
                'counterparty_user_id' => $row['counterparty_user_id'] === null ? null : (int) $row['counterparty_user_id'],
            ];
        }
        return $out;
    }

    // ── the objects under test ──────────────────────────────────────────

    /** The real resolver; only the suspension atom is answered for it. */
    private static function resolver(): CapabilityResolver
    {
        return new class extends CapabilityResolver {
            protected function notSuspended(int $userId): bool
            {
                return true;
            }
        };
    }

    // ── tests ───────────────────────────────────────────────────────────

    /** Control: the fixture is what the real count SQL sees, decoys excluded. */
    public function testTheRealCountReadsTheSeededOwnerRowsAndSkipsTheDecoys(): void
    {
        $this->seedOwnedGroups(1);

        self::assertSame(
            1,
            PeepSoGroupRepository::countOwnedUserGroupsOrFail(self::RECEIVER),
            'one User-kind owned group; the Hall, the trashed group and plain membership do not count'
        );
        self::assertSame('member_owner', PeepSoGroupRepository::getMembershipStatus(self::GIVER, self::GROUP));
        self::assertSame('member', PeepSoGroupRepository::getMembershipStatus(self::RECEIVER, self::GROUP));
        self::assertSame(0, self::db()->injectedFailures);
    }

    public function testUnderTheCapTheTransferIsAllowedAndBothLedgerRowsLand(): void
    {
        $this->seedOwnedGroups($this->cap - 1);
        $resolver = self::resolver();
        $service  = new RealCustodyServiceUnderTest($resolver);

        $decision = $resolver->can(self::RECEIVER, 'receive_community');
        self::assertTrue($decision->isAllowed(), 'under the cap, refused for: ' . $decision->reason);

        $result = $service->transfer(self::GIVER, self::GROUP, self::RECEIVER);

        self::assertSame(['ok' => true, 'group_id' => self::GROUP, 'new_owner_id' => self::RECEIVER], $result);
        self::assertSame([[self::GROUP, self::GIVER, self::RECEIVER]], $service->writerCalls);
        self::assertSame([[self::GROUP, self::GIVER, self::RECEIVER]], $service->auditCalls);
        self::assertSame([], $service->trueReasons);
        self::assertSame(
            [
                ['user_id' => self::GIVER, 'event' => 'transfer_out', 'counterparty_user_id' => self::RECEIVER],
                ['user_id' => self::RECEIVER, 'event' => 'receive', 'counterparty_user_id' => self::GIVER],
            ],
            self::ledgerRows(),
            'both custody rows, written for real'
        );
        self::assertSame(0, self::db()->injectedFailures);

        // The row that just landed is what the real cooldown read sees: the
        // same receiver, still under the cap, is now inside the 30-day
        // global cooldown.
        $again = $resolver->can(self::RECEIVER, 'receive_community');
        self::assertFalse($again->isAllowed());
        self::assertSame('cooldown_active', $again->reason);
    }

    public function testAtTheCapTheReceiverIsRefusedWithTheGenericReasonAndNothingIsWritten(): void
    {
        $this->seedOwnedGroups($this->cap);
        $resolver = self::resolver();
        $service  = new RealCustodyServiceUnderTest($resolver);

        $decision = $resolver->can(self::RECEIVER, 'receive_community');
        self::assertFalse($decision->isAllowed());
        self::assertSame('cap_reached', $decision->reason);

        $result = $service->transfer(self::GIVER, self::GROUP, self::RECEIVER);

        self::assertSame('bcc_forbidden', $result['error'] ?? null);
        self::assertSame(['reason' => 'receiver_ineligible'], $result['data'] ?? null, 'the wire never names the cap');
        self::assertSame(['cap_reached'], $service->trueReasons, 'the true reason stays server-side');
        self::assertSame([], $service->writerCalls);
        self::assertSame([], $service->auditCalls);
        self::assertSame([], self::ledgerRows());
    }

    /**
     * F-503: a count that did not run is not "owns none". The receiver is
     * under the cap by every real fact, so the ONLY reason to refuse is the
     * broken read — and it is refused as RETRYABLE, never collapsed into
     * receiver_ineligible, and the same request succeeds once the fault
     * clears.
     */
    public function testAFailedOwnedCountIsRefusedAsRetryableNotAsIneligible(): void
    {
        $this->seedOwnedGroups($this->cap - 1);
        $resolver = self::resolver();
        $service  = new RealCustodyServiceUnderTest($resolver);
        $wpdb     = self::db();

        $wpdb->failQueriesMatching = self::OWNED_COUNT_SQL;

        $decision = $resolver->can(self::RECEIVER, 'receive_community');
        self::assertFalse($decision->isAllowed());
        self::assertSame('unavailable', $decision->reason);
        self::assertGreaterThan(0, $wpdb->injectedFailures, 'the fault really hit the count read');

        $result = $service->transfer(self::GIVER, self::GROUP, self::RECEIVER);

        self::assertSame('bcc_unavailable', $result['error'] ?? null, 'a read failure was answered as a refusal of the member');
        self::assertSame(['reason' => 'unavailable'], $result['data'] ?? null);
        // The membership gates before step 6 read for real and passed: the
        // service got as far as the receiver's capability.
        self::assertSame(['unavailable'], $service->trueReasons);
        self::assertSame([], $service->writerCalls, 'nothing durable is admitted on an unreadable count');
        self::assertSame([], self::ledgerRows());

        // Retryable means exactly this.
        $wpdb->clearFaultInjection();
        $retry = $service->transfer(self::GIVER, self::GROUP, self::RECEIVER);

        self::assertSame(['ok' => true, 'group_id' => self::GROUP, 'new_owner_id' => self::RECEIVER], $retry);
        self::assertCount(2, self::ledgerRows());
    }

    /**
     * wpdb's SILENT failure paths return false with `last_error` left empty
     * and the PREVIOUS query's rows still in `last_result`. The strict count
     * checks query()'s own return (ProbesReads::runProbe), so this is a
     * refusal too — not a stale row read as a count.
     */
    public function testASilentlyFailedOwnedCountIsRefusedToo(): void
    {
        $this->seedOwnedGroups($this->cap - 1);
        $service = new RealCustodyServiceUnderTest(self::resolver());
        $wpdb    = self::db();

        $wpdb->failSilentlyMatching = self::OWNED_COUNT_SQL;

        $result = $service->transfer(self::GIVER, self::GROUP, self::RECEIVER);

        self::assertSame('bcc_unavailable', $result['error'] ?? null);
        self::assertGreaterThan(0, $wpdb->silentFailures, 'the silent fault really hit the count read');
        self::assertSame([], $service->writerCalls);
        self::assertSame([], self::ledgerRows());
    }

    /** @return array<string, array{0: string, 1: string}> the harness's fault, and its counter */
    public static function faults(): array
    {
        return [
            'an error'           => ['failQueriesMatching', 'injectedFailures'],
            'a silent failure'   => ['failSilentlyMatching', 'silentFailures'],
        ];
    }

    /**
     * An unreadable last change is not "never changed": the 30-day wait
     * can't be checked, so the receiver is refused as retryable. Under the
     * cap and with no change on record, only the broken read can refuse.
     */
    #[DataProvider('faults')]
    public function testAnUnreadableLastOwnershipChangeIsRefusedAsRetryable(string $fault, string $counter): void
    {
        $this->seedOwnedGroups($this->cap - 1);
        $resolver = self::resolver();
        $service  = new RealCustodyServiceUnderTest($resolver);
        $wpdb     = self::db();

        $wpdb->{$fault} = self::LAST_CHANGE_SQL;

        foreach (['receive_community', 'create_community'] as $key) {
            self::assertSame('unavailable', $resolver->can(self::RECEIVER, $key)->reason, $key);
        }
        $result = $service->transfer(self::GIVER, self::GROUP, self::RECEIVER);

        self::assertSame('bcc_unavailable', $result['error'] ?? null);
        self::assertGreaterThan(0, $wpdb->{$counter}, 'the fault really hit the read');
        self::assertSame([], $service->writerCalls);

        $wpdb->clearFaultInjection();
        self::assertSame([], self::ledgerRows());
        self::assertTrue($resolver->can(self::RECEIVER, 'receive_community')->isAllowed(), 'no change on record: no wait');
        self::assertSame(['ok' => true, 'group_id' => self::GROUP, 'new_owner_id' => self::RECEIVER], $service->transfer(self::GIVER, self::GROUP, self::RECEIVER));
    }
}

/**
 * The real service with its PeepSo- and WordPress-only edges stood in for.
 * Membership reads, advisory locks, the capability chain and the ledger
 * writes are the production code paths.
 */
final class RealCustodyServiceUnderTest extends CommunityCustodyService
{
    /** @var list<array{0: int, 1: int, 2: int}> [group, from, to] */
    public array $writerCalls = [];

    /** @var list<array{0: int, 1: int, 2: int}> [group, from, to] */
    public array $auditCalls = [];

    /** @var list<string> the server-side true reasons behind receiver refusals */
    public array $trueReasons = [];

    public function __construct(private readonly CapabilityResolver $resolver)
    {
    }

    /** Always User-kind here; the kind gate is CommunityCustodyServiceTest's. */
    protected function groupKind(int $groupId): GroupType
    {
        return GroupType::User;
    }

    protected function userExists(int $userId): bool
    {
        return true;
    }

    protected function capability(int $userId, string $key): CapabilityDecision
    {
        return $this->resolver->can($userId, $key);
    }

    protected function writerTransfer(int $groupId, int $fromUserId, int $toUserId): bool
    {
        $this->writerCalls[] = [$groupId, $fromUserId, $toUserId];
        return true;
    }

    protected function audit(int $groupId, int $fromUserId, int $toUserId): void
    {
        $this->auditCalls[] = [$groupId, $fromUserId, $toUserId];
    }

    protected function logReceiverDenied(int $groupId, int $fromUserId, int $toUserId, string $trueReason): void
    {
        $this->trueReasons[] = $trueReason;
    }
}
