<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Support\HallCardFacts;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Topic Halls 2b (F-597), on a real server: the Hall facts every Hall card
 * producer reads (HallCardFacts::forHalls). A chain Hall's Validators count
 * is its chain's (a chain with none is a real 0); a topic Hall has its
 * topic's label and no count; a Hall whose chain does not resolve, or whose
 * counts could not be read, has no count (the card leaves the stat out).
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(HallCardFacts::class)]
#[CoversClass(ValidatorRepository::class)]
final class HallCardFactsIntegrationTest extends TestCase
{
    private const CHAIN_A = 998001;   // three validators
    private const CHAIN_B = 998002;   // none

    private const HALL_A       = 998101;
    private const HALL_B       = 998102;
    private const TOPIC_HALL   = 998103;
    private const LOST_CHAIN   = 998104;   // tagged to a chain id with no chain row

    protected function setUp(): void
    {
        $this->purge();
        global $wpdb;

        foreach ([self::CHAIN_A => 'facts-a', self::CHAIN_B => 'facts-b'] as $id => $slug) {
            self::assertNotFalse($wpdb->insert(ChainRepository::table(), [
                'id' => $id, 'slug' => $slug, 'name' => 'Facts ' . $slug, 'chain_type' => 'cosmos', 'is_active' => 1,
            ]), $wpdb->last_error);
        }
        foreach ([1, 2, 3] as $n) {
            self::assertNotFalse($wpdb->insert(ValidatorRepository::table(), [
                'operator_address' => 'factsvaloper' . $n, 'chain_id' => self::CHAIN_A, 'expires_at' => '2099-01-01 00:00:00',
            ]), $wpdb->last_error);
        }

        $this->hall(self::HALL_A, ['_bcc_chain_tag' => (string) self::CHAIN_A]);
        $this->hall(self::HALL_B, ['_bcc_chain_tag' => (string) self::CHAIN_B]);
        $this->hall(self::TOPIC_HALL, ['_bcc_hall_topic' => 'defi', '_bcc_hall_topic_label' => 'DeFi']);
        $this->hall(self::LOST_CHAIN, ['_bcc_chain_tag' => '998999']);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
    }

    /** @return array<int, array{hall_kind: 'chain'|'topic'|null, topic_label: string|null, validator_count: int|null}> */
    private static function facts(): array
    {
        $ids = [self::HALL_A, self::HALL_B, self::TOPIC_HALL, self::LOST_CHAIN];

        return HallCardFacts::forHalls($ids, ChainRepository::resolveSlugsForGroups($ids));
    }

    /** ⭐ Each Hall's facts, from the real tables. */
    public function testEachHallGetsItsKindTopicAndValidators(): void
    {
        $facts = self::facts();

        self::assertSame(['hall_kind' => 'chain', 'topic_label' => null, 'validator_count' => 3], $facts[self::HALL_A]);
        self::assertSame(['hall_kind' => 'chain', 'topic_label' => null, 'validator_count' => 0], $facts[self::HALL_B], 'a chain with no validators is a real 0');
        self::assertSame(['hall_kind' => 'topic', 'topic_label' => 'DeFi', 'validator_count' => null], $facts[self::TOPIC_HALL], 'a topic Hall has no count');
        self::assertSame(['hall_kind' => 'chain', 'topic_label' => null, 'validator_count' => null], $facts[self::LOST_CHAIN], 'a chain that does not resolve has no count, not 0');
    }

    /** @return array<string, array{string}> */
    public static function faults(): array
    {
        return ['the read errors' => ['failQueriesMatching'], 'the read bails before flush()' => ['failSilentlyMatching']];
    }

    /** ⭐ Counts that could not be read leave every chain Hall without a count: no stat, never a 0 guess. */
    #[DataProvider('faults')]
    public function testUnreadableCountsLeaveNoCount(string $fault): void
    {
        global $wpdb;
        self::assertNotEmpty($wpdb->get_results('SELECT 1 AS left_behind'));

        $wpdb->{$fault} = '/GROUP BY chain_id/';
        try {
            $facts = self::facts();
            $fired = $wpdb->injectedFailures + $wpdb->silentFailures;
        } finally {
            $wpdb->clearFaultInjection();
        }

        self::assertGreaterThan(0, $fired, 'the fault must actually have fired');
        self::assertNull($facts[self::HALL_A]['validator_count']);
        self::assertNull($facts[self::HALL_B]['validator_count']);
        self::assertSame('chain', $facts[self::HALL_A]['hall_kind'], 'the kind is still known');

        self::assertSame(3, self::facts()[self::HALL_A]['validator_count'], 'a failed read is never cached: the next read is real');
    }

    // ── fixture ─────────────────────────────────────────────────────────

    /** @param array<string, string> $meta */
    private function hall(int $id, array $meta): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert($wpdb->posts, [
            'ID' => $id, 'post_title' => 'Facts Hall ' . $id, 'post_name' => 'facts-' . $id, 'post_type' => 'peepso-group', 'post_status' => 'publish',
        ]), $wpdb->last_error);
        foreach (['_bcc_group_kind' => 'hall', ...$meta] as $key => $value) {
            self::assertNotFalse($wpdb->insert($wpdb->postmeta, ['post_id' => $id, 'meta_key' => $key, 'meta_value' => $value]), $wpdb->last_error);
        }
    }

    private function purge(): void
    {
        global $wpdb;
        // The counts aggregate is cached for an hour; every test reads it fresh.
        wp_cache_delete('counts_by_chain', 'bcc_onchain_validators');
        $wpdb->query("DELETE FROM {$wpdb->postmeta}");
        $wpdb->query("DELETE FROM {$wpdb->posts}");
        $wpdb->query($wpdb->prepare('DELETE FROM `' . ValidatorRepository::table() . '` WHERE chain_id IN (%d, %d)', self::CHAIN_A, self::CHAIN_B));
        $wpdb->query($wpdb->prepare('DELETE FROM `' . ChainRepository::table() . '` WHERE id IN (%d, %d)', self::CHAIN_A, self::CHAIN_B));
    }
}
