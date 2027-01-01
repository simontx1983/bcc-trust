<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Observability\DegradationMetrics;
use BCC\Trust\Core\Repositories\ReputationRepository;
use BCC\Trust\Core\Services\GroupContextResolver;
use BCC\Trust\Core\Services\GroupsService;
use BCC\Trust\Onchain\Repositories\DelegatorGroupPageRepository;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository;
use BCC\Trust\Onchain\REST\ValidatorGroupsEndpoint;
use BCC\Trust\Onchain\Services\DelegatorGroupOwnerAligner as Aligner;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoBlocksTableFixture.php';

/**
 * A delegator group follows the operator of its validator page. Real SQL, and
 * bcc-core's real releaseOwner(), join() and appointOwner(); only PeepSo's own
 * classes are stand-ins (tests/Stubs/delegator-group-owner-stubs.php).
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(Aligner::class)]
#[CoversClass(DelegatorGroupPageRepository::class)]
final class DelegatorGroupOwnerAlignerIntegrationTest extends TestCase
{
    use PeepSoBlocksTableFixture;

    private const FORMER   = 610;
    private const OPERATOR = 611;
    private const RIVAL    = 612;
    private const MEMBER   = 613;
    /** No account with this number. */
    private const GONE     = 699;

    private const PAGE  = 7101;
    private const GROUP = 8101;

    private int $chain = 0;
    private int $otherChain = 0;

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query("DELETE FROM `{$wpdb->users}` WHERE ID BETWEEN 610 AND 699");
        $this->removePeepSoBlocksTable();
    }

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/delegator-group-owner-stubs.php';
        $this->ensurePeepSoBlocksTable();
        $GLOBALS['__bcc_actions']         = [];
        $GLOBALS['__bcc_hooks']           = [];
        $GLOBALS['__bcc_posts']           = [];
        $GLOBALS['__bcc_usermeta']        = [];
        $GLOBALS['__bcc_suspended']       = [];
        $GLOBALS['__bcc_current_user']    = 0;
        $GLOBALS['__bcc_test_transients'] = [];
        delete_option(Aligner::DISCOVERY_CURSOR);

        global $wpdb;
        $wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_group_members` (
                gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                gm_user_id BIGINT UNSIGNED NOT NULL,
                gm_group_id BIGINT UNSIGNED NOT NULL,
                gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
                gm_joined DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (gm_id)
            )"
        );
        $wpdb->query(
            "CREATE TABLE IF NOT EXISTS `{$wpdb->prefix}peepso_notifications` (
                not_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                not_user_id BIGINT UNSIGNED NOT NULL,
                not_from_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                not_module_id INT NOT NULL,
                not_external_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                not_act_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                not_type VARCHAR(64) NOT NULL,
                not_message TEXT NOT NULL,
                not_timestamp DATETIME NOT NULL,
                not_read TINYINT NOT NULL DEFAULT 0,
                PRIMARY KEY (not_id)
            )"
        );
        foreach (['peepso_notifications', 'bcc_onchain_claims', 'bcc_onchain_validators', 'bcc_wallet_links', 'peepso_group_members', 'bcc_trust_activity', 'postmeta', 'posts'] as $table) {
            self::assertNotFalse($wpdb->query("DELETE FROM `{$wpdb->prefix}{$table}`"), $wpdb->last_error);
        }
        // Two operators need the shipped claims table, without the optional constraint another suite leaves applied.
        $claims = $wpdb->prefix . 'bcc_onchain_claims';
        if ($wpdb->get_results("SHOW COLUMNS FROM `{$claims}` LIKE 'verified_operator_slot'") !== []) {
            $wpdb->query("ALTER TABLE `{$claims}` DROP INDEX uq_verified_operator, DROP COLUMN verified_operator_slot");
        }
        $chains = $wpdb->get_col("SELECT id FROM `{$wpdb->prefix}bcc_chains` WHERE chain_type = 'cosmos' ORDER BY id ASC LIMIT 2");
        [$this->chain, $this->otherChain] = array_map('intval', $chains);

        foreach ([self::FORMER, self::OPERATOR, self::RIVAL, self::MEMBER] as $user) {
            self::assertNotFalse($wpdb->query("INSERT INTO `{$wpdb->users}` (ID, user_login, display_name) VALUES ({$user}, 'user{$user}', 'User {$user}')"), $wpdb->last_error);
        }
    }

    // ── The table ───────────────────────────────────────────────────────

    /**
     * @return array<string, array{list<int>, int, array<int, string>, string, int, array<int, string>, list<string>}>
     *         operators in the claims, the owner field, roles; then the outcome, the owner field, roles, what is logged
     */
    public static function cases(): array
    {
        $member   = [self::MEMBER => 'member'];
        $released = 'delegator_group_owner_released';
        $appoint  = 'delegator_group_owner_appointed';

        return [
            'nobody operates it, a former owner' => [[], self::FORMER, [self::FORMER => 'member_owner'] + $member, 'aligned', 0, [self::FORMER => 'member'] + $member, [$released]],
            'nobody operates it, no owner'       => [[], 0, $member, 'noop', 0, $member, []],
            'nobody operates it, a gone account' => [[], self::GONE, [self::GONE => 'member_owner'] + $member, 'noop', self::GONE, [self::GONE => 'member_owner'] + $member, []],
            'the operator owns it'               => [[self::OPERATOR], self::OPERATOR, [self::OPERATOR => 'member_owner'] + $member, 'noop', self::OPERATOR, [self::OPERATOR => 'member_owner'] + $member, []],
            'a former owner, and a new operator' => [[self::OPERATOR], self::FORMER, [self::FORMER => 'member_owner', self::OPERATOR => 'member'] + $member, 'aligned', self::OPERATOR, [self::FORMER => 'member', self::OPERATOR => 'member_owner'] + $member, [$released, $appoint]],
            'the operator is not in it yet'      => [[self::OPERATOR], self::FORMER, [self::FORMER => 'member_owner'] + $member, 'aligned', self::OPERATOR, [self::FORMER => 'member', self::OPERATOR => 'member_owner'] + $member, [$released, $appoint]],
            'the operator may only read in it'   => [[self::OPERATOR], 0, [self::OPERATOR => 'member_readonly'] + $member, 'aligned', self::OPERATOR, [self::OPERATOR => 'member_owner'] + $member, [$appoint]],
            'an operator, and no owner'          => [[self::OPERATOR], 0, $member, 'aligned', self::OPERATOR, [self::OPERATOR => 'member_owner'] + $member, [$appoint]],
            'an operator, and a gone account'    => [[self::OPERATOR], self::GONE, [self::GONE => 'member_owner'] + $member, 'aligned', self::OPERATOR, [self::OPERATOR => 'member_owner'] + $member, [$appoint]],
            'only the owner field is left'       => [[], self::FORMER, [self::FORMER => 'member'] + $member, 'aligned', 0, [self::FORMER => 'member'] + $member, [$released]],
            'only the owner row is left'         => [[], 0, [self::FORMER => 'member_owner'] + $member, 'aligned', 0, [self::FORMER => 'member'] + $member, [$released]],
            'an appointment stopped halfway'     => [[self::OPERATOR], 0, [self::OPERATOR => 'member_owner'] + $member, 'aligned', self::OPERATOR, [self::OPERATOR => 'member_owner'] + $member, [$appoint]],
            'the field names a mere member'      => [[self::OPERATOR], self::OPERATOR, [self::OPERATOR => 'member'] + $member, 'aligned', self::OPERATOR, [self::OPERATOR => 'member_owner'] + $member, [$released, $appoint]],
            'the field names a banned member'    => [[self::OPERATOR], self::OPERATOR, [self::OPERATOR => 'banned'] + $member, 'misaligned', 0, [self::OPERATOR => 'banned'] + $member, [$released, 'delegator_group_owner_banned']],
            'the field names somebody outside'   => [[self::OPERATOR], self::OPERATOR, $member, 'aligned', self::OPERATOR, [self::OPERATOR => 'member_owner'] + $member, [$released, $appoint]],
            'two operators'                      => [[self::OPERATOR, self::RIVAL], self::FORMER, [self::FORMER => 'member_owner'] + $member, 'unknown', self::FORMER, [self::FORMER => 'member_owner'] + $member, []],
            'two owners'                         => [[self::OPERATOR], self::FORMER, [self::FORMER => 'member_owner', self::RIVAL => 'member_owner'] + $member, 'misaligned', self::FORMER, [self::FORMER => 'member_owner', self::RIVAL => 'member_owner'] + $member, []],
        ];
    }

    /**
     * @param list<int>          $operators
     * @param array<int, string> $roles
     * @param array<int, string> $rolesAfter
     * @param list<string>       $logged
     */
    #[DataProvider('cases')]
    public function testTheGroupBelongsToWhomeverTheClaimsName(array $operators, int $owner, array $roles, string $outcome, int $ownerAfter, array $rolesAfter, array $logged): void
    {
        $validator = $this->validator($operators);
        $this->group(self::GROUP, $validator, $owner, $roles);
        // Somebody else's page and group, which nothing here may touch.
        $this->group(self::GROUP + 1, $this->validator([self::RIVAL], self::PAGE + 1), self::RIVAL, [self::RIVAL => 'member_owner', self::FORMER => 'member_manager']);
        $other = $this->everythingOf(self::GROUP + 1);
        $rest  = $this->everythingOf(self::GROUP, true);
        $right = !in_array($outcome, ['aligned', 'misaligned'], true);

        self::assertSame($right ? [] : [self::PAGE], Aligner::discover(), 'the discovery sees the same');
        $before = $this->counters();
        self::assertSame($outcome, Aligner::align(self::PAGE));
        self::assertSame([$before[0] + (int) ($outcome === 'unknown'), $before[1] + (int) ($outcome === 'misaligned')], $this->counters());

        self::assertSame($ownerAfter, $this->ownerField(self::GROUP));
        self::assertEquals($rolesAfter, $this->roles(self::GROUP));
        self::assertSame($rest, $this->everythingOf(self::GROUP, true), 'name, text, kind and minimum stake stay');
        self::assertSame($other, $this->everythingOf(self::GROUP + 1));
        self::assertSame($logged, $this->logged());
        self::assertSame(in_array('delegator_group_owner_appointed', $logged, true) ? [[(string) self::OPERATOR, (string) self::GROUP, 'You are now the owner of ']] : [], $this->bells());

        // Again: nothing left to do, and nothing told twice.
        self::assertSame($outcome === 'aligned' ? 'noop' : $outcome, Aligner::align(self::PAGE));
        self::assertSame($logged, $this->logged());
    }

    public function testAPageWithoutAGroupIsLeftAlone(): void
    {
        $this->validator([self::OPERATOR]);

        self::assertSame('noop', Aligner::align(self::PAGE));
        self::assertSame('noop', Aligner::align(0));
        self::assertSame([], Aligner::discover());
    }

    public function testTheFormerOwnerCanNoLongerChangeTheGroupAndCanLeaveIt(): void
    {
        $this->group(self::GROUP, $this->validator([]), self::FORMER, [self::FORMER => 'member_owner']);
        $manage = static fn (): bool => (new GroupsService(new ReputationRepository(), new GroupContextResolver()))->canManagePublicAllPolicy(self::FORMER, self::GROUP);
        $leave  = static fn (): int => (new ValidatorGroupsEndpoint())->postLeave(new \WP_REST_Request(['id' => self::GROUP]))->get_status();
        $GLOBALS['__bcc_current_user'] = self::FORMER;
        self::assertTrue($manage());
        self::assertSame(403, $leave());

        self::assertSame('aligned', Aligner::align(self::PAGE));

        self::assertFalse($manage());
        self::assertSame(200, $leave());
        self::assertSame([], $this->roles(self::GROUP));
    }

    // ── An operator who can't have it ───────────────────────────────────

    public function testABanIsNotLiftedAndIsLoggedOnceNotOnEveryRun(): void
    {
        $this->group(self::GROUP, $this->validator([self::OPERATOR]), self::FORMER, [self::FORMER => 'member_owner', self::OPERATOR => 'banned']);

        self::assertSame('misaligned', Aligner::align(self::PAGE));
        self::assertSame('misaligned', Aligner::align(self::PAGE));

        self::assertSame(0, $this->ownerField(self::GROUP), 'the former owner lost it all the same');
        self::assertSame([self::FORMER => 'member', self::OPERATOR => 'banned'], $this->roles(self::GROUP));
        self::assertSame(['delegator_group_owner_released', 'delegator_group_owner_banned'], $this->logged());
        self::assertSame([], $this->bells());
    }

    public function testASuspendedOperatorGetsItAfterTheSuspensionAndIsNotAddedBefore(): void
    {
        $this->group(self::GROUP, $this->validator([self::OPERATOR]), self::FORMER, [self::FORMER => 'member_owner']);
        $GLOBALS['__bcc_suspended'] = [self::OPERATOR];

        self::assertSame('misaligned', Aligner::align(self::PAGE));
        self::assertSame(0, $this->ownerField(self::GROUP));
        self::assertSame([self::FORMER => 'member'], $this->roles(self::GROUP));

        $GLOBALS['__bcc_suspended'] = [];
        self::assertSame([self::PAGE], Aligner::discover());
        self::assertSame('aligned', Aligner::align(self::PAGE));
        self::assertSame(self::OPERATOR, $this->ownerField(self::GROUP));
    }

    public function testASuspensionThatCannotBeReadChangesNothingForTheOperator(): void
    {
        $this->group(self::GROUP, $this->validator([self::OPERATOR]), 0, []);
        $GLOBALS['__bcc_suspension_unknown'] = [self::OPERATOR];

        self::assertSame('unknown', Aligner::align(self::PAGE));
        self::assertSame([], $this->roles(self::GROUP));
    }

    public function testAClaimOfAnAccountThatIsGoneAddsNobody(): void
    {
        $this->group(self::GROUP, $this->validator([self::GONE]), 0, []);

        self::assertSame('misaligned', Aligner::align(self::PAGE));
        self::assertSame([], $this->roles(self::GROUP));
    }

    // ── Reads and writes that fail ──────────────────────────────────────

    /** @return array<string, array{string, bool}> the statement that fails, and whether the discovery uses it too */
    public static function reads(): array
    {
        return [
            'the page\'s groups' => ['/FROM \S*posts g\b/', true],
            'the claims'         => ['/onchain_claims/', true],
            'the owner fields'   => ['/u\.ID AS owner_id/', true],
            'the owner rows'     => ['/SELECT DISTINCT gm\.gm_group_id/', true],
            'the member\'s row'  => ['/^\s*SELECT gm_user_status/', false],
        ];
    }

    #[DataProvider('reads')]
    public function testAReadThatFailsGivesTheGroupToNobodyAndTheNextRunFinishes(string $read, bool $discovery): void
    {
        global $wpdb;
        $this->group(self::GROUP, $this->validator([self::OPERATOR]), $discovery ? self::FORMER : 0, $discovery ? [self::FORMER => 'member_owner'] : [self::OPERATOR => 'member']);
        $before = $this->everythingOf(self::GROUP);

        $wpdb->failQueriesMatching = $read;
        self::assertSame('unknown', Aligner::align(self::PAGE));
        self::assertGreaterThan(0, $wpdb->injectedFailures);
        if ($discovery) {
            $unread = $this->counters()[0];
            self::assertSame([], Aligner::discover());
            self::assertSame($unread + 1, $this->counters()[0]);
            self::assertFalse(get_option(Aligner::DISCOVERY_CURSOR), 'the same groups again next time');
        }
        $wpdb->clearFaultInjection();
        self::assertSame($before, $this->everythingOf(self::GROUP));
        self::assertSame([], $this->logged());

        self::assertSame([self::PAGE], Aligner::discover());
        self::assertSame('aligned', Aligner::align(self::PAGE));
        self::assertSame(self::OPERATOR, $this->ownerField(self::GROUP));
    }

    /** @return array<string, array{list<int>, int, array<int, string>, list<string>, int}> */
    public static function lastLooks(): array
    {
        return [
            'a release'      => [[], self::FORMER, [self::FORMER => 'member_owner'], ['delegator_group_owner_released'], 0],
            'an appointment' => [[self::OPERATOR], 0, [self::OPERATOR => 'member'], ['delegator_group_owner_appointed'], 1],
        ];
    }

    /**
     * bcc-core answers "unavailable" when only its last look failed. The next run would see nothing to do, so this one records it.
     *
     * @param list<int>          $operators
     * @param array<int, string> $roles
     * @param list<string>       $logged
     */
    #[DataProvider('lastLooks')]
    public function testAChangeThatOnlyCouldNotBeConfirmedIsRecorded(array $operators, int $owner, array $roles, array $logged, int $bells): void
    {
        $this->group(self::GROUP, $this->validator($operators), $owner, $roles);
        $this->onCount(static function (): void {
            $GLOBALS['wpdb']->failQueriesMatching = '/u\.ID AS owner_id/';
            $GLOBALS['wpdb']->failQueriesLimit    = 1;
        });

        self::assertSame('aligned', Aligner::align(self::PAGE));
        self::assertSame(1, $GLOBALS['wpdb']->injectedFailures);
        self::assertSame($logged, $this->logged());
        self::assertCount($bells, $this->bells());
    }

    public function testAReleaseThatStopsHalfwayIsFinishedByTheNextRunBeforeTheOperatorGetsIt(): void
    {
        global $wpdb;
        $this->group(self::GROUP, $this->validator([self::OPERATOR]), self::FORMER, [self::FORMER => 'member_owner']);
        $wpdb->failQueriesMatching = '/^\s*UPDATE \S*posts/';

        self::assertSame('misaligned', Aligner::align(self::PAGE));
        self::assertSame(self::FORMER, $this->ownerField(self::GROUP));
        self::assertSame([self::FORMER => 'member'], $this->roles(self::GROUP), 'their rights are gone, and nobody else came in');
        self::assertSame([], $this->logged());
        $wpdb->clearFaultInjection();

        self::assertSame('aligned', Aligner::align(self::PAGE));
        self::assertSame([self::FORMER => 'member', self::OPERATOR => 'member_owner'], $this->roles(self::GROUP));
    }

    public function testAnAppointmentThatFailsIsNotTold(): void
    {
        global $wpdb;
        $this->group(self::GROUP, $this->validator([self::OPERATOR]), 0, []);
        $wpdb->failQueriesMatching = '/^\s*UPDATE \S*posts/';

        self::assertSame('misaligned', Aligner::align(self::PAGE));
        self::assertSame([], $this->logged());
        self::assertSame([], $this->bells());
        $wpdb->clearFaultInjection();
        self::assertSame('aligned', Aligner::align(self::PAGE), 'and the next run finishes it');
        self::assertCount(1, $this->bells());
    }

    public function testNothingThatIsThrownReachesThePage(): void
    {
        $this->group(self::GROUP, $this->validator([]), self::FORMER, [self::FORMER => 'member_owner']);
        $this->onCount(static function (): void {
            throw new \RuntimeException('a listener failed');
        });

        self::assertSame('unknown', Aligner::align(self::PAGE));
    }

    // ── Which groups belong to a page ───────────────────────────────────

    public function testEveryGroupOfAPageFollowsAndOneThatFailsDoesNotStopTheOthers(): void
    {
        $one = $this->validator([self::OPERATOR], self::PAGE, true);
        $two = $this->validator([self::OPERATOR], self::PAGE, true, $this->otherChain);
        $this->group(self::GROUP, $one, self::FORMER, [self::FORMER => 'member_owner', self::OPERATOR => 'banned']);
        $this->group(self::GROUP + 1, $two, self::FORMER, [self::FORMER => 'member_owner']);
        $this->group(self::GROUP + 2, $two, self::FORMER, [self::FORMER => 'member_owner']); // a second one for the same validator

        self::assertSame([self::PAGE], Aligner::discover(), 'a page is named once');
        self::assertSame('misaligned', Aligner::align(self::PAGE));

        self::assertSame([0, self::OPERATOR, self::OPERATOR], array_map($this->ownerField(...), [self::GROUP, self::GROUP + 1, self::GROUP + 2]));
    }

    public function testTheWalletLinksPageComesBeforeThePagesOwnNote(): void
    {
        $validator = $this->validator([self::OPERATOR], self::PAGE, true);
        update_post_meta(self::PAGE + 5, '_bcc_onchain_validator_id', (string) $validator);
        $this->group(self::GROUP, $validator, self::FORMER, [self::FORMER => 'member_owner']);

        self::assertSame([], DelegatorGroupPageRepository::groupsOfPage(self::PAGE + 5));
        self::assertSame([self::GROUP], DelegatorGroupPageRepository::groupsOfPage(self::PAGE));
        self::assertSame([self::GROUP => self::PAGE], DelegatorGroupPageRepository::pagesOfGroupsAfter(0, 20));
    }

    /** A wallet link names no page unless somebody put one there: then the page's own note counts. */
    public function testAWalletLinkWithoutAPageLeavesItToThePagesOwnNote(): void
    {
        $validator = $this->validator([self::OPERATOR], 0, true);
        update_post_meta(self::PAGE, '_bcc_onchain_validator_id', (string) $validator);
        $this->group(self::GROUP, $validator, self::FORMER, [self::FORMER => 'member_owner']);

        self::assertSame([self::PAGE], Aligner::discover());
        self::assertSame('aligned', Aligner::align(self::PAGE));
        self::assertSame(self::OPERATOR, $this->ownerField(self::GROUP));
    }

    public function testATrashedGroupAnotherKindAndAGroupWithoutAPageAreLeftAlone(): void
    {
        global $wpdb;
        $validator = $this->validator([]);
        $this->group(self::GROUP, $validator, self::FORMER, [self::FORMER => 'member_owner']);
        $this->group(self::GROUP + 1, $validator, self::FORMER, [self::FORMER => 'member_owner']);
        $this->group(self::GROUP + 2, $this->validator([], 0), self::FORMER, [self::FORMER => 'member_owner']);
        $wpdb->update($wpdb->posts, ['post_status' => 'trash'], ['ID' => self::GROUP]);
        update_post_meta(self::GROUP + 1, ValidatorGroupRepository::META_KIND, 'holders');

        self::assertSame([], Aligner::discover());
        self::assertSame('noop', Aligner::align(self::PAGE));
        self::assertSame([self::FORMER, self::FORMER, self::FORMER], array_map($this->ownerField(...), [self::GROUP, self::GROUP + 1, self::GROUP + 2]));
    }

    public function testTheDiscoveryWalksAllGroupsInStepsAtTheSameCostAndStartsAgain(): void
    {
        global $wpdb;
        $batch = Aligner::DISCOVERY_BATCH;
        for ($i = 0; $i <= $batch; $i++) {
            $wrong = $i === 0 || $i === $batch;
            $this->group(self::GROUP + $i, $this->validator([self::OPERATOR], self::PAGE + $i), $wrong ? self::FORMER : self::OPERATOR, [($wrong ? self::FORMER : self::OPERATOR) => 'member_owner']);
        }

        $wpdb->resetQueryCount();
        self::assertSame([self::PAGE], Aligner::discover());
        $full = $wpdb->queryCount;
        self::assertSame([self::PAGE + $batch], Aligner::discover(), 'the rest');
        $wpdb->resetQueryCount();
        self::assertSame([self::PAGE], Aligner::discover(), 'from the start again');
        self::assertSame($full, $wpdb->queryCount);
        self::assertLessThanOrEqual(8, $full, 'the same few reads for one group or twenty');
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    /** @param list<int> $operators */
    private function validator(array $operators, int $pageId = self::PAGE, bool $byWallet = false, int $chain = 0): int
    {
        global $wpdb;
        static $n = 0;
        $n++;
        $chain  = $chain ?: $this->chain;
        $wallet = null;
        if ($byWallet) {
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_wallet_links', [
                'user_id' => self::OPERATOR, 'post_id' => $pageId, 'wallet_address' => 'cosmos1link' . $n, 'chain_id' => $chain, 'wallet_type' => 'validator', 'verified_at' => gmdate('Y-m-d H:i:s'),
            ]), $wpdb->last_error);
            $wallet = (int) $wpdb->insert_id;
        }
        self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_onchain_validators', [
            'wallet_link_id' => $wallet, 'operator_address' => 'cosmosvaloper1fixture' . $n, 'chain_id' => $chain, 'moniker' => 'Node ' . $n, 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400),
        ]), $wpdb->last_error);
        $validator = (int) $wpdb->insert_id;
        if (!$byWallet && $pageId > 0) {
            update_post_meta($pageId, '_bcc_onchain_validator_id', (string) $validator);
        }
        foreach ($operators as $user) {
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'bcc_onchain_claims', [
                'user_id' => $user, 'entity_type' => 'validator', 'entity_id' => $validator, 'wallet_address' => 'cosmos1claim' . $user, 'chain_id' => $chain, 'claim_role' => 'operator', 'status' => 'verified', 'verified_at' => gmdate('Y-m-d H:i:s'),
            ]), $wpdb->last_error);
        }

        return $validator;
    }

    /** @param array<int, string> $roles */
    private function group(int $id, int $validatorId, int $owner, array $roles): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID' => $id, 'post_title' => 'Delegators: "Node" & co', 'post_name' => 'group-' . $id, 'post_content' => 'Text', 'post_author' => $owner, 'post_type' => 'peepso-group', 'post_status' => 'publish',
        ]), $wpdb->last_error);
        ValidatorGroupRepository::writeGateConfig($id, $this->chain, $validatorId, 'cosmosvaloper1fixture', '2.5');
        foreach ($roles as $user => $role) {
            self::assertNotFalse($wpdb->insert($wpdb->prefix . 'peepso_group_members', ['gm_group_id' => $id, 'gm_user_id' => $user, 'gm_user_status' => $role]), $wpdb->last_error);
        }
    }

    private function onCount(\Closure $once): void
    {
        $GLOBALS['__bcc_on_count'] = $once;
    }

    private function ownerField(int $groupId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var("SELECT post_author FROM `{$wpdb->posts}` WHERE ID = {$groupId}");
    }

    /** @return array<int, string> */
    private function roles(int $groupId): array
    {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT gm_user_id, gm_user_status FROM `{$wpdb->prefix}peepso_group_members` WHERE gm_group_id = {$groupId} ORDER BY gm_user_id, gm_id") ?? [];

        return array_combine(array_map(static fn (object $r): int => (int) $r->gm_user_id, $rows), array_column($rows, 'gm_user_status'));
    }

    /** @return array<string, mixed> the group's post, meta and (unless $withoutOwner) its owner and members */
    private function everythingOf(int $groupId, bool $withoutOwner = false): array
    {
        global $wpdb;
        $all = [
            'post' => $wpdb->get_results("SELECT ID, post_title, post_name, post_content, post_status FROM `{$wpdb->posts}` WHERE ID = {$groupId}", 'ARRAY_A'),
            'meta' => $wpdb->get_results("SELECT meta_key, meta_value FROM `{$wpdb->postmeta}` WHERE post_id = {$groupId} ORDER BY meta_id", 'ARRAY_A'),
        ];

        return $withoutOwner ? $all : $all + ['owner' => $this->ownerField($groupId), 'roles' => $this->roles($groupId)];
    }

    /** @return array{int, int} times the owner could not be read, times it is not right */
    private function counters(): array
    {
        $count = static fn (string $event): int => DegradationMetrics::readEvent('validator_relationships', $event, time());

        return [$count('page_owner_unknown'), $count('page_owner_misaligned')];
    }

    /** @return list<string> */
    private function logged(): array
    {
        global $wpdb;

        return array_map('strval', $wpdb->get_col("SELECT action FROM `{$wpdb->prefix}bcc_trust_activity` WHERE action LIKE 'delegator\\_group\\_owner\\_%' AND user_id = 0 AND target_type = 'group' ORDER BY id"));
    }

    /** @return list<array{string, string, string}> who, about which group, the start of the words */
    private function bells(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results("SELECT not_user_id, not_external_id, not_message FROM `{$wpdb->prefix}peepso_notifications` ORDER BY not_id") ?? [];

        return array_map(static fn (object $r): array => [(string) $r->not_user_id, (string) $r->not_external_id, substr((string) $r->not_message, 0, 25)], $rows);
    }
}
