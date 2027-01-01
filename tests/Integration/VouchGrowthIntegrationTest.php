<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\Integration\PeepSoBanListener;
use BCC\Trust\Core\Plugin;
use BCC\Trust\Core\Repositories\AttestationRepository;
use BCC\Trust\Core\Repositories\UserInfoRepository;
use BCC\Trust\Core\Services\AttestationScoreSynthesis;
use BCC\Trust\Core\Services\EliteEligibilityService;
use BCC\Trust\Core\Services\EliteOverridePin;
use BCC\Trust\Core\Services\MemberSelfPageService;
use BCC\Trust\Core\Services\PageOwnerResolver;
use BCC\Trust\Core\Services\SuspendedGiverRecalculation;
use BCC\Trust\Disputes\Repositories\DisputeRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PeepSoUsersTableFixture.php';

/**
 * A vouch or a back grows with its giver's account over 90 days, as a review
 * does, and counts neither for the score nor for Elite while the giver is
 * suspended or banned.
 *
 * On the real tables, with the hooks the plugin registers itself.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(AttestationScoreSynthesis::class)]
#[CoversClass(SuspendedGiverRecalculation::class)]
#[CoversClass(EliteEligibilityService::class)]
final class VouchGrowthIntegrationTest extends TestCase
{
    use PeepSoUsersTableFixture;

    private const PAGE   = 986801;
    private const OTHER  = 986802;
    private const OWNER  = 986811;
    private const MEMBER = 986812;
    /** The first of the givers: GIVER, GIVER + 1, … */
    private const GIVER  = 986820;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/Stubs/vouch-growth-stubs.php';
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->clearFaultInjection();
        $this->ensurePeepSoUsersTable();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', TableRegistry::trustAttestations())) !== TableRegistry::trustAttestations()) {
            require_once dirname(__DIR__, 2) . '/includes/database/schema-trust-attestations.php';
            bcc_trust_create_trust_attestations_table();
        }
        if (!defined('DB_NAME')) {
            define('DB_NAME', (string) $wpdb->get_var('SELECT DATABASE()'));
        }
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', DisputeRepository::disputes_table())) !== DisputeRepository::disputes_table()) {
            DisputeRepository::install();
        }
        $this->purge();
        delete_option(AttestationScoreSynthesis::DECAY_CURSOR_OPTION);
        (new \ReflectionProperty(PageOwnerResolver::class, 'ownerCache'))->setValue(null, [self::PAGE => [self::OWNER], self::OTHER => [self::OWNER]]);
        foreach ([self::PAGE, self::OTHER, MemberSelfPageService::selfPageId(self::MEMBER)] as $pageId) {
            self::assertNotFalse($wpdb->insert(TableRegistry::scores(), ['page_id' => $pageId, 'category_id' => 0, 'page_owner_id' => self::OWNER, 'total_score' => 50]), $wpdb->last_error);
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        delete_option(AttestationScoreSynthesis::DECAY_CURSOR_OPTION);
        $this->purge();
        $this->dropPeepSoUsersTable();
    }

    private function purge(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query('DELETE FROM `' . TableRegistry::trustAttestations() . '`');
        $wpdb->query('DELETE FROM `' . TableRegistry::scores() . '` WHERE page_id IN (' . implode(',', [self::PAGE, self::OTHER, MemberSelfPageService::selfPageId(self::MEMBER)]) . ')');
        $wpdb->query('DELETE FROM `wp_users` WHERE ID BETWEEN 986800 AND 987099');
        $wpdb->query('DELETE FROM `wp_usermeta` WHERE user_id BETWEEN 986800 AND 987099');
        $wpdb->query('DELETE FROM `wp_peepso_users` WHERE usr_id BETWEEN 986800 AND 987099');
        $wpdb->query('DELETE FROM `' . TableRegistry::userInfo() . '` WHERE user_id BETWEEN 986800 AND 987099');
    }

    // ── The giver's account grows ───────────────────────────────────────

    /** @return iterable<string, array{int, float}> days since joining, and what a weight of 10 gives */
    public static function ages(): iterable
    {
        yield 'the first day'  => [0, 0.75];
        yield 'half way'       => [45, 5.38];
        yield 'the day before' => [89, 9.9];
        yield 'the last day'   => [90, 10.0];
        yield 'long after'     => [400, 10.0];
    }

    #[DataProvider('ages')]
    public function testAVouchIsWorthAsMuchAsAReviewOfTheSameAge(int $days, float $points): void
    {
        self::member(self::GIVER, $days);
        self::give(self::GIVER, 'validator_card', self::PAGE, weight: 10.0);
        self::give(self::GIVER, 'user_profile', self::MEMBER, 'stand_behind', 10.0);

        self::assertSame($points, self::synthesis()->synthesize('validator_card', self::PAGE), 'a vouch');
        self::assertSame($points, self::synthesis()->synthesize('user_profile', self::MEMBER), 'a back');
    }

    public function testTheSameVouchGrowsWithoutBeingGivenAgain(): void
    {
        self::member(self::GIVER, 0);
        self::give(self::GIVER, 'validator_card', self::PAGE, weight: 10.0);
        self::nightlyRun();
        self::assertSame(0.75, self::bonus(self::PAGE));

        // Thirty days on, for the account and for the vouch.
        self::sql('UPDATE wp_users SET user_registered = UTC_TIMESTAMP() - INTERVAL 30 DAY WHERE ID = ' . self::GIVER);
        self::sql('UPDATE `' . TableRegistry::trustAttestations() . '` SET created_at = UTC_TIMESTAMP() - INTERVAL 30 DAY');
        self::nightlyRun();

        self::assertSame(3.71, self::bonus(self::PAGE), '10 x 0.3833 for the account, x 0.9667 for a vouch of 30 days');
        self::assertSame(10.0, (float) $GLOBALS['wpdb']->get_var('SELECT weight_at_time FROM `' . TableRegistry::trustAttestations() . '`'), 'the stored weight stays');
    }

    public function testAnUnknownJoiningDayCountsAsTheFirstDay(): void
    {
        self::give(self::GIVER, 'validator_card', self::PAGE, weight: 10.0);
        self::assertSame(0.75, self::synthesis()->synthesize('validator_card', self::PAGE), 'no account row');

        self::member(self::GIVER, null);
        self::assertSame(0.75, self::synthesis()->synthesize('validator_card', self::PAGE), 'no date');
    }

    public function testEachGiverGrowsOnTheirOwn(): void
    {
        self::member(self::GIVER, 400);
        self::member(self::GIVER + 1, 0);
        self::give(self::GIVER, 'validator_card', self::PAGE);
        self::give(self::GIVER + 1, 'validator_card', self::PAGE);

        self::assertSame(1.08, self::synthesis()->synthesize('validator_card', self::PAGE));
    }

    // ── Suspended or banned ─────────────────────────────────────────────

    /** @return iterable<string, array{string, string}> what stops the giver, and what lets them back in */
    public static function stops(): iterable
    {
        $info = 'UPDATE `wp_bcc_trust_user_info` SET is_suspended = %d WHERE user_id = ' . self::GIVER;
        $ban  = "UPDATE `wp_peepso_users` SET usr_role = '%s' WHERE usr_id = " . self::GIVER;
        yield 'suspended by BCC'     => [sprintf($info, 1), sprintf($info, 0)];
        yield 'banned in PeepSo'     => [sprintf($ban, 'ban'), sprintf($ban, 'member')];
        yield 'a ban that runs out'  => [sprintf($ban, 'ban'), "INSERT INTO `wp_usermeta` (user_id, meta_key, meta_value) VALUES (" . self::GIVER . ", 'peepso_ban_user_date', '1000')"];
    }

    #[DataProvider('stops')]
    public function testAStoppedGiverCountsNeitherForTheScoreNorForElite(string $stop, string $letIn): void
    {
        foreach (range(0, 4) as $i) {
            self::member(self::GIVER + $i, 400);
            self::give(self::GIVER + $i, 'validator_card', self::PAGE, $i === 0 ? 'stand_behind' : 'vouch');
        }
        self::recalculate();
        self::assertSame([6.5, 1], [self::bonus(self::PAGE), self::eliteFlag(self::PAGE)], 'five givers');

        self::sql($stop);
        self::recalculate();
        self::assertSame([5.2, 0], [self::bonus(self::PAGE), self::eliteFlag(self::PAGE)], 'four of five');

        self::sql($letIn);
        self::recalculate();
        self::assertSame([6.5, 1], [self::bonus(self::PAGE), self::eliteFlag(self::PAGE)], 'back in');
    }

    public function testTheNightlyRunTakesThePointsWhenEveryGiverIsSuspended(): void
    {
        self::member(self::GIVER, 400);
        self::give(self::GIVER, 'validator_card', self::PAGE);
        self::nightlyRun();
        self::assertSame(1.0, self::bonus(self::PAGE));

        self::suspend(self::GIVER);
        self::nightlyRun();

        self::assertSame(0.0, self::bonus(self::PAGE));
        self::assertSame(50.0, self::total(self::PAGE));
    }

    // ── Right after a suspension or a ban ───────────────────────────────

    public function testASuspensionAndItsEndRecalculateEverybodyTheMemberVouchedForOrBacked(): void
    {
        Plugin::instance()->registerAsyncJobs();
        $self = MemberSelfPageService::selfPageId(self::MEMBER);
        self::member(self::GIVER, 400);
        self::member(self::GIVER + 1, 400);
        self::give(self::GIVER, 'validator_card', self::PAGE);
        self::give(self::GIVER, 'user_profile', self::MEMBER, 'stand_behind');
        self::give(self::GIVER + 1, 'validator_card', self::OTHER);
        self::nightlyRun();
        self::sql('UPDATE `' . TableRegistry::scores() . '` SET last_calculated_at = "2026-01-01 00:00:00" WHERE page_id = ' . self::OTHER);

        (new UserInfoRepository())->suspendUser(self::GIVER, 'test');
        self::assertSame(1.0, self::bonus(self::PAGE), 'staff do not wait for it');
        self::assertSame([[SuspendedGiverRecalculation::JOB, [self::GIVER]]], $GLOBALS['bcc_vg']['jobs']);
        self::runJobs();
        self::assertSame([0.0, 0.0], [self::bonus(self::PAGE), self::bonus($self)]);
        self::assertSame(1.0, self::bonus(self::OTHER));
        self::assertSame('2026-01-01 00:00:00', $GLOBALS['wpdb']->get_var('SELECT last_calculated_at FROM `' . TableRegistry::scores() . '` WHERE page_id = ' . self::OTHER), 'nobody else is touched');

        (new UserInfoRepository())->unsuspendUser(self::GIVER);
        self::runJobs();
        self::assertSame([1.0, 1.0], [self::bonus(self::PAGE), self::bonus($self)]);
    }

    public function testAPeepSoBanAndItsEndRecalculateToo(): void
    {
        Plugin::instance()->registerAsyncJobs();
        self::member(self::GIVER, 400);
        self::give(self::GIVER, 'validator_card', self::PAGE);
        self::nightlyRun();

        self::sql("UPDATE `wp_peepso_users` SET usr_role = 'ban' WHERE usr_id = " . self::GIVER);
        self::tellPeepSoRole('ban');
        self::runJobs();
        self::assertSame(0.0, self::bonus(self::PAGE));

        self::sql("UPDATE `wp_peepso_users` SET usr_role = 'member' WHERE usr_id = " . self::GIVER);
        self::tellPeepSoRole('member');
        self::runJobs();
        self::assertSame(1.0, self::bonus(self::PAGE));
    }

    public function testTwoChangesBeforeTheJobRanNeedOneJob(): void
    {
        SuspendedGiverRecalculation::schedule(self::GIVER);
        SuspendedGiverRecalculation::schedule(self::GIVER);
        SuspendedGiverRecalculation::schedule(self::GIVER + 1);
        SuspendedGiverRecalculation::schedule(0);

        self::assertSame([[SuspendedGiverRecalculation::JOB, [self::GIVER]], [SuspendedGiverRecalculation::JOB, [self::GIVER + 1]]], $GLOBALS['bcc_vg']['jobs']);
    }

    /** @return iterable<string, array{string, int, int}> the target of a vouch, and the page that carries its score */
    public static function targets(): iterable
    {
        yield 'a page'   => ['validator_card', self::PAGE, self::PAGE];
        yield 'a member' => ['user_profile', self::MEMBER, MemberSelfPageService::selfPageId(self::MEMBER)];
    }

    #[DataProvider('targets')]
    public function testTheJobDropsEliteAtOnce(string $kind, int $targetId, int $pageId): void
    {
        foreach (range(0, 4) as $i) {
            self::member(self::GIVER + $i, 400);
            self::give(self::GIVER + $i, $kind, $targetId);
        }
        self::sql('UPDATE `' . TableRegistry::scores() . '` SET positive_score = 60 WHERE page_id = ' . $pageId);
        self::elite()->recomputeFor($pageId);
        self::synthesis()->recomputeFor($kind, $targetId);
        self::assertSame('elite', self::tier($pageId));

        self::suspend(self::GIVER);
        self::assertSame(['done' => 1, 'failed' => 0, 'left' => 0], self::job()->run(self::GIVER));

        self::assertSame('trusted', self::tier($pageId), 'the score alone would still be enough');
    }

    public function testOneFailureDoesNotStopTheRest(): void
    {
        self::member(self::GIVER, 400);
        self::give(self::GIVER, 'validator_card', self::PAGE);
        self::give(self::GIVER, 'validator_card', self::OTHER);
        self::nightlyRun();
        self::suspend(self::GIVER);

        $wpdb = $GLOBALS['wpdb'];
        $wpdb->failQueriesMatching = '/COUNT\(DISTINCT a\.attestor_user_id\).*a\.target_id = ' . self::PAGE . '/s';
        self::assertSame(['done' => 1, 'failed' => 1, 'left' => 0], self::job()->run(self::GIVER));

        self::assertSame([1.0, 0.0], [self::bonus(self::PAGE), self::bonus(self::OTHER)]);
    }

    public function testOneJobStopsAtItsLimit(): void
    {
        self::member(self::GIVER, 400);
        foreach (range(1, BCC_ATTEST_GIVER_JOB_MAX_TARGETS + 3) as $i) {
            self::give(self::GIVER, 'validator_card', 980000 + $i);
        }
        // Every read of the Elite count fails, so each target is only counted.
        $GLOBALS['wpdb']->failQueriesMatching = '/COUNT\(DISTINCT a\.attestor_user_id\)/';

        self::assertSame(['done' => 0, 'failed' => BCC_ATTEST_GIVER_JOB_MAX_TARGETS, 'left' => 3], self::job()->run(self::GIVER));
    }

    // ── The numbers a member sees ───────────────────────────────────────

    #[DataProvider('stops')]
    public function testTheShownNumbersLeaveAStoppedGiverOut(string $stop, string $letIn): void
    {
        $attestations = new AttestationRepository();
        foreach ([0, 1] as $i) {
            self::member(self::GIVER + $i, 400);
            foreach (['vouch', 'stand_behind'] as $kind) {
                self::give(self::GIVER + $i, 'validator_card', self::PAGE, $kind);
                self::give(self::GIVER + $i, 'user_profile', self::MEMBER, $kind);
            }
        }
        // One taken back, which none of these ever counts.
        self::member(self::GIVER + 2, 400);
        self::give(self::GIVER + 2, 'validator_card', self::PAGE);
        self::sql('UPDATE `' . TableRegistry::trustAttestations() . '` SET revoked_at = created_at WHERE attestor_user_id = ' . (self::GIVER + 2));

        $shown = static function () use ($attestations): array {
            self::recalculate();

            return [
                $attestations->countByTarget('validator_card', self::PAGE),
                $attestations->countActiveVouchesByTargets('user_profile', [self::MEMBER]),
                (int) self::column('endorsement_count', self::PAGE),
            ];
        };
        $all = [['vouch_count' => 2, 'stand_behind_count' => 2, 'total' => 4], [self::MEMBER => 2], 2];
        self::assertSame($all, $shown());

        self::sql($stop);
        self::assertSame([['vouch_count' => 1, 'stand_behind_count' => 1, 'total' => 4], [self::MEMBER => 1], 1], $shown(), 'the total stays: the list has as many pages as before');
        self::assertSame([self::MEMBER => 4], $attestations->countActiveByTargets('user_profile', [self::MEMBER]), 'what is not shown as a number stays too');

        self::sql($letIn);
        self::assertSame($all, $shown());
    }

    // ── What cannot be read changes nothing ─────────────────────────────

    public function testAnUnreadableAnswerChangesNeitherTheScoreNorElite(): void
    {
        foreach (range(0, 4) as $i) {
            self::member(self::GIVER + $i, 400);
            self::give(self::GIVER + $i, 'validator_card', self::PAGE);
        }
        self::recalculate();
        $wpdb = $GLOBALS['wpdb'];

        foreach (['/weight_at_time.*bcc_giver/s' => 'synthesis', '/COUNT\(DISTINCT.*bcc_giver/s' => 'elite'] as $query => $service) {
            $wpdb->failQueriesMatching = $query;
            try {
                $service === 'elite' ? self::elite()->recomputeFor(self::PAGE) : self::synthesis()->recomputeFor('validator_card', self::PAGE);
                self::fail($service . ' went on');
            } catch (RepositoryReadFailure) {
            }
            $wpdb->clearFaultInjection();
            self::assertSame([6.5, 1], [self::bonus(self::PAGE), self::eliteFlag(self::PAGE)], $service);
        }
    }

    // ── Builders ────────────────────────────────────────────────────────

    private static function member(int $userId, ?int $joinedDaysAgo): void
    {
        $wpdb = $GLOBALS['wpdb'];
        // A minute earlier, so that a slow test does not end one day short.
        $joined = $joinedDaysAgo === null ? null : gmdate('Y-m-d H:i:s', time() - $joinedDaysAgo * 86400 - 60);
        self::assertNotFalse($wpdb->insert('wp_users', ['ID' => $userId, 'user_login' => 'giver' . $userId, 'user_registered' => $joined]), $wpdb->last_error);
        self::assertNotFalse($wpdb->insert(TableRegistry::userInfo(), ['user_id' => $userId, 'user_login' => 'giver' . $userId, 'user_email' => '', 'display_name' => '']), $wpdb->last_error);
        self::assertNotFalse($wpdb->insert('wp_peepso_users', ['usr_id' => $userId, 'usr_role' => 'member']), $wpdb->last_error);
    }

    private static function give(int $giver, string $targetKind, int $targetId, string $kind = 'vouch', float $weight = 1.0): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertNotFalse($wpdb->insert(TableRegistry::trustAttestations(), [
            'attestor_user_id' => $giver,
            'target_kind'      => $targetKind,
            'target_id'        => $targetId,
            'kind'             => $kind,
            'weight_at_time'   => $weight,
            'created_at'       => gmdate('Y-m-d H:i:s'),
        ]), $wpdb->last_error);
    }

    private static function suspend(int $userId): void
    {
        self::sql('UPDATE `' . TableRegistry::userInfo() . '` SET is_suspended = 1 WHERE user_id = ' . $userId);
    }

    private static function sql(string $sql): void
    {
        self::assertSame(1, $GLOBALS['wpdb']->query($sql), $sql . ' ' . $GLOBALS['wpdb']->last_error);
    }

    private static function synthesis(): AttestationScoreSynthesis
    {
        return Plugin::instance()->attestationScoreSynthesis();
    }

    private static function elite(): EliteEligibilityService
    {
        return new EliteEligibilityService(Plugin::instance()->scoreRepository(), new AttestationRepository(), new class extends EliteOverridePin {
            protected function readPostMeta(int $pageId): mixed
            {
                return '';
            }
        });
    }

    private static function job(): SuspendedGiverRecalculation
    {
        $plugin = Plugin::instance();

        return new SuspendedGiverRecalculation($plugin->attestationRepository(), $plugin->attestationScoreSynthesis(), self::elite(), $plugin->memberSelfPageService());
    }

    private static function recalculate(): void
    {
        self::elite()->recomputeFor(self::PAGE);
        self::synthesis()->recomputeFor('validator_card', self::PAGE);
    }

    private static function nightlyRun(): void
    {
        $summary = self::synthesis()->runDecaySweep();
        self::assertSame([0, true], [$summary['failed'], $summary['reached_end']]);
    }

    /** What WP-Cron does: take the job off the list, then run it. */
    private static function runJobs(): void
    {
        $jobs = $GLOBALS['bcc_vg']['jobs'];
        self::assertNotSame([], $jobs);
        $GLOBALS['bcc_vg']['jobs'] = [];
        Logger::reset();
        foreach ($jobs as [$hook, $args]) {
            do_action($hook, ...$args);
        }
        self::assertSame([], array_values(array_filter(Logger::$lines, static fn (array $line): bool => $line['level'] === 'error')));
    }

    private static function tellPeepSoRole(string $role): void
    {
        PeepSoBanListener::onRoleChange(self::GIVER, $role);
    }

    private static function bonus(int $pageId): float
    {
        return (float) self::column('attestation_bonus', $pageId);
    }

    private static function total(int $pageId): float
    {
        return (float) self::column('total_score', $pageId);
    }

    private static function tier(int $pageId): string
    {
        return (string) self::column('reputation_tier', $pageId);
    }

    private static function eliteFlag(int $pageId): int
    {
        return (int) self::column('elite_eligible', $pageId);
    }

    private static function column(string $column, int $pageId): ?string
    {
        return $GLOBALS['wpdb']->get_var("SELECT {$column} FROM `" . TableRegistry::scores() . "` WHERE page_id = {$pageId}");
    }
}
