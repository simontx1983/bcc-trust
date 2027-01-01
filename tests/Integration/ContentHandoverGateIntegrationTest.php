<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Integration;

use BCC\Trust\Core\Security\ContentHandoverGate;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Which administrators can hand their content over, asked of real claim rows. */
#[Group('integration')]
#[Group('mariadb')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ContentHandoverGateIntegrationTest extends TestCase
{
    private const BOSS = 986811;
    private const BOB  = 986812;
    private const PAGE = 986821;

    protected function setUp(): void
    {
        global $wpdb;
        require_once dirname(__DIR__) . '/Stubs/content-handover-stubs.php';
        $wpdb->clearFaultInjection();
        $this->purge();
        \HandoverWorld::$admins = [self::BOSS];
        ContentHandoverGate::register();
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']->clearFaultInjection();
        $this->purge();
    }

    private function purge(): void
    {
        self::assertNotFalse($GLOBALS['wpdb']->query('DELETE FROM ' . $GLOBALS['wpdb']->posts . ' WHERE ID = ' . self::PAGE));
        self::assertNotFalse($GLOBALS['wpdb']->query('DELETE FROM ' . ClaimRepository::table() . ' WHERE user_id IN (' . self::BOSS . ', ' . self::BOB . ')'));
    }

    private static function claim(int $userId, string $type, string $role, string $status, string $method): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query($wpdb->prepare(
            'INSERT INTO ' . ClaimRepository::table() . ' (user_id, entity_type, entity_id, wallet_address, chain_id, claim_role, status, verification_method) VALUES (%d, %s, ' . self::PAGE . ', %s, 0, %s, %s, %s)',
            $userId,
            $type,
            '',
            $role,
            $status,
            $method
        )), $wpdb->last_error);
    }

    /** @return iterable<string, array{int, string, string, string, string, bool}> */
    public static function claims(): iterable
    {
        yield 'proven by a wallet'         => [self::BOSS, 'validator', 'operator', 'verified', 'wallet', true];
        yield 'linked by staff'            => [self::BOSS, 'validator', 'operator', 'verified', 'staff', true];
        yield 'a collection'               => [self::BOSS, 'collection', 'creator', 'verified', 'wallet', true];
        yield 'ended'                      => [self::BOSS, 'validator', 'operator', 'revoked', 'wallet', false];
        yield 'on somebody else\'s team'   => [self::BOSS, 'page', 'representative', 'active', 'invite', false];
        yield 'somebody else\'s'           => [self::BOB, 'validator', 'operator', 'verified', 'wallet', false];
    }

    #[DataProvider('claims')]
    public function testAnAdministratorWhoHoldsAPageIsRefused(int $holder, string $type, string $role, string $status, string $method, bool $refused): void
    {
        self::claim($holder, $type, $role, $status, $method);

        try {
            \HandoverWorld::deleteUser(self::BOSS, self::BOB);
            $stopped = false;
        } catch (\HandoverStopped $e) {
            $stopped = $e->args['response'] === 400;
        }
        self::assertSame($refused, $stopped);
        self::assertSame($refused ? [] : ['content of ' . self::BOSS . ' to ' . self::BOB, 'account ' . self::BOSS . ' deleted'], \HandoverWorld::$done);
    }

    /** @return iterable<string, array{int, string, string, string, bool}> */
    public static function endedClaims(): iterable
    {
        yield 'the page is still theirs'     => [self::BOSS, 'page', 'operator', 'revoked', true];
        yield 'theirs, as its creator'       => [self::BOSS, 'page', 'creator', 'revoked', true];
        yield 'its row still says verified'  => [self::BOSS, 'page', 'operator', 'verified', true];
        yield 'the page is free'             => [0, 'page', 'operator', 'revoked', false];
        yield 'somebody else has it'         => [self::BOB, 'page', 'operator', 'revoked', false];
        yield 'they were only on its team'   => [self::BOSS, 'page', 'representative', 'revoked', false];
        yield 'a validator with its number'  => [self::BOSS, 'validator', 'operator', 'revoked', false];
        yield 'a page they made without one' => [self::BOSS, 'page', '', '', false];
    }

    /** A page follows its claim until PageOwnershipAligner has freed it. */
    #[DataProvider('endedClaims')]
    public function testAPageThatIsNotFreedYetIsNotHandedOver(int $author, string $type, string $role, string $status, bool $refused): void
    {
        global $wpdb;
        self::assertNotFalse($wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->posts} (ID, post_type, post_status, post_author) VALUES (%d, 'peepso-page', 'publish', %d)", self::PAGE, $author)), $wpdb->last_error);
        if ($role !== '') {
            self::claim(self::BOSS, $type, $role, $status, 'staff');
        }

        try {
            \HandoverWorld::deleteUser(self::BOSS, self::BOB);
            $stopped = false;
        } catch (\HandoverStopped $e) {
            $stopped = $e->args['response'] === 400;
        }
        self::assertSame($refused, $stopped);
    }

    /** @return iterable<string, array{string, string}> */
    public static function failures(): iterable
    {
        foreach (['the claims' => 'SELECT id FROM', 'the pages not freed yet' => 'SELECT c.id FROM'] as $what => $read) {
            yield $what . ', with an error' => ['failQueriesMatching', $read];
            yield $what . ', silently'      => ['failSilentlyMatching', $read];
        }
    }

    #[DataProvider('failures')]
    public function testAReadThatFailsIsNotAnEmptyAnswer(string $failure, string $read): void
    {
        global $wpdb;
        $wpdb->{$failure} = '/' . preg_quote($read . ' ' . ClaimRepository::table(), '/') . '/';

        try {
            \HandoverWorld::deleteUser(self::BOSS, self::BOB);
            self::fail('it went on');
        } catch (\HandoverStopped $e) {
            self::assertSame(503, $e->args['response']);
        }
        self::assertSame(1, $wpdb->injectedFailures + $wpdb->silentFailures);
        self::assertSame([], \HandoverWorld::$done);
    }
}
