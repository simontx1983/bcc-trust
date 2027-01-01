<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\DB\DB;
use BCC\Core\Log\Logger;
use BCC\Trust\Core\CLI\RetentionCommand;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\Repositories\StoredDetailsRepository;
use BCC\Trust\Core\Repositories\UnconfirmedSignupRepository;
use BCC\Trust\Core\Repositories\VoteRepository;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Services\CronService;
use BCC\Trust\Core\Services\RetentionLimits;
use BCC\Trust\Core\Services\UnconfirmedSignups;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\ClaimHoldRepository;
use BCC\Trust\Onchain\Repositories\SignalRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The end dates on a real database: nothing happens until one is switched on
 * by itself, each takes only what is past its date, and an account that ever
 * did anything stays.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(RetentionLimits::class)]
#[CoversClass(UnconfirmedSignups::class)]
#[CoversClass(UnconfirmedSignupRepository::class)]
#[CoversClass(StoredDetailsRepository::class)]
#[CoversClass(RetentionCommand::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RetentionLimitsIntegrationTest extends TestCase
{
    private const STAFF = 977001;
    private const OLD   = 977002;
    private const OTHER = 977003;

    /** @var list<string> tables this test made, because the test database has none */
    private array $made = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/retention-limits-stubs.php';
        global $wpdb;
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        $before = self::tables();
        $this->makeTheMissingTables();
        $this->made = array_values(array_diff(self::tables(), $before));
        $this->cleanUp();
        $GLOBALS['__roles']   = [self::STAFF => ['administrator']];
        $GLOBALS['__deleted'] = [];
        \WP_CLI::$out         = [];
        Logger::reset();
        $wpdb->insert('wp_users', ['ID' => self::STAFF, 'user_login' => 'staff', 'user_email' => 'staff@example.org', 'user_registered' => '2020-01-01 00:00:00']);
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $this->cleanUp();
        foreach ($this->made as $table) {
            $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
        }
        parent::tearDown();
    }

    /** @return list<string> */
    private static function tables(): array
    {
        return array_map('strval', $GLOBALS['wpdb']->get_col('SHOW TABLES'));
    }

    /** Our own ones as the plugin makes them, so a wrong name in the list shows. Only what WordPress and PeepSo own is a stand-in. */
    private function makeTheMissingTables(): void
    {
        global $wpdb;
        $missing = static fn (string $table): bool => !in_array($wpdb->prefix . 'bcc_' . $table, self::tables(), true) && !in_array($wpdb->prefix . 'bcc_trust_' . $table, self::tables(), true);
        foreach (['trust-attestations', 'findings', 'finding-decisions', 'cluster-findings', 'page-flags', 'page-follows', 'watch-batches', 'hidden-activities', 'photo-alts', 'quest-log', 'push-subscriptions', 'community-ownership-log', 'ballots', 'user-verifications', 'login-days'] as $name) {
            $table = str_replace('-', '_', $name);
            if ($missing($table)) {
                require_once dirname(__DIR__, 2) . "/includes/database/schema-{$name}.php";
                ("bcc_trust_create_{$table}_table")();
            }
        }
        require_once dirname(__DIR__, 2) . '/includes/database/schema-collection-signals.php';
        require_once dirname(__DIR__, 2) . '/includes/database/schema-project.php';
        foreach ([
            TableRegistry::pageReadModel()     => 'bcc_trust_create_page_tables',
            DB::table('collection_signals')    => 'bcc_onchain_create_collection_signals_table',
            DisputeRepository::disputes_table() => [DisputeRepository::class, 'install'],
            SignalRepository::table()          => [SignalRepository::class, 'install_own_table'],
        ] as $table => $make) {
            if (!in_array($table, self::tables(), true)) {
                $make();
            }
        }

        foreach (UnconfirmedSignupRepository::traces() as $table => $columns) {
            if (in_array($table, self::tables(), true)) {
                continue;
            }
            self::assertMatchesRegularExpression('/^' . $wpdb->prefix . '(comments$|peepso_)/', $table, 'a table of ours has to be the real one');
            $wpdb->query("CREATE TABLE `{$table}` (" . implode(', ', array_map(static fn (string $c): string => "`{$c}` BIGINT UNSIGNED NOT NULL DEFAULT 0", $columns)) . ')');
        }
    }

    private function cleanUp(): void
    {
        global $wpdb;
        $wpdb->query('DELETE FROM wp_users WHERE ID BETWEEN 977001 AND 977999');
        $wpdb->query('DELETE FROM wp_usermeta WHERE user_id BETWEEN 977001 AND 977999');
        $wpdb->query('DELETE FROM `' . TableRegistry::votes() . '`');
        $wpdb->query('DELETE FROM `' . ClaimHoldRepository::table() . '`');
        $wpdb->query('DELETE FROM `' . TableRegistry::loginDays() . '` WHERE user_id BETWEEN 977001 AND 977999');
        $wpdb->query('DELETE FROM `' . TableRegistry::userInfo() . '` WHERE user_id BETWEEN 977001 AND 977999');
        $wpdb->query('DELETE FROM `' . TableRegistry::activity() . '`');
        delete_option(RetentionLimits::SWITCH_OPTION);
    }

    private static function daysAgo(int $days): string
    {
        return gmdate('Y-m-d H:i:s', time() - $days * 86400);
    }

    /** A sign-up by email that was never confirmed. @param array<string, string> $meta */
    private static function signup(int $id, int $daysAgo = 31, array $meta = []): void
    {
        global $wpdb;
        $wpdb->insert('wp_users', ['ID' => $id, 'user_login' => 'u' . $id, 'user_email' => "u{$id}@example.org", 'user_registered' => self::daysAgo($daysAgo)]);
        foreach ($meta + [AuthSupport::META_WELCOME_DUE => '1', AuthSupport::META_EMAIL_VERIFIED => '0', AccountRecoveryService::META_HAS_PASSWORD => '1'] as $key => $value) {
            $wpdb->insert('wp_usermeta', ['user_id' => $id, 'meta_key' => $key, 'meta_value' => $value]);
        }
        $wpdb->insert(TableRegistry::loginDays(), ['user_id' => $id, 'day' => substr(self::daysAgo($daysAgo), 0, 10), 'source' => 'signup']);
        self::assertSame('', $wpdb->last_error);
    }

    private static function exists(int $userId): bool
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare('SELECT 1 FROM wp_users WHERE ID = %d', $userId)) !== null;
    }

    /** Runs the command and returns what it printed. @param array<string, mixed> $flags */
    private static function command(string $method, array $flags = []): string
    {
        \WP_CLI::$out = [];
        try {
            (new RetentionCommand())->{$method}([], $flags);
        } catch (\RetentionHalt) {
        }

        return implode("\n", \WP_CLI::$out);
    }

    private static function tokenOf(string $printed): string
    {
        self::assertSame(1, preg_match('/--confirm=([0-9a-f]{16})/', $printed, $m), $printed);

        return $m[1];
    }

    // ── the switch ──────────────────────────────────────────────────────

    public function testNothingHappensUntilOneIsSwitchedOnByItself(): void
    {
        self::signup(self::OLD);
        $this->review(1, self::daysAgo(400));
        $this->hold(self::daysAgo(400));

        RetentionLimits::create()->runDaily();
        self::assertSame([true, 1, 1], [self::exists(self::OLD), $this->addresses(), $this->attempts()]);

        self::assertTrue(RetentionLimits::set(RetentionLimits::REVIEW_ADDRESSES, true));
        RetentionLimits::create()->runDaily();
        self::assertSame([true, 0, 1], [self::exists(self::OLD), $this->addresses(), $this->attempts()], 'only the one that is on');
    }

    /** The real daily job runs them, and goes on when one breaks off. */
    public function testTheDailyJobRunsThemAndGoesOnWhenOneBreaksOff(): void
    {
        $this->review(1, self::daysAgo(400));
        self::signup(self::OLD);
        RetentionLimits::set(RetentionLimits::REVIEW_ADDRESSES, true);
        RetentionLimits::set(RetentionLimits::UNCONFIRMED_SIGNUPS, true);
        $GLOBALS['wpdb']->failQueriesMatching = '/mark\.meta_key/';

        $cron = new \ReflectionClass(CronService::class);
        $job  = $cron->newInstanceWithoutConstructor();
        $cron->getProperty('voteRepo')->setValue($job, new VoteRepository());
        $job->dailyCleanup();
        $GLOBALS['wpdb']->clearFaultInjection();

        self::assertSame([0, true], [$this->addresses(), self::exists(self::OLD)]);
        self::assertContains('[bcc-trust] a retention limit was not applied', array_column(Logger::$lines, 'message'));
    }

    public function testASwitchThatIsNoListOfKnownNamesCountsAsOff(): void
    {
        foreach (['1', true, ['all'], [RetentionLimits::UNCONFIRMED_SIGNUPS => true]] as $stored) {
            update_option(RetentionLimits::SWITCH_OPTION, $stored);
            foreach (RetentionLimits::ALL as $name) {
                self::assertFalse(RetentionLimits::isOn($name));
            }
        }
        self::assertFalse(RetentionLimits::isOn('all'));
    }

    public function testTheCommandCountsFirstAndSwitchesOnWithTheTokenOfThatCount(): void
    {
        $this->review(1, self::daysAgo(400));
        $printed = self::command('reviewAddresses');
        self::assertStringContainsString('still hold an IP address: 1', $printed);
        self::assertStringContainsString('COUNT ONLY', $printed);
        $flags = ['apply' => true, 'confirm' => self::tokenOf($printed), 'user-id' => (string) self::STAFF];

        $this->review(2, self::daysAgo(401));
        self::assertStringContainsString('Count again', self::command('reviewAddresses', $flags), 'the count changed');
        $flags['confirm'] = self::tokenOf(self::command('reviewAddresses'));
        self::assertStringContainsString('manage_options', self::command('reviewAddresses', ['user-id' => (string) self::OTHER] + $flags));
        self::assertFalse(RetentionLimits::isOn(RetentionLimits::REVIEW_ADDRESSES));

        self::assertStringContainsString('Switched on', self::command('reviewAddresses', $flags));
        self::assertTrue(RetentionLimits::isOn(RetentionLimits::REVIEW_ADDRESSES));
        self::assertSame(2, $this->addresses(), 'the daily clean-up does the work, not the command');
        self::assertSame('1', $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM `' . TableRegistry::activity() . "` WHERE action = 'admin_retention_switched_on' AND user_id = " . self::STAFF));
    }

    // ── device details ──────────────────────────────────────────────────

    public function testTheOldDeviceDetailsAreDeletedOnceByTheCommand(): void
    {
        global $wpdb;
        foreach ([self::OLD, self::OTHER] as $userId) {
            $wpdb->insert('wp_usermeta', ['user_id' => $userId, 'meta_key' => 'bcc_last_fingerprint_data', 'meta_value' => 'x']);
        }
        $wpdb->insert('wp_usermeta', ['user_id' => self::OLD, 'meta_key' => 'nickname', 'meta_value' => 'ana']);

        $printed = self::command('deviceDetails');
        self::assertStringContainsString('still stored: 2', $printed);
        self::assertSame(2, (new StoredDetailsRepository())->countDeviceDetails());

        self::assertStringContainsString('Deleted: 2.', self::command('deviceDetails', ['apply' => true, 'confirm' => self::tokenOf($printed), 'user-id' => (string) self::STAFF]));
        self::assertSame(0, (new StoredDetailsRepository())->countDeviceDetails());
        self::assertSame(['nickname' => ['ana']], get_user_meta(self::OLD));
    }

    // ── the address of a review ─────────────────────────────────────────

    private function review(int $voter, string $at): void
    {
        $GLOBALS['wpdb']->insert(TableRegistry::votes(), ['voter_user_id' => $voter, 'page_id' => 9, 'vote_type' => 1, 'reason' => 'kept', 'ip_address' => (string) inet_pton('192.0.2.1'), 'created_at' => $at, 'updated_at' => $at]);
    }

    private function addresses(): int
    {
        return (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM `' . TableRegistry::votes() . '` WHERE ip_address IS NOT NULL');
    }

    /** The review stays as it is, its last change included: another clean-up counts from that. */
    public function testOnlyTheAddressOfAnOldReviewGoes(): void
    {
        global $wpdb;
        $old = self::daysAgo(367);
        $this->review(1, $old);
        $this->review(2, self::daysAgo(360));
        RetentionLimits::set(RetentionLimits::REVIEW_ADDRESSES, true);

        RetentionLimits::create()->runDaily();

        $rows = $wpdb->get_results('SELECT voter_user_id, reason, status, ip_address IS NULL AS emptied, created_at, updated_at FROM `' . TableRegistry::votes() . '` ORDER BY voter_user_id', 'ARRAY_A');
        self::assertSame(['voter_user_id' => '1', 'reason' => 'kept', 'status' => '1', 'emptied' => '1', 'created_at' => $old, 'updated_at' => $old], array_map('strval', $rows[0]));
        self::assertSame('0', (string) $rows[1]['emptied'], 'less than twelve months');
    }

    // ── attempts to claim a page on hold ────────────────────────────────

    private function hold(string $tryAt): void
    {
        $GLOBALS['wpdb']->insert(ClaimHoldRepository::table(), ['page_id' => 9, 'validator_id' => 8, 'claim_key' => 'k' . $tryAt, 'source' => 's', 'note' => 'n', 'owner_yes' => 'y', 'set_by' => self::STAFF, 'set_at' => '2025-01-01 00:00:00', 'last_try_at' => $tryAt, 'last_try_by' => self::OLD]);
    }

    private function attempts(): int
    {
        return (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM `' . ClaimHoldRepository::table() . '` WHERE last_try_at IS NOT NULL OR last_try_by IS NOT NULL');
    }

    public function testAnOldAttemptIsEmptiedAndTheHoldStays(): void
    {
        $this->hold(self::daysAgo(367));
        $this->hold(self::daysAgo(360));
        self::assertStringContainsString('older than 12 months: 1', self::command('holdAttempts'));
        RetentionLimits::set(RetentionLimits::HOLD_ATTEMPTS, true);

        RetentionLimits::create()->runDaily();

        self::assertSame(1, $this->attempts());
        self::assertCount(2, ClaimHoldRepository::readActive(), 'both pages are still on hold');
    }

    // ── sign-ups never confirmed ────────────────────────────────────────

    public function testAnOldSignupGoesAndAYoungOneStays(): void
    {
        self::signup(self::OLD, 31);
        self::signup(self::OTHER, 29);
        $printed = self::command('unconfirmedSignups');
        self::assertStringContainsString('that would be deleted: 1', $printed);
        self::assertStringNotContainsString((string) self::OLD, $printed, 'no account is named');
        RetentionLimits::set(RetentionLimits::UNCONFIRMED_SIGNUPS, true);

        RetentionLimits::create()->runDaily();

        self::assertSame([false, true], [self::exists(self::OLD), self::exists(self::OTHER)]);
        self::assertSame((string) self::OLD, $GLOBALS['wpdb']->get_var('SELECT target_id FROM `' . TableRegistry::activity() . "` WHERE action = 'unconfirmed_signup_deleted'"));
    }

    /** @return array<string, array{string, string, string}> what is written, where, and the value */
    public static function reasonsToStay(): array
    {
        return [
            'the address is confirmed'     => ['meta', AuthSupport::META_EMAIL_VERIFIED, '1'],
            'no sign-up mark'              => ['meta', AuthSupport::META_WELCOME_DUE, ''],
            'made with a wallet'           => ['meta', AccountRecoveryService::META_SIGNUP_WALLET_LINK, '5'],
            'never had a password'         => ['meta', AccountRecoveryService::META_HAS_PASSWORD, '0'],
            'nobody knows if it had one'   => ['meta', AccountRecoveryService::META_HAS_PASSWORD, ''],
            'another way to sign in'       => ['meta', AuthSupport::META_OAUTH_PREFIX . 'google', '1'],
            'signed in on WordPress'       => ['meta', 'session_tokens', 'a:1:{s:1:"x";i:1;}'],
            'a day with a sign-in'         => ['day', 'login', ''],
            'a sign-in later than sign-up' => ['last sign-in', '', ''],
            'another role'                 => ['role', 'editor', ''],
            'may manage the site'          => ['may manage', '', ''],
        ];
    }

    #[DataProvider('reasonsToStay')]
    public function testAnyReasonToStayKeepsTheAccount(string $where, string $key, string $value): void
    {
        global $wpdb;
        self::signup(self::OLD);
        self::assertSame([self::OLD], self::wouldGo(), 'without the reason it would go');

        match ($where) {
            'meta'         => [
                $wpdb->query($wpdb->prepare('DELETE FROM wp_usermeta WHERE user_id = %d AND meta_key = %s', self::OLD, $key)),
                $wpdb->insert('wp_usermeta', ['user_id' => self::OLD, 'meta_key' => $key, 'meta_value' => $value]),
            ],
            'day'          => $wpdb->insert(TableRegistry::loginDays(), ['user_id' => self::OLD, 'day' => substr(self::daysAgo(5), 0, 10), 'source' => $key]),
            'last sign-in' => $wpdb->insert(TableRegistry::userInfo(), ['user_id' => self::OLD, 'user_login' => 'x', 'user_email' => 'x@example.org', 'display_name' => 'x', 'last_login' => self::daysAgo(1)]),
            'role'         => $GLOBALS['__roles'][self::OLD] = ['subscriber', $key],
            'may manage'   => $GLOBALS['__may_manage'] = [self::OLD],
        };
        self::assertSame('', $wpdb->last_error);
        RetentionLimits::set(RetentionLimits::UNCONFIRMED_SIGNUPS, true);

        RetentionLimits::create()->runDaily();

        self::assertTrue(self::exists(self::OLD));
        self::assertSame([], self::wouldGo());
    }

    /** @return list<int> */
    private static function wouldGo(): array
    {
        return (new UnconfirmedSignups(new UnconfirmedSignupRepository()))->look()['ids'];
    }

    /** One row in any column of any table on the list keeps the account. */
    public function testOneRowAnywhereKeepsTheAccount(): void
    {
        global $wpdb;
        $repository = new UnconfirmedSignupRepository();
        $mode       = (string) $wpdb->get_var('SELECT @@SESSION.sql_mode');
        $checked    = 0;
        self::assertFalse($repository->hasTrace(self::OLD));
        $history = [$wpdb->prefix . 'bcc_validator_relationship_log' => ['subject_user_id', 'actor_user_id']];
        foreach (UnconfirmedSignupRepository::traces() + $history as $table => $columns) {
            foreach ($columns as $column) {
                // Only the column that names the member matters here.
                $wpdb->query("SET SESSION sql_mode = ''");
                $written = $wpdb->query("INSERT INTO `{$table}` (`{$column}`) VALUES (" . self::OLD . ')');
                $wpdb->query($wpdb->prepare('SET SESSION sql_mode = %s', $mode));
                self::assertSame(1, $written, "{$table}.{$column}: {$wpdb->last_error}");
                self::assertTrue($repository->hasTrace(self::OLD), "{$table}.{$column}");
                $wpdb->query("DELETE FROM `{$table}` WHERE `{$column}` = " . self::OLD);
                self::assertFalse($repository->hasTrace(self::OLD), "{$table}.{$column} was the only one");
                $checked++;
            }
        }
        self::assertGreaterThan(50, $checked);
    }

    /** A vouch names its target by kind: one for the member counts, one for a page with the same number doesn't. */
    public function testAVouchForTheMemberKeepsTheAccount(): void
    {
        global $wpdb;
        $repository = new UnconfirmedSignupRepository();
        foreach (['validator_card' => false, 'user_profile' => true] as $kind => $keeps) {
            $wpdb->insert(TableRegistry::trustAttestations(), ['attestor_user_id' => self::OTHER, 'target_kind' => $kind, 'target_id' => self::OLD, 'kind' => 'vouch']);
            self::assertSame('', $wpdb->last_error);
            self::assertSame($keeps, $repository->hasTrace(self::OLD), $kind);
        }
        $wpdb->query('DELETE FROM `' . TableRegistry::trustAttestations() . '` WHERE attestor_user_id = ' . self::OTHER);
    }

    /** A table that can't be read is never "nothing there": the account stays, and it is said. */
    public function testAnAccountThatCannotBeCheckedStaysAndIsCounted(): void
    {
        global $wpdb;
        self::signup(self::OLD);
        $table = TableRegistry::stokes();
        $wpdb->query("RENAME TABLE `{$table}` TO `{$table}_away`");
        try {
            self::assertStringContainsString('could not be checked: 1', self::command('unconfirmedSignups'));
            RetentionLimits::set(RetentionLimits::UNCONFIRMED_SIGNUPS, true);
            Logger::reset();
            RetentionLimits::create()->runDaily();
        } finally {
            $wpdb->query("RENAME TABLE `{$table}_away` TO `{$table}`");
        }

        self::assertTrue(self::exists(self::OLD));
        self::assertSame([], $GLOBALS['__deleted']);
        self::assertContains('[bcc-trust] a retention limit was not applied completely', array_column(Logger::$lines, 'message'));
    }

    /** Nor is a list of wallets or a set of marks that can't be read: both say "could not be checked", not "has something here". */
    public function testWalletsOrMarksThatCannotBeReadAreSaidToo(): void
    {
        global $wpdb;
        self::signup(self::OLD);
        foreach (['/wallet_links/', '/meta_key, meta_value FROM wp_usermeta/'] as $read) {
            $wpdb->failQueriesMatching = $read;
            $look = (new UnconfirmedSignups(new UnconfirmedSignupRepository()))->look();
            $wpdb->clearFaultInjection();
            self::assertSame([[], 0, 1], [$look['ids'], $look['kept'], $look['unchecked']], $read);
        }
        self::assertSame([self::OLD], self::wouldGo());
    }

    /** A part of PeepSo that isn't installed holds nothing; not knowing whether it is keeps the account. */
    public function testAPeepSoTableThatIsNotThereHoldsNothing(): void
    {
        global $wpdb;
        self::signup(self::OLD);
        $wpdb->failQueriesMatching = '/SHOW TABLES LIKE .*friends/';
        $look = (new UnconfirmedSignups(new UnconfirmedSignupRepository()))->look();
        $wpdb->clearFaultInjection();
        self::assertSame([[], 1], [$look['ids'], $look['unchecked']]);

        $wpdb->query("DROP TABLE `{$wpdb->prefix}peepso_friends`");
        self::assertSame([self::OLD], self::wouldGo());
    }

    public function testAnAccountWithoutTheMarkIsOnlyCounted(): void
    {
        self::signup(self::OLD, 200, [AuthSupport::META_WELCOME_DUE => '']);
        $GLOBALS['wpdb']->query('DELETE FROM wp_usermeta WHERE user_id = ' . self::OLD . " AND meta_key = '" . AuthSupport::META_WELCOME_DUE . "'");

        $printed = self::command('unconfirmedSignups');

        self::assertStringContainsString('that would be deleted: 0', $printed);
        self::assertStringContainsString('without the sign-up mark, never deleted: 1', $printed);
    }

    /** Fifty a day at most; the rest waits for the next day. */
    public function testOneDayDeletesAtMostFifty(): void
    {
        for ($i = 0; $i < 52; $i++) {
            self::signup(977100 + $i);
        }
        RetentionLimits::set(RetentionLimits::UNCONFIRMED_SIGNUPS, true);

        RetentionLimits::create()->runDaily();

        self::assertCount(50, $GLOBALS['__deleted']);
        self::assertCount(2, self::wouldGo());
    }

    /** Those at the front that can't be checked don't use up the fifty. */
    public function testOnesThatCannotBeCheckedDoNotStopTheOnesBehindThem(): void
    {
        for ($i = 0; $i < 53; $i++) {
            self::signup(977100 + $i);
        }
        $GLOBALS['wpdb']->failQueriesMatching = '/wallet_links.*user_id = 9771([0-4]\d|50)\b/s';
        $done = (new UnconfirmedSignups(new UnconfirmedSignupRepository()))->deleteSome(50, microtime(true) + 60);
        $GLOBALS['wpdb']->clearFaultInjection();

        self::assertSame(['deleted' => 2, 'failed' => 51, 'more' => false], $done);
        self::assertSame([977151, 977152], $GLOBALS['__deleted']);
    }
}
