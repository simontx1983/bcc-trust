<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\Log\Logger;
use BCC\Trust\Core\Database\TableRegistry;
use BCC\Trust\Core\REST\RemovalRequestEndpoint;
use BCC\Trust\Core\Repositories\RemovalRequestRepository;
use BCC\Trust\Core\Security\TurnstileVerifier;
use BCC\Trust\Core\Services\RemovalRequestMailer;
use BCC\Trust\Core\Services\RemovalRequestService;
use BCC\Trust\Core\Support\Encryption;
use BCC\Trust\Core\Support\RemovalRequestSettings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A removal request on a real database, from the route to the confirmation:
 * it is saved whatever the bot check and the mail do, and what was typed
 * stands nowhere in plain text.
 */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
#[CoversClass(RemovalRequestEndpoint::class)]
#[CoversClass(RemovalRequestService::class)]
#[CoversClass(RemovalRequestMailer::class)]
#[CoversClass(RemovalRequestRepository::class)]
#[CoversClass(RemovalRequestSettings::class)]
final class RemovalRequestIntegrationTest extends TestCase
{
    private const SENT = [
        'kind'          => 'intimate_picture',
        'place'         => 'https://bcc.test/u/somebody, the second picture',
        'words'         => "My words,\nwith <b>signs</b> & ßäö 🔧",
        'contact'       => 'Person@example.test',
        'name'          => 'Typed Name',
        'good_faith'    => true,
        'client_key'    => '3F0C6F0E-7a51-4c52-9a52-0d6a6c0f1a11',
        'captcha_token' => 'token-of-the-widget',
    ];

    protected function setUp(): void
    {
        require_once __DIR__ . '/removal-request-stubs.php';
        define('BCC_ENCRYPTION_KEY', 'a key for this test');
        define('BCC_TURNSTILE_SITE_KEY', 'site');
        define('BCC_TURNSTILE_SECRET_KEY', 'secret');
        define('BCC_FRONTEND_ORIGIN', 'https://app.bcc.test');
        define('BCC_REQUEST_PEOPLE', '3,4');
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query('DELETE FROM ' . TableRegistry::removalRequests());
        $GLOBALS['__rr'] = ['used' => [], 'asked' => [], 'jobs' => [], 'mail' => true, 'sent' => []];
        self::botCheckSays(true);
        $GLOBALS['__bcc_test_options'][RemovalRequestSettings::OPTION] = '1';
        Logger::reset();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->clearFaultInjection();
        $wpdb->query('DELETE FROM ' . TableRegistry::removalRequests());
        unset($GLOBALS['__bcc_test_options'][RemovalRequestSettings::OPTION]);
    }

    private static function botCheckSays(bool $success, string $action = TurnstileVerifier::ACTION_REMOVAL_REQUEST, int $status = 200): void
    {
        $GLOBALS['__rr']['reply'] = ['code' => $status, 'body' => json_encode(['success' => $success, 'action' => $action, 'hostname' => 'app.bcc.test', 'error-codes' => []])];
    }

    /** @param array<string, mixed> $change */
    private static function send(array $change = []): \WP_REST_Response
    {
        return RemovalRequestEndpoint::create(new \WP_REST_Request($change + self::SENT));
    }

    /** @return list<array<string, string|null>> */
    private static function rows(): array
    {
        global $wpdb;

        return array_map(static fn (object $row): array => (array) $row, $wpdb->get_results('SELECT * FROM ' . TableRegistry::removalRequests() . ' ORDER BY id'));
    }

    /** What the background jobs do, once each. */
    private static function runJobs(): void
    {
        [$jobs, $GLOBALS['__rr']['jobs']] = [$GLOBALS['__rr']['jobs'], []];
        foreach ($jobs as [$hook, $args]) {
            self::assertSame(RemovalRequestMailer::HOOK, $hook);
            RemovalRequestMailer::run(...$args);
        }
    }

    private static function logged(): string
    {
        return (string) json_encode(Logger::$lines, JSON_UNESCAPED_UNICODE);
    }

    // ── saving ───────────────────────────────────────────────────────

    public function testARequestIsSavedAndAnswersItsNumberOnly(): void
    {
        $answer = self::send();

        self::assertSame(201, $answer->status);
        self::assertSame('no-store', $answer->headers['Cache-Control']);
        $row = self::rows()[0];
        self::assertSame(['number' => $row['number']], $answer->data['data']);
        self::assertMatchesRegularExpression('/^[2-9A-HJKMNP-Z]{4}-[2-9A-HJKMNP-Z]{4}$/', (string) $row['number']);
        self::assertSame(['intimate_picture', '1', '1', null], [$row['kind'], $row['good_faith'], $row['checked'], $row['mailed_at']]);
        self::assertSame(
            ['place' => self::SENT['place'], 'words' => self::SENT['words'], 'contact' => self::SENT['contact'], 'name' => self::SENT['name']],
            json_decode(Encryption::decrypt((string) $row['details']), true)
        );
    }

