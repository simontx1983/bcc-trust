<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * The one-time refresh of the stored Hall descriptions and Polygon's token,
 * against the REAL chains table.
 *
 * It replaces a value only while it is byte-for-byte the one seeded before, so
 * an edit made by hand (even one the column's collation would call equal)
 * survives, and a second run changes nothing.
 *
 * Bitcoin's row comes from the blog chain-tag step, not the main chain seed,
 * and the bootstrap does not run it, so this test runs it and removes the row.
 */
final class ChainIdentityRefreshIntegrationTest extends TestCase
{
    /** @var list<object{slug: string, description: string|null, native_token: string|null}> */
    private array $saved = [];

    private bool $addedBitcoin = false;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once dirname(__DIR__, 2) . '/includes/database/migration-runner.php';
        require_once dirname(__DIR__, 2) . '/includes/database/refresh-chain-identity.php';
        require_once dirname(__DIR__, 2) . '/includes/database/schema-blog-chain-tags.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $wpdb = $GLOBALS['wpdb'];
        $wpdb->clearFaultInjection();
        $this->addedBitcoin = $wpdb->get_var('SELECT slug FROM `' . self::table() . "` WHERE slug = 'bitcoin'") === null;
        bcc_blog_extend_chains_table();
        /** @var list<object{slug: string, description: string|null, native_token: string|null}> $rows */
        $rows        = $wpdb->get_results('SELECT slug, description, native_token FROM `' . self::table() . '`');
        $this->saved = $rows;
        self::assertNotEmpty($rows, 'the chain registry must be seeded');
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        foreach ($this->saved as $row) {
            $this->put($row->slug, 'description', $row->description);
            $this->put($row->slug, 'native_token', $row->native_token);
        }
        if ($this->addedBitcoin) {
            $GLOBALS['wpdb']->query('DELETE FROM `' . self::table() . "` WHERE slug = 'bitcoin'");
        }
        parent::tearDown();
    }

    private static function table(): string
    {
        return \BCC\Core\DB\DB::table('chains');
    }

    private function put(string $slug, string $column, ?string $value): void
    {
        $wpdb = $GLOBALS['wpdb'];
        $set  = $value === null ? 'NULL' : $wpdb->prepare('%s', $value);
        $wpdb->query('UPDATE `' . self::table() . '` SET ' . $column . ' = ' . $set . $wpdb->prepare(' WHERE slug = %s', $slug));
        self::assertSame('', (string) $wpdb->last_error);
    }

    private function get(string $slug, string $column): ?string
    {
        $wpdb = $GLOBALS['wpdb'];
        $v    = $wpdb->get_var($wpdb->prepare('SELECT ' . $column . ' FROM `' . self::table() . '` WHERE slug = %s', $slug));
        self::assertSame('', (string) $wpdb->last_error);

        return $v === null ? null : (string) $v;
    }

    public function testEveryChainStillOnTheOldTextGetsTheNewOne(): void
    {
        $previous = bcc_trust_previous_chain_descriptions();
        $defaults = bcc_onchain_chain_identity_defaults();
        self::assertSame(array_keys($defaults), array_keys($previous), 'one old text per seeded chain');
        foreach ($previous as $slug => $text) {
            $this->put($slug, 'description', $text);
        }
        $this->put('polygon', 'native_token', 'MATIC');

        self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, bcc_trust_refresh_chain_identity());

        foreach ($defaults as $slug => $identity) {
            self::assertSame($identity[1], $this->get($slug, 'description'), $slug);
            self::assertNotSame($previous[$slug], $identity[1], $slug);
        }
        self::assertSame('POL', $this->get('polygon', 'native_token'));
    }

    public function testAnEditedValueIsNeverOverwritten(): void
    {
        $previous = bcc_trust_previous_chain_descriptions();
        $edits    = [
            'ethereum' => 'Written by hand.',
            // Equal to the old text under the column's collation, not in bytes.
            'polygon'  => $previous['polygon'] . ' ',
            'cosmos'   => strtoupper($previous['cosmos']),
            'kujira'   => '',
            'juno'     => null,
        ];
        foreach ($edits as $slug => $text) {
            $this->put($slug, 'description', $text);
        }
        $this->put('polygon', 'native_token', 'matic');

        self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, bcc_trust_refresh_chain_identity());

        foreach ($edits as $slug => $text) {
            self::assertSame($text, $this->get($slug, 'description'), $slug);
        }
        self::assertSame('matic', $this->get('polygon', 'native_token'));
    }

    public function testASecondRunChangesNothing(): void
    {
        foreach (bcc_trust_previous_chain_descriptions() as $slug => $text) {
            $this->put($slug, 'description', $text);
        }
        $this->put('polygon', 'native_token', 'MATIC');
        bcc_trust_refresh_chain_identity();
        $this->put('ethereum', 'description', 'Edited after the refresh.');

        self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, bcc_trust_refresh_chain_identity());

        self::assertSame('Edited after the refresh.', $this->get('ethereum', 'description'));
        self::assertSame(bcc_onchain_chain_identity_defaults()['cosmos'][1], $this->get('cosmos', 'description'));
        self::assertSame('POL', $this->get('polygon', 'native_token'));
    }

    // ── Juno's text once more ───────────────────────────────────────────

    /** What the step above stored for Juno before its text was corrected. */
    private const JUNO_DECEMBER = "Juno is a blockchain where anyone can publish and use apps. People who stake its token, JUNO, vote on changes to the network. This Hall is for people who use Juno.";

    public function testJunosDecemberTextIsReplacedAndOnlyJunos(): void
    {
        $this->put('juno', 'description', self::JUNO_DECEMBER);
        // Another chain that happens to hold the same words is not Juno.
        $this->put('osmosis', 'description', self::JUNO_DECEMBER);

        self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, bcc_trust_refresh_juno_description());

        $new = bcc_onchain_chain_identity_defaults()['juno'][1];
        self::assertNotSame(self::JUNO_DECEMBER, $new);
        self::assertSame($new, $this->get('juno', 'description'));
        self::assertSame(self::JUNO_DECEMBER, $this->get('osmosis', 'description'));

        // A second run finds nothing, whatever staff wrote in between.
        $this->put('juno', 'description', 'Written by staff.');
        self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, bcc_trust_refresh_juno_description());
        self::assertSame('Written by staff.', $this->get('juno', 'description'));
    }

    public function testAnEditedJunoTextIsNeverOverwritten(): void
    {
        foreach (['Written by staff.', self::JUNO_DECEMBER . ' ', strtoupper(self::JUNO_DECEMBER), '', null] as $text) {
            $this->put('juno', 'description', $text);

            self::assertSame(BCC_TRUST_MIGRATION_COMPLETE, bcc_trust_refresh_juno_description());

            self::assertSame($text, $this->get('juno', 'description'));
        }
    }

    public function testAFailedJunoWriteIsNotRecordedAsDone(): void
    {
        $this->put('juno', 'description', self::JUNO_DECEMBER);
        $GLOBALS['wpdb']->failQueriesMatching = '/UPDATE .*SET description/s';

        self::assertSame(BCC_TRUST_MIGRATION_INCOMPLETE, bcc_trust_refresh_juno_description());

        $GLOBALS['wpdb']->clearFaultInjection();
        self::assertSame(self::JUNO_DECEMBER, $this->get('juno', 'description'));
    }

    public function testBothStepsAreRegisteredAsOneTimeMigrationsInOrder(): void
    {
        $mine = array_values(array_filter(
            bcc_trust_pending_migrations(),
            static fn (array $m): bool => in_array($m['id'], ['hall_identity_2026_12_v1', 'juno_description_2026_12_v1'], true)
        ));

        self::assertSame(
            ['bcc_trust_refresh_chain_identity', 'bcc_trust_refresh_juno_description'],
            array_column($mine, 'callback')
        );
        self::assertCount(2, array_unique(array_column($mine, 'done_option')), 'each step remembers itself');
        foreach ($mine as $migration) {
            self::assertTrue(is_callable($migration['callback']));
        }
    }
}
