<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Tests\Unit;

use BCC\Trust\Onchain\Repositories\ValidatorAddressRepository;
use BCC\Trust\Tests\Support\CoreSibling;
use BCC\Trust\Tests\Support\WpdbFailedStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Which search texts are looked up as an address at all, and which tables
 * such a lookup reads. What it finds is FindValidatorByAddressIntegrationTest.
 */
#[CoversClass(ValidatorAddressRepository::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ValidatorAddressRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        defined('ABSPATH') || define('ABSPATH', sys_get_temp_dir() . '/');
        eval('namespace BCC\Core\DB; final class DB { public static function table(string $n): string { return "wp_bcc_" . $n; } }');
        foreach (['ProbesReads', 'PeepSoPagePrivacy', 'PeepSoPageRepository'] as $class) {
            require_once CoreSibling::require("src/Repositories/{$class}.php");
        }
        eval('namespace BCC\Core\Log; final class Logger { /** @var list<string> */ public static array $lines = []; public static function error(string $m, array $c = []): void { self::$lines[] = $m . " " . json_encode($c); } }');
        $GLOBALS['wpdb'] = new class {
            use WpdbFailedStatement;

            public string $posts      = 'wp_posts';
            public string $postmeta   = 'wp_postmeta';
            public string $last_error = '';
            /** @var list<object> */
            public array $last_result = [];
            /** @var list<string> */
            public array $ran = [];

            public function prepare(string $sql, mixed ...$args): string
            {
                return vsprintf(str_replace('%s', "'%s'", $sql), $args);
            }

            public function query(string $sql): int|false
            {
                $this->ran[]      = $sql;
                $this->last_error = '';
                if ($this->statementFails($sql)) {
                    return false;
                }
                $this->last_result = str_contains($sql, 'operator_address')
                    ? [(object) ['id' => '7', 'address' => 'MadeUpNodeMadeUpNodeMadeUpNodeMadeUpNode11']]
                    : [(object) ['validator_id' => '7', 'page_id' => '70', 'slug' => 'made-up']];

                return 1;
            }
        };
    }

    /** @return iterable<string, array{string}> */
    public static function ordinaryTexts(): iterable
    {
        foreach ([
            '', 'a', 'everstake', 'Everstake Validator', 'cosmos', 'cosmosvaloper1', 'near', '.near', 'nearly there', 'staking on near',
            str_repeat('a', 31), str_repeat('a', 51), str_repeat('0', 40), 'https://example.org/v/some-validator-with-a-long-name',
            'cosmosvaloper1' . str_repeat('q', 37), '1' . str_repeat('0', 40), 'a.near b.near', str_repeat('g', 64),
            '0x' . str_repeat('ab', 20), 'MadeUpNodeMadeUpNode MadeUpNodeMadeUpNode11', "MadeUpNodeMadeUpNodeMadeUpNodeMadeUp\u{200B}Node",
        ] as $text) {
            yield "'{$text}'" => [$text];
        }
    }

    #[DataProvider('ordinaryTexts')]
    public function testAnOrdinaryTextCostsNoRead(string $text): void
    {
        self::assertSame([], ValidatorAddressRepository::pageIdsFor($text));
        self::assertSame([], $GLOBALS['wpdb']->ran);
    }

    /** @return iterable<string, array{string}> */
    public static function addresses(): iterable
    {
        yield 'base58, 32'   => [str_repeat('a', 32)];
        yield 'base58, 50'   => [str_repeat('a', 50)];
        yield 'prefix, 38'   => ['cosmosvaloper1' . str_repeat('0', 38)];
        yield 'in capitals'  => ['THOR1' . str_repeat('0', 38)];
        yield 'NEAR'         => ['made-up_1.pool.near'];
        yield 'NEAR, hex'    => [str_repeat('0f', 32)];
        yield 'spaces around' => ['  made-up.near '];
    }

    #[DataProvider('addresses')]
    public function testAWholeAddressIsLookedUp(string $text): void
    {
        // The row the database offers carries another address, so nothing is found.
        self::assertSame([], ValidatorAddressRepository::pageIdsFor($text));
        self::assertCount(1, $GLOBALS['wpdb']->ran);
    }

    public function testAFailedLookupIsReportedWithoutTheAddress(): void
    {
        $address = 'MadeUpNodeMadeUpNodeMadeUpNodeMadeUpNode11';
        $file    = (string) tempnam(sys_get_temp_dir(), 'bcc-read-log');
        $before  = (string) ini_get('error_log');
        ini_set('error_log', $file);
        try {
            $GLOBALS['wpdb']->failsOn   = 'operator_address';
            $GLOBALS['wpdb']->failsWith = "Unknown column '{$address}' in 'WHERE'";

            self::assertNull(ValidatorAddressRepository::pageIdsFor($address), 'a failed read is not "nobody has it"');

            self::assertStringContainsString($address, $GLOBALS['wpdb']->ran[0], 'the read that failed held the address');
            self::assertSame('', file_get_contents($file), 'nothing from WordPress');
            self::assertSame(
                ['[ValidatorAddressRepository] the address lookup failed {"db_error":"Unknown column ..."}'],
                \BCC\Core\Log\Logger::$lines
            );
            self::assertStringNotContainsString($address, $GLOBALS['wpdb']->last_error);
        } finally {
            ini_set('error_log', $before);
            @unlink($file);
        }
    }

    /** The address is known, but the read of its page failed. */
    public function testAFailedReadOfThePageIsNoAnswerEither(): void
    {
        $GLOBALS['wpdb']->failsOn   = 'wp_postmeta';
        $GLOBALS['wpdb']->failsWith = 'made-up failure';

        // WordPress reports this read too: it holds numbers only.
        $file   = (string) tempnam(sys_get_temp_dir(), 'bcc-read-log');
        $before = (string) ini_set('error_log', $file);
        try {
            self::assertNull(ValidatorAddressRepository::pageIdsFor('MadeUpNodeMadeUpNodeMadeUpNodeMadeUpNode11'));
        } finally {
            ini_set('error_log', $before);
            @unlink($file);
        }
        self::assertCount(2, $GLOBALS['wpdb']->ran);
        self::assertCount(1, \BCC\Core\Log\Logger::$lines, 'the failure stays visible');
    }

    /** Only the validator table, the networks and the page: nothing about a member. */
    public function testItReadsNothingAboutAMember(): void
    {
        self::assertSame([70], ValidatorAddressRepository::pageIdsFor('MadeUpNodeMadeUpNodeMadeUpNodeMadeUpNode11'));

        preg_match_all('/\bwp_\w+/', implode("\n", $GLOBALS['wpdb']->ran), $tables);
        $tables = array_values(array_unique($tables[0]));
        sort($tables);
        self::assertSame(['wp_bcc_chains', 'wp_bcc_onchain_validators', 'wp_postmeta', 'wp_posts'], $tables);
        self::assertDoesNotMatchRegularExpression('/user|author|wallet|claim/i', implode("\n", $GLOBALS['wpdb']->ran));
    }
}
