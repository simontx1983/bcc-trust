<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Tests\Support\PageListCardHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A validator card carries the claimant's badge, profile and logo only while
 * the page is theirs, or has no author yet.
 */
#[CoversClass(CardViewService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CardNamesItsOwnerTest extends TestCase
{
    use PageListCardHarness;

    private const PAGE     = 8300;
    private const CLAIMANT = 9;
    private const OTHER    = 8;
    private const LOGO     = 'https://example.test/logo.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        // First, so its option store answers what the chain facts of a row read.
        require_once dirname(__DIR__) . '/Stubs/breaker-real-stubs.php';
        require_once dirname(__DIR__) . '/Stubs/card-cover-wiring-stubs.php';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_ccw']);
        parent::tearDown();
    }

    /** @return iterable<string, array{int, string, string|null}> author, method of the claim, badge */
    public static function claimedPages(): iterable
    {
        yield 'the claimant\'s page, by wallet'    => [self::CLAIMANT, 'wallet', 'Wallet Verified'];
        yield 'the claimant\'s page, by staff'     => [self::CLAIMANT, 'staff', 'Verified by BCC'];
        yield 'just claimed, no author yet'        => [0, 'wallet', 'Wallet Verified'];
        yield 'somebody else\'s page, by wallet'   => [self::OTHER, 'wallet', null];
        yield 'somebody else\'s page, by staff'    => [self::OTHER, 'staff', null];
    }

    #[DataProvider('claimedPages')]
    public function testTheClaimantIsShownOnTheirOwnPageOnly(int $author, string $method, ?string $badge): void
    {
        $card = $this->card($author, ['state' => 'RESOLVED', 'user_id' => self::CLAIMANT], [$method]);

        self::assertSame($badge, $card['owner_verification']['label'] ?? null);
        self::assertSame($badge === null ? null : 'Claimant Brand', $card['operator_profile']['brand_name'] ?? null);
        self::assertSame($badge === null ? null : self::LOGO, $card['crest']['image_url']);
        self::assertTrue($card['is_claimed'], 'the page itself stays claimed');
    }

    /** @return iterable<string, array{int, array{state: string, user_id: int|null}}> */
    public static function pagesWithoutOneClaimant(): iterable
    {
        yield 'contested' => [self::OTHER, ['state' => 'AMBIGUOUS', 'user_id' => null]];
        yield 'unclaimed' => [0, ['state' => 'UNCLAIMED', 'user_id' => null]];
    }

    /** @param array{state: string, user_id: int|null} $operator */
    #[DataProvider('pagesWithoutOneClaimant')]
    public function testAPageWithoutOneClaimantNamesNobody(int $author, array $operator): void
    {
        $card = $this->card($author, $operator, []);

        self::assertNull($card['owner_verification']);
        self::assertNull($card['operator_profile']);
    }

    /** The badge goes, the offer of a stronger proof stays: it is the claimant's own, on any page. */
    #[DataProvider('authorsOfAClaimedPage')]
    public function testTheClaimantMayStillProveThePageWithTheirWallet(int $author, bool $badge): void
    {
        $claimed = ['state' => 'RESOLVED', 'user_id' => self::CLAIMANT];
        $card    = $this->card($author, $claimed, ['staff'], self::CLAIMANT);

        self::assertSame($badge, $card['owner_verification'] !== null);
        self::assertSame(47, $card['claim_target']['entity_id'] ?? null);
        self::assertTrue($card['permissions']['can_claim']['allowed']);

        self::assertNull($this->card($author, $claimed, ['staff'], self::OTHER)['claim_target'], 'nobody else');
        self::assertNull($this->card($author, $claimed, ['wallet'], self::CLAIMANT)['claim_target'], 'nothing stronger left');
    }

    /** @return iterable<string, array{int, bool}> author, whether the badge shows */
    public static function authorsOfAClaimedPage(): iterable
    {
        yield 'their own page'       => [self::CLAIMANT, true];
        yield 'somebody else\'s page' => [self::OTHER, false];
    }

    /** Each social address is drawn under its service's name, so one that leads elsewhere is left out. */
    public function testTheCardCarriesTheOperatorsLinksAndOnlyAddressesOfTheirOwnSite(): void
    {
        $links = [['label' => 'Docs', 'url' => 'https://docs.example']];
        $card  = $this->card(self::CLAIMANT, ['state' => 'RESOLVED', 'user_id' => self::CLAIMANT], ['wallet'], 0, [
            'website_url'  => 'http://anvil.example',
            'x_url'        => 'https://anvil.example/x',
            'discord_url'  => 'http://discord.gg/anvil',
            'telegram_url' => 'https://t.me/anvil',
            'youtube_url'  => 'https://youtu.be/abc',
            'links'        => json_encode($links),
        ])['operator_profile'];

        self::assertSame('http://anvil.example', $card['website_url']);
        self::assertSame(
            ['x' => '', 'discord' => 'http://discord.gg/anvil', 'telegram' => 'https://t.me/anvil', 'youtube' => 'https://youtu.be/abc'],
            $card['socials']
        );
        self::assertSame($links, $card['links']);

        $none = $this->card(self::CLAIMANT, ['state' => 'RESOLVED', 'user_id' => self::CLAIMANT], ['wallet'], 0, ['website_url' => 'javascript:alert(1)'])['operator_profile'];
        self::assertSame('', $none['website_url'], 'no web address');
        self::assertSame(['x' => '', 'discord' => '', 'telegram' => '', 'youtube' => ''], $none['socials']);
        self::assertSame([], $none['links']);
    }

    /**
     * @param array{state: string, user_id: int|null} $operator
     * @param list<string> $methods
     * @param array<string, string> $profile
     * @return array<string, mixed>
     */
    private function card(int $author, array $operator, array $methods, int $viewerId = 0, array $profile = []): array
    {
        $GLOBALS['__bcc_ccw'] = ['covers' => [], 'authors' => [self::PAGE => $author], 'attachments' => [55 => self::LOGO]];

        $rows = $viewerId === 0 ? [] : [(object) [
            'validator_id' => '47', 'chain_id' => '3', 'chain_slug' => 'cosmoshub', 'chain_name' => 'Cosmos Hub', 'chain_type' => 'cosmos',
            'operator_address' => 'cosmosvaloper1abc', 'vote_account' => null, 'status' => 'active', 'commission_rate' => null, 'voting_power_rank' => null,
            'total_stake' => null, 'self_stake' => null, 'delegator_count' => null, 'jailed_count' => null, 'native_token' => null, 'logo_url' => null, 'moniker' => 'Validator One',
            'uptime_30d' => null, 'uptime_at' => null, 'uptime_window_blocks' => null, 'uptime_missed_blocks' => null,
            'fetched_at' => '2026-12-16 12:00:00', 'last_indexed_at' => '2026-12-16 12:00:00',
        ]];

        return $this->pageListCard(self::PAGE, $rows, $viewerId, [
            'claimed_pages'     => [self::PAGE => true],
            'page_operators'    => [self::PAGE => $operator],
            'owner_methods'     => $methods === [] ? [] : [self::PAGE => $methods],
            'operator_profiles' => $methods === [] ? [] : [self::PAGE => $profile + [
                'brand_name' => 'Claimant Brand', 'bio' => '', 'website_url' => '', 'x_url' => '', 'discord_url' => '', 'telegram_url' => '', 'youtube_url' => '', 'links' => '', 'logo_attachment_id' => 55,
            ]],
        ]);
    }
}
