<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\DelegatorGroupView;
use PHPUnit\Framework\TestCase;

/** The actual Card block must never interpret an unconfirmed display as Create. */
final class DelegatorGroupCardControlsTest extends TestCase
{
    /** @return array<string,mixed> */
    private static function knownAbsent(): array
    {
        return ['reservation_absent' => true, 'group_known' => true, 'group_id' => null,
            'binding_ids' => [71], 'owner_exists' => true];
    }

    /** @return list<object> */
    private static function rows(): array
    {
        return [(object) ['validator_id' => 71, 'moniker' => 'Example validator', 'chain_type' => 'cosmos',
            'chain_slug' => 'example', 'chain_name' => 'Example chain', 'native_token' => 'unit']];
    }

    public function testConfirmedAbsenceAndAValidBindingKeepFirstCreationAvailable(): void
    {
        $block = DelegatorGroupView::forCard(701, true, self::rows(), [], self::knownAbsent());
        self::assertTrue($block['can_create']);
        self::assertFalse($block['can_edit_min_stake']);
    }

    public function testAConfirmedRetainedCreationDeniesOrdinaryCreation(): void
    {
        $facts = self::knownAbsent();
        $facts['reservation_absent'] = false;
        $block = DelegatorGroupView::forCard(701, true, self::rows(), [], $facts);
        self::assertFalse($block['can_create'], 'Retained creation must not advertise a replay.');
    }

    public function testUnknownFactsAndAHiddenFailedOrMissingGroupDisplayCannotGrantCreate(): void
    {
        foreach ([null, array_replace(self::knownAbsent(), ['group_known' => false]),
            array_replace(self::knownAbsent(), ['group_id' => 801]),
        ] as $facts) {
            $block = DelegatorGroupView::forCard(701, true, self::rows(), [], $facts);
            self::assertFalse($block['can_create']);
        }
    }

    public function testMissingOwnerMissingBindingAndDeniedPowerNeverGrantCreate(): void
    {
        foreach ([['owner_exists' => false], ['binding_ids' => []], ['binding_ids' => [72]]] as $changes) {
            $block = DelegatorGroupView::forCard(701, true, self::rows(), [], array_replace(self::knownAbsent(), $changes));
            self::assertFalse($block['can_create']);
        }
        self::assertFalse(DelegatorGroupView::forCard(701, false, self::rows(), [], self::knownAbsent())['can_create']);
    }
}
