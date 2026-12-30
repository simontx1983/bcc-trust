<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Core\DB\AdvisoryLock;
use BCC\Trust\Onchain\Repositories\OnchainCircuitBreakerRepository;
use BCC\Trust\Onchain\Support\OnchainCircuitBreaker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * A success writes to the failure counter only when there is a counter.
 *
 * The writes are counted by the database server itself (`Com_delete` and its
 * neighbours for this session), so nothing here depends on how the statement
 * was sent.
 *
 * The other half is what must NOT change: a counter another worker wrote is
 * cleared, although this worker's own copy of the breaker state knows nothing
 * about it. The decision is therefore taken from the row, not from the state.
 */
#[CoversClass(OnchainCircuitBreakerRepository::class)]
#[CoversClass(OnchainCircuitBreaker::class)]
#[Group('mariadb')]
final class BreakerSuccessWritesIntegrationTest extends TestCase
{
    private const CHAIN   = 7715;
    private const COUNTER = '_bcc_cb_counter_7715';

    protected function setUp(): void
    {
        parent::setUp();
        $this->reset();
    }

    protected function tearDown(): void
    {
        global $wpdb;
        $wpdb->failQueriesMatching = null;
        $this->reset();
        parent::tearDown();
    }

    private function reset(): void
    {
        OnchainCircuitBreaker::forgetForEndpointChange(self::CHAIN);
        delete_option('bcc_onchain_last_success_' . self::CHAIN);
        AdvisoryLock::release('bcc_cb_probe_' . self::CHAIN);
    }

    /** Write statements this session has sent so far, by the server's count. */
    private function writes(): int
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SHOW SESSION STATUS WHERE Variable_name IN
             ('Com_insert', 'Com_update', 'Com_replace', 'Com_delete')"
        );
        self::assertCount(4, $rows);

        return array_sum(array_map(static fn ($row): int => (int) $row->Value, $rows));
    }

    /** The row itself, past every cache. */
    private function counter(): ?int
    {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::COUNTER
        ));

        return $value === null ? null : (int) $value;
    }

    public function testAHundredSuccessesOnAHealthyChainWriteNothingToTheCounter(): void
    {
        $before = $this->writes();

        for ($i = 0; $i < 100; $i++) {
            OnchainCircuitBreaker::recordSuccess(self::CHAIN);
        }

        self::assertSame(0, $this->writes() - $before);
    }

    public function testAStoredCounterIsClearedWithOneWrite(): void
    {
        OnchainCircuitBreakerRepository::incrementFailureCounter(self::COUNTER);
        OnchainCircuitBreakerRepository::incrementFailureCounter(self::COUNTER);
        self::assertSame(2, $this->counter());
        $before = $this->writes();

        OnchainCircuitBreaker::recordSuccess(self::CHAIN);
        OnchainCircuitBreaker::recordSuccess(self::CHAIN);

        self::assertSame(1, $this->writes() - $before);
        self::assertNull($this->counter());
    }

    /**
     * Two workers: the other one recorded failures, this one still sees a
     * chain without any.
     */
    public function testACounterFromAnotherWorkerIsClearedAlthoughThisOneSeesNoFailures(): void
    {
        OnchainCircuitBreaker::recordSuccess(self::CHAIN);
        for ($i = 0; $i < 4; $i++) {
            OnchainCircuitBreakerRepository::incrementFailureCounter(self::COUNTER);
        }
        self::assertSame(OnchainCircuitBreaker::PHASE_CLOSED, OnchainCircuitBreaker::phase(self::CHAIN));

        OnchainCircuitBreaker::recordSuccess(self::CHAIN);
        self::assertNull($this->counter());

        // Failures before a success do not count towards the next opening.
        for ($i = 0; $i < OnchainCircuitBreaker::FAILURE_THRESHOLD - 1; $i++) {
            OnchainCircuitBreaker::recordFailure(self::CHAIN);
        }
        self::assertSame(OnchainCircuitBreaker::PHASE_CLOSED, OnchainCircuitBreaker::phase(self::CHAIN));
        OnchainCircuitBreaker::recordFailure(self::CHAIN);
        self::assertSame(OnchainCircuitBreaker::PHASE_OPEN, OnchainCircuitBreaker::phase(self::CHAIN));
    }

    /** "Could not look" is not "there is none". */
    public function testTheCounterIsStillClearedWhenLookingForItFails(): void
    {
        global $wpdb;
        OnchainCircuitBreakerRepository::incrementFailureCounter(self::COUNTER);

        $wpdb->failQueriesMatching = '/^\s*SELECT.*option_name/is';
        OnchainCircuitBreakerRepository::deleteCounter(self::COUNTER);
        $wpdb->failQueriesMatching = null;

        self::assertNull($this->counter());
    }

    public function testOnlyTheNamedCounterIsCleared(): void
    {
        OnchainCircuitBreakerRepository::incrementFailureCounter(self::COUNTER);
        OnchainCircuitBreakerRepository::incrementFailureCounter(self::COUNTER . '0');

        OnchainCircuitBreakerRepository::deleteCounter(self::COUNTER);

        global $wpdb;
        self::assertSame(1, (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = '" . self::COUNTER . "0'"
        ));
        OnchainCircuitBreakerRepository::deleteCounter(self::COUNTER . '0');
    }
}
