<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Services\CardViewService;
use BCC\Trust\Onchain\Services\ValidatorPageMinter;
use BCC\Trust\Tests\Support\PageListCardHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * `handle_is_machine_made` — did a person choose this page's handle, or did
 * the indexer generate it at mint?
 *
 * ## What the flag is for
 *
 * `ValidatorPageMinter` mints a slug of
 * `{moniker-slug}-{chain-slug}-{addr-tail-6}` (or
 * `{chain-slug}-validator-{addr-tail-6}` when a chain returns no moniker).
 * Nobody picked that. A client rendering it as a chosen name invents an
 * identity for an operator who has not claimed the page — and the handle is
 * PERMANENT, because `$handle` is `post_name` and nothing in `Domain/Onchain`
 * writes `wp_posts`, which is what keeps a shared `/v/<slug>` link working
 * across a rename ({@see ValidatorProfileMonikerTest}).
 *
 * ## ⭐ WHY THESE TESTS BUILD A REAL CARD
 *
 * Because a field can be perfectly resolved and never emitted. That is the
 * defect {@see CardCoverWiringTest} exists for: `'cover_photo_url' => null`
 * swapped into both builders SURVIVED all 28 `CardViewService` suites,
 * because the resolvers were tested and nothing asserted that the builders
 * call them. So the cases below go through `getPageCardForList()` — the
 * entry point the validator directory uses — and read the EMITTED key. The
 * harness is that suite's, moved into a trait rather than copied.
 */
