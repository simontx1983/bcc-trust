<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Core\Support\PublicIdentity;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Tests\Support\PageListCardHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Who a validator card names as its operator (`messaging.operator`): a
 * signed-in member gets the handle and nothing else, a signed-out reader
 * gets null. `destination` and `can_message` are the same rule for both.
 *
 * The cases read the card the builder emits, not the resolver.
 */
#[Group('unit')]
#[CoversClass(CardViewService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CardOperatorForMembersTest extends TestCase
{
    use PageListCardHarness;

    private const PAGE_ID     = 8300;
    private const OPERATOR_ID = 4201;
    private const VIEWER_ID   = 4202;

    private const ALLOWED = ['allowed' => true, 'unlock_hint' => null, 'reason_code' => null];

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/card-cover-wiring-stubs.php';

        $GLOBALS['__bcc_ccw'] = ['covers' => [], 'options' => ['bcc_validator_messaging_enabled' => 1], 'authors' => [self::PAGE_ID => self::OPERATOR_ID]];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_ccw']);
        parent::tearDown();
    }

    public function testASignedInMemberGetsTheHandleAndNothingElse(): void
    {
        $operator = get_userdata(self::OPERATOR_ID);
        self::assertNotFalse($operator);
        $handle = PublicIdentity::forUser($operator)['handle'];
        self::assertNotSame('', $handle, 'the control: this operator has a handle to show');

        self::assertSame(
            ['destination' => 'operator', 'operator' => ['handle' => $handle]],
            $this->card(self::VIEWER_ID, self::ALLOWED)['messaging']
        );
    }

    public function testASignedOutReaderGetsNoOperator(): void
    {
        $card = $this->card(0, null);

        self::assertSame(['destination' => 'operator', 'operator' => null], $card['messaging']);
        self::assertSame(
            ['allowed' => false, 'unlock_hint' => 'Sign in to send a message.', 'reason_code' => 'auth_required'],
            $card['permissions']['can_message'],
            'the button still says what a signed-out reader has to do'
        );
    }

    /**
     * The website keeps one shared copy of the signed-out card, so that card
     * holds nothing that names the operator anywhere, whoever asked before.
     */
    public function testTheSignedOutCardIsTheSameAfterAMembersRead(): void
    {
        $before = $this->card(0, null);
        $this->card(self::VIEWER_ID, self::ALLOWED);

        self::assertSame($before, $this->card(0, null));
    }

    /**
     * A refusal closes the button. It changes neither the destination nor the
     * handle, so the card never tells a member which refusal it was.
     *
     * @param array{allowed: bool, unlock_hint: string|null, reason_code: string|null} $refusal
     */
    #[DataProvider('refusals')]
    public function testARefusalChangesOnlyThePermission(array $refusal): void
    {
        $open   = $this->card(self::VIEWER_ID, self::ALLOWED);
        $closed = $this->card(self::VIEWER_ID, $refusal);

        self::assertSame($open['messaging'], $closed['messaging']);
        self::assertSame($refusal, $closed['permissions']['can_message']);
    }

    /** @return iterable<string, array{array{allowed: bool, unlock_hint: string|null, reason_code: string|null}}> */
    public static function refusals(): iterable
    {
        yield 'the operator takes no messages' => [['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'messaging_unavailable']];
        yield 'the member is suspended' => [['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'sender_restricted']];
        yield 'the member switched messages off' => [[
            'allowed'     => false,
            'unlock_hint' => 'Turn on direct messages in your settings to send messages.',
            'reason_code' => 'sender_chat_disabled',
        ]];
    }

    /** Two owners: no name for anybody, as for a page with none. */
    public function testAPageWithCompetingClaimsNamesNobody(): void
    {
        $card = $this->pageListCard(self::PAGE_ID, [], self::VIEWER_ID, [
            'page_operators' => [self::PAGE_ID => ['state' => ClaimRepository::OPERATOR_AMBIGUOUS, 'user_id' => null]],
        ]);

        self::assertSame(['destination' => 'unavailable', 'operator' => null], $card['messaging']);
    }

    /**
     * An operator the list withholds from this viewer: one answer for members
     * and signed-out readers, the one a page with competing claims gives, and
     * only for that operator.
     */
    public function testAWithheldOperatorIsNotNamedAndTakesNoMessages(): void
    {
        foreach ([[self::VIEWER_ID, self::ALLOWED], [0, null]] as [$viewerId, $eligibility]) {
            self::assertSame('wallet', $this->card($viewerId, $eligibility)['owner_verification']['kind'] ?? null, 'control');
            $card = $this->card($viewerId, $eligibility, [self::OPERATOR_ID => true]);

            self::assertSame(['destination' => 'unavailable', 'operator' => null], $card['messaging']);
            self::assertSame(
                ['allowed' => false, 'unlock_hint' => null, 'reason_code' => 'not_applicable'],
                $card['permissions']['can_message']
            );
            self::assertNull($card['owner_verification']);
        }

        self::assertSame(
            $this->card(self::VIEWER_ID, self::ALLOWED),
            $this->card(self::VIEWER_ID, self::ALLOWED, [self::OPERATOR_ID + 1 => true]),
            'somebody else on the list'
        );
    }

    /**
     * @param array{allowed: bool, unlock_hint: string|null, reason_code: string|null}|null $eligibility
     * @param array<int, true> $withheld
     * @return array<string, mixed>
     */
    private function card(int $viewerId, ?array $eligibility, array $withheld = []): array
    {
        return $this->pageListCard(self::PAGE_ID, [], $viewerId, [
            'page_operators'      => [self::PAGE_ID => ['state' => ClaimRepository::OPERATOR_RESOLVED, 'user_id' => self::OPERATOR_ID]],
            'owner_methods'       => [self::PAGE_ID => ['wallet']],
            'withheld_operators'  => $withheld,
            'message_eligibility' => $eligibility === null ? [] : [self::PAGE_ID => $eligibility],
        ]);
    }
}
