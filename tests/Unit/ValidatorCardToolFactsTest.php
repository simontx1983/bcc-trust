<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Core\Support\PageCardPrefetcher;
use BCC\Trust\Onchain\Services\DelegatorGroupView;
use BCC\Trust\Onchain\Services\PagePowerAccess;
use BCC\Trust\Onchain\Services\PagePowerContext;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorCardToolFactsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/../Stubs/strict-branding-read-stubs.php';
        require_once __DIR__ . '/../Stubs/validator-tool-facts-stubs.php';
        $GLOBALS['wpdb'] = new \StrictBrandingWpdb();
        $GLOBALS['tool_fact_viewer'] = 11;
    }

    public function testFiftyCardsReuseOnePowerDecisionAndFourCommunityQueries(): void
    {
        global $wpdb;
        $ids = range(701, 750);
        foreach ($ids as $id) {
            PagePowerAccess::$contexts[$id . ':11'] = self::context($id, 21);
        }
        $wpdb->answers = [array_map(self::binding(...), $ids), [],
            array_map(static fn(int $id): object => (object) ['page_id' => (string) $id, 'reservation_absent' => $id === 701 ? '1' : '0'], $ids),
            [(object) ['user_id' => '21', 'user_login' => 'private', 'display_name' => 'Owner', 'handle' => null]]];
        $facts = PageCardPrefetcher::validatorToolFacts($ids, 11);
        self::assertCount(1, PagePowerAccess::$calls);
        self::assertCount(50, PagePowerAccess::$calls[0]);
        self::assertCount(4, $wpdb->queries);
        self::assertLessThanOrEqual(65536, strlen($wpdb->queries[0]));
        foreach ($ids as $id) {
            $block = DelegatorGroupView::forCard($id, $facts['contexts'][$id]->may('edit_community'), [], [], $facts['community'][$id]);
            self::assertSame($id === 701, $block['can_create']);
        }
        self::assertCount(4, $wpdb->queries, 'Card composition never rereads authority, reservation or bindings per row.');
    }

    public function testUnknownCommunityFactsDenyCreationWithoutDiscardingIndependentKnownPowers(): void
    {
        global $wpdb;
        PagePowerAccess::$contexts['701:11'] = self::context(701, 21);
        $wpdb->answers = [[self::binding(701)], false];
        $facts = PageCardPrefetcher::validatorToolFacts([701], 11);
        self::assertTrue($facts['contexts'][701]->may('edit_community'));
        self::assertSame([], $facts['community']);
        self::assertFalse(DelegatorGroupView::forCard(701, true, [], [], $facts['community'][701] ?? null)['can_create']);
        self::assertCount(2, $wpdb->queries);
    }

    public function testUnknownAuthorityAndAbsentVerifiedOwnerNeverReadOrGrantCommunityState(): void
    {
        global $wpdb;
        PagePowerAccess::$unavailable = true;
        self::assertSame(['contexts' => [], 'community' => []], PageCardPrefetcher::validatorToolFacts([701], 11));
        PagePowerAccess::$unavailable = false;
        PagePowerAccess::$contexts['701:11'] = self::context(701, null);
        $facts = PageCardPrefetcher::validatorToolFacts([701], 11);
        self::assertSame([], $facts['community']);
        self::assertSame([], $wpdb->queries);
        self::assertTrue($facts['contexts'][701]->may('edit_community'), 'Nullable-owner staff powers remain canonical; community alone requires an owner.');
    }

    public function testAnonymousOrDifferentActualViewerNeverStartsAuthorityOrStorageReads(): void
    {
        self::assertSame(['contexts' => [], 'community' => []], PageCardPrefetcher::validatorToolFacts([701], 0));
        self::assertSame(['contexts' => [], 'community' => []], PageCardPrefetcher::validatorToolFacts([701], 12));
        self::assertSame([], PagePowerAccess::$calls);
        self::assertSame([], $GLOBALS['wpdb']->queries);
        self::assertSame(['contexts' => [], 'community' => []], PageCardPrefetcher::primeFor([], 11)['validator_tool_facts']);
    }

    private static function context(int $page, ?int $owner): PagePowerContext
    {
        return new PagePowerContext(11, $page, $owner, 'administrator', true, ['administrator' => ['edit_community' => true]]);
    }

    private static function binding(int $id): object
    {
        return (object) ['page_id' => (string) $id, 'validator_id' => (string) ($id + 100), 'chain_id' => '31',
            'chain_slug' => 'example', 'chain_name' => 'Example', 'chain_type' => 'cosmos',
            'operator_address' => 'example-validator', 'moniker' => 'Example validator', 'native_token' => 'unit'];
    }
}