#[Group('unit')]
#[CoversClass(CardViewService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CardHandleProvenanceTest extends TestCase
{
    use PageListCardHarness;

    private const PAGE_ID = 8300;

    protected function setUp(): void
    {
        parent::setUp();
        require_once dirname(__DIR__) . '/Stubs/card-cover-wiring-stubs.php';

        $GLOBALS['__bcc_ccw'] = ['covers' => []];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__bcc_ccw']);
        parent::tearDown();
    }

    // ──────────────────────────────────────────────────────────────────
    // The emitted flag
    // ──────────────────────────────────────────────────────────────────

    /** ⭐ A page the indexer minted carries the mint marker, so: true. */
    public function testAMintedPagesHandleIsMachineMade(): void
    {
        $this->markerIs('4217');

        $card = $this->pageListCard(self::PAGE_ID);

        self::assertArrayHasKey('handle_is_machine_made', $card, 'the key must be on every entity card');
        self::assertTrue($card['handle_is_machine_made']);
    }

    /**
     * ⭐ THE CONTROL, and the reason the case above means anything: the same
     * page with no mint marker answers false. A resolver hard-wired to true
     * passes the first test and fails here.
     */
    public function testAPageWithNoMintMarkerIsNotMachineMade(): void
    {
        // No marker set at all — the stub answers '' for an absent key,
        // exactly as get_post_meta() does.
        $card = $this->pageListCard(self::PAGE_ID);

        self::assertArrayHasKey('handle_is_machine_made', $card);
        self::assertFalse(
            $card['handle_is_machine_made'],
            'a project or creator page — anything the indexer did not mint — chose its own handle'
        );
    }

    /**
     * ⚠ PRESENT-BUT-BLANK IS NOT A MARKER. A meta row written as an empty
     * or whitespace-only string must not read as "minted": `get_post_meta()`
     * cannot distinguish an absent key from an empty value, so the only safe
     * reading of both is "no marker".
     */
    public function testABlankMarkerIsNotAMarker(): void
    {
        foreach (['', ' ', "\t\n "] as $blank) {
            $this->markerIs($blank);

            self::assertFalse(
                $this->pageListCard(self::PAGE_ID)['handle_is_machine_made'],
                'a blank marker must not read as minted: ' . var_export($blank, true)
            );
        }
    }

    /**
     * ⚠ The value must be a real `bool` on the wire, not a truthy string.
     * The marker is a numeric STRING in post_meta (`(string) $row->id`), and
     * emitting it unconverted would send `"4217"` where the contract
     * promises a boolean.
     */
    public function testTheFlagIsABooleanAndNotTheMarkerValue(): void
    {
        $this->markerIs('4217');

        $value = $this->pageListCard(self::PAGE_ID)['handle_is_machine_made'];

        self::assertIsBool($value);
        self::assertNotSame('4217', $value);
    }

    // ──────────────────────────────────────────────────────────────────
    // The key the flag is read from
    // ──────────────────────────────────────────────────────────────────

    /**
     * ⛔ THE WIRE KEY IS PINNED, because this constant is now the name the
     * minter WRITES under and six other read paths still interpolate the
     * literal into SQL (ClaimRepository, ValidatorRepository,
     * PageDiscoveryRepository and the admin reader). A typo in the constant
     * would not fail a type check — it would silently detach every minted
     * page from its claim seam.
     *
     * ⚠⚠ And it is NOT `_bcc_gate_validator_id`, which is a different key on
     * a delegator GROUP post. The two have been confused before.
     */
    public function testTheMintMarkerKeyIsTheOneTheSqlReadersUse(): void
    {
        self::assertSame('_bcc_onchain_validator_id', ValidatorPageMinter::VALIDATOR_ID_META);
        self::assertNotSame(
            '_bcc_gate_validator_id',
            ValidatorPageMinter::VALIDATOR_ID_META,
            'the gate key belongs to delegator groups, not to minted pages'
        );
    }

    // ──────────────────────────────────────────────────────────────────
    // ⚠ The key does NOT leak onto the other card kinds
    // ──────────────────────────────────────────────────────────────────

    /**
     * Member and community cards must not carry the key: they have no mint
     * concept, and a member's handle is always chosen. Asserted structurally
     * because building those two shapes needs two further harnesses — but
     * ⭐ WITH A POSITIVE CONTROL in the same test, so a locator that silently
     * matched nothing cannot pass: the ENTITY builder's slice must contain
     * the key.
     */
    public function testOnlyTheEntityBuilderEmitsTheKey(): void
    {
        // ⚠ THE BUILDERS, NOT THE LIST ENTRY POINTS. `getPageCardForList()`
        // and `getMemberCardForList()` are three-line delegators holding no
        // array at all; the arrays live in `getPageCard()` and
        // `getMemberCardByUserId()`. The slice's own sanity assertion caught
        // both on the first two runs, which is exactly why it is there — a
        // locator aimed at a delegator would otherwise have "proved" the key
        // absent from every card kind, this one included.
        $entity    = self::builderSlice('private function getPageCard(');
        $member    = self::builderSlice('private function getMemberCardByUserId(');
        $community = self::builderSlice('public function getCommunityCardFromGroupData');

        // The control: the locator works, and the entity path emits the key.
        self::assertStringContainsString(
            "'handle_is_machine_made'",
            $entity,
            'control: the entity builder must emit the key, or this test proves nothing'
        );

        self::assertStringNotContainsString("'handle_is_machine_made'", $member);
        self::assertStringNotContainsString("'handle_is_machine_made'", $community);
    }

    // ── helpers ───────────────────────────────────────────────────────

    private function markerIs(string $value): void
    {
        $GLOBALS['__bcc_ccw']['meta'][self::PAGE_ID][ValidatorPageMinter::VALIDATOR_ID_META] = $value;
    }

    /**
     * The source of one builder: from its signature to the next method
     * declaration, so an assertion cannot drift into a neighbour.
     *
     * ⚠ Comment-stripped first. A check over raw source can be satisfied —
     * or defeated — by the file's own prose, which is how the sibling suite's
     * "there is no wp_update_post" comment once broke its own assertion.
     */
    private static function builderSlice(string $signature): string
    {
        $src = file_get_contents(
            dirname(__DIR__, 2) . '/app/Domain/Core/Services/CardViewService.php'
        );
        self::assertNotFalse($src, 'could not read CardViewService.php');

        $code  = (string) preg_replace('!/\*.*?\*/!s', '', $src);
        $code  = (string) preg_replace('!//[^\r\n]*!', '', $code);
        $start = strpos($code, $signature);
        self::assertNotFalse($start, 'builder not found: ' . $signature);

        $next = $start + strlen($signature);
        $end  = strlen($code);
        foreach (["\n    public function ", "\n    private function ", "\n    protected function "] as $boundary) {
            $at = strpos($code, $boundary, $next);
            if ($at !== false && $at < $end) {
                $end = $at;
            }
        }

        $slice = substr($code, $start, $end - $start);
        self::assertStringContainsString("'handle'", $slice, 'the slice must hold the builder that emits a handle');

        return $slice;
    }
}
