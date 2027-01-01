<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * `CollectionRepository::findManyByIds()` against a REAL MySQL.
 *
 * ── WHY THIS FILE EXISTS ────────────────────────────────────────────────
 * The Verify Collections hide/unhide button read `$rows[0]` from this
 * method. The method returns a MAP KEYED BY COLLECTION ID, so `[0]` was
 * null for every id the admin page can emit and every hide and unhide
 * answered "collection not found" while writing nothing at all.
 *
 * The unit suite could not catch it: the test double returned a
 * convenient zero-indexed list, so the wrong access looked right. Fixing
 * the double fixes today's blindness, but a double is only ever an
 * ASSERTION about production. This file is the EVIDENCE — the real SQL,
 * the real `get_results()`, the real re-keying loop — so the shape the
 * doubles copy is anchored to something that cannot drift silently.
 *
 * If you change how this method keys its result, this test is where the
 * contract is written down, and every caller listed on the method's
 * docblock has to move with it.
 */
#[Group('integration')]
#[CoversClass(CollectionRepository::class)]
final class CollectionLookupContractIntegrationTest extends TestCase
{
    private const CONTRACT_A = '0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const CONTRACT_B = '0xbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private int $chainId = 0;

    protected function setUp(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query('DELETE FROM `' . CollectionRepository::table() . '`');

        // The installer seeds the chain registry; any active chain will do
        // — findManyByIds INNER JOINs it for slug + chain_type.
        $chainId = (int) $wpdb->get_var(
            'SELECT id FROM `' . ChainRepository::table() . '` ORDER BY id ASC LIMIT 1'
        );
        self::assertGreaterThan(0, $chainId, 'the chain registry must be seeded for the JOIN to resolve');
        $this->chainId = $chainId;
    }

    /** @return int the AUTO_INCREMENT id the row actually landed on */
    private function insertCollection(string $contract, string $name): int
    {
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->query($wpdb->prepare(
            'INSERT INTO `' . CollectionRepository::table() . '`
                (contract_address, chain_id, collection_name, token_standard, expires_at)
             VALUES (%s, %d, %s, %s, %s)',
            $contract,
            $this->chainId,
            $name,
            'CW-721',
            '2099-01-01 00:00:00'
        ));
        self::assertSame('', (string) $wpdb->last_error, 'fixture insert failed');

        return (int) $wpdb->insert_id;
    }

    /**
     * The holder gate's single-row read answers with the same row as the
     * list read, and null only means that no row matched.
     */
    public function testFindByIdOrThrowReturnsTheSameRowOrNull(): void
    {
        $id = $this->insertCollection(self::CONTRACT_A, 'Alpha');

        self::assertEquals(
            CollectionRepository::findManyByIds([$id])[$id],
            CollectionRepository::findByIdOrThrow($id)
        );
        self::assertNull(CollectionRepository::findByIdOrThrow($id + 1000));
    }

    /**
     * THE CONTRACT. Keys are collection ids, and each row's own `id`
     * agrees with the key it is filed under.
     */
    public function testFindManyByIdsReturnsAMapKeyedByCollectionId(): void
    {
        $idA = $this->insertCollection(self::CONTRACT_A, 'Alpha');
        $idB = $this->insertCollection(self::CONTRACT_B, 'Beta');

        $rows = CollectionRepository::findManyByIds([$idA, $idB]);
        self::assertSame('', (string) $GLOBALS['wpdb']->last_error, 'findManyByIds left a SQL error behind');

        $keys = array_keys($rows);
        sort($keys);
        self::assertSame([$idA, $idB], $keys, 'the result is keyed by collection id');

        foreach ($rows as $key => $row) {
            self::assertSame($key, (int) $row->id, 'the key and the row must be the same collection');
        }

        self::assertSame('Alpha', (string) $rows[$idA]->collection_name);
        self::assertSame('Beta', (string) $rows[$idB]->collection_name);
    }

    /**
     * The precise access that was broken: real ids are large, so index 0
     * is absent from a real result. A caller reading `$rows[0]` gets
     * nothing — which is what the admin hide button did, forever.
     */
    public function testTheResultIsNotAPositionalList(): void
    {
        $id = $this->insertCollection(self::CONTRACT_A, 'Alpha');
        self::assertGreaterThan(0, $id, 'AUTO_INCREMENT never hands out 0');

        $rows = CollectionRepository::findManyByIds([$id]);

        self::assertArrayNotHasKey(0, $rows, 'position 0 is not the first row — it is nothing');
        self::assertArrayHasKey($id, $rows);
        self::assertNotSame(array_values($rows), $rows, 'a list would compare equal to its own values');
    }

