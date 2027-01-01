<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Controllers\NftSelectionController;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Services\HoldingsService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The member's own list of NFTs, asked for again.
 *
 * THE RULES
 *   - a stored list is replaced only by a list read in full;
 *   - a read that failed says so: 503 `bcc_unavailable`, and what is stored
 *     stays;
 *   - a chain that ANSWERED, but holds something we cannot list, is not a
 *     failed read: what was found is shown, nothing is stored, and an older
 *     stored list goes;
 *   - a community check never reads any of this as "holds" or "holds none".
 *
 * Driven through the two routes, with the real services behind them; the
 * chain, the wallets and the store are scripted.
 */
#[CoversClass(HoldingsService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HoldingsRefreshKeepsTheListTest extends TestCase
{
    private const USER     = 7;
    private const COSMOS   = 8;
    private const SOLANA   = 9;
    private const EVM      = 10;
    private const STOPPED  = 11;
    private const INACTIVE = 12;

    private const CONTRACT = 'cosmos12gsv9tmjhhg86wg9fnd9cnju28jx3fxva9cn8dh9meketkfxxajqmg3exz';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/holdings-completeness-stubs.php';

        \BccHoldingsWorld::reset();
        \BCC\Core\Log\Logger::reset();
        ChainRepository::reset();
        ChainRepository::seed(self::COSMOS, 'cosmos', 'cosmos');
        ChainRepository::seed(self::SOLANA, 'solana', 'solana');
        ChainRepository::seed(self::EVM, 'ethereum', 'evm');
        ChainRepository::seed(self::STOPPED, 'stargaze', 'cosmos');
        ChainRepository::seed(self::INACTIVE, 'juno', 'cosmos', false);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    private function wallet(int $linkId, int $chainId): void
    {
        \BccHoldingsWorld::$wallets[] = (object) [
            'id'             => (string) $linkId,
            'chain_id'       => (string) $chainId,
            'wallet_address' => 'wallet-' . $linkId,
            'is_primary'     => '0',
            'created_at'     => '2026-01-01 00:00:00',
        ];
    }

    /** @return array<string, mixed> */
    private function item(string $tokenId, int $chainId = self::COSMOS): array
    {
        return [
            'contract_address' => self::CONTRACT,
            'token_id'         => $tokenId,
            'chain_id'         => $chainId,
            'collection_name'  => 'A Collection',
            'name'             => null,
            'image_url'        => null,
            'metadata_uri'     => null,
            'token_standard'   => 'CW-721',
        ];
    }

    /** @param list<string> $tokenIds */
    private function store(int $linkId, array $tokenIds): void
    {
        \BccHoldingsWorld::$transients['bcc_holdings_w_' . $linkId] = [
            'items'             => array_map(fn(string $id): array => $this->item($id), $tokenIds),
            'truncated'         => false,
            'complete'          => true,
            'observed_at'       => time() - 7200,
            'served_from_cache' => false,
        ];
    }

    /** @return list<string>|null the token ids stored for one wallet, null when nothing is stored */
    private function stored(int $linkId): ?array
    {
        $list = \BccHoldingsWorld::$transients['bcc_holdings_w_' . $linkId] ?? null;

        return is_array($list) ? array_column($list['items'], 'token_id') : null;
    }

    /** @param list<string> $tokenIds */
    private function answers(array $tokenIds, bool $complete = true, ?bool $readFailed = false, ?string $cursor = null): void
    {
        $answer = [
            'items'             => array_map(fn(string $id): array => $this->item($id), $tokenIds),
            'truncated'         => $cursor !== null,
            'cursor'            => $cursor,
            'complete'          => $complete,
            'served_from_cache' => false,
        ];
        if ($readFailed !== null) {
            $answer['read_failed'] = $readFailed;
        }
        \BccHoldingsWorld::$listAnswers[] = $answer;
    }

    private function refresh(): \WP_REST_Response
    {
        return NftSelectionController::rest_refresh(new \WP_REST_Request());
    }

    private function picker(bool $force = false): \WP_REST_Response
    {
        return NftSelectionController::rest_picker(new \WP_REST_Request(['force' => $force]));
    }

    /** @return list<string> */
    private function shown(\WP_REST_Response $r): array
    {
        self::assertSame(200, $r->get_status());
        $body = (array) $r->get_data();

        return array_column($body['data']['items'], 'token_id');
    }

    private function assertUnavailable(\WP_REST_Response $r): void
    {
        self::assertSame(503, $r->get_status());
        $body = (array) $r->get_data();
        self::assertSame('bcc_unavailable', $body['error']['code'] ?? null);
        self::assertArrayNotHasKey('data', $body);
        self::assertSame('private, no-store', $r->headers['Cache-Control'] ?? null, 'an answer about this moment is not kept');
    }

    // ── how often ───────────────────────────────────────────────────────

    /** Two buttons, one limit: a refresh costs the node the same from both. */
    public function testAFourthRefreshInAMinuteIsRefusedWhicheverButtonWasUsed(): void
    {
        $this->wallet(1, self::COSMOS);
        foreach (['1', '2', '3'] as $id) {
            $this->answers([$id]);
        }
        $this->shown($this->refresh());
        $this->shown($this->picker(true));
        $this->shown($this->refresh());

        foreach ([$this->refresh(), $this->picker(true)] as $refused) {
            self::assertSame(429, $refused->get_status());
            self::assertSame('bcc_rate_limited', ((array) $refused->get_data())['error']['code'] ?? null);
        }
        self::assertCount(3, $this->listCalls(), 'a refused refresh asks nobody');

        // It doesn't cost the member the list, nor the window.
        self::assertSame(['3'], $this->stored(1));
        self::assertSame(['3'], $this->shown($this->picker()));
    }

    public function testOpeningKeepsItsOwnLimit(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->shown($this->picker());
        }
        self::assertSame(429, $this->picker()->get_status());
        $this->shown($this->picker(true));
    }

    // ── a list read in full ─────────────────────────────────────────────

    public function testAListReadInFullReplacesTheStoredOne(): void
    {
        $this->wallet(1, self::COSMOS);
        $this->store(1, ['1', '2']);
        $this->answers(['3']);

        self::assertSame(['3'], $this->shown($this->refresh()));
        self::assertSame(['3'], $this->stored(1));
        self::assertSame([1], \BccHoldingsWorld::$refreshStamps);
    }

    public function testAWalletThatNowHoldsNothingIsStoredAsEmpty(): void
    {
        $this->wallet(1, self::COSMOS);
        $this->store(1, ['1', '2']);
        $this->answers([]);

        self::assertSame([], $this->shown($this->refresh()));
        self::assertSame([], $this->stored(1));
    }

    // ── a read that failed ──────────────────────────────────────────────

    public function testARefreshThatCouldNotReadKeepsTheStoredListAndSaysSo(): void
    {
        $this->wallet(1, self::COSMOS);
        $this->store(1, ['1', '2']);
        $this->answers([], false, true);

        $this->assertUnavailable($this->refresh());
        self::assertSame(['1', '2'], $this->stored(1));
        self::assertSame([], \BccHoldingsWorld::$refreshStamps);

        // And the member still sees their list on the next opening.
        self::assertSame(['1', '2'], $this->shown($this->picker()));
        self::assertSame(['list_holdings'], $this->listCalls(), 'served from the store');
    }

    public function testTheForcedPickerFollowsTheSameRule(): void
    {
        $this->wallet(1, self::COSMOS);
        $this->store(1, ['1']);
        $this->answers([], false, true);

        $this->assertUnavailable($this->picker(true));
        self::assertSame(['1'], $this->stored(1));
    }

    public function testPartOfAListIsNotTheListWhenTheRestCouldNotBeRead(): void
    {
        $this->wallet(1, self::COSMOS);
        $this->store(1, ['1', '2']);
        $this->answers(['1'], false, true);

        $this->assertUnavailable($this->refresh());
        self::assertSame(['1', '2'], $this->stored(1));
    }

    /** The failed page may be any page, also after one that merely left something out. */
    public function testALaterPageThatFailedCountsAsAFailedRead(): void
    {
        $this->wallet(1, self::SOLANA);
        $this->store(1, ['1', '2']);
        $this->answers(['1'], false, false, '2');
        $this->answers([], false, true);

        $this->assertUnavailable($this->refresh());
        self::assertSame(['1', '2'], $this->stored(1));
    }

    /** @return array<string, array{bool}> */
    public static function laterPages(): array
    {
        return ['a page in full' => [true], 'a page that leaves something out' => [false]];
    }

    /** And an earlier failed page is not made good by a later one that answered. */
    #[DataProvider('laterPages')]
    public function testAnEarlierFailedPageStaysAFailedRead(bool $complete): void
    {
        $this->wallet(1, self::SOLANA);
        $this->store(1, ['1', '2']);
        $this->answers(['1'], false, true, '2');
        $this->answers(['2'], $complete, false);

        $this->assertUnavailable($this->refresh());
        self::assertSame(['1', '2'], $this->stored(1));
    }

    /** A driver that says "not complete" and not why has not read the list. */
    public function testAnIncompleteListWithoutAReasonIsAFailedRead(): void
    {
        $this->wallet(1, self::COSMOS);
        $this->store(1, ['1']);
        $this->answers([], false, null);

        $this->assertUnavailable($this->refresh());
        self::assertSame(['1'], $this->stored(1));
    }

    public function testOneFailedWalletIsSaidAndTheOtherIsStillRefreshed(): void
    {
        $this->wallet(1, self::COSMOS);
        $this->wallet(2, self::SOLANA);
        $this->store(1, ['1']);
        $this->store(2, ['5']);
        $this->answers([], false, true);
        $this->answers(['6']);

        $this->assertUnavailable($this->refresh());
        self::assertSame(['1'], $this->stored(1));
        self::assertSame(['6'], $this->stored(2));
    }

    public function testAnUnreadableWalletListIsNotAMemberWithoutWallets(): void
    {
        \BccHoldingsWorld::$walletReadFails = true;

        $this->assertUnavailable($this->refresh());
        $this->assertUnavailable($this->picker());
    }

    /** The wallet read names only wallets whose network exists, so a missing one was not read. */
    public function testANetworkThatCouldNotBeReadIsAFailedRead(): void
    {
        $this->wallet(1, 99);
        $this->store(1, ['1']);

        $this->assertUnavailable($this->refresh());
        $this->assertUnavailable($this->picker());
        self::assertSame(['1'], $this->stored(1));
    }

    // ── opening the window ──────────────────────────────────────────────

    /** A wallet linked a moment ago: nothing is stored yet. */
    public function testOpeningWithNothingStoredAndNothingReadIsNotAnEmptyWallet(): void
    {
        $this->wallet(1, self::COSMOS);
        $this->answers([], false, true);

        $this->assertUnavailable($this->picker());
        self::assertNull($this->stored(1));
    }

    public function testOpeningShowsWhatWasFound(): void
    {
        $this->wallet(1, self::COSMOS);
        $this->wallet(2, self::SOLANA);
        $this->store(2, ['5']);
        $this->answers([], false, true);

        self::assertSame(['5'], $this->shown($this->picker()));
    }

    public function testAMemberWithoutWalletsGetsAnEmptyList(): void
    {
        self::assertSame([], $this->shown($this->picker()));
        self::assertSame([], $this->shown($this->refresh()));
    }

    // ── answered, but not everything can be listed ──────────────────────

    public function testAnAnsweredListWithSomethingLeftOutIsShownAndNotStored(): void
    {
        $this->wallet(1, self::SOLANA);
        $this->store(1, ['1', '2']);
        $this->answers(['3'], false, false);

        self::assertSame(['3'], $this->shown($this->refresh()));
        self::assertNull($this->stored(1), 'the older list goes');
        self::assertSame([], \BccHoldingsWorld::$refreshStamps);
    }

    public function testAnAnsweredListWithEverythingLeftOutIsNotAFailure(): void
    {
        $this->wallet(1, self::SOLANA);
        $this->answers([], false, false);
        $this->answers([], false, false);

        self::assertSame([], $this->shown($this->picker()));
        self::assertSame([], $this->shown($this->refresh()));
    }

    // ── networks nobody can read ────────────────────────────────────────

    /** @return array<string, array{int, bool}> */
    public static function unreadableForGood(): array
    {
        return [
            'a network we have no list for' => [self::EVM, false],
            'a network that has stopped'    => [self::STOPPED, true],
            'a network we switched off'     => [self::INACTIVE, true],
        ];
    }

    #[DataProvider('unreadableForGood')]
    public function testAWalletNobodyCanReadDoesNotFailTheOthers(int $chainId, bool $canList): void
    {
        \BccHoldingsWorld::$canList = $canList;
        $this->wallet(1, $chainId);
        $this->store(1, ['9']);
        if ($canList) {
            $this->answers([], false, true);
        }

        self::assertSame([], $this->shown($this->refresh()));
        self::assertSame(['9'], $this->stored(1), 'nothing was read, so nothing is replaced');
    }

    // ── the answer's shape ──────────────────────────────────────────────

    public function testTheAnswerKeepsItsShape(): void
    {
        $this->wallet(1, self::COSMOS);
        $this->answers(['1']);

        $body = (array) $this->refresh()->get_data();

        self::assertSame(
            ['items', 'truncated', 'wallets_checked', 'wallets_truncated', 'selected_keys', 'refreshed_at', 'meta'],
            array_keys($body['data'])
        );
    }

    // ── community checks ────────────────────────────────────────────────

    /** @return array<string, array{list<string>, bool}> */
    public static function listsThatDecideNothing(): array
    {
        return [
            'answered, with the collection in it' => [['1'], false],
            'answered, without the collection'    => [[], false],
            'not read, with the collection in it' => [['1'], true],
            'not read, without the collection'    => [[], true],
        ];
    }

    /**
     * Neither in nor out: after a list that is not complete, the check asks
     * the chain itself, and a chain that does not answer is UNKNOWN.
     *
     * @param list<string> $tokenIds
     */
    #[DataProvider('listsThatDecideNothing')]
    public function testAnIncompleteListNeverDecidesACommunityCheck(array $tokenIds, bool $readFailed): void
    {
        $this->wallet(1, self::COSMOS);
        $this->answers($tokenIds, false, $readFailed);
        $this->refresh();
        \BccHoldingsWorld::$countIsUnknown = true;

        $verdict = HoldingsService::eligibilityVerdict(self::USER, 'cosmos', self::CONTRACT, 1);

        self::assertTrue($verdict->isUnknown());
        self::assertFalse($verdict->isEligible());
        self::assertFalse($verdict->isIneligible());
        self::assertContains('count_holdings', \BccHoldingsWorld::$fetcherCalls, 'the chain was asked');
    }

    /** The other way round, so the case above can fail: the chain's own answer does decide. */
    public function testTheChainsOwnAnswerDecidesAfterAnIncompleteList(): void
    {
        $this->wallet(1, self::COSMOS);
        $this->answers([], false, false);
        $this->refresh();
        \BccHoldingsWorld::$countAnswer = 1;

        self::assertTrue(HoldingsService::eligibilityVerdict(self::USER, 'cosmos', self::CONTRACT, 1)->isEligible());
    }

    /** @return list<string> */
    private function listCalls(): array
    {
        return array_values(array_filter(
            \BccHoldingsWorld::$fetcherCalls,
            static fn(string $c): bool => $c === 'list_holdings'
        ));
    }
}
