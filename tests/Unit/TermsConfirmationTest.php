<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Core\REST\Auth\AuthSupport;
use BCC\Trust\Core\REST\MyTermsConfirmationEndpoint;
use BCC\Trust\Core\Security\SuspendedWriteGate;
use BCC\Trust\Core\Security\TermsConfirmationGate;
use BCC\Trust\Core\Services\AccountRecoveryService;
use BCC\Trust\Core\Services\TermsConfirmation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A member's "I'm 18 or older, and I agree to the Terms": the record, who is
 * asked for it, what waits until they answer, and who may write it.
 *
 * The sign-ups themselves: {@see SignUpAsksForTheBoxTest}.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TermsConfirmationTest extends TestCase
{
    private const MEMBER = 41;
    private const KEY    = '_bcc_terms_confirmation';
    private const TERMS  = TermsConfirmation::TERMS_VERSIONS[0];
    private const YES    = [
        'age_and_terms_confirmed' => true,
        'terms_version'           => self::TERMS,
        'privacy_version'         => TermsConfirmation::PRIVACY_VERSIONS[0],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/terms-confirmation-stubs.php';
        require_once __DIR__ . '/../Stubs/account-prehijack-stubs.php';
        $GLOBALS['__bcc_ph']   = ['users' => [], 'meta' => [], 'options' => [], 'locks' => []];
        $GLOBALS['__bcc_susp'] = [];
        $GLOBALS['__bcc_tc']   = [
            'db'      => [self::MEMBER => ['nickname' => ['m']]],
            'memo'    => [],
            'filters' => [],
            'user'    => self::MEMBER,
        ];
        TermsConfirmation::register();
    }

    private static function turnOn(string ...$options): void
    {
        foreach ($options as $option) {
            $GLOBALS['__bcc_ph']['options'][$option] = '1';
        }
    }

    /** @return list<mixed> */
    private static function saved(int $userId = self::MEMBER): array
    {
        $entries = $GLOBALS['__bcc_tc']['db'][$userId][self::KEY] ?? [];
        self::assertLessThanOrEqual(1, count($entries), 'one entry per member');

        return json_decode($entries[0] ?? '[]', true);
    }

    /** A record as another request, or an earlier day, left it in the table. */
    private static function given(string $termsVersion, string $at = '2026-01-02T03:04:05Z'): void
    {
        $GLOBALS['__bcc_tc']['db'][self::MEMBER][self::KEY] = [json_encode([...self::saved(), [
            'age_18_or_older' => true,
            'terms_version'   => $termsVersion,
            'privacy_version' => '2026-01-01',
            'confirmed_at'    => $at,
        ]])];
        $GLOBALS['__bcc_tc']['memo'] = [];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, array<string, mixed>}
     */
    private static function answer(array $body = self::YES): array
    {
        $response = (new MyTermsConfirmationEndpoint())->confirm(new \WP_REST_Request($body));
        $data     = $response->get_data();
        self::assertIsArray($data);

        return [$response->get_status(), $data];
    }

    /** @return array{int, string, string}|null status, code, reason */
    private static function write(string $method = 'POST', string $route = '/bcc/v1/posts'): ?array
    {
        $response = TermsConfirmationGate::decide($method, $route, self::MEMBER);
        if ($response === null) {
            return null;
        }
        $error = ((array) $response->get_data())['error'];

        return [$response->get_status(), $error['code'], $error['data']['reason_code'] ?? ''];
    }

    private const HELD = [403, 'bcc_forbidden', 'terms_pending'];

    // ── the switches ─────────────────────────────────────────────────────

    public function testEverythingIsOffUntilItIsTurnedOn(): void
    {
        self::assertFalse(TermsConfirmation::isSaving());
        self::assertFalse(TermsConfirmation::isRequired());
        self::assertFalse(TermsConfirmation::isPending(self::MEMBER));
        self::assertSame([], AuthSupport::termsPendingFlag(self::MEMBER));
        self::assertNull(self::write());
        self::assertSame(404, self::answer()[0]);
        self::assertSame([], self::saved());
        self::assertSame([], $GLOBALS['__bcc_tc']['memo'], 'and no record is even looked up');
    }

    /** @return array<string, array{mixed}> */
    public static function notOn(): array
    {
        return ['0' => ['0'], 'off' => ['off'], 'false' => ['false'], 'yes' => ['yes'], 'two' => [2], 'a list' => [['1']]];
    }

    #[DataProvider('notOn')]
    public function testOnlyWhatWordPressStoresForOnIsOn(mixed $value): void
    {
        foreach ([TermsConfirmation::OPTION_SAVE, TermsConfirmation::OPTION_REQUIRE, TermsConfirmation::OPTION_ASK] as $option) {
            $GLOBALS['__bcc_ph']['options'][$option] = $value;
        }

        self::assertFalse(TermsConfirmation::isSaving());
        self::assertFalse(TermsConfirmation::isRequired());
        self::assertFalse(TermsConfirmation::isAsking());
    }

    public function testRequiringOrAskingSavesAsWell(): void
    {
        self::turnOn(TermsConfirmation::OPTION_REQUIRE);
        self::assertTrue(TermsConfirmation::isSaving());

        $GLOBALS['__bcc_ph']['options'] = [TermsConfirmation::OPTION_ASK => '1'];
        self::assertTrue(TermsConfirmation::isSaving());
        self::assertFalse(TermsConfirmation::isRequired());
    }

    public function testAMemberIsNotAskedWhileAnswersAreOnlySaved(): void
    {
        self::turnOn(TermsConfirmation::OPTION_SAVE, TermsConfirmation::OPTION_REQUIRE);

        self::assertSame([], AuthSupport::termsPendingFlag(self::MEMBER));
        self::assertNull(self::write());
    }

    // ── the answer ───────────────────────────────────────────────────────

    public function testAnAnswerSavesExactlyFourValuesAndTheTimeIsTheServers(): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);
        $before = gmdate('Y-m-d\TH:i:s\Z');

        $answer = self::answer(self::YES + ['confirmed_at' => '2001-01-01T00:00:00Z', 'birth_date' => '1990-01-01']);

        self::assertSame(200, $answer[0]);
        self::assertSame(['ok' => true], $answer[1]['data']);
        self::assertCount(1, self::saved());
        $record = self::saved()[0];
        self::assertSame(['age_18_or_older', 'terms_version', 'privacy_version', 'confirmed_at'], array_keys($record));
        self::assertTrue($record['age_18_or_older']);
        self::assertSame(self::TERMS, $record['terms_version']);
        self::assertSame(self::YES['privacy_version'], $record['privacy_version']);
        self::assertGreaterThanOrEqual($before, $record['confirmed_at']);
        self::assertLessThanOrEqual(gmdate('Y-m-d\TH:i:s\Z'), $record['confirmed_at']);
        self::assertSame([], $GLOBALS['__bcc_ph']['audit_log'] ?? [], 'no second copy in a log');
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function noTick(): array
    {
        $p = TermsConfirmation::PARAM;

        return [
            'missing'      => [[]],
            'false'        => [[$p => false]],
            'null'         => [[$p => null]],
            'empty'        => [[$p => '']],
            'text "true"'  => [[$p => 'true']],
            'text "false"' => [[$p => 'false']],
            'text "1"'     => [[$p => '1']],
            'number 1'     => [[$p => 1]],
            'a list'       => [[$p => [true]]],
            'another name' => [['age_confirmed' => true]],
        ];
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function anotherText(): array
    {
        return [
            'no versions'          => [['terms_version' => null, 'privacy_version' => null]],
            'an older Terms'       => [['terms_version' => '2026-01-01']],
            'an invented Terms'    => [['terms_version' => '2099-01-01']],
            'an invented Privacy'  => [['privacy_version' => '2099-01-01']],
            'a list'               => [['terms_version' => TermsConfirmation::TERMS_VERSIONS]],
            'empty'                => [['privacy_version' => '']],
        ];
    }

    /** @param array<string, mixed> $shown */
    #[DataProvider('anotherText')]
    public function testAYesToATextWeDoNotKnowIsRefusedAndNotSaved(array $shown): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);

        [$status, $data] = self::answer($shown + self::YES);

        self::assertSame(409, $status);
        self::assertSame('bcc_terms_changed', $data['error']['code']);
        self::assertSame('Our Terms have changed. Please reload the page.', $data['error']['message']);
        self::assertSame([], self::saved());
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('noTick')]
    public function testAnythingButTrueIsNoAnswer(array $body): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);

        [$status, $data] = self::answer($body + array_diff_key(self::YES, [TermsConfirmation::PARAM => 1]));

        self::assertSame(400, $status);
        self::assertSame('bcc_age_not_confirmed', $data['error']['code']);
        self::assertSame("Please confirm that you're 18 or older and agree to the Terms.", $data['error']['message']);
        self::assertSame([], self::saved());
        self::assertSame(self::HELD, self::write());
    }

    public function testAYesToTermsFromBeforeTheQuestionDoesNotAnswerIt(): void
    {
        $request = new \WP_REST_Request(self::YES);

        self::assertNotNull(TermsConfirmation::shownIn($request), 'good for a sign-up');
        self::assertNotNull(TermsConfirmation::shownIn($request, self::TERMS));
        self::assertNull(TermsConfirmation::shownIn($request, '2099-01-01'));
    }

    public function testASignedOutCallerCannotAnswer(): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);
        $GLOBALS['__bcc_tc']['user'] = 0;

        self::assertSame(401, self::answer()[0]);
    }

    public function testTheAnswerHasThePerAccountLimit(): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);
        $GLOBALS['__bcc_ph']['throttle_deny'] = true;

        self::assertSame(429, self::answer()[0]);
        self::assertSame(['me_write:' . self::MEMBER], $GLOBALS['__bcc_ph']['throttle_keys']);
        self::assertSame([], self::saved());
    }

    public function testAnsweringAgainKeepsTheFirstTime(): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);
        self::given(self::TERMS, '2026-12-31T00:00:00Z');
        $first = self::saved();

        self::assertSame(200, self::answer()[0]);

        self::assertSame($first, self::saved());
    }

    /** The other tab saves while this one waits for the lock, after this request already read "no answer". */
    public function testTwoTabsAtOnceLeaveOneRecord(): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);
        self::assertTrue(TermsConfirmation::isPending(self::MEMBER));
        $GLOBALS['__bcc_ph']['on_acquire'] = static function (): void {
            $memo = $GLOBALS['__bcc_tc']['memo'];
            self::given(self::TERMS, '2026-12-31T00:00:00Z');
            $GLOBALS['__bcc_tc']['memo'] = $memo; // another process: this one's copy is old
            unset($GLOBALS['__bcc_ph']['on_acquire']);
        };

        self::assertSame(200, self::answer()[0]);

        self::assertCount(1, self::saved());
        self::assertSame('2026-12-31T00:00:00Z', self::saved()[0]['confirmed_at']);
        $lock = 'bcc_terms_confirmation_' . self::MEMBER;
        self::assertSame(['acquire:' . $lock, 'release:' . $lock], $GLOBALS['__bcc_ph']['locks']);
    }

    /** @return array<string, array{string}> */
    public static function cannotSave(): array
    {
        return ['lock busy' => ['lock'], 'record unreadable' => ['read'], 'write fails' => ['add']];
    }

    #[DataProvider('cannotSave')]
    public function testAnAnswerThatCouldNotBeSavedSaysTryAgain(string $what): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);
        match ($what) {
            'lock' => $GLOBALS['__bcc_ph']['lock_deny'] = true,
            'read' => $GLOBALS['__bcc_tc']['fail_read'] = true,
            'add'  => $GLOBALS['__bcc_tc']['fail_add'] = true,
        };

        [$status, $data] = self::answer();

        self::assertSame(503, $status);
        self::assertSame('bcc_unavailable', $data['error']['code']);
        self::assertSame([], self::saved());

        $GLOBALS['__bcc_ph']['lock_deny'] = $GLOBALS['__bcc_tc']['fail_read'] = $GLOBALS['__bcc_tc']['fail_add'] = false;
        self::assertSame(200, self::answer()[0], 'the next try works');
    }

    // ── who is asked ─────────────────────────────────────────────────────

    public function testAMemberWithoutAnAnswerIsAskedOnceAndThenWritesAtOnce(): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);

        self::assertSame(['terms_pending' => true], AuthSupport::termsPendingFlag(self::MEMBER));
        self::assertSame(self::HELD, self::write());

        self::assertSame(200, self::answer()[0]);

        self::assertSame([], AuthSupport::termsPendingFlag(self::MEMBER));
        self::assertNull(self::write());
    }

    public function testAnOlderYesIsAskedAgainAndTheOlderOneStays(): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);
        self::given('2026-01-01');
        self::assertTrue(TermsConfirmation::isPending(self::MEMBER));

        self::assertSame(200, self::answer()[0]);

        self::assertSame(['2026-01-01', self::TERMS], array_column(self::saved(), 'terms_version'));
        self::assertFalse(TermsConfirmation::isPending(self::MEMBER));
    }

    public function testAMemberWithManyEarlierAnswersCanStillAnswer(): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);
        $earlier = ['2026-01-01', '2026-02-01', '2026-03-01', '2026-04-01', '2026-05-01', '2026-06-01', '2026-07-01'];
        foreach ($earlier as $version) {
            self::given($version);
        }
        self::assertSame(self::HELD, self::write());

        self::assertSame(200, self::answer()[0]);

        self::assertSame([...$earlier, self::TERMS], array_column(self::saved(), 'terms_version'));
        self::assertNull(self::write());
    }

    public function testADamagedEntryIsNoAnswerAndCanBeAnswered(): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);
        foreach (['not json', '7', 'null'] as $damaged) {
            $GLOBALS['__bcc_tc']['db'][self::MEMBER][self::KEY] = [$damaged];
            $GLOBALS['__bcc_tc']['memo'] = [];
            self::assertTrue(TermsConfirmation::isPending(self::MEMBER), $damaged);

            self::assertSame(200, self::answer()[0], $damaged);

            self::assertCount(1, self::saved(), $damaged);
        }
    }

    public function testOnlyAVersionThatNeedsANewYesAsksAgain(): void
    {
        $yes = static fn (string $terms, string $privacy = '2027-02-01'): array => [
            ['age_18_or_older' => true, 'terms_version' => $terms, 'privacy_version' => $privacy, 'confirmed_at' => 'x'],
        ];

        self::assertFalse(TermsConfirmation::coversTerms($yes('2027-02-01'), '2027-03-01'), 'a new yes is needed since March');
        self::assertTrue(TermsConfirmation::coversTerms($yes('2027-03-01'), '2027-03-01'));
        self::assertTrue(TermsConfirmation::coversTerms($yes('2027-04-01'), '2027-03-01'), 'agreed to a later version');
        self::assertTrue(TermsConfirmation::coversTerms($yes('2027-03-01', '2020-01-01'), '2027-03-01'), 'the Privacy version alone asks nobody');
        self::assertTrue(TermsConfirmation::coversTerms([...$yes('2026-01-01'), ...$yes('2027-03-01')], '2027-03-01'), 'any of the entries');
    }

    public function testTheVersionsAreDatesAndTheNewestTermsAnswerTheQuestion(): void
    {
        $since = TermsConfirmation::TERMS_NEW_YES_SINCE;
        foreach ([...TermsConfirmation::TERMS_VERSIONS, ...TermsConfirmation::PRIVACY_VERSIONS, $since] as $date) {
            $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            self::assertInstanceOf(\DateTimeImmutable::class, $read);
            self::assertSame($date, $read->format('Y-m-d'));
        }
        self::assertContains($since, TermsConfirmation::TERMS_VERSIONS, 'else the question could not be answered');
    }

    /** @return array<string, array{mixed}> */
    public static function notARecord(): array
    {
        $v = ['terms_version' => '2099-01-01'];

        return [
            'text'            => ['1'],
            'empty'           => [[]],
            'no age'          => [$v],
            'age as text'     => [$v + ['age_18_or_older' => '1']],
            'no version'      => [['age_18_or_older' => true]],
            'version no text' => [['age_18_or_older' => true, 'terms_version' => 20990101]],
        ];
    }

    #[DataProvider('notARecord')]
    public function testAnIncompleteEntryIsNotAYes(mixed $entry): void
    {
        self::assertFalse(TermsConfirmation::coversTerms([$entry], '2026-01-01'));
    }

    // ── what waits ───────────────────────────────────────────────────────

    /** @return array<string, array{string, string}> */
    public static function open(): array
    {
        require_once __DIR__ . '/SuspendedWriteGateTest.php'; // its lists, also when this file runs alone
        $open = [
            'delete the account'     => ['DELETE', '/bcc/v1/me/account'],
            'delete a post'          => ['DELETE', '/bcc/v1/feed/feed_9'],
            'delete a comment'       => ['DELETE', '/bcc/v1/posts/feed_9/comments/c_1'],
            'delete a picture'       => ['DELETE', '/bcc/v1/me/profile/avatar'],
            'delete a review'        => ['DELETE', '/bcc/v1/me/reviews/5'],
            'remove a wallet'        => ['DELETE', '/bcc/v1/wallets/5'],
            'email address'          => ['PATCH', '/bcc/v1/me/account/email'],
            'email address, code'    => ['POST', '/bcc/v1/me/account/email/verify'],
            'recovery email'         => ['POST', '/bcc/v1/me/account/recovery-email'],
            'recovery email, code'   => ['POST', '/bcc/v1/me/account/recovery-email/verify'],
            'disconnect GitHub'      => ['POST', '/bcc-trust/v1/github/disconnect'],
            'disconnect X'           => ['POST', '/bcc-trust/v1/x/disconnect'],
            'leave a group'          => ['POST', '/bcc/v1/me/groups/5/leave'],
            'leave a holder group'   => ['POST', '/bcc/v1/me/holder-groups/5/leave'],
            'leave a validator group' => ['POST', '/bcc/v1/me/validator-groups/5/leave'],
            'leave a team'           => ['POST', '/bcc/v1/me/validator-pages/5/team/leave'],
            'cancel my join request' => ['POST', '/bcc/v1/me/groups/5/request-join/cancel'],
            'decline an invitation'  => ['POST', '/bcc/v1/me/groups/5/invite/decline'],
            'decline a team'         => ['POST', '/bcc/v1/me/team-invites/5/decline'],
            'archive an announcement' => ['POST', '/bcc/v1/validators/5/announcements/7/archive'],
            'notifications read'     => ['POST', '/bcc/v1/me/notifications/mark-read'],
            'report content'         => ['POST', '/bcc/v1/me/reports'],
            'report a member'        => ['POST', '/bcc-trust/v1/report-user'],
            'capital letters'        => ['post', '/BCC/v1/Me/Reports/'],
            'answer'                 => ['POST', '/bcc/v1/me/terms-confirmation'],
            'read'                   => ['GET', '/bcc/v1/feed'],
            'not one of our routes'  => ['POST', '/wp/v2/posts'],
        ];

        return $open + SuspendedWriteGateTest::allowed();
    }

    #[DataProvider('open')]
    public function testTheseStayOpen(string $method, string $route): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);

        self::assertNull(self::write($method, $route));

        $GLOBALS['__bcc_tc']['fail_read'] = true;
        self::assertNull(self::write($method, $route), 'also when the record cannot be read');
    }

    /** @return array<string, array{string, string}> */
    public static function held(): array
    {
        require_once __DIR__ . '/SuspendedWriteGateTest.php';
        $held = SuspendedWriteGateTest::blocked();
        unset($held['report'], $held['another appeal verb']); // open here: a report, and every DELETE

        return $held + [
            'vote'                     => ['POST', '/bcc/v1/disputes/3/vote'],
            'comment'                  => ['POST', '/bcc/v1/posts/feed_1/comments'],
            'link a wallet'            => ['POST', '/bcc/v1/auth/wallet-link'],
            'join a group'             => ['POST', '/bcc/v1/me/groups/5/join'],
            'ask to join'              => ['POST', '/bcc/v1/me/groups/5/request-join'],
            'accept an invitation'     => ['POST', '/bcc/v1/me/groups/5/invite/accept'],
            'accept a team'            => ['POST', '/bcc/v1/me/team-invites/5/accept'],
            'invite somebody'          => ['POST', '/bcc/v1/me/groups/5/invites'],
            'write an announcement'    => ['POST', '/bcc/v1/validators/5/announcements'],
            'edit an announcement'     => ['PATCH', '/bcc/v1/validators/5/announcements/7'],
            'publish an announcement'  => ['POST', '/bcc/v1/validators/5/announcements/7/publish'],
            'pin an announcement'      => ['POST', '/bcc/v1/validators/5/announcements/7/pin'],
            'below the archive route'  => ['POST', '/bcc/v1/validators/5/announcements/7/archive/1'],
            'edit a post'              => ['PATCH', '/bcc/v1/posts/5'],
            'another method there'     => ['PATCH', '/bcc/v1/me/account'],
            'below the report route'   => ['POST', '/bcc/v1/me/reports/1'],
            'below a leave route'      => ['POST', '/bcc/v1/me/groups/5/leave/1'],
            'a write added later'      => ['POST', '/bcc/v1/something-new'],
            'capital letters'          => ['post', '/BCC/v1/Posts'],
        ];
    }

    #[DataProvider('held')]
    public function testEveryOtherWriteWaits(string $method, string $route): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);

        self::assertSame(self::HELD, self::write($method, $route));
    }

    public function testAnUnreadableRecordAnswersTryAgainAndTheNextRequestReadsAgain(): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);
        self::given(self::TERMS);
        $GLOBALS['__bcc_tc']['fail_read'] = true;

        self::assertSame([503, 'bcc_unavailable', ''], self::write());
        self::assertSame([], AuthSupport::termsPendingFlag(self::MEMBER), 'nobody is asked on a guess');
        self::assertSame([['[bcc-trust] terms confirmation could not be read; a write was answered "try again"', []]], $GLOBALS['__bcc_ph']['log_warnings'], 'no member named');

        $GLOBALS['__bcc_tc']['fail_read'] = false;
        self::assertNull(self::write());
    }

    public function testASignedOutRequestPasses(): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);

        self::assertNull(TermsConfirmationGate::decide('POST', '/bcc/v1/posts', 0));
    }

    public function testASuspendedMemberMayAnswerAndStaysSuspended(): void
    {
        self::turnOn(TermsConfirmation::OPTION_ASK);
        $GLOBALS['__bcc_susp'] = [self::MEMBER => true];

        self::assertNull(SuspendedWriteGate::decide('POST', '/bcc/v1/me/terms-confirmation', self::MEMBER));
        self::assertSame(200, self::answer()[0]);

        self::assertSame(403, SuspendedWriteGate::decide('POST', '/bcc/v1/posts', self::MEMBER)?->get_status());
        self::assertTrue(AuthSupport::resolveSuspended(self::MEMBER));
    }

    /** The suspension speaks first: its gate runs before this one. */
    public function testBothGatesAreRegisteredInThatOrder(): void
    {
        SuspendedWriteGate::register();
        TermsConfirmationGate::register();

        self::assertSame([20, 21], $GLOBALS['__bcc_tc']['priorities']['rest_pre_dispatch']);
        $boot = (string) file_get_contents(dirname(__DIR__, 2) . '/bcc-trust.php');
        self::assertStringContainsString('\BCC\Trust\Core\Services\TermsConfirmation::register();', $boot);
        self::assertStringContainsString('\BCC\Trust\Core\Security\TermsConfirmationGate::register();', $boot);
    }

    // ── who may write it ─────────────────────────────────────────────────

    public function testNoOtherCodeCanAddChangeOrRemoveTheEntry(): void
    {
        self::given('2026-01-01');
        $before = $GLOBALS['__bcc_tc']['db'];

        foreach ([self::KEY, '_BCC_Terms_Confirmation'] as $key) {
            self::assertFalse(add_user_meta(self::MEMBER, $key, 'x'));
            self::assertFalse(update_user_meta(self::MEMBER, $key, 'x'));
            self::assertFalse(delete_user_meta(self::MEMBER, $key));
        }

        self::assertSame($before, $GLOBALS['__bcc_tc']['db']);
        self::assertTrue(update_user_meta(self::MEMBER, 'nickname', 'other'), 'everything else is untouched');
    }

    public function testOnlyOneClassKnowsTheEntry(): void
    {
        $root  = dirname(__DIR__, 2);
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/app', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (str_contains((string) file_get_contents((string) $file), self::KEY)) {
                $found[] = basename((string) $file);
            }
        }

        self::assertSame(['TermsConfirmation.php'], $found);
    }

    // ── createAccount(), the one door ────────────────────────────────────

    /** @param array<string, mixed> $meta */
    private static function create(bool $confirmed, array $meta = []): int|\WP_Error
    {
        $shown = ['terms' => self::TERMS, 'privacy' => self::YES['privacy_version']];

        return AccountRecoveryService::createAccount(
            ['user_login' => 'new', 'user_email' => '', 'user_pass' => 'p', 'meta_input' => ['bcc_handle' => 'new'] + $meta],
            false,
            $confirmed ? $shown : null
        );
    }

    public function testWhileRequiredNoAccountIsMadeWithoutIt(): void
    {
        self::turnOn(TermsConfirmation::OPTION_REQUIRE);

        $result = AccountRecoveryService::createAccount(['user_login' => 'new', 'user_email' => '', 'user_pass' => 'p'], false);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('bcc_age_not_confirmed', $result->get_error_code());
        self::assertCount(1, $GLOBALS['__bcc_tc']['db'], 'nothing was created');
    }

    public function testAnAccountIsMadeTogetherWithItsRecord(): void
    {
        self::turnOn(TermsConfirmation::OPTION_REQUIRE);

        $id = self::create(true, [self::KEY => '{"terms_version":"2099-01-01"}']);

        self::assertIsInt($id);
        self::assertCount(1, self::saved($id));
        self::assertSame(self::TERMS, self::saved($id)[0]['terms_version'], 'never a record the caller brought');
        self::assertFalse(update_user_meta($id, self::KEY, 'x'), 'closed again afterwards');
    }

    public function testAnAnswerThatWasNotSavedWithTheAccountIsLoggedWithoutTheMember(): void
    {
        self::turnOn(TermsConfirmation::OPTION_SAVE);
        self::assertIsInt(self::create(true));
        self::assertSame([], $GLOBALS['__bcc_ph']['log_errors'] ?? []);

        $GLOBALS['__bcc_tc']['fail_add'] = true;
        $id = self::create(true);

        self::assertIsInt($id);
        self::assertSame([], self::saved($id));
        self::assertSame(
            ['[bcc-trust] terms confirmation: an account was created, its answer was not saved'],
            $GLOBALS['__bcc_ph']['log_errors']
        );
    }

    public function testNoTickOrNoSavingMeansNoRecord(): void
    {
        $off = self::create(true, [self::KEY => '{"terms_version":"2099-01-01"}']);
        self::assertIsInt($off);
        self::assertSame([], self::saved($off));

        self::turnOn(TermsConfirmation::OPTION_SAVE);
        $unticked = self::create(false);
        self::assertIsInt($unticked);
        self::assertSame([], self::saved($unticked));
    }
}