    /**
     * Ids that matched nothing are simply ABSENT — the result is shorter
     * than the input and holds no null placeholders, so `?? null` on the
     * requested id is the correct read for a miss.
     */
    public function testUnknownIdsAreAbsentRatherThanNull(): void
    {
        $id      = $this->insertCollection(self::CONTRACT_A, 'Alpha');
        $missing = $id + 100_000;

        $rows = CollectionRepository::findManyByIds([$id, $missing]);

        self::assertCount(1, $rows);
        self::assertArrayNotHasKey($missing, $rows);
        self::assertNull($rows[$missing] ?? null);
    }

    public function testAnEmptyIdListNeverQueries(): void
    {
        $GLOBALS['wpdb']->last_error = '';

        self::assertSame([], CollectionRepository::findManyByIds([]));
        self::assertSame('', (string) $GLOBALS['wpdb']->last_error);
    }

    /** @return array<string, array{int, int}> collections asked for, queries */
    public static function lengths(): array
    {
        return [
            'today'                 => [37, 1],
            'one full portion'      => [200, 1],
            'one more than that'    => [201, 2],
            'a long list'           => [250, 2],
        ];
    }

    #[DataProvider('lengths')]
    public function testEveryCollectionOfALongListIsAnswered(int $count, int $queries): void
    {
        $ids = $this->insertMany($count);

        $GLOBALS['wpdb']->resetQueryCount();
        $rows = CollectionRepository::findManyByIds($ids);

        self::assertSame($queries, $GLOBALS['wpdb']->queryCount, 'one query per 200 collections');
        self::assertEqualsCanonicalizing($ids, array_keys($rows));
        self::assertSame('Collection ' . ($count - 1), (string) $rows[$ids[$count - 1]]->collection_name);
    }

    /** @return array<string, array{int, string}> the place of a collection in the portion that fails, how it fails */
    public static function failures(): array
    {
        return [
            'the first portion, with an error'    => [0, 'failQueriesMatching'],
            'the last portion, with an error'     => [249, 'failQueriesMatching'],
            // No error, and the rows of the portion before are still there.
            'the last portion, without an error'  => [249, 'failSilentlyMatching'],
        ];
    }

    #[DataProvider('failures')]
    public function testOnePortionThatCannotBeReadIsNeverAShorterMap(int $place, string $how): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $ids  = $this->insertMany(250);
        $wpdb->{$how} = '/\b' . $ids[$place] . '\b/';

        try {
            self::assertSame([], CollectionRepository::findManyByIds($ids));
            self::assertSame(1, $wpdb->injectedFailures + $wpdb->silentFailures, 'the portion did fail');
        } finally {
            $wpdb->clearFaultInjection();
        }
    }

    /** @return list<int> */
    private function insertMany(int $count): array
    {
        $first  = 700_001;
        $values = [];
        for ($i = 0; $i < $count; $i++) {
            $values[] = '(' . ($first + $i) . ", 'contract{$i}', {$this->chainId}, 'Collection {$i}', '2099-01-01 00:00:00')";
        }
        self::assertSame($count, $GLOBALS['wpdb']->query(
            'INSERT INTO `' . CollectionRepository::table() . '` (id, contract_address, chain_id, collection_name, expires_at) VALUES ' . implode(',', $values)
        ), $GLOBALS['wpdb']->last_error);

        return range($first, $first + $count - 1);
    }

    /** The note "same name as another collection" looks at verified collections only, on every chain. */
    public function testAnotherVerifiedCollectionWithTheSameNameIsFound(): void
    {
        $wpdb  = $GLOBALS['wpdb'];
        $mine  = $this->insertCollection(self::CONTRACT_A, 'Alpha');
        $other = $this->insertCollection(self::CONTRACT_B, 'Alpha');
        $find  = static fn (string $name): bool => CollectionRepository::hasOtherVerifiedNamed($name, $mine);

        self::assertFalse($find('Alpha'), 'an unverified collection is no reason to warn');

        $wpdb->query($wpdb->prepare(
            'UPDATE `' . CollectionRepository::table() . '` SET is_verified = 1 WHERE id = %d',
            $mine
        ));
        self::assertFalse($find('Alpha'), 'a collection is not its own twin');

        $wpdb->query($wpdb->prepare(
            'UPDATE `' . CollectionRepository::table() . '` SET is_verified = 1 WHERE id = %d',
            $other
        ));
        self::assertTrue($find('Alpha'));
        self::assertTrue($find('alpha'), 'a copy that only changes the case is a twin too');
        self::assertFalse($find('Alph%'));
    }
}
