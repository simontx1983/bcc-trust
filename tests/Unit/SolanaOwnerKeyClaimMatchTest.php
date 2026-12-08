<?php

declare(strict_types=1);

namespace BCC\Trust\Tests\Unit;

use BCC\Trust\Onchain\Services\ClaimService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The Solana owner-key match a validator claim runs (rev 3.13 §3), through
 * the real SolanaVoteAuthorityFetcher over a scripted wire:
 *
 *  - the member AND the validator are rate limited BEFORE any read, and a
 *    refused limit reads nothing;
 *  - only the STORED vote account and identity are sent;
 *  - a linked wallet equal to the identity is never a candidate (R5), and
 *    with no candidate nothing is limited or read;
 *  - an answer the endpoints cannot settle is "not now", never "your wallet
 *    does not match".
 *
 * Separate processes: the Throttle stub and the endpoint constant must not leak.
 */
#[CoversClass(ClaimService::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SolanaOwnerKeyClaimMatchTest extends TestCase
{
    private const USER      = 42;
    private const VALIDATOR = 9;
    private const CHAIN     = 19;
    private const VOTE      = 'VVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVV';
    private const NODE      = 'NNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNN';
    private const OWNER     = 'WWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWW';
    private const OTHER     = 'XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../Stubs/solana-vote-authority-stubs.php';
        \BccSolanaWire::reset();
        if (!defined('BCC_HELIUS_RPC_URL')) {
            define('BCC_HELIUS_RPC_URL', 'https://mainnet.helius-rpc.test/?api-key=TESTKEY');
        }
        if (!class_exists('\\BCC\\Core\\Security\\Throttle', false)) {
            eval('namespace BCC\\Core\\Security; final class Throttle { public static function allow(string $action, int $limit = 10, int $window = 60, ?string $key = null, bool $countDenied = true): bool { $GLOBALS["__throttle"][] = [$action, $limit, $window, $key]; return !in_array($key, $GLOBALS["__throttle_deny"], true); } }');
        }
        $GLOBALS['__throttle']      = [];
        $GLOBALS['__throttle_deny'] = [];
    }

    /** Both endpoints answer the vote account with $withdrawer and $node. */
    private static function chainSays(string $withdrawer, string $node = self::NODE): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount($withdrawer, $node));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount($withdrawer, $node));
    }

    /**
     * @param list<array{0: string, 1: int}> $wallets [address, chain id]
     * @return array<string, mixed>
     */
    private static function match(array $wallets, string $vote = self::VOTE): array
    {
        $m = new ReflectionMethod(ClaimService::class, 'matchOwnerKey');
        $m->setAccessible(true);

        $result = $m->invoke(
            null,
            self::USER,
            array_map(static fn (array $w): object => (object) ['wallet_address' => $w[0], 'chain_id' => $w[1]], $wallets),
            (object) ['id' => self::VALIDATOR, 'chain_id' => self::CHAIN, 'operator_address' => self::NODE, 'vote_account' => $vote]
        );
        self::assertIsArray($result);

        return $result;
    }

    /** @return list<array{0: string, 1: int, 2: int, 3: string}> */
    private static function expectedLimits(): array
    {
        return [
            ['solana_owner_key_claim', 5, 600, 'bcc_throttle_solana_owner_key_claim_user_' . self::USER],
            ['solana_owner_key_claim', 20, 600, 'bcc_throttle_solana_owner_key_claim_validator_' . self::VALIDATOR],
        ];
    }

    public function testTheWalletHoldingTheWithdrawAuthorityIsTheMatch(): void
    {
        self::chainSays(self::OWNER);

        $result = self::match([[self::OTHER, self::CHAIN], [self::OWNER, self::CHAIN]]);

        self::assertSame(['match' => ['wallet_address' => self::OWNER, 'chain_id' => self::CHAIN, 'role' => 'operator', 'owner_key' => true]], $result);
        self::assertSame(self::expectedLimits(), $GLOBALS['__throttle'], 'the member and the validator, each limited once');
    }

    public function testOnlyTheStoredVoteAccountIsRead(): void
    {
        self::chainSays(self::OWNER);

        self::match([[self::OWNER, self::CHAIN]]);

        self::assertCount(2, \BccSolanaWire::$bodies, 'one read per endpoint');
        foreach (\BccSolanaWire::$bodies as [, $body]) {
            $request = json_decode($body, true);
            self::assertSame('getAccountInfo', $request['method'] ?? null);
            self::assertSame(self::VOTE, $request['params'][0] ?? null);
            self::assertStringNotContainsString(self::OWNER, $body, 'never a value the member supplied');
        }
    }

    public function testARefusedMemberLimitReadsNothing(): void
    {
        self::chainSays(self::OWNER);
        $GLOBALS['__throttle_deny'] = ['bcc_throttle_solana_owner_key_claim_user_' . self::USER];

        self::assertSame('rate_limited', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null);
        self::assertSame([], \BccSolanaWire::$bodies);
    }

    public function testARefusedValidatorLimitReadsNothing(): void
    {
        self::chainSays(self::OWNER);
        $GLOBALS['__throttle_deny'] = ['bcc_throttle_solana_owner_key_claim_validator_' . self::VALIDATOR];

        self::assertSame('rate_limited', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null);
        self::assertSame(self::expectedLimits(), $GLOBALS['__throttle']);
        self::assertSame([], \BccSolanaWire::$bodies);
    }

    /** R5: the identity key is proven only through its own challenge, never as a linked wallet. */
    public function testTheIdentityWalletIsNeverACandidate(): void
    {
        self::chainSays(self::NODE);

        self::assertSame(['match' => null], self::match([[self::NODE, self::CHAIN]]));
        self::assertSame([], $GLOBALS['__throttle'], 'no candidate: nothing is limited');
        self::assertSame([], \BccSolanaWire::$bodies, 'and nothing is read');
    }

    public function testNoWalletOnTheChainReadsNothing(): void
    {
        self::assertSame(['match' => null], self::match([[self::OWNER, self::CHAIN + 1]]));
        self::assertSame([], $GLOBALS['__throttle']);
        self::assertSame([], \BccSolanaWire::$bodies);
    }

    public function testAnAgreedWithdrawerNoWalletHoldsIsNoMatch(): void
    {
        self::chainSays(self::OTHER);

        self::assertSame(['match' => null], self::match([[self::OWNER, self::CHAIN]]));
    }

    /** "Not now": the endpoints disagree, the chain names another identity, or there is no vote account on record. */
    public function testAnAnswerTheEndpointsCannotSettleIsNotNow(): void
    {
        \BccSolanaWire::route('helius-rpc.test', \BccSolanaWire::voteAccount(self::OWNER, self::NODE));
        \BccSolanaWire::route('mainnet-beta', \BccSolanaWire::voteAccount(self::OTHER, self::NODE));
        self::assertSame('owner_key_unavailable', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null);

        \BccSolanaWire::reset();
        self::chainSays(self::OWNER, self::OTHER);
        self::assertSame('owner_key_unavailable', self::match([[self::OWNER, self::CHAIN]])['error'] ?? null, 'the stored identity must be the one the chain names');

        \BccSolanaWire::reset();
        self::assertSame('owner_key_unavailable', self::match([[self::OWNER, self::CHAIN]], '')['error'] ?? null);
        self::assertSame([], \BccSolanaWire::$bodies, 'no vote account on record: nothing is read');
    }
}
