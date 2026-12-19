<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\CLI\ApplyGuard;
use BCC\Trust\Core\CLI\SessionsCommand;
use BCC\Trust\Core\Repositories\TokenStateRepository;
use BCC\Trust\Core\Support\JwtToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * S2: `wp bcc-trust sessions revoke-all`, the breach switch.
 *
 * The REAL command, ApplyGuard, JwtToken, TokenStateRepository and
 * PushSubscriptionRepository over the doubles in
 * tests/Stubs/sessions-command-stubs.php (WP_CLI, WordPress's session and
 * application-password classes, a $wpdb holding usermeta, the cut-off option
 * and the push table).
 *
 * Pinned: a dry run writes nothing and prints counts, never an id; --apply
 * needs the token (bound to the environment and the cut-off in force) and an
 * administrator; the cut-off goes FIRST and nothing else runs when it does
 * not land; after it every step runs whatever the others did, is checked by
 * counting what it left, and a step that left something fails the run;
 * every bearer token issued up to the run is refused afterwards, refresh
 * included, and the cut-off is raised again after the deletes, so a token
 * re-minted during the run is refused too; application passwords and push
 * rows go in bounded batches; the audit row is written even when a step
 * throws.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SessionsRevokeAllCommandTest extends TestCase
{
    // Distinctive ids, so the output can be searched for them.
    private const ADMIN  = 61057;
    private const MEMBER = 48213;
    private const HOLDER = 39127;
    private const EMPTY  = 27961;

    private \SessionsWpdb $db;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/sessions-command-stubs.php';
        $this->db            = new \SessionsWpdb();
        $GLOBALS['wpdb']     = $this->db;
        $GLOBALS['__bcc_s2'] = ['admins' => [self::ADMIN], 'out' => [], 'log' => [], 'audit' => [], 'steps' => []];

        // Two members with WordPress sessions; two with application passwords
        // (three in all); one more whose list was emptied, which is nothing;
        // three push subscriptions.
        $this->db->inner->put(self::ADMIN, 'session_tokens', ['a' => ['expiration' => 2000000000]]);
        $this->db->inner->put(self::MEMBER, 'session_tokens', ['b' => ['expiration' => 2000000000]]);
        $this->db->inner->put(self::ADMIN, '_application_passwords', [['uuid' => 'p1'], ['uuid' => 'p2']]);
        $this->db->inner->put(self::HOLDER, '_application_passwords', [['uuid' => 'p3']]);
        $this->db->inner->put(self::EMPTY, '_application_passwords', []);
        $this->db->push = 3;
    }

    /**
     * Run the command; its exit code (0 = it returned).
     *
     * @param array<string, mixed> $assoc
     * @param list<string>         $args
     */
    private static function runCommand(array $assoc = [], array $args = []): int
    {
        try {
            (new SessionsCommand())->revokeAll($args, $assoc);
            return 0;
        } catch (\S2CliHalt $halt) {
            return $halt->getCode();
        }
    }

    private function apply(?string $token = null, ?int $userId = self::ADMIN): int
    {
        $assoc = ['apply' => true, 'confirm' => $token ?? self::tokenFor()];
        if ($userId !== null) {
            $assoc['user-id'] = (string) $userId;
        }
        return self::runCommand($assoc);
    }

    private static function tokenFor(int $cutOff = 0): string
    {
        return SessionsCommand::token(ApplyGuard::environment(), $cutOff);
    }

    private static function cliText(): string
    {
        return implode("\n", array_map(static fn (array $l): string => $l[0] . ': ' . $l[1], $GLOBALS['__bcc_s2']['out']));
    }

    /** @return list<string> the write statements run, in order */
    private function writes(): array
    {
        return array_values(array_filter(
            $this->db->queries,
            static fn (string $q): bool => preg_match('/^\s*(INSERT|UPDATE|DELETE)\b/', $q) === 1
        ));
    }

    /** @return list<string> */
    private static function steps(): array
    {
        return $GLOBALS['__bcc_s2']['steps'];
    }

    /** @return array<string, mixed> the one audit row's meta */
    private static function auditMeta(): array
    {
        self::assertCount(1, $GLOBALS['__bcc_s2']['audit']);
        return $GLOBALS['__bcc_s2']['audit'][0][2];
    }

    private static function holders(string $key): ?int
    {
        return TokenStateRepository::countMembersHolding($key);
    }

    /** Nothing after the cut-off ran: every session, password and device is still there. */
    private function assertNothingElseRan(): void
    {
        self::assertSame(['cut-off'], self::steps());
        self::assertSame(2, self::holders(TokenStateRepository::WP_SESSIONS_KEY));
        self::assertSame(2, self::holders(TokenStateRepository::APP_PASSWORDS_KEY));
        self::assertSame(3, $this->db->push);
        self::assertSame([], $GLOBALS['__bcc_s2']['audit']);
        self::assertStringContainsString('The session cut-off could not be recorded', self::cliText());
    }

    // ── The dry run ──────────────────────────────────────────────────────────

    public function testTheDryRunPrintsCountsAndWritesNothing(): void
    {
        self::assertSame(0, self::runCommand());

        $out = self::cliText();
        self::assertStringContainsString('Session cut-off in force: none', $out);
        self::assertStringContainsString('Members with WordPress sessions: 2', $out);
        self::assertStringContainsString('Members with application passwords: 2', $out);
        self::assertStringContainsString('Push subscriptions: 3', $out);
        self::assertStringContainsString('DRY RUN: nothing was written.', $out);
        self::assertStringContainsString('--confirm=' . self::tokenFor(), $out);
        self::assertSame([], $this->writes());
        self::assertSame([], self::steps());
        self::assertSame(0, JwtToken::sessionCutOff());
    }

    /** Counts only: no member's id reaches the output, dry run or apply. */
    public function testTheOutputNamesNoMember(): void
    {
        self::assertSame(0, self::runCommand());
        self::assertSame(0, $this->apply());

        $out = self::cliText();
        foreach ([self::ADMIN, self::MEMBER, self::HOLDER, self::EMPTY] as $id) {
            self::assertStringNotContainsString((string) $id, $out);
        }
    }

    public function testAFailedReadStopsThePlanAndWritesNothing(): void
    {
        $this->db->pushCountFails = true;

        self::assertSame(ApplyGuard::EXIT_FAILED, self::runCommand());
        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());
        self::assertSame([], $this->writes());
        self::assertSame([], self::steps());
    }

    // ── The apply guard ──────────────────────────────────────────────────────

    public function testApplyNeedsTheTokenAndAnAdministrator(): void
    {
        self::assertSame(ApplyGuard::EXIT_INVALID_ARGS, self::runCommand(['apply' => true]), 'no token');
        self::assertSame(ApplyGuard::EXIT_INVALID_ARGS, $this->apply('0000000000000000'), 'a wrong token');
        self::assertSame(ApplyGuard::EXIT_INVALID_ARGS, $this->apply(null, null), 'no operator');
        self::assertSame(ApplyGuard::EXIT_INVALID_ARGS, $this->apply(null, self::MEMBER), 'not an administrator');
        self::assertSame(
            ApplyGuard::EXIT_INVALID_ARGS,
            self::runCommand(['apply' => true, 'confirm' => self::tokenFor(), 'user-id' => (string) self::ADMIN, 'at' => '1']),
            'there is no time argument'
        );
        self::assertSame(ApplyGuard::EXIT_INVALID_ARGS, self::runCommand([], ['now']), 'no positional argument');

        self::assertSame([], $this->writes());
        self::assertSame([], self::steps());
    }

    /** A token printed before an earlier run (another cut-off) is refused. */
    public function testATokenFromBeforeAnEarlierRunIsRefused(): void
    {
        $stale = self::tokenFor();
        self::assertSame(0, $this->apply($stale));
        $GLOBALS['__bcc_s2']['steps'] = [];
        $writes = count($this->writes());

        self::assertSame(ApplyGuard::EXIT_INVALID_ARGS, $this->apply($stale));
        self::assertSame($writes, count($this->writes()));
        self::assertSame([], self::steps());
    }

    // ── Apply ────────────────────────────────────────────────────────────────

    public function testApplySignsEveryMemberOutOfEveryDevice(): void
    {
        $before = JwtToken::encode(self::MEMBER, 'member');
        self::assertTrue(JwtToken::decode($before)['ok']);
        $start = time();

        self::assertSame(0, $this->apply(), self::cliText());

        // Every bearer token issued up to the run is refused, refresh included.
        $cutOff = JwtToken::sessionCutOff();
        self::assertIsInt($cutOff);
        self::assertGreaterThanOrEqual($start, $cutOff);
        self::assertSame(JwtToken::ERR_CUT_OFF, JwtToken::decode($before)['error'] ?? null);
        self::assertSame(JwtToken::ERR_CUT_OFF, JwtToken::decodeForRefresh($before)['error'] ?? null);
        // WordPress sessions, application passwords and push subscriptions are gone.
        self::assertSame(0, self::holders(TokenStateRepository::WP_SESSIONS_KEY));
        self::assertSame(0, self::holders(TokenStateRepository::APP_PASSWORDS_KEY));
        self::assertSame(0, $this->db->push);

        // The cut-off first and again last; the member whose list was empty
        // is not visited.
        self::assertSame(
            ['cut-off', 'wordpress-sessions', 'application-passwords:' . self::HOLDER, 'application-passwords:' . self::ADMIN, 'push-delete', 'cut-off'],
            self::steps()
        );
        $first = self::auditMeta()['cut_off'];
        self::assertIsInt($first);
        self::assertGreaterThanOrEqual($start, $first);
        self::assertLessThanOrEqual($cutOff, $first);
        self::assertSame([[
            'sessions_cut_off_all',
            null,
            [
                'environment'           => ApplyGuard::environment(),
                'cut_off'               => $first,
                'cut_off_again'         => $cutOff,
                'wp_session_members'    => 2,
                'app_password_members'  => 2,
                'app_passwords_deleted' => 3,
                'push_deleted'          => 3,
                'failed_steps'          => [],
                'thrown'                => null,
            ],
            'system',
            self::ADMIN,
        ]], $GLOBALS['__bcc_s2']['audit']);
        self::assertStringContainsString('success: Every member is signed out.', self::cliText());
    }

    /**
     * A request that had passed its token check before the first raise can
     * re-mint (refresh, a continuation) in a later second. The second raise,
     * after the deletes, refuses that token too.
     */
    public function testATokenMintedDuringTheRunIsCutOffByTheSecondRaise(): void
    {
        $now   = time();
        $inner = $this->db->inner;
        $moved = false;
        // As if the first raise had landed 10 seconds ago and the deletes had
        // taken that long: once the WordPress sessions are gone, the stored
        // cut-off reads 10 seconds back.
        $this->db->afterQuery = static function (string $sql) use ($inner, &$moved, $now): void {
            unset($sql);
            if (!$moved && in_array('wordpress-sessions', $GLOBALS['__bcc_s2']['steps'], true)) {
                $moved = true;
                $inner->optionValues[TokenStateRepository::CUT_OFF_OPTION] = (string) ($now - 10);
            }
        };
        // Minted during the run: after that first cut-off, before the end.
        $duringTheRun = JwtToken::encode(self::MEMBER, 'member', ['iat' => $now - 5]);
        self::assertTrue(JwtToken::decode($duringTheRun)['ok']);

        self::assertSame(0, $this->apply(), self::cliText());

        self::assertTrue($moved, 'the stored cut-off was moved back during the run');
        self::assertGreaterThanOrEqual($now, (int) JwtToken::sessionCutOff());
        self::assertSame(JwtToken::ERR_CUT_OFF, JwtToken::decode($duringTheRun)['error'] ?? null);
        self::assertSame(JwtToken::ERR_CUT_OFF, JwtToken::decodeForRefresh($duringTheRun)['error'] ?? null);
    }

    /**
     * A second raise that does not land fails the run (exit 3, named); the
     * first cut-off stands, every other step ran, and the run is audited.
     */
    public function testASecondRaiseThatDoesNotLandFailsTheRunAndTheFirstStands(): void
    {
        $this->db->cutOffWriteFails = 2;

        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());

        self::assertSame(
            ['cut-off', 'wordpress-sessions', 'application-passwords:' . self::HOLDER, 'application-passwords:' . self::ADMIN, 'push-delete', 'cut-off'],
            self::steps()
        );
        $meta = self::auditMeta();
        self::assertSame(['cut-off-again'], $meta['failed_steps']);
        self::assertNull($meta['cut_off_again']);
        self::assertIsInt($meta['cut_off']);
        self::assertSame($meta['cut_off'], JwtToken::sessionCutOff(), 'the first cut-off stands');
        self::assertSame(0, self::holders(TokenStateRepository::WP_SESSIONS_KEY));
        self::assertSame(0, self::holders(TokenStateRepository::APP_PASSWORDS_KEY));
        self::assertSame(0, $this->db->push);
        self::assertStringContainsString('these steps left something behind or did not land: cut-off-again', self::cliText());
    }

    /**
     * A step that throws after the cut-off still leaves the audit row, with
     * the steps reached, the count so far and the class of what threw (never
     * its message); the throw goes on, and nothing after it ran.
     */
    public function testAStepThatThrowsStillWritesTheAuditRow(): void
    {
        $GLOBALS['__bcc_s2']['app_password_throws'] = [self::ADMIN];

        $thrown = null;
        try {
            $this->apply();
        } catch (\S2StepFailure $e) {
            $thrown = $e;
        }

        self::assertInstanceOf(\S2StepFailure::class, $thrown);
        // Keyset order: the holder first, then the admin, whose delete threw.
        self::assertSame(
            ['cut-off', 'wordpress-sessions', 'application-passwords:' . self::HOLDER, 'application-passwords:' . self::ADMIN],
            self::steps()
        );
        $meta = self::auditMeta();
        self::assertSame(['application-passwords'], $meta['failed_steps']);
        self::assertSame(['step' => 'application-passwords', 'class' => \S2StepFailure::class], $meta['thrown']);
        self::assertSame(1, $meta['app_passwords_deleted'], "the holder's one, before the throw");
        self::assertNull($meta['push_deleted']);
        self::assertNull($meta['cut_off_again']);
        self::assertIsInt($meta['cut_off']);
        self::assertSame($meta['cut_off'], JwtToken::sessionCutOff(), 'the cut-off is in force');
        self::assertStringNotContainsString('a hook on the deletion failed', (string) json_encode($meta));
        self::assertSame(3, $this->db->push, 'nothing after the throw ran');
    }

    /** A second run is safe, and the cut-off only moves forward. */
    public function testASecondRunIsSafe(): void
    {
        self::assertSame(0, $this->apply());
        $first = (int) JwtToken::sessionCutOff();

        self::assertSame(0, $this->apply(self::tokenFor($first)), self::cliText());
        self::assertGreaterThanOrEqual($first, (int) JwtToken::sessionCutOff());
    }

    /** @return array<string, array{string}> */
    public static function failedCutOffWrites(): array
    {
        return [
            'the statement fails'               => ['error'],
            'the statement answers false early' => ['false_early'],
        ];
    }

    /** When the cut-off does not land, NOTHING else runs and nothing is audited. */
    #[DataProvider('failedCutOffWrites')]
    public function testAFailedCutOffStopsEverything(string $mode): void
    {
        // The plan's three usermeta / options reads are statements 0-2; the
        // cut-off write is statement 3.
        $this->db->inner->modes = [3 => $mode];

        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());

        self::assertStringStartsWith('INSERT INTO wp_options', trim($this->db->inner->queries[3]));
        $this->assertNothingElseRan();
        self::assertSame('[bcc-trust] session cut-off not raised to now; any cut-off already in force stands', $GLOBALS['__bcc_s2']['log'][0][1] ?? null);
    }

    /** A cut-off that cannot be read back is not a cut-off either. */
    public function testACutOffThatCannotBeReadBackStopsEverything(): void
    {
        $this->db->inner->modes = [4 => 'error'];

        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());

        self::assertStringContainsString('AS cut_off FROM wp_options', (string) preg_replace('/\s+/', ' ', $this->db->inner->queries[4]));
        $this->assertNothingElseRan();
    }

    /** The write ran, but what is read back is below now: refused, nothing else runs. */
    public function testACutOffLostBeforeItsReadBackStopsEverything(): void
    {
        $inner = $this->db->inner;
        $this->db->afterQuery = static function (string $sql) use ($inner): void {
            if (str_starts_with(trim($sql), 'INSERT INTO wp_options')) {
                $inner->optionValues[TokenStateRepository::CUT_OFF_OPTION] = '1000';
            }
        };

        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());
        $this->assertNothingElseRan();
    }

    /** After the cut-off, a failing step does not stop the others, and fails the run. */
    public function testAFailedPushDeleteStillRunsEverythingElseAndFailsTheRun(): void
    {
        $this->db->pushDeleteFailsAt = 1;

        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());

        self::assertSame(0, self::holders(TokenStateRepository::WP_SESSIONS_KEY));
        self::assertSame(0, self::holders(TokenStateRepository::APP_PASSWORDS_KEY));
        $meta = self::auditMeta();
        self::assertSame(['push-subscriptions'], $meta['failed_steps']);
        self::assertArrayHasKey('push_deleted', $meta);
        self::assertNull($meta['push_deleted']);
        self::assertStringContainsString('these steps left something behind or did not land: push-subscriptions', self::cliText());
        self::assertGreaterThan(0, (int) JwtToken::sessionCutOff());
    }

    public function testSessionsThatSurviveAreReported(): void
    {
        $GLOBALS['__bcc_s2']['sessions_survive'] = true;

        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());
        self::assertSame(['wordpress-sessions'], self::auditMeta()['failed_steps']);
        self::assertSame(0, $this->db->push, 'the later steps still ran');
    }

    public function testAMemberWhosePasswordsCouldNotBeDeletedIsReportedAndTheRestGo(): void
    {
        $GLOBALS['__bcc_s2']['app_password_fails'] = [self::ADMIN];

        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());
        $meta = self::auditMeta();
        self::assertSame(['application-passwords'], $meta['failed_steps']);
        self::assertSame(1, $meta['app_passwords_deleted'], "the other member's one password");
        self::assertSame(0, $this->db->push, 'the later steps still ran');
    }

    /**
     * WordPress said it could not delete, though the count afterwards finds
     * nothing: the run still reports it (what WordPress answered is not
     * overruled by a later read).
     */
    public function testAnErrorWordPressReportedFailsTheRunEvenWhenTheListIsGone(): void
    {
        $GLOBALS['__bcc_s2']['app_password_error_after_write'] = [self::HOLDER];

        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());
        self::assertSame(0, self::holders(TokenStateRepository::APP_PASSWORDS_KEY));
        $meta = self::auditMeta();
        self::assertSame(['application-passwords'], $meta['failed_steps']);
        self::assertSame(2, $meta['app_passwords_deleted'], "only the administrator's two are counted");
    }

    /** A delete that answered but left the list is caught by the count after it. */
    public function testPasswordsThatSurviveAreReported(): void
    {
        $GLOBALS['__bcc_s2']['app_password_survive'] = [self::HOLDER];

        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());
        self::assertSame(['application-passwords'], self::auditMeta()['failed_steps']);
        self::assertSame(0, $this->db->push, 'the later steps still ran');
    }

    /** A device registering during the run is caught by the count after the delete. */
    public function testADeviceRegisteringDuringTheRunIsReported(): void
    {
        $this->db->pushArrivesAfterDelete = 1;

        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());
        $meta = self::auditMeta();
        self::assertSame(['push-subscriptions'], $meta['failed_steps']);
        self::assertSame(3, $meta['push_deleted']);
        self::assertSame(1, $this->db->push);
    }

    /** Application passwords go a batch of members at a time, each member once. */
    public function testApplicationPasswordsAreDeletedInBatches(): void
    {
        for ($id = 100; $id < 100 + SessionsCommand::APP_PASSWORD_BATCH + 20; $id++) {
            $this->db->inner->put($id, '_application_passwords', [['uuid' => 'x' . $id]]);
        }

        self::assertSame(0, $this->apply(), self::cliText());

        $visited = array_values(preg_grep('/^application-passwords:/', self::steps()) ?: []);
        self::assertCount(SessionsCommand::APP_PASSWORD_BATCH + 22, $visited);
        self::assertSame(array_values(array_unique($visited)), $visited);
        $lists = array_filter($this->db->queries, static fn (string $q): bool => str_contains($q, 'SELECT DISTINCT user_id'));
        self::assertCount(2, $lists, '522 holders: a full batch of 500, then a short one');
        self::assertSame(SessionsCommand::APP_PASSWORD_BATCH + 23, self::auditMeta()['app_passwords_deleted']);
    }

    /**
     * A member whose delete fails keeps a list, so the next batch's read
     * would return them again: the keyset (user id above the last one seen)
     * visits each member once.
     */
    public function testAMemberWhoseDeleteFailsIsVisitedOnce(): void
    {
        for ($id = 100; $id < 100 + SessionsCommand::APP_PASSWORD_BATCH + 20; $id++) {
            $this->db->inner->put($id, '_application_passwords', [['uuid' => 'x' . $id]]);
        }
        $GLOBALS['__bcc_s2']['app_password_fails'] = [100];

        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());

        $visited = array_values(preg_grep('/^application-passwords:/', self::steps()) ?: []);
        self::assertSame(array_values(array_unique($visited)), $visited);
        self::assertCount(SessionsCommand::APP_PASSWORD_BATCH + 22, $visited);
        self::assertSame(['application-passwords'], self::auditMeta()['failed_steps']);
    }

    /** The push delete is batched (1 000 rows a statement) until a short batch. */
    public function testPushSubscriptionsAreDeletedInBatches(): void
    {
        $this->db->push = 2500;

        self::assertSame(0, $this->apply());

        self::assertCount(3, array_filter(self::steps(), static fn (string $s): bool => $s === 'push-delete'));
        self::assertSame(2500, self::auditMeta()['push_deleted']);
    }

    /** Bounded: 100 statements at most per run; past it the run fails and says so. */
    public function testThePushDeleteStopsAtItsBound(): void
    {
        $this->db->push = 100500;

        self::assertSame(ApplyGuard::EXIT_FAILED, $this->apply());

        self::assertCount(100, array_filter(self::steps(), static fn (string $s): bool => $s === 'push-delete'));
        self::assertSame(500, $this->db->push, 'what is left for the next run');
        self::assertSame(['push-subscriptions'], self::auditMeta()['failed_steps']);
        self::assertSame('[bcc-trust] push subscriptions not all deleted: batch bound reached; run again', $GLOBALS['__bcc_s2']['log'][0][1] ?? null);
    }

    public function testAnAuditRowThatCannotBeWrittenIsAWarningNotAFailure(): void
    {
        $GLOBALS['__bcc_s2']['audit_fails'] = true;

        self::assertSame(0, $this->apply());
        self::assertStringContainsString('warning: The audit row could not be written', self::cliText());
    }
}
