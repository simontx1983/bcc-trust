<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Admin\FeedbackListTable;
use BCC\Trust\Core\Admin\FeedbackPage;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\REST\MyFeedbackEndpoint;
use BCC\Trust\Core\Repositories\FeedbackRepository;
use BCC\Trust\Core\Services\FeedbackMailer;
use BCC\Trust\Core\Services\FeedbackService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The feedback form on a real database, from the request to the mail and the
 * staff page: what is kept, what is refused, and that what a member typed
 * stands in the table, the mail and the staff page and nowhere else.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(FeedbackService::class)]
#[CoversClass(FeedbackMailer::class)]
#[CoversClass(FeedbackPage::class)]
#[CoversClass(FeedbackListTable::class)]
#[CoversClass(MyFeedbackEndpoint::class)]
final class FeedbackFormIntegrationTest extends TestCase
{
    private const ALICE = 988201;
    private const BOB   = 988202;
    private const STAFF = 988203;

    private const TEAM = 'team@example.test';
    private const TEXT = 'My words <b>here</b> see www.example.test/x or ask me@example.test';

    protected function setUp(): void
    {
        require_once __DIR__ . '/feedback-form-stubs.php';
        global $wpdb;
        $wpdb->clearFaultInjection();
        foreach ([TableRegistry::feedback(), TableRegistry::activity()] as $table) {
            $wpdb->query("DELETE FROM {$table}");
        }
        foreach ([self::ALICE => 'alice', self::BOB => 'bob'] as $id => $login) {
            self::assertNotFalse($wpdb->insert($wpdb->users, ['ID' => $id, 'user_login' => $login]), $wpdb->last_error);
        }
        $GLOBALS['__fb'] = [
            'user' => self::ALICE, 'limits' => [], 'used' => [], 'deny' => '', 'queue_away' => false,
            'jobs' => [], 'mail' => 'works', 'sent' => [], 'users_read' => [], 'total' => 0,
            'handles' => [self::ALICE => 'alice-handle', self::BOB => 'bob-handle'],
        ];
        $GLOBALS['__bcc_test_options'][FeedbackMailer::ADDRESS_OPTION] = self::TEAM;
        $GLOBALS['__bcc_test_caps'] = [];
        $_GET = $_POST = $_REQUEST = [];
        Logger::reset();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query('DELETE FROM ' . TableRegistry::feedback());
        $wpdb->query("DELETE FROM {$wpdb->users} WHERE ID IN (" . self::ALICE . ',' . self::BOB . ')');
    }

