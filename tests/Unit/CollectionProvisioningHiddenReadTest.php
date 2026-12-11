<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit;

use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Tests\Support\CoreSibling;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real repository SQL producer; no storage writes or connection required. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CollectionProvisioningHiddenReadTest extends TestCase
{
    private object $db;

    protected function setUp(): void
    {
        parent::setUp();
        require_once CoreSibling::require('src/DB/DB.php');
        $this->db = new class {
            public string $prefix = 'wp_';
            public string $last_error = '';
            public string $sql = '';
            public bool $fail = false;

            public function prepare(string $sql, mixed ...$args): string
            {
                foreach ($args as $value) {
                    $sql = (string) preg_replace('/%[ds]/', is_string($value) ? "'" . $value . "'" : (string) $value, $sql, 1);
                }
                return $sql;
            }

            public function get_row(string $sql): ?object
            {
                $this->sql = $sql;
                $this->last_error = $this->fail ? 'read unavailable' : '';
                if ($this->fail) {
                    return null;
                }
                $row = (object) ['id' => '42'];
                // A missing projection must stay missing rather than being
                // supplied by the fake independently of the real query.
                if (str_contains($sql, 'AS is_hidden')) {
                    $row->is_hidden = '1';
                }
                return $row;
            }

            public function get_results(string $sql): array
            {
                $this->sql = $sql;
                $this->last_error = '';
                return [];
            }
        };
        $GLOBALS['wpdb'] = $this->db;
    }

    public function testProvisioningRowProjectsAuthoritativeHiddenState(): void
    {
        $read = CollectionRepository::readProvisioningRow(42);
        self::assertTrue($read['available']);
        self::assertSame('1', $read['row']->is_hidden);
        self::assertStringContainsString('FROM wp_bcc_nft_spam_contracts s', $this->db->sql);
        self::assertStringContainsString('s.chain_id = c.chain_id', $this->db->sql);
        self::assertStringContainsString('s.contract_address = LOWER(c.contract_address)', $this->db->sql);
        self::assertStringContainsString("s.rule = 'deny'", $this->db->sql);
        self::assertStringContainsString('WHERE c.id = 42', $this->db->sql);
    }

    public function testRequestedQueueExcludesTheSameHiddenPredicateAndStaysBounded(): void
    {
        CollectionRepository::listRequested(17, 900);
        self::assertMatchesRegularExpression('/AND NOT \(EXISTS \(/', $this->db->sql);
        self::assertStringContainsString('FROM wp_bcc_nft_spam_contracts s', $this->db->sql);
        self::assertStringContainsString("s.rule = 'deny'", $this->db->sql);
        self::assertStringContainsString('AND c.id > 17', $this->db->sql);
        self::assertStringContainsString('LIMIT 200', $this->db->sql);
    }
}
