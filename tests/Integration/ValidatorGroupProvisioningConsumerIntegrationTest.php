<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\PeepSo\PeepSoGroupWriter;
use BCC\Core\Repositories\PeepSoGroupRepository;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorGroupRepository as Groups;
use BCC\Trust\Onchain\Repositories\ValidatorRepository as Validators;
use BCC\Trust\Onchain\Services\PageTeamSettings;
use BCC\Trust\Onchain\Services\RelationshipRefusal;
use BCC\Trust\Onchain\Services\ValidatorGroupProvisioningService as Service;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Real Service, live page policy, Core212 and generated SQL on disposable CI.
 * WordPress/PeepSo models are database-backed doubles, not an installed SDK.
 * Connect-only synthetic-winner races prove loser serialization separately.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorGroupProvisioningConsumerIntegrationTest extends TestCase
{
    private const PAGE = 1311101;
    private const OWNER = 1311201;
    private const ACTOR = 1311202;
    private const NEXT_OWNER = 1311203;
    private const RACE_GROUP = 1311102;
    private int $chain = 0;
    private int $validator = 0;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/delegator-group-stubs.php';
        require_once __DIR__ . '/../Stubs/delegator-provisioning-account-stubs.php';
        global $wpdb;
        $GLOBALS['__bcc_current_user'] = self::ACTOR;
        $GLOBALS['__bcc_actions'] = $GLOBALS['__bcc_hooks'] = $GLOBALS['__bcc_posts'] = $GLOBALS['__bcc_usermeta'] = [];
        $GLOBALS['__bcc_group_creates'] = $GLOBALS['__bcc_group_inserted_ids'] = [];
        $GLOBALS['__bcc_group_on_create'] = $GLOBALS['__bcc_group_after_insert'] = $GLOBALS['__bcc_group_on_publish'] = null;
        $GLOBALS['__bcc_peepso_roles'] = array_fill_keys([self::OWNER, self::ACTOR, self::NEXT_OWNER], 'member');
        $GLOBALS['__bcc_suspended'] = $GLOBALS['__bcc_suspension_unknown'] = $GLOBALS['__bcc_test_object_cache'] = [];
        $_GET = $_POST = $_REQUEST = [];
        self::assertNotFalse($wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}peepso_group_members (
            gm_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, gm_group_id BIGINT UNSIGNED NOT NULL,
            gm_user_id BIGINT UNSIGNED NOT NULL, gm_user_status VARCHAR(32) NOT NULL DEFAULT 'member',
            gm_joined DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(gm_id)
        ) ENGINE=InnoDB"));
        foreach ([self::OWNER, self::ACTOR, self::NEXT_OWNER] as $id) {
            $wpdb->delete($wpdb->users, ['ID' => $id]);
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $id, 'user_login' => 'community-consumer-fixture-' . $id]));
        }
        self::assertNotFalse($wpdb->insert($wpdb->posts, ['ID' => self::PAGE, 'post_author' => self::OWNER,
            'post_type' => 'peepso-page', 'post_status' => 'publish', 'post_title' => 'Consumer fixture']));
        self::assertNotFalse($wpdb->insert(ChainRepository::table(), ['slug' => 'community-consumer-fixture',
            'name' => 'Community consumer fixture', 'chain_type' => 'cosmos']));
        $this->chain = (int) $wpdb->insert_id;
        self::assertNotFalse($wpdb->insert(Validators::table(), ['chain_id' => $this->chain,
            'operator_address' => 'consumer-fixture-validator', 'moniker' => 'Consumer fixture',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400)]));
        $this->validator = (int) $wpdb->insert_id;
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE,
            'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validator]));
        $this->claim(self::OWNER, 'validator', $this->validator, 'operator', 'verified');
        $this->claim(self::ACTOR, 'page', self::PAGE, 'administrator', 'active');
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $groups = $GLOBALS['__bcc_group_inserted_ids'];
        foreach ($wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 4",
            Groups::META_VALIDATOR_ID, (string) $this->validator)) as $id) { $groups[] = (int) $id; }
        foreach (array_unique($groups) as $id) {
            $wpdb->delete($wpdb->prefix . 'peepso_group_members', ['gm_group_id' => $id]);
            $wpdb->delete($wpdb->postmeta, ['post_id' => $id]);
            $wpdb->delete($wpdb->posts, ['ID' => $id]);
        }
        $wpdb->delete($wpdb->postmeta, ['post_id' => self::PAGE]);
        $wpdb->delete($wpdb->posts, ['ID' => self::PAGE]);
        $wpdb->delete(ClaimRepository::table(), ['entity_type' => 'validator', 'entity_id' => $this->validator]);
        $wpdb->delete(ClaimRepository::table(), ['entity_type' => 'page', 'entity_id' => self::PAGE]);
        $wpdb->delete(Validators::table(), ['id' => $this->validator]);
        $wpdb->delete(ChainRepository::table(), ['id' => $this->chain]);
        $wpdb->delete($wpdb->prefix . 'bcc_trust_activity', ['user_id' => self::ACTOR]);
        foreach ([self::OWNER, self::ACTOR, self::NEXT_OWNER] as $id) { $wpdb->delete($wpdb->users, ['ID' => $id]); }
    }

    public function testActualTeamConsumerCreatesOnlyTheVerifiedOwnersNativeMembership(): void
    {
        $result = $this->create('2.5');
        self::assertSame(Service::STATUS_CREATED, $result['status']);
        self::assertTrue($result['committed']);
        self::assertSame(['post' => ['owner_id' => self::OWNER, 'status' => 'publish', 'type' => 'peepso-group'],
            'members' => [self::OWNER => 'member_owner']], PeepSoGroupRepository::getNewGroupState($result['group_id']));
        self::assertSame(self::ACTOR, get_current_user_id());
        self::assertCount(1, $GLOBALS['__bcc_group_creates']);
        self::assertSame(self::OWNER, $GLOBALS['__bcc_group_creates'][0]['owner_id']);
        self::assertSame('complete', $this->reservation()['state']);
        self::assertSame(['2.5'], Groups::readGateValuesStrict($result['group_id'])[Groups::META_MIN_STAKE]);
        $events = array_filter($GLOBALS['__bcc_actions'], static fn (array $event): bool => $event[0] === 'peepso_action_group_create');
        self::assertCount(1, $events);
        global $wpdb;
        self::assertSame(self::ACTOR, (int) $wpdb->get_var($wpdb->prepare(
            "SELECT user_id FROM {$wpdb->prefix}bcc_trust_activity WHERE action = 'validator_group_created' AND target_id = %d LIMIT 1", $result['group_id'])));
    }

    public function testActualCreateHoldsPageGroupAndNewOwnerPairLocks(): void
    {
        $peer = $this->peer();
        $observed = [];
        $GLOBALS['__bcc_group_on_publish'] = static function (int $id) use ($peer, &$observed): void {
            foreach (['bcc_claim:page:' . self::PAGE . ':operator', 'bcc_delegator_group:' . self::PAGE,
                PeepSoGroupWriter::memberLockKey($id, self::OWNER)] as $key) {
                $statement = $peer->prepare('SELECT GET_LOCK(?,0)');
                $statement->bind_param('s', $key);
                $statement->execute();
                $observed[$key] = (string) $statement->get_result()->fetch_row()[0];
                $statement->close();
            }
        };
        try {
            self::assertSame(Service::STATUS_CREATED, $this->create()['status']);
            self::assertSame(['0', '0', '0'], array_values($observed));
            foreach (array_keys($observed) as $key) {
                $statement = $peer->prepare('SELECT IS_FREE_LOCK(?)');
                $statement->bind_param('s', $key); $statement->execute();
                self::assertSame('1', (string) $statement->get_result()->fetch_row()[0]); $statement->close();
            }
        } finally { $peer->close(); }
    }

    public function testActualOwnerAndBindingChangesDuringDraftInitializationCompensateOnlyThatDraft(): void
    {
        global $wpdb;
        foreach (['owner', 'binding'] as $change) {
            $GLOBALS['__bcc_group_on_create'] = function () use ($change, $wpdb): void {
                if ($change === 'owner') {
                    $wpdb->update(ClaimRepository::table(), ['user_id' => self::NEXT_OWNER], ['entity_type' => 'validator', 'entity_id' => $this->validator]);
                } else {
                    $wpdb->delete($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id']);
                }
            };
            $result = $this->create();
            self::assertSame(Service::STATUS_ERROR, $result['status']);
            self::assertArrayNotHasKey('committed', $result, 'Only full exact same-request compensation may report an ordinary failure.');
            self::assertNull(Groups::readCreationReservation(self::PAGE));
            foreach ($GLOBALS['__bcc_group_inserted_ids'] as $id) { self::assertSame(['post' => null, 'members' => []], PeepSoGroupRepository::getNewGroupState($id)); }
            $wpdb->update(ClaimRepository::table(), ['user_id' => self::OWNER], ['entity_type' => 'validator', 'entity_id' => $this->validator]);
            if ($change === 'binding') { self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => self::PAGE, 'meta_key' => '_bcc_onchain_validator_id', 'meta_value' => (string) $this->validator])); }
        }
        self::assertSame([], array_values(array_filter($GLOBALS['__bcc_actions'], static fn (array $event): bool => $event[0] === 'peepso_action_group_create')));
    }

    public function testActualMissingGateValueCompensatesAndClearsOnlyItsMatchingReservation(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = '/INSERT INTO .*postmeta.*_bcc_gate_min_stake/';
        $result = $this->create();
        self::assertGreaterThan(0, $wpdb->injectedFailures);
        $wpdb->clearFaultInjection();
        self::assertSame(Service::STATUS_ERROR, $result['status']);
        self::assertArrayNotHasKey('committed', $result);
        self::assertNull(Groups::readCreationReservation(self::PAGE));
        self::assertCount(1, $GLOBALS['__bcc_group_inserted_ids']);
        self::assertSame(['post' => null, 'members' => []], PeepSoGroupRepository::getNewGroupState($GLOBALS['__bcc_group_inserted_ids'][0]));
    }

    public function testActualUnreturnedInsertIdKeepsReservedAndNeverReplaysNativeCreation(): void
    {
        $GLOBALS['__bcc_group_after_insert'] = static function (int $id): void { throw new \RuntimeException('fixture result unavailable'); };
        $result = $this->create();
        self::assertSame(Service::STATUS_ERROR, $result['status']);
        self::assertTrue($result['committed']);
        self::assertSame(0, $result['group_id']);
        $before = Groups::readCreationReservation(self::PAGE);
        self::assertSame('reserved', $this->reservation()['state']);
        self::assertTrue($this->create()['committed']);
        self::assertSame($before, Groups::readCreationReservation(self::PAGE));
        self::assertCount(1, $GLOBALS['__bcc_group_creates']);
        self::assertSame(['post' => ['owner_id' => self::OWNER, 'status' => 'draft', 'type' => 'peepso-group'], 'members' => []],
            PeepSoGroupRepository::getNewGroupState($GLOBALS['__bcc_group_inserted_ids'][0]));
    }

    public function testActualPublishedReadFaultKeepsDraftReservationEvenWithAVisibleGroup(): void
    {
        global $wpdb;
        $GLOBALS['__bcc_group_on_publish'] = static function (int $id) use ($wpdb): void { $wpdb->failSilentlyMatching = '/SELECT ID, post_author, post_status, post_type/'; };
        $result = $this->create();
        self::assertGreaterThan(0, $wpdb->silentFailures);
        $wpdb->clearFaultInjection();
        self::assertSame(Service::STATUS_ERROR, $result['status']); self::assertTrue($result['committed']);
        self::assertSame('draft', $this->reservation()['state']);
        self::assertSame([$this->validator => $result['group_id']], Groups::findGroupIdsForValidatorsStrict([$this->validator]));
        $retry = $this->create();
        self::assertSame(Service::STATUS_ERROR, $retry['status']); self::assertTrue($retry['committed']);
        self::assertCount(1, $GLOBALS['__bcc_group_creates']);
    }

    public function testActualPreflightOwnerAccountAndStrictGroupFaultsWriteNoReservation(): void
    {
        global $wpdb;
        $wpdb->delete($wpdb->users, ['ID' => self::OWNER]);
        try { $this->create(); self::fail('A verified native owner must exist before reservation.'); }
        catch (RelationshipRefusal $error) { self::assertSame(403, $error->status); }
        self::assertNull(Groups::readCreationReservation(self::PAGE)); self::assertSame([], $GLOBALS['__bcc_group_creates']);
        self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => self::OWNER, 'user_login' => 'consumer-restored-owner']));
        $wpdb->failSilentlyMatching = '/MIN\(pm_validator.post_id\)/';
        try { $this->create(); self::fail('Unknown group state must never permit creation.'); }
        catch (RepositoryReadFailure) { self::assertGreaterThan(0, $wpdb->silentFailures); }
        $wpdb->clearFaultInjection(); self::assertNull(Groups::readCreationReservation(self::PAGE)); self::assertSame([], $GLOBALS['__bcc_group_creates']);
    }

    public function testActualMinimumUpdateAfterOwnerHandoverNeverTransfersTheNativeGroup(): void
    {
        global $wpdb;
        $created = $this->create(); $id = $created['group_id'];
        $before = PeepSoGroupRepository::getNewGroupState($id);
        self::assertNotFalse($wpdb->update(ClaimRepository::table(), ['user_id' => self::NEXT_OWNER], ['entity_type' => 'validator', 'entity_id' => $this->validator]));
        $result = (new Service())->updateMinStake(self::ACTOR, self::PAGE, '3.5');
        self::assertSame(Service::STATUS_UPDATED, $result['status']); self::assertTrue($result['committed']);
        self::assertSame(['3.5'], Groups::readMinStakeValuesStrict($id));
        self::assertSame($before, PeepSoGroupRepository::getNewGroupState($id));
        self::assertCount(1, $GLOBALS['__bcc_group_creates']);
    }

    public function testActualMinimumRecognitionKeepsLegacyFormsAndRefusesConflictOrUnknown(): void
    {
        global $wpdb;
        $id = $this->create()['group_id'];
        foreach ([[], [' 1.50 ', '1.5'], ['1e2'], ['1e309'], ['10000000000']] as $values) {
            $label = 'Stored values: ' . json_encode($values, JSON_THROW_ON_ERROR);
            $wpdb->delete($wpdb->postmeta, ['post_id' => $id, 'meta_key' => Groups::META_MIN_STAKE]);
            foreach ($values as $value) { self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => Groups::META_MIN_STAKE, 'meta_value' => $value])); }
            self::assertSame(Service::STATUS_UPDATED, (new Service())->updateMinStake(self::ACTOR, self::PAGE, '2')['status'], $label);
            self::assertSame(array_fill(0, max(1, count($values)), '2'), Groups::readMinStakeValuesStrict($id), $label);
        }
        self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => Groups::META_MIN_STAKE, 'meta_value' => '3']));
        try { (new Service())->updateMinStake(self::ACTOR, self::PAGE, '4'); self::fail('Conflicting saved values must not be replaced from a guessed current value.'); }
        catch (RepositoryReadFailure) { self::assertSame(['2', '3'], Groups::readMinStakeValuesStrict($id)); }
        $wpdb->failSilentlyMatching = '/SELECT post_id, meta_key, meta_value.*' . preg_quote(Groups::META_MIN_STAKE, '/') . '/s';
        self::assertSame([], PageTeamSettings::read(self::PAGE));
        self::assertSame(0, $wpdb->silentFailures, 'The minimum fault must not affect permission settings.');
        try { (new Service())->updateMinStake(self::ACTOR, self::PAGE, '4'); self::fail('Unknown is never absent/default.'); }
        catch (RepositoryReadFailure) { self::assertSame(1, $wpdb->silentFailures); }
        $wpdb->clearFaultInjection();
        self::assertSame(['2', '3'], Groups::readMinStakeValuesStrict($id));
    }

    public function testActualLoserWaitsForASyntheticCompleteWinnerAndCreatesNothing(): void
    {
        $result = $this->race('complete');
        self::assertSame(['status' => Service::STATUS_EXISTS, 'group_id' => self::RACE_GROUP], $result);
        self::assertSame('complete', $this->reservation()['state']);
        self::assertSame([], $GLOBALS['__bcc_group_creates']);
        self::assertSame(['post' => ['owner_id' => self::OWNER, 'status' => 'publish', 'type' => 'peepso-group'],
            'members' => [self::OWNER => 'member_owner']], PeepSoGroupRepository::getNewGroupState(self::RACE_GROUP));
        self::assertSame([$this->validator => self::RACE_GROUP], Groups::findGroupIdsForValidatorsStrict([$this->validator]));
    }

    public function testActualLoserOfAnInterruptedSyntheticWinnerNeverReplaysItsReservation(): void
    {
        $result = $this->race('reserved');
        self::assertSame(Service::STATUS_ERROR, $result['status']); self::assertTrue($result['committed']);
        $before = Groups::readCreationReservation(self::PAGE);
        self::assertSame('reserved', $this->reservation()['state']);
        self::assertSame(['post' => null, 'members' => []], PeepSoGroupRepository::getNewGroupState(self::RACE_GROUP));
        self::assertTrue($this->create()['committed']);
        self::assertSame($before, Groups::readCreationReservation(self::PAGE));
        self::assertSame([], $GLOBALS['__bcc_group_creates']);
    }

    /**
     * Connect-only synthetic saved winner, not a second Service/native SDK.
     * NEVER require Integration/bootstrap.php: it recreates the active DB.
     *
     * @return array{status:string,group_id:int,committed?:true}
     */
    private function race(string $mode): array
    {
        global $wpdb;
        $database = (string) $wpdb->get_var('SELECT DATABASE()');
        self::assertSame('bcc_test', $database); self::assertSame('bcc_test', getenv('BCC_TEST_DB_NAME'));
        self::assertSame('wp_', $wpdb->prefix);
        $pageLock = 'bcc_claim:page:' . self::PAGE . ':operator';
        $groupLock = 'bcc_delegator_group:' . self::PAGE;
        self::assertNull(Groups::readCreationReservation(self::PAGE));
        self::assertSame(['post' => null, 'members' => []], PeepSoGroupRepository::getNewGroupState(self::RACE_GROUP));
        // The fixture owns this exact prospective ID even if the child fails.
        $GLOBALS['__bcc_group_inserted_ids'][] = self::RACE_GROUP;
        $script = <<<'PHP'
            mysqli_report(MYSQLI_REPORT_OFF);
            $stage = 'preflight'; $connection = null; $pageHeld = $groupHeld = false; $exit = 1;
            try {
                if (getenv('RACE_DB') !== 'bcc_test' || getenv('BCC_TEST_DB_NAME') !== 'bcc_test' || getenv('RACE_PREFIX') !== 'wp_') { throw new RuntimeException(); }
                $ids = [];
                foreach (['PAGE', 'GROUP', 'VALIDATOR', 'CHAIN', 'OWNER', 'ACTOR'] as $name) {
                    $raw = getenv('RACE_' . $name);
                    if (!is_string($raw) || preg_match('/^[1-9][0-9]*$/D', $raw) !== 1) { throw new RuntimeException(); }
                    $id = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if (!is_int($id)) { throw new RuntimeException(); } $ids[$name] = $id;
                }
                $mode = getenv('RACE_MODE'); if (!in_array($mode, ['complete', 'reserved'], true)) { throw new RuntimeException(); }
                $nonce = getenv('RACE_NONCE'); if (!is_string($nonce) || preg_match('/^[a-f0-9]{32}$/D', $nonce) !== 1) { throw new RuntimeException(); }
                $connection = mysqli_connect(getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1', getenv('BCC_TEST_DB_USER') ?: 'root', getenv('BCC_TEST_DB_PASS') ?: 'root', 'bcc_test', (int) (getenv('BCC_TEST_DB_PORT') ?: 10005));
                if (!$connection || !$connection->set_charset('utf8mb4') || $connection->query('SELECT DATABASE()')->fetch_row()[0] !== 'bcc_test') { throw new RuntimeException(); }
                $pageLock = 'bcc_claim:page:' . $ids['PAGE'] . ':operator'; $groupLock = 'bcc_delegator_group:' . $ids['PAGE'];
                $scalar = static function (string $sql, string $key) use ($connection): string {
                    $statement = $connection->prepare($sql); if (!$statement) { throw new RuntimeException(); }
                    $statement->bind_param('s', $key); if (!$statement->execute()) { throw new RuntimeException(); }
                    $value = (string) $statement->get_result()->fetch_row()[0]; $statement->close(); return $value;
                };
                $write = static function (string $sql, string $types, array $values) use ($connection): int {
                    $statement = $connection->prepare($sql); if (!$statement) { throw new RuntimeException(); }
                    $statement->bind_param($types, ...$values);
                    if (!$statement->execute() || $statement->affected_rows !== 1) { throw new RuntimeException(); }
                    $insertId = (int) $connection->insert_id; $statement->close(); return $insertId;
                };
                $stage = 'locks'; $pageHeld = $scalar('SELECT GET_LOCK(?,5)', $pageLock) === '1';
                if (!$pageHeld) { throw new RuntimeException(); }
                $groupHeld = $scalar('SELECT GET_LOCK(?,5)', $groupLock) === '1'; if (!$groupHeld) { throw new RuntimeException(); }
                // Existing bounded overlap precedent; parent proves actual DB
                // lock ownership and no artifact before entering the Service.
                usleep(1000000);
                $stage = 'reserved';
                $record = ['version' => 1, 'page_id' => $ids['PAGE'], 'validator_id' => $ids['VALIDATOR'],
                    'owner_user_id' => $ids['OWNER'], 'actor_user_id' => $ids['ACTOR'], 'nonce' => $nonce,
                    'state' => 'reserved', 'group_id' => null];
                $raw = json_encode($record, JSON_THROW_ON_ERROR); $key = '_bcc_delegator_creation';
                if (strlen($raw) > 2048) { throw new RuntimeException(); }
                $metaId = $write('INSERT INTO wp_postmeta (post_id,meta_key,meta_value) VALUES (?,?,?)', 'iss', [$ids['PAGE'], $key, $raw]);
                if ($metaId <= 0) { throw new RuntimeException(); }
                if ($mode === 'complete') {
                    $stage = 'draft';
                    $write("INSERT INTO wp_posts (ID,post_author,post_title,post_name,post_content,post_type,post_status) VALUES (?,?,'Delegators: Fixture winner','consumer-race-winner','','peepso-group','draft')", 'ii', [$ids['GROUP'], $ids['OWNER']]);
                    $write("INSERT INTO wp_peepso_group_members (gm_group_id,gm_user_id,gm_user_status) VALUES (?,?,'member_owner')", 'ii', [$ids['GROUP'], $ids['OWNER']]);
                    foreach (['peepso_group_privacy' => '1', '_bcc_group_kind' => 'delegators', '_bcc_gate_chain_id' => (string) $ids['CHAIN'], '_bcc_gate_validator_id' => (string) $ids['VALIDATOR'], '_bcc_gate_operator_address' => 'consumer-fixture-validator', '_bcc_gate_min_stake' => '1'] as $metaKey => $value) {
                        $write('INSERT INTO wp_postmeta (post_id,meta_key,meta_value) VALUES (?,?,?)', 'iss', [$ids['GROUP'], $metaKey, $value]);
                    }
                    $record['state'] = 'draft'; $record['group_id'] = $ids['GROUP']; $draft = json_encode($record, JSON_THROW_ON_ERROR);
                    $write('UPDATE wp_postmeta SET meta_value=? WHERE meta_id=? AND post_id=? AND meta_key=? AND BINARY meta_value=BINARY ?', 'siiss', [$draft, $metaId, $ids['PAGE'], $key, $raw]);
                    $stage = 'complete';
                    $write("UPDATE wp_posts SET post_status='publish' WHERE ID=? AND post_author=? AND post_type='peepso-group' AND post_status='draft'", 'ii', [$ids['GROUP'], $ids['OWNER']]);
                    $record['state'] = 'complete'; $complete = json_encode($record, JSON_THROW_ON_ERROR);
                    $write('UPDATE wp_postmeta SET meta_value=? WHERE meta_id=? AND post_id=? AND meta_key=? AND BINARY meta_value=BINARY ?', 'siiss', [$complete, $metaId, $ids['PAGE'], $key, $draft]);
                }
                $exit = 0;
            } catch (Throwable $error) { fwrite(STDERR, 'community-race-stage:' . $stage . PHP_EOL); }
            finally {
                if ($connection instanceof mysqli) {
                    try { if ($groupHeld && $scalar('SELECT RELEASE_LOCK(?)', $groupLock) !== '1') { $exit = 1; } }
                    catch (Throwable $error) { $exit = 1; }
                    try { if ($pageHeld && $scalar('SELECT RELEASE_LOCK(?)', $pageLock) !== '1') { $exit = 1; } }
                    catch (Throwable $error) { $exit = 1; }
                    $connection->close();
                }
            }
            exit($exit);
            PHP;
        $environment = array_merge(getenv(), ['RACE_DB' => $database, 'RACE_PREFIX' => $wpdb->prefix,
            'RACE_PAGE' => (string) self::PAGE, 'RACE_GROUP' => (string) self::RACE_GROUP, 'RACE_VALIDATOR' => (string) $this->validator,
            'RACE_CHAIN' => (string) $this->chain, 'RACE_OWNER' => (string) self::OWNER, 'RACE_ACTOR' => (string) self::ACTOR,
            'RACE_MODE' => $mode, 'RACE_NONCE' => bin2hex(random_bytes(16))]);
        $process = proc_open([PHP_BINARY, '-r', $script], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        self::assertIsResource($process); fclose($pipes[0]);
        stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
        try {
            $ready = false;
            for ($i = 0; $i < 200 && !$ready; $i++) {
                $pageHolder = $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $pageLock));
                $groupHolder = $wpdb->get_var($wpdb->prepare('SELECT IS_USED_LOCK(%s)', $groupLock));
                $ready = $pageHolder !== null && $groupHolder !== null && (string) $pageHolder === (string) $groupHolder;
                if (!$ready) { usleep(25000); }
            }
            self::assertTrue($ready, 'The same peer connection must hold BOTH canonical locks.');
            self::assertNull(Groups::readCreationReservation(self::PAGE), 'Enter the actual Service while the peer critical section is open.');
            self::assertSame(['post' => null, 'members' => []], PeepSoGroupRepository::getNewGroupState(self::RACE_GROUP));
            $result = $this->create();
            $exit = -1;
            for ($i = 0; $i < 400; $i++) {
                $status = proc_get_status($process);
                if (!$status['running']) { $exit = $status['exitcode']; break; }
                usleep(25000);
            }
            self::assertNotSame(-1, $exit, 'The exact owned child must finish within its bounded test lifetime.');
            $error = stream_get_contents($pipes[2]);
            $closed = proc_close($process); if ($closed >= 0) { $exit = $closed; }
            self::assertSame(0, $exit, 'Synthetic peer failed: ' . $error);
            foreach ([$pageLock, $groupLock] as $key) { self::assertSame('1', (string) $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $key))); }
            return $result;
        } finally {
            if (is_resource($process)) {
                $status = proc_get_status($process); if ($status['running']) { proc_terminate($process); }
                proc_close($process);
            }
            foreach ([1, 2] as $pipe) { if (is_resource($pipes[$pipe])) { fclose($pipes[$pipe]); } }
        }
    }

    /** @return array{status:string,group_id:int,committed?:true} */
    private function create(string $minimum = '1'): array
    {
        return (new Service())->createForPage(self::ACTOR, self::PAGE, $this->validator, $minimum);
    }

    /** @return array<string,mixed> */
    private function reservation(): array
    {
        $row = Groups::readCreationReservation(self::PAGE); self::assertNotNull($row);
        return json_decode($row['meta_value'], true, 16, JSON_THROW_ON_ERROR);
    }

    private function claim(int $user, string $type, int $entity, string $role, string $status): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(ClaimRepository::table(), ['user_id' => $user, 'entity_type' => $type,
            'entity_id' => $entity, 'wallet_address' => '', 'chain_id' => 0, 'claim_role' => $role, 'status' => $status,
            'verified_at' => $status === 'verified' ? gmdate('Y-m-d H:i:s') : null, 'verification_method' => 'staff',
            'invited_by' => self::OWNER, 'accepted_at' => gmdate('Y-m-d H:i:s'), 'reconfirmed' => 1]));
    }

    private function peer(): \mysqli
    {
        global $wpdb;
        $connection = mysqli_connect(getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1', getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root', (string) $wpdb->get_var('SELECT DATABASE()'), (int) (getenv('BCC_TEST_DB_PORT') ?: 10005));
        self::assertInstanceOf(\mysqli::class, $connection);
        return $connection;
    }
}
