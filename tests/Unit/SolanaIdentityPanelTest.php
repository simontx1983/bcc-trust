<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Admin\SolanaIdentityPanel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** The staff list of Solana validators that need a look, and its one button. */
#[CoversClass(SolanaIdentityPanel::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SolanaIdentityPanelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/solana-identity-panel-stubs.php';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST                     = ['validator_id' => '41', 'seen_identity' => 'NewAddress'];
        $_GET                      = [];
    }

    private static function submit(): string
    {
        try {
            SolanaIdentityPanel::handle_confirm();
        } catch (\IdentityPanelStop $stop) {
            return $stop->getMessage();
        }
        self::fail('the handler returned');
    }

    /** @return array<string, mixed> */
    private static function a_case(int $id, ?string $kind, ?string $state, ?string $seen = 'NewAddress'): array
    {
        return [
            'validator_id' => $id, 'moniker' => "Name <{$id}>", 'operator_address' => "address{$id}", 'vote_account' => "vote{$id}",
            'case_kind' => $kind, 'case_state' => $state, 'seen_identity' => $seen, 'seen_vote' => "vote{$id}", 'since' => '2026-12-30 08:15:42', 'former_of' => null,
        ];
    }

    private static function screen(): string
    {
        ob_start();
        SolanaIdentityPanel::render();

        return (string) ob_get_clean();
    }

    public function testTheButtonConfirmsExactlyWhatWasOnTheScreen(): void
    {
        self::assertSame('redirected', self::submit());

        self::assertSame(['bcc_solana_identity_confirm_41'], \IdentityPanel::$nonces, 'a nonce of this validator');
        self::assertSame([[41, 'NewAddress']], \IdentityPanel::$confirmed);
        self::assertSame(1, \IdentityPanel::$pageFactsCleared);
        self::assertStringContainsString('subtab=validators&solana_result=changed', \IdentityPanel::$redirect);
    }

    public function testNothingChangedClearsNothing(): void
    {
        \IdentityPanel::$result = 'not_fresh';

        self::submit();

        self::assertSame(0, \IdentityPanel::$pageFactsCleared);
        self::assertStringContainsString('solana_result=not_fresh', \IdentityPanel::$redirect);
    }

    public function testWithoutTheStaffRightOrByALinkNothingHappens(): void
    {
        \IdentityPanel::$staff = false;
        self::assertSame('died 403', self::submit());

        \IdentityPanel::$staff    = true;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        self::assertSame('died 405', self::submit());

        self::assertSame([], \IdentityPanel::$confirmed);
    }

    public function testAnIncompleteFormAsksNobody(): void
    {
        foreach ([['validator_id' => '41'], ['seen_identity' => 'NewAddress'], ['validator_id' => '41', 'seen_identity' => ['x']]] as $post) {
            $_POST = $post;
            self::submit();
            self::assertStringContainsString('solana_result=not_open', \IdentityPanel::$redirect);
        }
        self::assertSame([], \IdentityPanel::$confirmed);
    }

    public function testAFailureIsReportedByReferenceOnly(): void
    {
        \IdentityPanel::$throws = new \RuntimeException('secret path /var/x');

        self::submit();

        self::assertMatchesRegularExpression('/solana_result=failed&ref=bcc-[0-9a-f]{8}/', \IdentityPanel::$redirect);
        self::assertStringNotContainsString('secret', \IdentityPanel::$redirect);
        self::assertSame(['admin_solana_identity_change_failed'], \IdentityPanel::$audits);
        self::assertSame(0, \IdentityPanel::$pageFactsCleared);
    }

    public function testWithNoOpenCaseThereIsNothingToSee(): void
    {
        self::assertSame('', trim(self::screen()));
    }

    /** ⭐ Only a new identity address has a button; every other case says that there is none. */
    public function testOnlyANewIdentityHasAButton(): void
    {
        $kinds = [
            1 => ['new_identity', 'waiting'], 2 => ['identity_taken', 'waiting'], 3 => ['other_vote', 'held'], 4 => ['names_many', 'held'],
            5 => ['no_vote', 'held'], 6 => ['history', 'held'], 7 => ['history', 'suspected'], 8 => [null, null],
        ];
        foreach ($kinds as $id => [$kind, $state]) {
            \IdentityPanel::$cases[] = self::a_case($id, $kind, $state);
        }

        $html = self::screen();

        self::assertSame(1, substr_count($html, '<button'));
        self::assertStringContainsString('value="bcc_solana_identity_confirm_1"', $html);
        self::assertStringContainsString('name="seen_identity" value="NewAddress"', $html);
        self::assertSame(5, substr_count($html, 'There is no button for this yet. Please tell the BCC developers today. The name of the validator is enough.'));
        self::assertSame(8, count(array_unique(array_map(static fn (array $k): string => SolanaIdentityPanel::explain(...$k), $kinds))));
        self::assertStringContainsString('Name &lt;1&gt;', $html);
        self::assertStringNotContainsString('Name <1>', $html);
        self::assertStringContainsString('Stored: <code style="word-break:break-all">address1</code><br>Now: <code style="word-break:break-all">NewAddress</code>', $html);
        self::assertStringContainsString('2026-12-30 08:15<', $html);
        self::assertSame([true], \IdentityPanel::$listed);
        self::assertStringContainsString('If several show the same text, one message is enough.', $html);

        \IdentityPanel::$cases = [self::a_case(1, 'no_vote', 'held')];
        self::assertStringNotContainsString('one message is enough', self::screen());
    }

    /** ⭐ When another validator had the address before, the text says so by name. */
    public function testAFormerAddressOfAnotherValidatorIsExplained(): void
    {
        \IdentityPanel::$cases    = [['former_of' => 'Old <holder>'] + self::a_case(1, 'new_identity', 'waiting')];
        \IdentityPanel::$heldBack = [[
            'validator_id' => 0, 'moniker' => 'Newcomer', 'operator_address' => '', 'vote_account' => null, 'case_kind' => 'former_address', 'case_state' => 'held',
            'seen_identity' => 'FreedAddress', 'seen_vote' => 'NewVote', 'since' => '2026-12-29 07:00:00', 'former_of' => 'Holder Two',
        ]];

        $html = self::screen();

        self::assertStringContainsString('But another validator had this address before: Old &lt;holder&gt;. So it does not change by itself. Please ask the BCC developers before you use the button.', $html);
        self::assertStringNotContainsString('changes by itself, usually', $html);
        self::assertStringContainsString('another validator had its identity address before: Holder Two. So we did not add it, and it has no page here.', $html);
        self::assertStringContainsString('Stored: <code style="word-break:break-all">none</code><br>Now: <code style="word-break:break-all">FreedAddress</code>', $html);
        self::assertStringContainsString('NewVote', $html);
        self::assertLessThan(strpos($html, 'Name &lt;1&gt;'), strpos($html, 'Newcomer'), 'what has no page comes first');
        self::assertSame(1, substr_count($html, '<button'), 'only the stored validator has one');

        \IdentityPanel::$cases = [];
        self::assertStringContainsString('Newcomer', self::screen(), 'also with no other open case');
    }

    /** With the brake on the fault is in the list: one warning, and no row for each suspicion. */
    public function testTheBrakeIsOneWarning(): void
    {
        \IdentityPanel::$brake = ['since' => '2026-12-30 08:00:00'];

        self::assertStringContainsString('More than one in ten Solana validators', self::screen());
        self::assertSame([false], \IdentityPanel::$listed);
    }

    /** A list that can't be read never looks like an empty one. */
    public function testAnUnreadableListSaysSo(): void
    {
        \IdentityPanel::$cases = null;

        $html = self::screen();

        self::assertStringContainsString('could not be read', $html);
        self::assertStringNotContainsString('secret', $html);
    }

    public function testEveryOutcomeHasItsOwnMessage(): void
    {
        $messages = [];
        foreach (['changed', 'not_open', 'not_fresh', 'not_confirmed', 'history', 'running', 'taken', 'failed'] as $result) {
            $notice = SolanaIdentityPanel::noticeFor($result, 'bcc-1');
            self::assertNotNull($notice, $result);
            $messages[] = $notice['message'];
        }

        self::assertSame($messages, array_unique($messages));
        self::assertNull(SolanaIdentityPanel::noticeFor('', ''));
    }
}