    private static function key(int $n): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $n);
    }

    /** @param array<string, mixed> $change */
    private static function send(int $n = 1, array $change = []): \WP_REST_Response
    {
        return MyFeedbackEndpoint::create(new \WP_REST_Request(array_merge([
            'kind'        => 'ugly',
            'message'     => self::TEXT,
            'follow_up'   => 'Every time',
            'may_message' => true,
            'client_key'  => self::key($n),
            'context'     => [
                'path' => '/v/some-validator/reviews?ref=1', 'device' => 'phone', 'browser' => 'safari', 'browser_version' => 19,
                'window_width' => 393, 'window_height' => 847, 'theme' => 'dark', 'site_version' => '51e91abf73b03993778a',
            ],
        ], $change)));
    }

    /** @return list<object> */
    private static function rows(): array
    {
        global $wpdb;

        return $wpdb->get_results('SELECT * FROM ' . TableRegistry::feedback() . ' ORDER BY id');
    }

    /** @param array<string, mixed> $change */
    private static function set(array $change, int $id): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->update(TableRegistry::feedback(), $change, ['id' => $id]));
    }

    /** The daily run, then the jobs it queued. */
    private static function runDaily(): void
    {
        $GLOBALS['__fb']['jobs'] = [];
        $sent = $GLOBALS['__fb']['sent'];
        FeedbackMailer::runDaily();
        self::assertSame($sent, $GLOBALS['__fb']['sent'], 'the daily run itself sends no mail');
        foreach ($GLOBALS['__fb']['jobs'] as [$hook, $args]) {
            self::assertSame(FeedbackMailer::HOOK, $hook);
            FeedbackMailer::run(...$args);
        }
    }

    private static function utc(int $secondsAgo): string
    {
        return gmdate('Y-m-d H:i:s', time() - $secondsAgo);
    }

    private static function assertTextNotLogged(): void
    {
        global $wpdb;
        $logged = (string) json_encode([Logger::$lines, $wpdb->get_results('SELECT * FROM ' . TableRegistry::activity())]);
        foreach (['My words', 'Every time', 'example.test'] as $part) {
            self::assertStringNotContainsString($part, $logged);
        }
    }

    // ── the route ───────────────────────────────────────────────────────

    public function testAMessageIsSavedAndQueuedForTheMail(): void
    {
        $answer = self::send();

        self::assertSame(201, $answer->status);
        self::assertSame(['received' => true], $answer->data['data']);
        self::assertSame('no-store', $answer->headers['Cache-Control']);
        $row = (array) self::rows()[0];
        foreach ([
            'user_id' => self::ALICE, 'kind' => 'ugly', 'message' => self::TEXT, 'follow_up' => 'Every time', 'may_message' => 1,
            'page_kind' => 'validator', 'page_path' => '/v/some-validator', 'device' => 'phone', 'browser' => 'safari',
            'browser_version' => 19, 'window_width' => 390, 'window_height' => 850, 'theme' => 'dark',
            'site_version' => '51e91abf73b0', 'runs_validator_page' => 0,
        ] as $column => $value) {
            self::assertSame((string) $value, (string) $row[$column], $column);
        }
        self::assertEqualsWithDelta(time(), strtotime($row['sent_at'] . ' UTC'), 30);
        self::assertSame([[FeedbackMailer::HOOK, [(int) $row['id']], FeedbackMailer::GROUP]], $GLOBALS['__fb']['jobs']);
        self::assertSame([], $GLOBALS['__fb']['sent'], 'the request itself sends no mail');
        self::assertTextNotLogged();
    }

    public function testOnlyTheMessageItselfIsNeeded(): void
    {
        self::assertSame(201, self::send(1, ['follow_up' => null, 'may_message' => 'yes', 'context' => 'nonsense'])->status);

        $row = self::rows()[0];
        self::assertNull($row->follow_up);
        self::assertSame('0', (string) $row->may_message, 'only a plain yes is a yes');
        self::assertSame('other', $row->page_kind);
        self::assertNull($row->page_path);
        self::assertNull($row->device);
    }

    public function testTheSameKeyAgainIsTheSameMessage(): void
    {
        self::send();
        $used = $GLOBALS['__fb']['used'];
        $again = self::send(1, ['message' => 'Other words', 'client_key' => strtoupper(self::key(1))]);

        self::assertSame(201, $again->status);
        self::assertSame(['received' => true], $again->data['data']);
        self::assertCount(1, self::rows());
        self::assertSame(self::TEXT, self::rows()[0]->message);
        self::assertCount(1, $GLOBALS['__fb']['jobs']);
        $counted = $GLOBALS['__fb']['used'];
        unset($used['me_write:' . self::ALICE], $counted['me_write:' . self::ALICE]);
        self::assertSame($used, $counted, 'a repeat takes nothing from the limits');

        $GLOBALS['__fb']['user'] = self::BOB;
        self::send();
        self::assertCount(2, self::rows(), 'the key counts per member');
    }

    public function testTheSameMessageTwiceAtOnceIsOneRowAndOneMail(): void
    {
        // The other request saves between this one's look and its own save.
        $GLOBALS['__fb']['meanwhile']['feedback_daily'] = static function (): void {
            $GLOBALS['__fb']['meanwhile'] = [];
            self::send();
        };

        self::assertSame(201, self::send(1, ['message' => 'Other words'])->status);
        self::assertCount(1, self::rows());
        self::assertSame(self::TEXT, self::rows()[0]->message);
        self::assertCount(1, $GLOBALS['__fb']['jobs']);
    }

    public function testThreeInTenMinutesPerMember(): void
    {
        foreach ([1, 2, 3] as $n) {
            self::assertSame(201, self::send($n)->status);
        }
        $fourth = self::send(4);

        self::assertSame(429, $fourth->status);
        self::assertSame('bcc_rate_limited', $fourth->data['error']['code']);
        self::assertSame('feedback_too_fast', $fourth->data['error']['data']['reason_code']);
        self::assertCount(3, self::rows());
        self::assertSame([3, 600, 'feedback_burst:' . self::ALICE], $GLOBALS['__fb']['limits']['feedback_burst']);
        self::send(5);
        self::assertSame(3, $GLOBALS['__fb']['used']['feedback_burst:' . self::ALICE], 'trying again never makes the wait longer');

        $GLOBALS['__fb']['user'] = self::BOB;
        self::assertSame(201, self::send(4)->status);
    }

    public function testTenInADayPerMember(): void
    {
        for ($n = 1; $n <= 10; $n++) {
            unset($GLOBALS['__fb']['used']['feedback_burst:' . self::ALICE]);
            self::assertSame(201, self::send($n)->status);
        }
        unset($GLOBALS['__fb']['used']['feedback_burst:' . self::ALICE]);
        $next = self::send(11);

        self::assertSame(429, $next->status);
        self::assertSame('feedback_daily_limit', $next->data['error']['data']['reason_code']);
        self::assertSame([10, 86400, 'feedback_daily:' . self::ALICE], $GLOBALS['__fb']['limits']['feedback_daily']);
        self::assertCount(10, self::rows());
        self::assertSame(10, $GLOBALS['__fb']['used']['feedback_daily:' . self::ALICE]);
    }

    public function testTheLimitOfAllOwnWritesCountsToo(): void
    {
        $GLOBALS['__fb']['deny'] = 'me_write';

        self::assertSame(429, self::send()->status);
        self::assertSame([], self::rows());
        self::assertSame([120, 60, 'me_write:' . self::ALICE], $GLOBALS['__fb']['limits']['me_write']);
    }

    public function testSignedOutIsRefused(): void
    {
        $GLOBALS['__fb']['user'] = 0;

        self::assertSame(401, self::send()->status);
        self::assertSame([], self::rows());
        self::assertSame([], $GLOBALS['__fb']['limits']);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function refused(): iterable
    {
        yield 'no kind'            => ['kind', null];
        yield 'unknown kind'       => ['kind', 'great'];
        yield 'kind is a list'     => ['kind', ['ugly']];
        yield 'no message'         => ['message', null];
        yield 'only blanks'        => ['message', " \u{A0}\n\t "];
        yield 'nothing to see'     => ['message', " \u{200B}\u{2060}\n\u{FEFF}"];
        yield 'message too long'   => ['message', str_repeat('ä', 2001)];
        yield 'message is a list'  => ['message', ['My words']];
        yield 'not UTF-8'          => ['message', "My words \xC3\x28"];
        yield 'answer too long'    => ['follow_up', str_repeat('a', 501)];
        yield 'answer not UTF-8'   => ['follow_up', "My words \xC3\x28"];
        yield 'answer is a number' => ['follow_up', 5];
        yield 'no key'             => ['client_key', null];
        yield 'key is no UUID'     => ['client_key', 'My words'];
        yield 'key with more'      => ['client_key', '00000000-0000-4000-8000-000000000001' . "\n"];
    }

    #[DataProvider('refused')]
    public function testWhatCannotBeReadIsRefusedWithoutRepeatingIt(string $field, mixed $value): void
    {
        $answer = self::send(1, [$field => $value]);

        self::assertSame(400, $answer->status);
        self::assertSame('bcc_invalid_request', $answer->data['error']['code']);
        self::assertStringNotContainsString('My words', (string) json_encode($answer->data));
        self::assertSame([], self::rows());
        self::assertArrayNotHasKey('feedback_burst', $GLOBALS['__fb']['limits']);
    }

    public function testCharactersAreCountedNotBytes(): void
    {
        self::assertSame(201, self::send(1, ['message' => str_repeat('🔧', 2000), 'follow_up' => str_repeat('ß', 500)])->status);
        self::assertSame(str_repeat('🔧', 2000), self::rows()[0]->message);
        self::assertSame(201, self::send(2, ['message' => "\r\n " . str_repeat("a\r\n", 999) . "bc \n"])->status, 'a line end is one, blanks around it are cut');
        self::assertSame(str_repeat("a\n", 999) . 'bc', self::rows()[1]->message);
        self::send(3, ['message' => "one\rtwo"]);
        self::assertSame("one\ntwo", self::rows()[2]->message);
    }

    public function testInvisibleControlCharactersAreTakenOut(): void
    {
        self::send(1, ['message' => "one\ttwo\nthree\0\x1B[31m\u{85} \u{202E}four\u{2066}", 'follow_up' => "  \u{202E} "]);

        self::assertSame("one\ttwo\nthree[31m four", self::rows()[0]->message);
        self::assertNull(self::rows()[0]->follow_up);
    }

    public function testASaveThatFailsSaysSoAndNamesNoText(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = '/INSERT INTO \S*bcc_feedback/';
        $answer = self::send();
        self::assertSame('', $wpdb->last_error, 'nothing left for the next one who logs it');
        $wpdb->clearFaultInjection();

        self::assertSame(503, $answer->status);
        self::assertSame('bcc_unavailable', $answer->data['error']['code']);
        self::assertSame([], self::rows());
        self::assertSame([], $GLOBALS['__fb']['jobs']);
        self::assertStringContainsString('feedback was not saved', (string) json_encode(Logger::$lines));
        self::assertStringNotContainsString('My words', (string) json_encode($answer->data));
        self::assertTextNotLogged();
    }

    public function testARepeatThatCannotBeLookedUpIsNotTakenAsNew(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = '/SELECT id FROM \S*bcc_feedback/';
        $answer = self::send();
        $wpdb->clearFaultInjection();

        self::assertSame(503, $answer->status);
        self::assertSame([], self::rows());
    }

    public function testWhetherTheMemberRunsAValidatorPage(): void
    {
        global $wpdb;
        $claims = \BCC\Core\DB\DB::table('onchain_claims');
        $wpdb->query("DELETE FROM {$claims}");
        self::assertNotFalse($wpdb->insert($claims, [
            'user_id' => self::ALICE, 'entity_type' => 'validator', 'entity_id' => 1, 'chain_id' => 1,
            'wallet_address' => 'cosmos1test', 'claim_role' => 'operator', 'status' => 'verified',
        ]), $wpdb->last_error);
        self::send(1);
        $GLOBALS['__fb']['user'] = self::BOB;
        self::send(2);
        $wpdb->failQueriesMatching = '/FROM \S*' . preg_quote($claims, '/') . '/';
        self::assertSame(201, self::send(3)->status, 'the message counts more than this answer');
        $wpdb->clearFaultInjection();
        $wpdb->query("DELETE FROM {$claims}");

        self::assertSame(['1', '0', null], array_map(static fn (object $r): ?string => $r->runs_validator_page === null ? null : (string) $r->runs_validator_page, self::rows()));
    }

    // ── the mail ────────────────────────────────────────────────────────

    public function testTheMailSaysWhatWasSentAndNotByWhom(): void
    {
        self::send();
        $id = (int) self::rows()[0]->id;
        FeedbackMailer::run($id);

        self::assertCount(1, $GLOBALS['__fb']['sent']);
        ['to' => $to, 'subject' => $subject, 'body' => $body, 'headers' => $headers] = $GLOBALS['__fb']['sent'][0];
        self::assertSame(self::TEAM, $to);
        self::assertSame('New feedback: The ugly', $subject);
        self::assertStringContainsString('Validator page: /v/some-validator', $body);
        self::assertStringContainsString('My words &lt;b&gt;here&lt;/b&gt;', $body);
        self::assertStringContainsString('Every time', $body);
        self::assertStringContainsString('Entry ' . $id, $body);
        self::assertStringContainsString('page=bcc-feedback', $body);
        foreach (['alice', (string) self::ALICE, 'www.example', 'me@example', 'safari'] as $not) {
            self::assertStringNotContainsString($not, $body . implode($headers), $not);
        }
        self::assertNotNull(self::rows()[0]->mailed_at);

        FeedbackMailer::run($id);
        self::assertCount(1, $GLOBALS['__fb']['sent'], 'once');
        self::assertTextNotLogged();
    }

    public function testAnAccountDeletedBeforeTheMailMeansNoMail(): void
    {
        global $wpdb;
        self::send();
        $id = (int) self::rows()[0]->id;
        (new FeedbackRepository())->deleteForMember(self::ALICE);
        FeedbackMailer::run($id);
        self::assertSame([], $GLOBALS['__fb']['sent']);

        self::send(2);
        $wpdb->delete($wpdb->users, ['ID' => self::ALICE]);
        FeedbackMailer::run((int) self::rows()[0]->id);
        self::runDaily();
        self::assertSame([], $GLOBALS['__fb']['sent'], 'also when the row is still there');
    }

    /** @return iterable<string, array{string}> */
    public static function waysToFail(): iterable
    {
        yield 'refused' => ['fails'];
        yield 'broken'  => ['throws'];
    }

    #[DataProvider('waysToFail')]
    public function testAFailedMailWaitsForTheDailyJob(string $how): void
    {
        self::send();
        $GLOBALS['__fb']['mail'] = $how;
        FeedbackMailer::run((int) self::rows()[0]->id);

        self::assertNull(self::rows()[0]->mailed_at);
        self::assertSame(self::TEXT, self::rows()[0]->message);
        self::assertTextNotLogged();

        $GLOBALS['__fb']['mail'] = 'works';
        self::runDaily();
        self::assertCount(1, $GLOBALS['__fb']['sent']);
        self::assertNotNull(self::rows()[0]->mailed_at);
    }

    public function testAJobThatIsNotQueuedKeepsTheThankYou(): void
    {
        $GLOBALS['__fb']['queue_away'] = true;

        self::assertSame(201, self::send()->status);
        self::assertStringContainsString('was not queued', (string) json_encode(Logger::$lines));
        self::assertTextNotLogged();
    }

    public function testTheDailyJobTakesTwentyOfTheLastThreeDays(): void
    {
        for ($n = 1; $n <= 23; $n++) {
            $GLOBALS['__fb']['used'] = [];
            self::send($n);
        }
        $rows = self::rows();
        self::set(['sent_at' => self::utc(3 * DAY_IN_SECONDS + 60)], (int) $rows[0]->id);
        self::set(['sent_at' => self::utc(3 * DAY_IN_SECONDS - 60)], (int) $rows[1]->id);
        self::runDaily();

        self::assertCount(20, $GLOBALS['__fb']['sent']);
        $rows = self::rows();
        self::assertNull($rows[0]->mailed_at);
        self::assertNotNull($rows[1]->mailed_at);
        self::assertNull($rows[22]->mailed_at);
    }

    public function testFiftyMailsInADay(): void
    {
        global $wpdb;
        $table = TableRegistry::feedback();
        $rows  = [];
        for ($n = 101; $n <= 150; $n++) {
            $rows[] = '(' . self::BOB . ", '" . self::key($n) . "', 'good', 'x', 'other', '" . self::utc(60) . "', '" . self::utc($n === 101 ? DAY_IN_SECONDS - 60 : 30) . "')";
        }
        $wpdb->query("INSERT INTO {$table} (user_id, client_key, kind, message, page_kind, sent_at, mailed_at) VALUES " . implode(',', $rows));
        self::send();
        $id = (int) self::rows()[50]->id;
        FeedbackMailer::run($id);
        self::assertSame([], $GLOBALS['__fb']['sent']);

        self::set(['mailed_at' => self::utc(DAY_IN_SECONDS + 60)], (int) self::rows()[0]->id);
        FeedbackMailer::run($id);
        self::assertCount(1, $GLOBALS['__fb']['sent']);
    }

    public function testWithoutAnAddressNothingIsSentOrQueued(): void
    {
        $GLOBALS['__bcc_test_options'][FeedbackMailer::ADDRESS_OPTION] = '';

        self::assertSame(201, self::send()->status);
        FeedbackMailer::run((int) self::rows()[0]->id);
        FeedbackMailer::runDaily();
        self::assertSame([], $GLOBALS['__fb']['jobs']);
        self::assertSame([], $GLOBALS['__fb']['sent']);
        self::assertNull(self::rows()[0]->mailed_at);
        self::assertSame([], Logger::$lines, 'no address is a choice, not a failure');
    }

    public function testTwoWorkersTakeOneMailOnce(): void
    {
        self::send();
        $id   = (int) self::rows()[0]->id;
        $repo = new FeedbackRepository();

        self::assertTrue($repo->takeForMail($id, '2026-01-01 00:00:00'));
        self::assertFalse($repo->takeForMail($id, '2026-01-01 00:00:01'));
        $repo->giveBackMail($id, '2026-01-01 00:00:01');
        self::assertNotNull(self::rows()[0]->mailed_at, 'only the worker that has it gives it back');
        $repo->giveBackMail($id, '2026-01-01 00:00:00');
        self::assertNull(self::rows()[0]->mailed_at);
    }

    // ── the staff page ──────────────────────────────────────────────────

    private static function page(): string
    {
        $GLOBALS['__bcc_test_caps'] = ['manage_options'];
        $_REQUEST = $_GET;
        ob_start();
        FeedbackPage::render();

        return (string) ob_get_clean();
    }

    /** @param array<string, string> $fields */
    private static function press(string $handler, string $action, ?int $id, array $fields = []): string
    {
        $GLOBALS['__fb']['user']    = self::STAFF;
        $GLOBALS['__bcc_test_caps'] = $GLOBALS['__bcc_test_caps'] ?: ['manage_options'];
        $_SERVER['REQUEST_METHOD']  = $_SERVER['REQUEST_METHOD'] ?? 'POST';
        $_POST = $fields + ['_wpnonce' => 'test-nonce-' . md5($action . ($id === null ? '' : '_' . $id)), 'feedback_id' => (string) $id];
        try {
            [FeedbackPage::class, $handler]();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        self::fail('every button ends in a redirect');
    }

    /** @return list<array{string, string|null, string|null}> */
    private static function audit(): array
    {
        global $wpdb;

        return array_map(
            static fn (object $r): array => [$r->action, $r->target_id === null ? null : (string) $r->target_id, $r->meta],
            $wpdb->get_results('SELECT action, target_id, meta FROM ' . TableRegistry::activity() . ' ORDER BY id')
        );
    }

    public function testStaffSeeWhatIsNotDoneAndFilterIt(): void
    {
        self::send(1);
        self::send(2, ['kind' => 'idea', 'message' => 'A wish', 'follow_up' => '', 'may_message' => false, 'context' => ['path' => '/u/somebody']]);
        $GLOBALS['__fb']['user'] = self::BOB;
        self::send(3, ['kind' => 'good', 'message' => 'Old and done', 'context' => ['path' => '/']]);
        $ids = array_map(static fn (object $r): int => (int) $r->id, self::rows());
        self::set(['done_at' => self::utc(0), 'done_by' => self::STAFF], $ids[2]);

        $html = self::page();
        self::assertSame(2, $GLOBALS['__fb']['total']);
        self::assertStringContainsString('My words &lt;b&gt;here&lt;/b&gt;', $html);
        self::assertStringNotContainsString('<b>here', $html);
        self::assertStringContainsString('<code>/v/some-validator</code>', $html);
        self::assertStringContainsString('@alice-handle', $html);
        self::assertStringContainsString('user_id=' . self::ALICE, $html);
        self::assertSame(1, substr_count($html, 'You may message them about this'));
        self::assertStringContainsString('A wish', $html);
        self::assertStringNotContainsString('somebody', $html);
        self::assertStringNotContainsString('Old and done', $html);
        self::assertLessThan(strpos($html, 'My words'), strpos($html, 'A wish'), 'newest first');
        self::assertSame([[self::ALICE]], $GLOBALS['__fb']['users_read'], 'all members of a page in one read');
        self::assertMatchesRegularExpression('~>Not done <span class="count">\(2\)~', $html);
        self::assertMatchesRegularExpression('~>Done <span class="count">\(1\)~', $html);
        self::assertMatchesRegularExpression('~>All <span class="count">\(3\)~', $html);
        self::assertMatchesRegularExpression('~>The good <span class="count">\(0\)~', $html);
        self::assertMatchesRegularExpression('~>The wish list <span class="count">\(1\)~', $html);

        $_GET = ['feedback_state' => 'all', 'feedback_kind' => 'good'];
        $html = self::page();
        self::assertSame(1, $GLOBALS['__fb']['total']);
        self::assertStringContainsString('Old and done', $html);
        self::assertStringContainsString('Open again', $html);
        self::assertMatchesRegularExpression('~>Not done <span class="count">\(0\)~', $html);

        $_GET = ['feedback_state' => 'done'];
        self::page();
        self::assertSame(1, $GLOBALS['__fb']['total']);
    }

    public function testTwentyToAPage(): void
    {
        for ($n = 1; $n <= 21; $n++) {
            $GLOBALS['__fb']['used'] = [];
            self::send($n, ['message' => "Number {$n}."]);
        }
        $html = self::page();
        self::assertStringContainsString('Number 2.', $html);
        self::assertStringNotContainsString('Number 1.', $html);

        $_GET = ['paged' => '2'];
        $html = self::page();
        self::assertStringContainsString('Number 1.', $html);
        self::assertStringNotContainsString('Number 2.', $html);
    }

    public function testPagesWithTheMostComplaintsComeFirst(): void
    {
        $n = 0;
        foreach ([['good', '/'], ['good', '/'], ['idea', '/'], ['bad', '/disputes/5'], ['ugly', '/disputes/6'], ['bad', '/v/one']] as [$kind, $path]) {
            $GLOBALS['__fb']['used'] = [];
            self::send(++$n, ['kind' => $kind, 'context' => ['path' => $path]]);
        }
        $html  = self::page();
        $table = substr($html, (int) strpos($html, '<h2>By page</h2>'));

        self::assertSame(1, preg_match_all('~<th scope="row">Disputes</th><td>0</td><td>1</td><td>1</td><td>0</td><td>2</td>~', $table));
        self::assertSame(1, preg_match_all('~<th scope="row">Home</th><td>2</td><td>0</td><td>0</td><td>1</td><td>3</td>~', $table));
        preg_match_all('~<th scope="row">([^<]+)~', $table, $order);
        self::assertSame(['Disputes', 'Validator page', 'Home'], $order[1]);
    }

    public function testTheButtonsMarkOpenAndDeleteAndLeaveOnlyANumberInTheAuditLog(): void
    {
        self::send();
        $id   = (int) self::rows()[0]->id;
        $view = ['feedback_kind' => 'ugly', 'feedback_state' => 'all', 'paged' => '2'];

        $to = self::press('handleDone', FeedbackPage::DO_DONE, $id, $view);
        self::assertStringContainsString('page=bcc-feedback&feedback_kind=ugly&feedback_state=all&paged=2&bcc_feedback=done', $to);
        self::assertNotNull(self::rows()[0]->done_at);
        self::assertSame((string) self::STAFF, (string) self::rows()[0]->done_by);
        self::set(['done_at' => '2026-01-01 00:00:00'], $id);
        self::assertStringContainsString('bcc_feedback=nothing', self::press('handleDone', FeedbackPage::DO_DONE, $id));
        self::assertSame('2026-01-01 00:00:00', self::rows()[0]->done_at, 'the first one stays');

        self::assertStringContainsString('bcc_feedback=reopened', self::press('handleReopen', FeedbackPage::DO_REOPEN, $id));
        self::assertNull(self::rows()[0]->done_at);
        self::assertNull(self::rows()[0]->done_by);
        self::assertStringContainsString('bcc_feedback=nothing', self::press('handleReopen', FeedbackPage::DO_REOPEN, $id));

        self::assertStringContainsString('bcc_feedback=deleted', self::press('handleDelete', FeedbackPage::DO_DELETE, $id));
        self::assertSame([], self::rows());
        self::assertStringContainsString('bcc_feedback=nothing', self::press('handleDelete', FeedbackPage::DO_DELETE, $id));

        $names = array_column(self::audit(), 0);
        self::assertSame(['admin_feedback_done', 'admin_feedback_reopened', 'admin_feedback_deleted'], $names);
        self::assertSame([(string) $id], array_values(array_unique(array_column(self::audit(), 1))));
        self::assertTextNotLogged();
    }

    public function testNoButtonWorksWithoutTheRightTheFormAndItsMark(): void
    {
        self::send();
        $id = (int) self::rows()[0]->id;
        foreach ([
            ['handleDone', FeedbackPage::DO_DONE, $id],
            ['handleReopen', FeedbackPage::DO_REOPEN, $id],
            ['handleDelete', FeedbackPage::DO_DELETE, $id],
            ['handleAddress', FeedbackPage::DO_ADDRESS, null],
        ] as [$handler, $action, $entry]) {
            $GLOBALS['__bcc_test_caps'] = ['edit_posts'];
            self::assertStringStartsWith('refused', self::press($handler, $action, $entry), $handler);
            $GLOBALS['__bcc_test_caps'] = ['manage_options'];
            $_SERVER['REQUEST_METHOD']  = 'GET';
            self::assertStringStartsWith('refused', self::press($handler, $action, $entry), $handler);
            $_SERVER['REQUEST_METHOD'] = 'POST';
            self::assertSame('refused: nonce', self::press($handler, 'something else', $entry), $handler);
        }
        self::assertCount(1, self::rows());
        self::assertNull(self::rows()[0]->done_at);
        self::assertSame(self::TEAM, FeedbackMailer::address());
        self::assertSame([], self::audit());

        $GLOBALS['__bcc_test_caps'] = [];
        ob_start();
        FeedbackPage::render();
        self::assertSame('', (string) ob_get_clean());
    }

    public function testTheAddressIsSetAndRemovedAndNeverLogged(): void
    {
        self::assertStringContainsString('address_wrong', self::press('handleAddress', FeedbackPage::DO_ADDRESS, null, ['feedback_address' => 'no address']));
        self::assertSame(self::TEAM, FeedbackMailer::address());
        self::assertStringContainsString('address_saved', self::press('handleAddress', FeedbackPage::DO_ADDRESS, null, ['feedback_address' => ' new@example.test ']));
        self::assertSame('new@example.test', FeedbackMailer::address());
        self::assertStringContainsString('value="new@example.test"', self::page());
        self::assertStringNotContainsString('No address is set', self::page());
        self::assertStringContainsString('address_removed', self::press('handleAddress', FeedbackPage::DO_ADDRESS, null, ['feedback_address' => '']));
        self::assertSame('', FeedbackMailer::address());
        self::assertStringContainsString('No address is set, so no email is sent.', self::page());

        self::assertSame(['admin_feedback_address_saved', 'admin_feedback_address_removed'], array_column(self::audit(), 0));
        self::assertTextNotLogged();
    }

    public function testAListThatCannotBeReadSaysSo(): void
    {
        global $wpdb;
        self::send();
        $wpdb->failQueriesMatching = '/FROM \S*bcc_feedback/';
        $html = self::page();
        $wpdb->clearFaultInjection();

        self::assertStringContainsString('The feedback could not be read.', $html);
        self::assertStringNotContainsString('No feedback here.', $html);
    }

    public function testDeleteAsksFirst(): void
    {
        self::send();

        self::assertMatchesRegularExpression(
            '~<form[^>]*onsubmit="return confirm\([^>]*Delete this message for good\?[^>]*>\s*<input[^>]*value="bcc_feedback_delete"~',
            self::page()
        );
        self::assertSame(1, substr_count(self::page(), 'onsubmit='), 'the other buttons do not ask');
    }
}
