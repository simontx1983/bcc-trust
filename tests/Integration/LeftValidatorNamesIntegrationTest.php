<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\ValidatorNameRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\LeftValidatorNames;
use BCC\Trust\Onchain\Support\ValidatorIndexCleanRuns;
use BCC\Trust\Onchain\Support\ValidatorStatusProjection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Names for Solana validators that are no longer on the chain's list, on the
 * real validators table: who gets one, who keeps theirs, and two validators
 * that publish the same one.
 */
#[Group('integration')]
#[Group('mariadb')]
#[CoversClass(LeftValidatorNames::class)]
#[CoversClass(ValidatorNameRepository::class)]
final class LeftValidatorNamesIntegrationTest extends TestCase
{
    private const LEFT    = 'LeftAaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa1';
    private const LEFT_2  = 'LeftBbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb2';
    private const RUNNING = 'RunsCccccccccccccccccccccccccccccccccccccccc3';

    private const BEFORE = '2026-12-01 00:00:00';
    private const CUTOFF = '2026-12-10 00:00:00';
    private const NEWEST = '2026-12-10 04:00:00';

    private int $chainId = 0;

    /** @var mixed */
    private $names;

    /** @var mixed */
    private $cleanRuns;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['wpdb']->clearFaultInjection();
        $chainId = ChainRepository::resolveIdAnyState('solana');
        self::assertIsInt($chainId);
        $this->chainId   = $chainId;
        $this->names     = get_transient('bcc_sol_names_' . $chainId);
        $this->cleanRuns = get_option(ValidatorIndexCleanRuns::OPTION, []);
        $this->clear();
        $this->cleanRunsAt(self::NEWEST, self::CUTOFF);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->clear();
        set_transient('bcc_sol_names_' . $this->chainId, $this->names, 3600);
        update_option(ValidatorIndexCleanRuns::OPTION, $this->cleanRuns, false);
        ValidatorStatusProjection::reset();
        parent::tearDown();
    }

    public function testAValidatorThatLeftGetsItsPublishedName(): void
    {
        $this->validator(self::LEFT, self::short(self::LEFT), self::BEFORE);
        $this->validator(self::LEFT_2, null, null);
        $this->published([self::LEFT => " Old\u{200B} Anchor ", self::LEFT_2 => 'Never Listed']);

        LeftValidatorNames::run();

        self::assertSame('Old Anchor', $this->moniker(self::LEFT), 'cleaned like every other name');
        self::assertSame('Never Listed', $this->moniker(self::LEFT_2));
    }

    public function testTheRunningOneKeepsASharedNameAndTheOneThatLeftGetsItsShortAddress(): void
    {
        $this->validator(self::RUNNING, 'Anchor Staking', self::NEWEST);
        $this->validator(self::LEFT, self::short(self::LEFT), self::BEFORE);
        // The running one's name is known from an earlier run only.
        $this->published([self::LEFT => 'ANCHOR staking']);

        LeftValidatorNames::run();

        self::assertSame('Anchor Staking', $this->moniker(self::RUNNING));
        self::assertSame('ANCHOR staking (Left...aaa1)', $this->moniker(self::LEFT));
    }

    public function testANameStoredBeforeTheKeyWasChangedIsMarkedToo(): void
    {
        // Named while it was on the list; its operator now runs another key.
        $this->validator(self::LEFT, 'Anchor Staking', self::BEFORE);
        $this->validator(self::RUNNING, 'Anchor Staking', self::CUTOFF);
        $this->published([self::RUNNING => 'Anchor Staking', self::LEFT => 'Anchor Staking']);

        LeftValidatorNames::run();
        LeftValidatorNames::run();

        self::assertSame('Anchor Staking', $this->moniker(self::RUNNING));
        self::assertSame('Anchor Staking (Left...aaa1)', $this->moniker(self::LEFT), 'once, not twice');
    }

    public function testTwoThatLeftWithOneNameAreBothMarked(): void
    {
        $this->validator(self::LEFT, self::short(self::LEFT), self::BEFORE);
        $this->validator(self::LEFT_2, self::short(self::LEFT_2), self::BEFORE);
        $this->published([self::LEFT => 'Twin', self::LEFT_2 => 'Twin']);

        LeftValidatorNames::run();

        self::assertSame('Twin (Left...aaa1)', $this->moniker(self::LEFT));
        self::assertSame('Twin (Left...bbb2)', $this->moniker(self::LEFT_2));
    }

    public function testAStoredNameIsNeverReplacedByNothing(): void
    {
        $this->validator(self::LEFT, 'Kept Name', self::BEFORE);
        $this->validator(self::RUNNING, 'Kept Name', self::NEWEST);

        foreach ([[], ['somebody-else' => 'X'], [self::LEFT => ''], [self::LEFT => "\u{200B}"], [self::LEFT => 'https://example.test']] as $published) {
            $this->published($published);
            LeftValidatorNames::run();
            self::assertSame('Kept Name', $this->moniker(self::LEFT), (string) json_encode($published));
        }

        set_transient('bcc_sol_names_' . $this->chainId, ['failed' => true], 3600);
        LeftValidatorNames::run();
        self::assertSame('Kept Name', $this->moniker(self::LEFT), 'the names could not be read');
    }

    public function testAValidatorOnTheListIsLeftToTheIndexRun(): void
    {
        $this->validator(self::RUNNING, self::short(self::RUNNING), self::CUTOFF);
        $this->published([self::RUNNING => 'Anchor Staking']);

        LeftValidatorNames::run();

        self::assertSame(self::short(self::RUNNING), $this->moniker(self::RUNNING));
    }

    public function testNobodyIsJudgedToHaveLeftAfterOneCleanRun(): void
    {
        $this->validator(self::LEFT, self::short(self::LEFT), self::BEFORE);
        $this->published([self::LEFT => 'Old Anchor']);
        $this->cleanRunsAt(self::NEWEST);

        LeftValidatorNames::run();

        self::assertSame(self::short(self::LEFT), $this->moniker(self::LEFT));
    }

    public function testANameChangedMeanwhileIsNotOverwritten(): void
    {
        $id = $this->validator(self::LEFT, 'Now', self::BEFORE);

        self::assertFalse(ValidatorNameRepository::compareAndSet($id, 'now', 'Other'), 'another spelling is another name');
        self::assertFalse(ValidatorNameRepository::compareAndSet($id, null, 'Other'));
        self::assertSame('Now', $this->moniker(self::LEFT));
        self::assertTrue(ValidatorNameRepository::compareAndSet($id, 'Now', "100% O'Brien %s"));
        self::assertSame("100% O'Brien %s", $this->moniker(self::LEFT));
    }

    // ── Fixture ───────────────────────────────────────────────────────

    private static function short(string $address): string
    {
        return substr($address, 0, 6) . '...' . substr($address, -4);
    }

    private function validator(string $address, ?string $moniker, ?string $lastListed): int
    {
        global $wpdb;
        self::assertNotFalse($wpdb->insert(ValidatorRepository::table(), [
            'operator_address' => $address,
            'chain_id'         => $this->chainId,
            'moniker'          => $moniker,
            'status'           => $lastListed === null || $lastListed < self::CUTOFF ? 'inactive' : 'active',
            'last_indexed_at'  => $lastListed,
            'fetched_at'       => self::BEFORE,
            'expires_at'       => self::BEFORE,
        ]), (string) $wpdb->last_error);

        return (int) $wpdb->insert_id;
    }

    private function moniker(string $address): ?string
    {
        global $wpdb;
        $name = $wpdb->get_var($wpdb->prepare(
            'SELECT moniker FROM `' . ValidatorRepository::table() . '` WHERE chain_id = %d AND operator_address = %s LIMIT 1',
            $this->chainId,
            $address
        ));
        self::assertSame('', (string) $wpdb->last_error);

        return $name === null ? null : (string) $name;
    }

    /** @param array<string, string> $names */
    private function published(array $names): void
    {
        set_transient('bcc_sol_names_' . $this->chainId, ['raw' => $names, 'logos' => []], 3600);
    }

    private function cleanRunsAt(string ...$newestFirst): void
    {
        update_option(ValidatorIndexCleanRuns::OPTION, [$this->chainId => $newestFirst], false);
        ValidatorStatusProjection::reset();
    }

    private function clear(): void
    {
        global $wpdb;
        foreach ([self::LEFT, self::LEFT_2, self::RUNNING] as $address) {
            $wpdb->delete(ValidatorRepository::table(), ['operator_address' => $address]);
        }
    }
}