    public function testNothingTypedStandsInPlainTextAnywhere(): void
    {
        self::send();
        self::runJobs();

        $kept = (string) json_encode([self::rows(), $GLOBALS['__rr']['asked'], $GLOBALS['__rr']['jobs'], $GLOBALS['__rr']['used']], JSON_UNESCAPED_UNICODE) . self::logged();
        foreach (['somebody', 'My words', 'example.test', 'Typed Name'] as $part) {
            self::assertStringNotContainsStringIgnoringCase($part, $kept);
        }
    }

    public function testOnlyThePlaceIsNeeded(): void
    {
        $bare = array_fill_keys(['words', 'contact', 'name', 'good_faith', 'client_key', 'captcha_token'], null);

        self::assertSame(201, self::send($bare)->status);
        self::assertSame(201, self::send(['client_key' => 'not one', 'kind' => 'child_abuse'] + $bare)->status);
        self::assertSame(['0', '0'], array_column(self::rows(), 'good_faith'));
        self::assertSame(['0', '0'], array_column(self::rows(), 'checked'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unusable(): iterable
    {
        yield 'no place'          => [['place' => " \n"]];
        yield 'a place as a list' => [['place' => ['x']]];
        yield 'an unknown kind'   => [['kind' => 'other']];
        yield 'no kind'           => [['kind' => null]];
        yield 'too long'          => [['place' => str_repeat('é', 2001)]];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('unusable')]
    public function testWhatNobodyCouldActOnIsRefused(array $change): void
    {
        $answer = self::send($change);

        self::assertSame([400, 'bcc_invalid_request'], [$answer->status, $answer->data['error']['code']]);
        self::assertSame([], self::rows());
    }

    public function testTheLongestTextsFit(): void
    {
        self::assertSame(201, self::send(['place' => str_repeat('é', 2000), 'words' => str_repeat('🔧', 2000), 'name' => str_repeat('ß', 200)])->status);
        self::assertSame(2000, mb_strlen((string) json_decode(Encryption::decrypt((string) self::rows()[0]['details']), true)['words']));
    }

    public function testTheSameRequestSentAgainStaysOneWithItsNumber(): void
    {
        $first = self::send()->data['data'];
        $again = self::send(['place' => 'somewhere else', 'client_key' => strtolower(self::SENT['client_key'])]);

        self::assertSame([201, $first], [$again->status, $again->data['data']]);
        self::assertCount(1, self::rows());
        self::assertCount(1, $GLOBALS['__rr']['jobs']);
    }

    public function testNoNumberOfRequestsIsTooMany(): void
    {
        for ($i = 0; $i < 30; $i++) {
            self::assertSame(201, self::send(['client_key' => null])->status);
        }
        self::assertCount(30, array_unique(array_column(self::rows(), 'number')));
    }

    /** @return iterable<string, array{string}> */
    public static function notOn(): iterable
    {
        yield 'never set' => [''];
        yield 'off'       => ['0'];
        yield 'a word'    => ['off'];
    }

    #[DataProvider('notOn')]
    public function testSwitchedOffTheFormIsNotThere(string $value): void
    {
        $GLOBALS['__bcc_test_options'][RemovalRequestSettings::OPTION] = $value;

        self::assertSame(404, self::send()->status);
        self::assertSame([], self::rows());
    }

    public function testWhileNobodyIsNamedToAnswerTheFormIsNotThere(): void
    {
        $GLOBALS['__rr']['admins'] = [5];

        self::assertSame(404, self::send()->status);
        self::assertSame([], self::rows());
    }

    public function testARequestThatWasNotSavedSaysSo(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = '/INSERT INTO \S*bcc_removal_requests/';

        self::assertSame(503, self::send()->status);
        self::assertSame([], $GLOBALS['__rr']['jobs']);
        self::assertStringContainsString('was not saved', self::logged());
    }

    // ── the bot check ────────────────────────────────────────────────

    /** @return iterable<string, array{bool, string, int, string|null, int}> */
    public static function verdicts(): iterable
    {
        yield 'passed'                    => [true, 'removal-request', 200, '1', 1];
        yield 'failed'                    => [false, 'removal-request', 200, '0', 0];
        yield 'solved at the sign-in'     => [true, 'login', 200, '0', 0];
        yield 'the check is out of order' => [true, 'removal-request', 500, null, 1];
    }

    #[DataProvider('verdicts')]
    public function testTheBotCheckSortsAndRefusesNobody(bool $success, string $action, int $status, ?string $checked, int $mails): void
    {
        self::botCheckSays($success, $action, $status);

        self::assertSame(201, self::send()->status);
        self::assertSame($checked, self::rows()[0]['checked']);
        self::assertCount($mails, $GLOBALS['__rr']['jobs']);
        self::assertSame([['secret' => 'secret', 'response' => 'token-of-the-widget', 'saved' => 1]], $GLOBALS['__rr']['asked'], 'asked after saving, and without an IP address');
    }

    public function testAboveTheLimitOfChecksARequestIsSavedWithoutOne(): void
    {
        $GLOBALS['__rr']['used']['removal_check:all'] = RemovalRequestService::CHECKS_PER_MINUTE - 1;

        self::send(['client_key' => null, 'captcha_token' => '']);
        self::send(['client_key' => null]);
        $last = self::send(['client_key' => null]);

        self::assertSame(['0', '1', null], array_column(self::rows(), 'checked'), 'without a token nobody is asked, so it costs no check');
        self::assertCount(1, $GLOBALS['__rr']['asked']);
        self::assertSame([201, ['number' => self::rows()[2]['number']]], [$last->status, $last->data['data']]);
    }

    // ── the confirmation ─────────────────────────────────────────────

    public function testTheConfirmationHoldsTheNumberAndNothingTyped(): void
    {
        self::send();
        $job = $GLOBALS['__rr']['jobs'][0];
        self::runJobs();
        RemovalRequestMailer::run(...$job[1]);

        self::assertCount(1, $GLOBALS['__rr']['sent'], 'once');
        $mail = $GLOBALS['__rr']['sent'][0];
        self::assertSame(self::SENT['contact'], $mail['to']);
        self::assertStringContainsString((string) self::rows()[0]['number'], $mail['body']);
        foreach (['bcc.test', 'My words', 'Typed Name', 'picture'] as $part) {
            self::assertStringNotContainsStringIgnoringCase($part, $mail['subject'] . $mail['body']);
        }
        self::assertNotNull(self::rows()[0]['mailed_at']);
    }

    public function testOfTwoWorkersOneSendsTheMail(): void
    {
        self::send();
        $id         = (int) self::rows()[0]['id'];
        $repository = new RemovalRequestRepository();

        self::assertNotNull($repository->findToConfirm($id));
        self::assertTrue($repository->takeForMail($id, '2027-01-01 10:00:00'));
        self::assertFalse($repository->takeForMail($id, '2027-01-01 10:00:01'));
        self::assertNull($repository->findToConfirm($id));
        $repository->giveBackMail($id, '2027-01-01 10:00:01');
        self::assertSame('2027-01-01 10:00:00', self::rows()[0]['mailed_at'], 'only the worker that took it gives it back');
    }

    public function testARowThatCannotBeDecryptedSendsNothing(): void
    {
        global $wpdb;
        self::send();
        $wpdb->query('UPDATE ' . TableRegistry::removalRequests() . " SET details = 'x'");
        self::runJobs();

        self::assertSame([], $GLOBALS['__rr']['sent']);
    }

    public function testAPhoneNumberGetsNoMail(): void
    {
        self::assertSame(201, self::send(['contact' => '+1 555 0100'])->status);
        self::assertSame([], $GLOBALS['__rr']['jobs']);
    }

    public function testAMailThatFailedIsNotMarkedAsSent(): void
    {
        $GLOBALS['__rr']['mail'] = false;
        self::send();
        self::runJobs();

        self::assertNull(self::rows()[0]['mailed_at']);
    }

    public function testOneAddressGetsThreeMailsADayAndEveryRequestIsKept(): void
    {
        for ($i = 0; $i < 5; $i++) {
            self::send(['client_key' => null, 'contact' => $i % 2 === 0 ? 'person@example.test' : 'PERSON@example.test']);
        }
        self::runJobs();

        self::assertCount(5, self::rows());
        self::assertCount(RemovalRequestMailer::PER_ADDRESS, $GLOBALS['__rr']['sent']);
    }

    public function testAllTogetherGetAHundredMailsADay(): void
    {
        $GLOBALS['__rr']['used']['removal_mail:all'] = RemovalRequestMailer::PER_DAY - 1;
        self::send(['client_key' => null, 'contact' => 'a@example.test']);
        self::send(['client_key' => null, 'contact' => 'b@example.test']);
        self::runJobs();

        self::assertCount(1, $GLOBALS['__rr']['sent']);
        self::assertCount(2, self::rows());
    }
}
