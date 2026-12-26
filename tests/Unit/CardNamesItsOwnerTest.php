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

    /**
     * @param array{state: string, user_id: int|null} $operator
     * @param list<string> $methods
     * @return array<string, mixed>
     */
    private function card(int $author, array $operator, array $methods): array
    {
        $GLOBALS['__bcc_ccw'] = ['covers' => [], 'authors' => [self::PAGE => $author], 'attachments' => [55 => self::LOGO]];

        return $this->pageListCard(self::PAGE, [], 0, [
            'claimed_pages'     => [self::PAGE => true],
            'page_operators'    => [self::PAGE => $operator],
            'owner_methods'     => $methods === [] ? [] : [self::PAGE => $methods],
            'operator_profiles' => $methods === [] ? [] : [self::PAGE => [
                'brand_name' => 'Claimant Brand', 'bio' => '', 'website_url' => '', 'x_url' => '', 'discord_url' => '', 'telegram_url' => '', 'logo_attachment_id' => 55,
            ]],
        ]);
    }
}
