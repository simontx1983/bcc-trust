<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Tests\Unit {

    use BCC\Trust\Onchain\Services\ClaimReverifySweepService;
    use BCC\Trust\Onchain\Support\ProviderRequestBudget;
    use BCC\Trust\Onchain\ValueObjects\EligibilityVerdict;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\DataProvider;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;

    /**
     * F-14 PR B2: the weekly re-verify sweep.
     *
     * KEEP / REVOKE / UNKNOWN per claim; UNKNOWN (or any throw) NEVER revokes.
     * Report mode (the default) only audits what it would revoke; enforce mode
     * revokes and rings the claimant's bell. Validator: a gone row or a wallet
     * that no longer proves the operator revokes; a jailed validator is kept;
     * a STORED Cosmos operator that does not decode is unknown, never a revoke.
     * Holder: INELIGIBLE revokes, an exhausted budget stops the tick on that
     * claim. Creator (PR C): owner() names one of the claimant's wallets = keep,
     * another non-zero address that a second source confirms = revoke, anything
     * else (renounced, unreadable, unconfirmed, non-EVM) = unknown.
     */
    #[CoversClass(ClaimReverifySweepService::class)]
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class ClaimReverifySweepTest extends TestCase
    {
        // A Cosmos operator and the same 20 bytes as an account address.
        private const VALOPER = 'cosmosvaloper1qy352euf40x77qfrg4ncn27dauqjx3t8vjukmd';
        private const ACCOUNT = 'cosmos1qy352euf40x77qfrg4ncn27dauqjx3t8fxgrh7';
        /** A valid account address with DIFFERENT bytes from the operator. */
        private const OTHER_ACCOUNT = 'cosmos1lmwt4xrk2sepplkuh2v8v4pjzrldew5c9hfvs5';
        /** A valid valoper that decodes to 32 bytes (Bech32::encode of 32 × 0x01), not 20. */
        private const VALOPER_32_BYTES = 'cosmosvaloper1qyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqszqgpqyqsvjay5m';

        private const VOTE_ACCOUNT = 'VVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVVV';
        private const NODE_KEY     = 'NNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNN';
        private const OWNER_KEY    = 'WWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWWW';
        private const NEW_OWNER    = 'XXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX';

        protected function setUp(): void
        {
            parent::setUp();
            if (!class_exists('\\BCC\\Core\\Log\\Logger', false)) {
                eval('namespace BCC\\Core\\Log; final class Logger { public static function info(string $m, array $c = []): void {} public static function warning(string $m, array $c = []): void { $GLOBALS["__warnings"][] = [$m, $c]; } public static function error(string $m, array $c = []): void {} }');
            }
            $GLOBALS['__warnings'] = [];
            TestSweep::reset();
        }

        /** @return object */
        private static function validatorClaim(int $id, ?int $entityRow = 9, string $wallet = self::ACCOUNT): object
        {
            return (object) [
                'id' => (string) $id, 'user_id' => '5', 'entity_type' => 'validator', 'entity_id' => '9',
                'wallet_address' => $wallet, 'chain_id' => '3', 'claim_role' => 'operator',
                'entity_row_id' => $entityRow === null ? null : (string) $entityRow,
                'operator_address' => self::VALOPER, 'contract_address' => null,
                'entity_name' => 'Iqlusion', 'chain_slug' => 'cosmos', 'chain_type' => 'cosmos',
            ];
        }

        private static function holderClaim(int $id, string $role = 'holder'): object
        {
            return (object) [
                'id' => (string) $id, 'user_id' => '6', 'entity_type' => 'collection', 'entity_id' => '4',
                'wallet_address' => '0xabc', 'chain_id' => '1', 'claim_role' => $role,
                'entity_row_id' => '4', 'operator_address' => null, 'contract_address' => '0xc0ffee',
                'entity_name' => 'Bad Kids', 'chain_slug' => 'ethereum', 'chain_type' => 'evm',
            ];
        }

        private static function wallet(string $address = self::ACCOUNT, int $chainId = 3): object
        {
            return (object) ['id' => '1', 'wallet_address' => $address, 'chain_id' => (string) $chainId];
        }

        // ── validator claims ────────────────────────────────────────────────

        public function testAValidatorClaimWhoseWalletStillProvesTheOperatorIsKept(): void
        {
            TestSweep::$rows    = [self::validatorClaim(1)];
            TestSweep::$wallets = [5 => [self::wallet()]];

            $stats = (new TestSweep())->sweep();

            self::assertSame(1, $stats['kept']);
            self::assertSame([], TestSweep::$wouldRevoke);
        }

        public function testAGoneWalletLinkIsAWouldRevokeInReportMode(): void
        {
            TestSweep::$rows    = [self::validatorClaim(1)];
            TestSweep::$wallets = [5 => []];

            $stats = (new TestSweep())->sweep();

            self::assertSame('report', $stats['mode']);
            self::assertSame(1, $stats['would_revoke']);
            self::assertSame([[1, 'wallet_link_gone']], TestSweep::$wouldRevoke);
            self::assertSame([], TestSweep::$revoked, 'report mode never revokes');
            self::assertSame([], TestSweep::$bells, 'report mode never rings the bell');
        }

        public function testAWalletOnAnotherChainOrAnotherAddressDoesNotCount(): void
        {
            TestSweep::$rows    = [self::validatorClaim(1)];
            TestSweep::$wallets = [5 => [self::wallet(self::ACCOUNT, 99), self::wallet('cosmos1other')]];

            (new TestSweep())->sweep();

            self::assertSame([[1, 'wallet_link_gone']], TestSweep::$wouldRevoke);
        }

        public function testALinkThatNoLongerProvesTheOperatorRevokes(): void
        {
            // The claim's wallet is still linked, but it is not the operator's
            // account (the operator address changed underneath it). F-648: now
            // returns 'operator_address_mismatch' (chain-side, rings staff).
            $claim = self::validatorClaim(1, 9, self::OTHER_ACCOUNT);
            TestSweep::$rows    = [$claim];
            TestSweep::$wallets = [5 => [self::wallet(self::OTHER_ACCOUNT)]];

            (new TestSweep())->sweep();

            self::assertSame([[1, 'operator_address_mismatch']], TestSweep::$wouldRevoke);
        }

        public function testAGoneValidatorRowRevokes(): void
        {
            TestSweep::$rows = [self::validatorClaim(1, null)];

            (new TestSweep())->sweep();

            self::assertSame([[1, 'validator_row_gone']], TestSweep::$wouldRevoke);
        }

        public function testAFailedWalletReadIsUnknownNeverARevoke(): void
        {
            TestSweep::$rows        = [self::validatorClaim(1)];
            TestSweep::$walletsThrow = true;

            $stats = (new TestSweep())->sweep();

            self::assertSame([], TestSweep::$wouldRevoke);
            self::assertSame(['error' => 1], $stats['skipped_reasons']);
        }

        // ── a stored operator address that does not decode ──────────────────

        /** @return iterable<string, array{string}> */
        public static function undecodableOperators(): iterable
        {
            yield 'bad checksum'          => [substr(self::VALOPER, 0, -1) . 'q'];
            yield 'not bech32 at all'     => ['not-an-operator'];
            yield 'empty'                 => [''];
            yield 'decodes, not 20 bytes' => [self::VALOPER_32_BYTES];
        }

        /**
         * No wallet can ever match a stored Cosmos operator that does not
         * decode to 20 bytes: the ROW is bad, not the link. Unknown, counted,
         * and logged with ids only (never an address).
         */
        #[DataProvider('undecodableOperators')]
        public function testAStoredCosmosOperatorThatDoesNotDecodeIsUnknownNeverARevoke(string $operator): void
        {
            $claim                   = self::validatorClaim(1);
            $claim->operator_address = $operator;
            TestSweep::$rows    = [$claim];
            TestSweep::$wallets = [5 => [self::wallet()]];

            $stats = (new TestSweep())->sweep();

            self::assertSame([], TestSweep::$wouldRevoke);
            self::assertSame(['operator_address_undecodable' => 1], $stats['skipped_reasons']);
            self::assertSame([[
                '[bcc-trust] claim re-verify: stored operator address does not decode, treated as unknown',
                ['claim_id' => 1, 'entity_row_id' => 9, 'chain_id' => 3],
            ]], $GLOBALS['__warnings']);
        }

        public function testTheThirtyTwoByteFixtureReallyDecodes(): void
        {
            $decoded = \BCC\Core\Crypto\Bech32::decode(self::VALOPER_32_BYTES);

            self::assertNotNull($decoded, 'the case must be "decodes, wrong length", not "does not decode"');
            self::assertSame(32, strlen($decoded['bytes']));
        }

        public function testAnUndecodableStoredOperatorIsNeverRevokedInEnforceMode(): void
        {
            $claim                   = self::validatorClaim(1);
            $claim->operator_address = 'not-an-operator';
            TestSweep::$rows    = [$claim];
            TestSweep::$wallets = [5 => [self::wallet()]];
            TestSweep::$enforce = true;

            $stats = (new TestSweep())->sweep();

            self::assertSame(0, $stats['revoked']);
            self::assertSame([], TestSweep::$revoked);
            self::assertSame([], TestSweep::$bells);
        }

        /**
         * The wallet side is the claimant's: a linked wallet that does not decode
         * still revokes. F-648: it is a data fault, not a chain-side change, so
         * the reason stays `wallet_link_gone` and no staff bell rings.
         */
        public function testALinkedWalletThatDoesNotDecodeStillRevokes(): void
        {
            TestSweep::$rows    = [self::validatorClaim(1, 9, 'cosmos1notdecodable')];
            TestSweep::$wallets = [5 => [self::wallet('cosmos1notdecodable')]];

            (new TestSweep())->sweep();

            self::assertSame([[1, 'wallet_link_gone']], TestSweep::$wouldRevoke);
            self::assertSame([], $GLOBALS['__warnings']);
        }

        /** The wallet check runs first: a direct match keeps even an undecodable operator. */
        public function testADirectMatchStillKeepsAnUndecodableOperator(): void
        {
            $claim                   = self::validatorClaim(1, 9, 'not-an-operator');
            $claim->operator_address = 'not-an-operator';
            TestSweep::$rows    = [$claim];
            TestSweep::$wallets = [5 => [self::wallet('not-an-operator')]];

            $stats = (new TestSweep())->sweep();

            self::assertSame(1, $stats['kept']);
            self::assertSame([], $GLOBALS['__warnings']);
        }

        /** Only Cosmos has a decode step: another family's mismatch still revokes, as a mismatch. */
        public function testANonCosmosOperatorMismatchStillRevokes(): void
        {
            $claim                   = self::validatorClaim(1, 9, '0xabc');
            $claim->operator_address = 'not-an-operator';
            $claim->chain_type       = 'evm';
            $claim->chain_slug       = 'ethereum';
            TestSweep::$rows    = [$claim];
            TestSweep::$wallets = [5 => [self::wallet('0xabc')]];

            (new TestSweep())->sweep();

            self::assertSame([[1, 'operator_address_mismatch']], TestSweep::$wouldRevoke);
            self::assertSame([], $GLOBALS['__warnings']);
        }

        /**
         * The decode rule is matchValidator's own: a padded, mixed-case stored
         * operator decodes (trimmed and folded), so it keeps the claimant's
         * validator and revokes another's. Neither reads as undecodable.
         * F-648: when operator decodes but wallet doesn't match, the reason is
         * now 'operator_address_mismatch' (chain-side, rings staff).
         */
        public function testThePaddedMixedCaseOperatorFollowsTheClaimTimeRule(): void
        {
            $operator = ' ' . ucfirst(self::VALOPER) . ' ';
            $mine     = self::validatorClaim(1);
            $mine->operator_address = $operator;
            $theirs   = self::validatorClaim(2, 9, self::OTHER_ACCOUNT);
            $theirs->operator_address = $operator;
            TestSweep::$rows    = [$mine, $theirs];
            TestSweep::$wallets = [5 => [self::wallet(), self::wallet(self::OTHER_ACCOUNT)]];

            $stats = (new TestSweep())->sweep();

            self::assertSame(1, $stats['kept']);
            self::assertSame([[2, 'operator_address_mismatch']], TestSweep::$wouldRevoke);
            self::assertSame([], $GLOBALS['__warnings']);
        }

        /** F-648: report mode only audits a mismatch; it revokes nothing and rings nothing. */
        public function testReportModeOnlyAuditsAnOperatorMismatch(): void
        {
            $claim                   = self::validatorClaim(1);
            $claim->operator_address = self::OTHER_ACCOUNT;
            TestSweep::$rows    = [$claim];
            TestSweep::$wallets = [5 => [self::wallet()]]; // only ACCOUNT, not OTHER_ACCOUNT

            (new TestSweep())->sweep();

            self::assertSame([[1, 'operator_address_mismatch']], TestSweep::$wouldRevoke);
            self::assertSame([], TestSweep::$revoked);
            self::assertSame([], TestSweep::$bells);
        }

        /** F-648: in enforce mode the mismatch reason reaches both the revoke and the member's notice. */
        public function testEnforceModeRevokesAMismatchWithItsOwnReason(): void
        {
            $claim                   = self::validatorClaim(1);
            $claim->operator_address = self::OTHER_ACCOUNT;
            TestSweep::$rows    = [$claim];
            TestSweep::$wallets = [5 => [self::wallet()]];
            TestSweep::$enforce = true;

            $stats = (new TestSweep())->sweep();

            self::assertSame(1, $stats['revoked']);
            self::assertSame([[1, 'operator_address_mismatch']], TestSweep::$revoked);
            self::assertSame([[5, 1, 'Iqlusion', 'operator_address_mismatch']], TestSweep::$bells);
        }

        /** The notice names a validator as its page does; one that is gone has no name to give. */
        public function testTheNoticeNamesAValidatorWithoutAStoredName(): void
        {
            $unnamed              = self::validatorClaim(1);
            $unnamed->entity_name = null;
            $gone                   = self::validatorClaim(2, null);
            $gone->entity_name      = null;
            $gone->operator_address = null;
            TestSweep::$rows    = [$unnamed, $gone];
            TestSweep::$wallets = [5 => []];
            TestSweep::$enforce = true;

            (new TestSweep())->sweep();

            $short = substr(self::VALOPER, 0, 6) . '...' . substr(self::VALOPER, -4);
            self::assertSame(['Unnamed validator ' . $short, ''], array_column(TestSweep::$bells, 2));
        }

        // ── claims no linked wallet proved ──────────────────────────────────

        private static function notWalletProven(int $id, string $method): object
        {
            $claim                      = self::validatorClaim($id);
            $claim->wallet_address      = '';
            $claim->chain_id            = '0';
            $claim->chain_slug          = null;
            $claim->chain_type          = null;
            $claim->verification_method = $method;

            return $claim;
        }

        /**
         * A staff-approved claim stores no wallet ('' / chain 0). It must never
         * be decided by a wallet match, which would read "link gone" and revoke
         * every staff row on the first run.
         */
        public function testAStaffApprovedClaimIsKeptWithoutAnyWallet(): void
        {
            TestSweep::$rows    = [self::notWalletProven(1, 'staff')];
            TestSweep::$wallets = [5 => [self::wallet('')]];

            $stats = (new TestSweep())->sweep();

            self::assertSame(1, $stats['kept']);
            self::assertSame([], TestSweep::$wouldRevoke);
        }

        public function testAProofClaimIsNeverRevokedByTheWalletSweep(): void
        {
            TestSweep::$rows    = [self::notWalletProven(1, 'siws'), self::notWalletProven(2, 'solana_identity')];
            TestSweep::$wallets = [5 => []];

            $stats = (new TestSweep())->sweep();

            self::assertSame([], TestSweep::$wouldRevoke);
            self::assertSame(['proof_recheck_not_here' => 2], $stats['skipped_reasons']);
        }

        public function testAnUnknownMethodIsNeverRevokedAndIsCounted(): void
        {
            $GLOBALS['__metrics'] = [];
            if (!class_exists('\\BCC\\Core\\Observability\\DegradationMetrics', false)) {
                eval('namespace BCC\\Core\\Observability; final class DegradationMetrics { public static function record(string $s, string $e = "activation"): void { $GLOBALS["__metrics"][] = [$s, $e]; } }');
            }
            TestSweep::$rows    = [self::notWalletProven(1, 'carrier_pigeon')];
            TestSweep::$wallets = [5 => []];

            $stats = (new TestSweep())->sweep();

            self::assertSame([], TestSweep::$wouldRevoke);
            self::assertSame(['unknown_verification_method' => 1], $stats['skipped_reasons']);
            self::assertSame([['validator_relationships', 'unknown_verification_method']], $GLOBALS['__metrics']);
        }

        public function testARowWithoutAMethodIsAWalletClaimAsBefore(): void
        {
            TestSweep::$rows    = [self::validatorClaim(1)]; // no verification_method property
            TestSweep::$wallets = [5 => []];

            (new TestSweep())->sweep();

            self::assertSame([[1, 'wallet_link_gone']], TestSweep::$wouldRevoke);
        }

        // ── holder / creator claims ─────────────────────────────────────────

        public function testHolderVerdictsMapToKeepRevokeAndUnknown(): void
        {
            TestSweep::$rows = [self::holderClaim(1), self::holderClaim(2), self::holderClaim(3)];
            TestSweep::$verdicts = [
                EligibilityVerdict::eligible(1, 1),
                EligibilityVerdict::ineligible(1, 0),
                EligibilityVerdict::unknownBecause(1, null, EligibilityVerdict::REASON_PROVIDER_UNAVAILABLE),
            ];

            $stats = (new TestSweep())->sweep();

            self::assertSame(1, $stats['kept']);
            self::assertSame([[2, 'no_longer_holder']], TestSweep::$wouldRevoke);
            self::assertSame([EligibilityVerdict::REASON_PROVIDER_UNAVAILABLE => 1], $stats['skipped_reasons']);
        }

        private static function creatorClaim(int $id, string $chainType = 'evm'): object
        {
            $row = self::holderClaim($id, 'creator');
            $row->chain_type = $chainType;

            return $row;
        }

        /** @return array{ok: true, owner: string} */
        private static function names(string $owner): array
        {
            return ['ok' => true, 'owner' => $owner];
        }

        public function testCreatorOwnersMapToKeepRevokeAndUnknown(): void
        {
            TestSweep::$rows = [self::creatorClaim(1), self::creatorClaim(2), self::creatorClaim(3)];
            TestSweep::$wallets[6] = [self::wallet('0xABC', 1)]; // EVM: case-insensitive
            TestSweep::$owners = ['0xabc', '0xfeed', null];
            TestSweep::$secondOwners = [self::names('0xfeed')];

            $stats = (new TestSweep())->sweep();

            self::assertSame(1, $stats['kept']);
            self::assertSame([[2, 'no_longer_owner']], TestSweep::$wouldRevoke);
            self::assertSame(['owner_unknown' => 1], $stats['skipped_reasons'], 'renounced or unreadable never revokes');
            self::assertSame(array_fill(0, 3, ['ethereum', '0xc0ffee']), TestSweep::$ownerCalls, "asked once per claim, on the collection's chain");
            self::assertSame([['ethereum', '0xc0ffee']], TestSweep::$secondCalls, 'the second source is asked about claim 2 only');
            self::assertSame(0, TestSweep::$verdictCalls, 'no holdings read for a creator claim');
        }

        /** The owner may be any of the claimant's wallets on the chain, as at claim time. */
        public function testACreatorWhoMovedTheContractToAnotherOwnWalletKeepsTheClaim(): void
        {
            TestSweep::$rows = [self::creatorClaim(1)];
            TestSweep::$wallets[6] = [self::wallet('0xabc', 1), self::wallet('0xDEF', 1)];
            TestSweep::$owners = ['0xdef'];
            TestSweep::$enforce = true;

            $stats = (new TestSweep())->sweep();

            self::assertSame(1, $stats['kept']);
            self::assertCount(1, TestSweep::$ownerCalls, 'one read, whatever the number of wallets');
            self::assertSame([], TestSweep::$secondCalls);
            self::assertSame([], TestSweep::$revoked);
        }

        /** Only the claimant's own wallets on that chain count. */
        public function testAnotherMembersWalletOrAnotherChainDoesNotKeepTheClaim(): void
        {
            TestSweep::$rows = [self::creatorClaim(1)];
            TestSweep::$wallets = [
                6 => [self::wallet('0xabc', 1), self::wallet('0xdef', 2)],
                7 => [self::wallet('0xdef', 1)],
            ];
            TestSweep::$owners = ['0xdef'];
            TestSweep::$secondOwners = [self::names('0xDEF')];

            (new TestSweep())->sweep();

            self::assertSame([[1, 'no_longer_owner']], TestSweep::$wouldRevoke);
        }

        /** The claim's own link comes first: its end is not undone by another wallet's ownership. */
        public function testAGoneClaimWalletEndsTheClaimEvenIfAnotherOwnWalletIsTheOwner(): void
        {
            TestSweep::$rows = [self::creatorClaim(1), self::creatorClaim(2, 'solana')];
            TestSweep::$wallets[6] = [self::wallet('0xdef', 1)];
            TestSweep::$owners = ['0xdef'];
            TestSweep::$solanaVerdicts = [true];

            (new TestSweep())->sweep();

            self::assertSame([[1, 'wallet_link_gone'], [2, 'wallet_link_gone']], TestSweep::$wouldRevoke);
            self::assertSame([], TestSweep::$ownerCalls);
            self::assertSame([], TestSweep::$solanaCalls);
        }

        /** @return iterable<string, array{array<string, mixed>, string}> */
        public static function secondSourcesThatSettleNothing(): iterable
        {
            yield 'another owner'          => [['ok' => true, 'owner' => '0xbeef'], 'owner_second_source_disagrees'];
            yield 'the claimant'           => [['ok' => true, 'owner' => '0xabc'], 'owner_second_source_disagrees'];
            yield 'no answer'              => [['ok' => false, 'reason' => 'unavailable'], 'owner_second_source_unavailable'];
            yield 'no owner'               => [['ok' => false, 'reason' => 'no_owner'], 'owner_second_source_no_owner'];
            yield 'the same provider'      => [['ok' => false, 'reason' => 'same_provider'], 'owner_second_source_same_provider'];
            yield 'none for this chain'    => [['ok' => false, 'reason' => 'none'], 'owner_second_source_none'];
        }

        /** @param array<string, mixed> $second */
        #[DataProvider('secondSourcesThatSettleNothing')]
        public function testAnOwnerTheSecondSourceDoesNotConfirmIsUnknownInBothModes(array $second, string $reason): void
        {
            foreach ([false, true] as $enforce) {
                TestSweep::reset();
                TestSweep::$rows = [self::creatorClaim(1)];
                TestSweep::$wallets[6] = [self::wallet('0xabc', 1)];
                TestSweep::$owners = ['0xfeed'];
                TestSweep::$secondOwners = [$second];
                TestSweep::$enforce = $enforce;

                $stats = (new TestSweep())->sweep();

                self::assertSame([$reason => 1], $stats['skipped_reasons']);
                self::assertSame([], TestSweep::$wouldRevoke);
                self::assertSame([], TestSweep::$revoked);
                self::assertSame([], TestSweep::$bells);
            }
        }

        /** The second question costs a unit too; without it nothing is decided and the claim is retried. */
        public function testTheSecondSourceIsChargedToTheBudgetAndStopsTheTick(): void
        {
            TestSweep::$rows = [self::creatorClaim(1), self::creatorClaim(2)];
            TestSweep::$wallets[6] = [self::wallet('0xabc', 1)];
            TestSweep::$owners = ['0xabc', '0xfeed'];
            TestSweep::$secondOwners = [self::names('0xfeed')];
            TestSweep::$budgetRequests = 2;

            $stats = (new TestSweep())->sweep();

            self::assertTrue($stats['stopped_on_budget']);
            self::assertSame([], TestSweep::$secondCalls, 'no question without budget');
            self::assertSame(1, TestSweep::$cursor, 'claim 2 is retried on a fresh budget');
            self::assertSame([], TestSweep::$wouldRevoke);

            TestSweep::$owners = ['0xabc', '0xfeed', '0xfeed'];
            (new TestSweep())->sweep();

            self::assertSame([[2, 'no_longer_owner']], TestSweep::$wouldRevoke, 'a fresh budget pays for both questions');
        }

        public function testACreatorWhoseWalletLinkIsGoneRevokesWithoutAnRpc(): void
        {
            TestSweep::$rows = [self::creatorClaim(1)];
            TestSweep::$wallets[6] = [self::wallet('0xabc', 2), self::wallet('0xdef', 1)]; // other chain / other address

            (new TestSweep())->sweep();

            self::assertSame([[1, 'wallet_link_gone']], TestSweep::$wouldRevoke);
            self::assertSame([], TestSweep::$ownerCalls);
        }

        public function testACreatorClaimOnAnUnsupportedChainIsUnknown(): void
        {
            TestSweep::$rows = [self::creatorClaim(1, 'cosmos')];
            TestSweep::$wallets[6] = [self::wallet('0xabc', 1)];

            $stats = (new TestSweep())->sweep();

            self::assertSame(['creator_check_unsupported_chain' => 1], $stats['skipped_reasons']);
            self::assertSame([], TestSweep::$wouldRevoke);
            self::assertSame([], TestSweep::$ownerCalls);
            self::assertSame([], TestSweep::$solanaCalls);
        }

        /**
         * F-339: a Solana creator claim is re-verified against the collection
         * mint's current full update authority. Same mapping and rule as EVM
         * (F-14 decision A): true keeps, a different real authority revokes,
         * unknown (renounced, unreadable, outage) never revokes.
         */
        public function testSolanaAuthorityVerdictsMapToKeepRevokeAndUnknown(): void
        {
            TestSweep::$rows = [self::creatorClaim(1, 'solana'), self::creatorClaim(2, 'solana'), self::creatorClaim(3, 'solana')];
            TestSweep::$wallets[6] = [self::wallet('0xabc', 1), self::wallet('0xdef', 1), self::wallet('0xdef', 2)];
            TestSweep::$solanaVerdicts = [true, false, null];

            $stats = (new TestSweep())->sweep();

            self::assertSame(1, $stats['kept']);
            self::assertSame([[2, 'no_longer_owner']], TestSweep::$wouldRevoke);
            self::assertSame(['owner_unknown' => 1], $stats['skipped_reasons'], 'renounced or unreadable never revokes');
            self::assertSame(['ethereum', ['0xabc', '0xdef'], '0xc0ffee'], TestSweep::$solanaCalls[0], "asked on the collection's chain, for the claimant's wallets there and the mint");
            self::assertSame([], TestSweep::$ownerCalls, 'no EVM owner() read for a Solana claim');
            self::assertSame(0, TestSweep::$verdictCalls, 'no holdings read for a creator claim');
        }

        public function testASolanaClaimWalletMustMatchExactlyBase58IsCaseSensitive(): void
        {
            TestSweep::$rows = [self::creatorClaim(1, 'solana')];
            TestSweep::$wallets[6] = [self::wallet('0xABC', 1)]; // the claim wallet is 0xabc

            (new TestSweep())->sweep();

            self::assertSame([[1, 'wallet_link_gone']], TestSweep::$wouldRevoke);
            self::assertSame([], TestSweep::$solanaCalls);
        }

        public function testTheSolanaReadIsChargedToTheBudgetAndStopsTheTick(): void
        {
            TestSweep::$rows = [self::creatorClaim(1, 'solana'), self::creatorClaim(2, 'solana')];
            TestSweep::$wallets[6] = [self::wallet('0xabc', 1)];
            TestSweep::$solanaVerdicts = [true, false];
            TestSweep::$budgetRequests = 1;

            $stats = (new TestSweep())->sweep();

            self::assertCount(1, TestSweep::$solanaCalls, 'the second read is never made');
            self::assertTrue($stats['stopped_on_budget']);
            self::assertSame([], TestSweep::$wouldRevoke);
        }

        // ── Solana owner-key claims (rev 3.13 §3) ───────────────────────────

        private static function ownerKeyClaim(int $id, string $vote = self::VOTE_ACCOUNT, string $wallet = self::OWNER_KEY): object
        {
            return (object) [
                'id' => (string) $id, 'user_id' => '5', 'entity_type' => 'validator', 'entity_id' => '9',
                'wallet_address' => $wallet, 'chain_id' => '19', 'claim_role' => 'operator',
                'verification_method' => 'wallet', 'entity_row_id' => '9',
                'operator_address' => self::NODE_KEY, 'vote_account' => $vote, 'contract_address' => null,
                'entity_name' => 'Example Validator', 'chain_slug' => 'solana', 'chain_type' => 'solana',
            ];
        }

        /** @return array{ok: true, withdrawer: string, node: string} */
        private static function agreed(string $withdrawer): array
        {
            return ['ok' => true, 'withdrawer' => $withdrawer, 'node' => self::NODE_KEY];
        }

        private static function recordingMetrics(): void
        {
            $GLOBALS['__metrics'] = [];
            if (!class_exists('\\BCC\\Core\\Observability\\DegradationMetrics', false)) {
                eval('namespace BCC\\Core\\Observability; final class DegradationMetrics { public static function record(string $s, string $e = "activation"): void { $GLOBALS["__metrics"][] = [$s, $e]; } }');
            }
        }

        public function testAnOwnerKeyClaimFollowsOnlyAnAgreedWithdrawer(): void
        {
            self::recordingMetrics();
            TestSweep::$rows = [self::ownerKeyClaim(1), self::ownerKeyClaim(2), self::ownerKeyClaim(3)];
            TestSweep::$wallets[5] = [self::wallet(self::OWNER_KEY, 19)];
            TestSweep::$voteAnswers = [self::agreed(self::OWNER_KEY), self::agreed(self::NEW_OWNER), ['ok' => false, 'reason' => 'disagreement']];

            $stats = (new TestSweep())->sweep();

            self::assertSame(1, $stats['kept']);
            self::assertSame([[2, 'owner_key_changed']], TestSweep::$wouldRevoke);
            self::assertSame(['owner_key_disagreement' => 1], $stats['skipped_reasons']);
            self::assertSame(array_fill(0, 3, [self::VOTE_ACCOUNT, self::NODE_KEY]), TestSweep::$voteCalls, 'only the STORED vote account and identity are read');
            self::assertSame([['solana_vote_authority', 'owner_key_changed']], $GLOBALS['__metrics'], 'the alarm, once, for the changed authority only');
        }

        public function testEveryAnswerTheEndpointsCannotSettleIsUnknownNeverARevoke(): void
        {
            self::recordingMetrics();
            $reasons = ['unconfigured', 'unavailable', 'disagreement', 'not_a_vote_account', 'identity_mismatch', 'invalid_input'];
            TestSweep::$enforce = true;
            TestSweep::$rows = array_map(static fn (int $i): object => self::ownerKeyClaim($i), range(1, count($reasons)));
            TestSweep::$wallets[5] = [self::wallet(self::OWNER_KEY, 19)];
            TestSweep::$voteAnswers = array_map(static fn (string $r): array => ['ok' => false, 'reason' => $r], $reasons);

            $stats = (new TestSweep())->sweep();

            self::assertSame([], TestSweep::$revoked);
            self::assertSame([], TestSweep::$bells);
            self::assertSame(count($reasons), $stats['skipped_unknown']);
            self::assertSame([], $GLOBALS['__metrics']);
        }

        public function testAnOwnerKeyClaimWithoutAVoteAccountIsUnknownWithoutARead(): void
        {
            TestSweep::$rows = [self::ownerKeyClaim(1, '')];
            TestSweep::$wallets[5] = [self::wallet(self::OWNER_KEY, 19)];

            $stats = (new TestSweep())->sweep();

            self::assertSame([], TestSweep::$wouldRevoke);
            self::assertSame(['owner_key_vote_account_missing' => 1], $stats['skipped_reasons']);
            self::assertSame([], TestSweep::$voteCalls);
        }

        /**
         * Before F-515 a Solana validator was claimed by linking its identity
         * key as a wallet. Such a claim is kept and counted, never read for
         * and never an alarm, with or without a vote account on record.
         */
        public function testALegacyIdentityWalletClaimIsKeptAndCountedWithoutARead(): void
        {
            self::recordingMetrics();
            TestSweep::$enforce = true;
            TestSweep::$rows = [self::ownerKeyClaim(1, self::VOTE_ACCOUNT, self::NODE_KEY), self::ownerKeyClaim(2, '', self::NODE_KEY)];
            TestSweep::$wallets[5] = [self::wallet(self::NODE_KEY, 19)];
            TestSweep::$voteAnswers = [self::agreed(self::OWNER_KEY), self::agreed(self::OWNER_KEY)];

            $stats = (new TestSweep())->sweep();

            self::assertSame([], TestSweep::$revoked);
            self::assertSame([], TestSweep::$bells);
            self::assertSame(['owner_key_legacy_identity_wallet' => 2], $stats['skipped_reasons']);
            self::assertSame([], TestSweep::$voteCalls);
            self::assertSame([], $GLOBALS['__metrics']);
        }

        /** The same for the identity address the validator had when it was claimed: up to the second of the change, or with no time on the claim. */
        public function testAFormerIdentityWalletClaimIsKeptAndCountedToo(): void
        {
            self::recordingMetrics();
            TestSweep::$enforce = true;
            TestSweep::$rows = [self::ownerKeyClaim(2)];
            foreach ([3 => '2026-12-01 09:59:59', 4 => '2026-12-01 10:00:00', 5 => null] as $id => $at) {
                $claim = self::ownerKeyClaim($id, self::VOTE_ACCOUNT, self::NEW_OWNER);
                $claim->verified_at = $at;
                TestSweep::$rows[] = $claim;
            }
            TestSweep::$wallets[5] = [self::wallet(self::NEW_OWNER, 19), self::wallet(self::OWNER_KEY, 19)];
            TestSweep::$formerIdentities = [self::NEW_OWNER => '2026-12-01 10:00:00'];
            TestSweep::$voteAnswers = [self::agreed(self::OWNER_KEY)];

            $stats = (new TestSweep())->sweep();

            self::assertSame([[], []], [TestSweep::$revoked, TestSweep::$bells]);
            self::assertSame(1, $stats['kept'], 'the claim of the owner key');
            self::assertSame(['owner_key_legacy_identity_wallet' => 3], $stats['skipped_reasons']);
            self::assertCount(1, TestSweep::$voteCalls);
            self::assertSame([], $GLOBALS['__metrics']);
        }

        /** A claim from after the change was matched with the owner key, so it follows the owner key. */
        public function testAClaimMadeWithAFormerIdentityAfterTheChangeFollowsTheOwnerKey(): void
        {
            self::recordingMetrics();
            foreach ([1, 2] as $id) {
                $claim = self::ownerKeyClaim($id);
                $claim->verified_at = '2026-12-01 10:00:01';
                TestSweep::$rows[] = $claim;
            }
            TestSweep::$wallets[5] = [self::wallet(self::OWNER_KEY, 19)];
            TestSweep::$formerIdentities = [self::OWNER_KEY => '2026-12-01 10:00:00'];
            TestSweep::$voteAnswers = [self::agreed(self::OWNER_KEY), self::agreed(self::NEW_OWNER)];

            $stats = (new TestSweep())->sweep();

            self::assertCount(2, TestSweep::$voteCalls);
            self::assertSame(1, $stats['kept'], 'still the owner key');
            self::assertSame([[2, 'owner_key_changed']], TestSweep::$wouldRevoke);
            self::assertSame([['solana_vote_authority', 'owner_key_changed']], $GLOBALS['__metrics']);
        }

        public function testAGoneLinkOnAnOwnerKeyClaimRevokesWithoutARead(): void
        {
            TestSweep::$rows = [self::ownerKeyClaim(1)];
            TestSweep::$wallets[5] = [self::wallet(self::NEW_OWNER, 19), self::wallet(self::OWNER_KEY, 3)];

            (new TestSweep())->sweep();

            self::assertSame([[1, 'wallet_link_gone']], TestSweep::$wouldRevoke);
            self::assertSame([], TestSweep::$voteCalls);
        }

        public function testTheOwnerKeyReadCostsTwoAndStopsTheTick(): void
        {
            TestSweep::$rows = [self::ownerKeyClaim(1), self::ownerKeyClaim(2)];
            TestSweep::$wallets[5] = [self::wallet(self::OWNER_KEY, 19)];
            TestSweep::$voteAnswers = [self::agreed(self::OWNER_KEY), self::agreed(self::OWNER_KEY)];
            TestSweep::$budgetRequests = 3;

            $stats = (new TestSweep())->sweep();

            self::assertCount(1, TestSweep::$voteCalls, 'the second read is never made');
            self::assertTrue($stats['stopped_on_budget']);
            self::assertSame(1, $stats['kept']);
        }

        public function testEnforceModeRevokesAChangedOwnerKeyAndRingsTheBell(): void
        {
            self::recordingMetrics();
            TestSweep::$enforce = true;
            TestSweep::$rows = [self::ownerKeyClaim(1)];
            TestSweep::$wallets[5] = [self::wallet(self::OWNER_KEY, 19)];
            TestSweep::$voteAnswers = [self::agreed(self::NEW_OWNER)];

            (new TestSweep())->sweep();

            self::assertSame([[1, 'owner_key_changed']], TestSweep::$revoked);
            self::assertSame([[5, 1, 'Example Validator', 'owner_key_changed']], TestSweep::$bells);
        }

        public function testACosmosValidatorClaimNeverReadsAVoteAccount(): void
        {
            TestSweep::$rows = [self::validatorClaim(1)];
            TestSweep::$wallets[5] = [self::wallet()];

            $stats = (new TestSweep())->sweep();

            self::assertSame(1, $stats['kept']);
            self::assertSame([], TestSweep::$voteCalls);
        }

        public function testACreatorClaimOnAVanishedCollectionIsUnknown(): void
        {
            $row = self::creatorClaim(1);
            $row->entity_row_id = null;
            TestSweep::$rows = [$row];

            $stats = (new TestSweep())->sweep();

            self::assertSame(['collection_unresolved' => 1], $stats['skipped_reasons']);
            self::assertSame([], TestSweep::$ownerCalls);
        }

        public function testAFailedWalletReadOnACreatorClaimIsUnknown(): void
        {
            TestSweep::$rows = [self::creatorClaim(1)];
            TestSweep::$walletsThrow = true;
            TestSweep::$owners = ['0xfeed'];

            $stats = (new TestSweep())->sweep();

            self::assertSame(['error' => 1], $stats['skipped_reasons']);
            self::assertSame([], TestSweep::$wouldRevoke);
        }

        public function testTheOwnerReadIsChargedToTheBudgetAndStopsTheTick(): void
        {
            TestSweep::$rows = [self::creatorClaim(1), self::creatorClaim(2)];
            TestSweep::$wallets[6] = [self::wallet('0xabc', 1)];
            TestSweep::$owners = ['0xabc', '0xfeed'];
            TestSweep::$budgetRequests = 1;

            $stats = (new TestSweep())->sweep();

            self::assertTrue($stats['stopped_on_budget']);
            self::assertSame(1, $stats['kept']);
            self::assertCount(1, TestSweep::$ownerCalls, 'no read without budget');
            self::assertSame(1, TestSweep::$cursor, 'claim 2 is retried on a fresh budget');
            self::assertSame([], TestSweep::$wouldRevoke);
        }

        public function testEnforceModeRevokesAMovedOwnerAndRingsTheBell(): void
        {
            TestSweep::$rows = [self::creatorClaim(1)];
            TestSweep::$wallets[6] = [self::wallet('0xabc', 1)];
            TestSweep::$owners = ['0xfeed'];
            TestSweep::$secondOwners = [self::names('0xfeed')];
            TestSweep::$enforce = true;

            (new TestSweep())->sweep();

            self::assertSame([[1, 'no_longer_owner']], TestSweep::$revoked);
            self::assertSame([[6, 1, 'Bad Kids', 'no_longer_owner']], TestSweep::$bells);
        }

        public function testAnExhaustedBudgetStopsTheTickOnThatClaimAndContinues(): void
        {
            TestSweep::$rows = [self::holderClaim(1), self::holderClaim(2), self::holderClaim(3)];
            TestSweep::$verdicts = [
                EligibilityVerdict::eligible(1, 1),
                EligibilityVerdict::unknownBecause(1, null, EligibilityVerdict::REASON_BUDGET_EXHAUSTED),
            ];

            $stats = (new TestSweep())->sweep();

            self::assertTrue($stats['stopped_on_budget']);
            self::assertSame(1, $stats['checked']);
            self::assertSame(1, TestSweep::$cursor, 'the cursor stays BEFORE claim 2 so it is retried');
            self::assertSame(1, TestSweep::$continuations);
        }

        public function testAClaimThatAloneExhaustsAFreshBudgetIsSkippedNotLoopedOn(): void
        {
            TestSweep::$rows = [self::holderClaim(1), self::holderClaim(2)];
            TestSweep::$verdicts = [
                EligibilityVerdict::unknownBecause(1, null, EligibilityVerdict::REASON_BUDGET_EXHAUSTED),
                EligibilityVerdict::eligible(1, 1),
            ];

            $stats = (new TestSweep())->sweep();

            self::assertFalse($stats['stopped_on_budget']);
            self::assertSame([EligibilityVerdict::REASON_BUDGET_EXHAUSTED => 1], $stats['skipped_reasons']);
            self::assertSame(1, $stats['kept'], 'the sweep moved past it');
        }

        // ── enforce mode ────────────────────────────────────────────────────

        public function testEnforceModeRevokesAndRingsTheBell(): void
        {
            TestSweep::$enforce = true;
            TestSweep::$rows    = [self::validatorClaim(1), self::holderClaim(2)];
            TestSweep::$wallets = [5 => []];
            TestSweep::$verdicts = [EligibilityVerdict::ineligible(1, 0)];

            $stats = (new TestSweep())->sweep();

            self::assertSame('enforce', $stats['mode']);
            self::assertSame([[1, 'wallet_link_gone'], [2, 'no_longer_holder']], TestSweep::$revoked);
            self::assertSame([[5, 1, 'Iqlusion', 'wallet_link_gone'], [6, 2, 'Bad Kids', 'no_longer_holder']], TestSweep::$bells);
            self::assertSame([], TestSweep::$wouldRevoke, 'enforce mode does not write would-apply rows');
            self::assertSame(2, $stats['revoked']);
        }

        public function testAnAlreadyRevokedClaimRingsNoBell(): void
        {
            TestSweep::$enforce     = true;
            TestSweep::$revokeResult = false;
            TestSweep::$rows        = [self::validatorClaim(1)];
            TestSweep::$wallets     = [5 => []];

            $stats = (new TestSweep())->sweep();

            self::assertSame(1, $stats['already_revoked']);
            self::assertSame([], TestSweep::$bells);
        }

        public function testAFailedRevokeIsUnknownAndRingsNoBell(): void
        {
            TestSweep::$enforce     = true;
            TestSweep::$revokeThrow = true;
            TestSweep::$rows        = [self::validatorClaim(1)];
            TestSweep::$wallets     = [5 => []];

            $stats = (new TestSweep())->sweep();

            self::assertSame(0, $stats['revoked']);
            self::assertSame(['revoke_failed' => 1], $stats['skipped_reasons']);
            self::assertSame([], TestSweep::$bells);
        }

        // ── the list of reasons ─────────────────────────────────────────────

        /** A reason the revoke service refuses would leave the claim verified for good. */
        public function testEveryReasonOfTheCheckIsOneTheRevokeServiceKnows(): void
        {
            self::assertSame([], array_values(array_diff(
                ClaimReverifySweepService::REASONS,
                \BCC\Trust\Onchain\Services\ClaimService::REVOKE_REASONS
            )));
        }

        public function testTheListHoldsExactlyTheReasonsTheCheckGives(): void
        {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Domain/Onchain/Services/ClaimReverifySweepService.php');
            $calls  = preg_match_all('/\[self::REVOKE,/', $source);
            preg_match_all("/\\[self::REVOKE, '([a-z_]+)'\\]/", $source, $m);

            self::assertCount((int) $calls, $m[1], 'every reason is written as a plain word');
            self::assertEqualsCanonicalizing(ClaimReverifySweepService::REASONS, array_values(array_unique($m[1])));
        }

        public function testAReasonOutsideTheListEndsNothingInEitherMode(): void
        {
            foreach ([false, true] as $enforce) {
                TestSweep::reset();
                $GLOBALS['__warnings'] = [];
                TestSweep::$rows    = [self::validatorClaim(1)];
                TestSweep::$enforce = $enforce;
                $sweep = new class extends TestSweep {
                    public function decide(object $row, ProviderRequestBudget $budget): array
                    {
                        return [self::REVOKE, 'a_new_reason'];
                    }
                };

                $stats = $sweep->sweep();

                self::assertSame(['unlisted_reason' => 1], $stats['skipped_reasons']);
                self::assertSame([], TestSweep::$wouldRevoke);
                self::assertSame([], TestSweep::$revoked);
                self::assertSame([], TestSweep::$bells);
                self::assertSame([[
                    '[bcc-trust] claim re-verify: a reason outside the list ends nothing',
                    ['claim_id' => 1, 'reason' => 'a_new_reason'],
                ]], $GLOBALS['__warnings']);
            }
        }

        /** An ended EVM creator claim costs two units: three pay for one and a half. */
        public function testBothQuestionsAreTakenFromTheBudget(): void
        {
            TestSweep::$rows = [self::creatorClaim(1), self::creatorClaim(2)];
            TestSweep::$wallets[6] = [self::wallet('0xabc', 1)];
            TestSweep::$owners = ['0xfeed', '0xfeed'];
            TestSweep::$secondOwners = [self::names('0xfeed'), self::names('0xfeed')];
            TestSweep::$budgetRequests = 3;

            $stats = (new TestSweep())->sweep();

            self::assertTrue($stats['stopped_on_budget']);
            self::assertCount(1, TestSweep::$secondCalls);
            self::assertSame([[1, 'no_longer_owner']], TestSweep::$wouldRevoke);
        }

        // ── lock, cursor, continuation ──────────────────────────────────────

        public function testAHeldLockSkipsTheTick(): void
        {
            TestSweep::$lockHeldElsewhere = true;
            TestSweep::$rows = [self::validatorClaim(1)];

            $stats = (new TestSweep())->sweep();

            self::assertTrue($stats['locked']);
            self::assertSame(0, $stats['checked']);
            self::assertSame(0, TestSweep::$releases, 'a lock this run did not take is not released');
        }

        public function testTheDeadlineSavesTheCursorAndContinuesAndTheLockIsReleased(): void
        {
            TestSweep::$secondsPerClaim = 20; // 30 s budget: 2 claims a tick.
            TestSweep::$rows    = [self::validatorClaim(1), self::validatorClaim(2), self::validatorClaim(3)];
            TestSweep::$wallets = [5 => [self::wallet()]];

            $stats = (new TestSweep())->sweep();

            self::assertTrue($stats['continued']);
            self::assertSame(2, TestSweep::$cursor);
            self::assertSame(1, TestSweep::$continuations);
            self::assertSame(1, TestSweep::$releases);
        }

        public function testAFailedClaimReadKeepsTheCursorAndReleasesTheLock(): void
        {
            TestSweep::$cursor     = 7;
            TestSweep::$listThrows = true;

            try {
                (new TestSweep())->sweep();
                self::fail('a failed read must propagate, not read as "no more claims"');
            } catch (\RuntimeException) {
            }

            self::assertSame(7, TestSweep::$cursor);
            self::assertSame(1, TestSweep::$releases);
        }

        public function testACompleteCycleClearsTheCursor(): void
        {
            TestSweep::$cursor  = 0;
            TestSweep::$rows    = [self::validatorClaim(1)];
            TestSweep::$wallets = [5 => [self::wallet()]];

            $stats = (new TestSweep())->sweep();

            self::assertTrue($stats['complete']);
            self::assertNull(TestSweep::$cursor);
        }
    }

    /** The sweep with every collaborator replaced. */
    class TestSweep extends ClaimReverifySweepService
    {
        /** @var list<object> */
        public static array $rows = [];
        public static bool $listThrows = false;
        /** @var array<int, list<object>> */
        public static array $wallets = [];
        public static bool $walletsThrow = false;
        /** @var list<EligibilityVerdict> */
        public static array $verdicts = [];
        public static int $verdictCalls = 0;
        public static bool $enforce = false;
        public static bool $revokeResult = true;
        public static bool $revokeThrow = false;
        /** @var list<array{int, string}> */
        public static array $revoked = [];
        /** @var list<array{int, string}> */
        public static array $wouldRevoke = [];
        /** @var list<array{int, int, string, string}> */
        public static array $bells = [];
        public static ?int $cursor = null;
        public static int $continuations = 0;
        public static bool $lockHeldElsewhere = false;
        public static int $releases = 0;
        public static int $clock = 0;
        public static int $secondsPerClaim = 0;
        /** @var list<string|null> */
        public static array $owners = [];
        /** @var list<array<string, mixed>> */
        public static array $secondOwners = [];
        /** @var list<array{string, string}> */
        public static array $secondCalls = [];
        /** @var list<bool|null> */
        public static array $solanaVerdicts = [];
        /** @var list<array{0: string, 1: list<string>, 2: string}> */
        public static array $solanaCalls = [];
        /** @var list<array{string, string}> */
        public static array $ownerCalls = [];
        public static int $budgetRequests = 300;
        /** @var list<array<string, mixed>> */
        public static array $voteAnswers = [];
        /** @var list<array{0: string, 1: string}> */
        public static array $voteCalls = [];
        /** @var list<string> */
        /** @var array<string, string> address => when the validator left it */
        public static array $formerIdentities = [];

        public static function reset(): void
        {
            self::$rows = []; self::$listThrows = false; self::$wallets = []; self::$walletsThrow = false;
            self::$verdicts = []; self::$verdictCalls = 0; self::$enforce = false; self::$revokeResult = true;
            self::$revokeThrow = false; self::$revoked = []; self::$wouldRevoke = []; self::$bells = [];
            self::$cursor = null; self::$continuations = 0; self::$lockHeldElsewhere = false; self::$releases = 0;
            self::$clock = 0; self::$secondsPerClaim = 0;
            self::$owners = []; self::$ownerCalls = []; self::$secondOwners = []; self::$secondCalls = []; self::$budgetRequests = 300;
            self::$solanaVerdicts = []; self::$solanaCalls = [];
            self::$voteAnswers = []; self::$voteCalls = []; self::$formerIdentities = [];
        }

        public function enforcing(): bool { return self::$enforce; }
        protected function now(): int { return self::$clock; }
        protected function acquireLock(): bool { return !self::$lockHeldElsewhere; }
        protected function releaseLock(): void { self::$releases++; }
        protected function readCursor(): int { return self::$cursor ?? 0; }
        protected function writeCursor(int $claimId): void { self::$cursor = $claimId; }
        protected function clearCursor(): void { self::$cursor = null; }
        protected function scheduleContinuation(): void { self::$continuations++; }

        protected function listClaims(int $afterId, int $limit): array
        {
            if (self::$listThrows) {
                throw new \RuntimeException('read failed');
            }
            $out = array_values(array_filter(self::$rows, static fn (object $r): bool => (int) $r->id > $afterId));
            return array_slice($out, 0, $limit);
        }

        protected function verifiedWallets(int $userId): array
        {
            self::$clock += self::$secondsPerClaim;
            if (self::$walletsThrow) {
                throw new \RuntimeException('wallet read failed');
            }
            return self::$wallets[$userId] ?? [];
        }

        protected function newBudget(): ProviderRequestBudget
        {
            return new ProviderRequestBudget(self::$budgetRequests, 20);
        }

        protected function holdingVerdict(int $userId, string $chainSlug, string $contract, ProviderRequestBudget $budget): EligibilityVerdict
        {
            self::$clock += self::$secondsPerClaim;
            $v = self::$verdicts[self::$verdictCalls] ?? EligibilityVerdict::eligible(1, 1);
            self::$verdictCalls++;
            return $v;
        }

        protected function solanaAuthorityAmong(string $chainSlug, array $wallets, string $collectionMint): ?bool
        {
            $v = array_key_exists(count(self::$solanaCalls), self::$solanaVerdicts) ? self::$solanaVerdicts[count(self::$solanaCalls)] : null;
            self::$solanaCalls[] = [$chainSlug, $wallets, $collectionMint];
            return $v;
        }

        protected function identityLeftAt(int $validatorId, string $address): ?string { return self::$formerIdentities[$address] ?? null; }

        protected function voteAuthority(string $voteAccount, string $identity): array
        {
            $answer = self::$voteAnswers[count(self::$voteCalls)] ?? ['ok' => false, 'reason' => 'unavailable'];
            self::$voteCalls[] = [$voteAccount, $identity];
            return $answer;
        }

        protected function contractOwner(string $chainSlug, string $contract): ?string
        {
            $v = self::$owners[count(self::$ownerCalls)] ?? null;
            self::$ownerCalls[] = [$chainSlug, $contract];
            return $v;
        }

        protected function secondOwner(string $chainSlug, string $contract): array
        {
            $v = self::$secondOwners[count(self::$secondCalls)] ?? ['ok' => false, 'reason' => 'unavailable'];
            self::$secondCalls[] = [$chainSlug, $contract];
            return $v;
        }

        protected function revoke(int $claimId, string $reason): bool
        {
            if (self::$revokeThrow) {
                throw new \RuntimeException('revoke failed before commit');
            }
            self::$revoked[] = [$claimId, $reason];
            return self::$revokeResult;
        }

        protected function notify(int $userId, int $claimId, string $entityName, string $reason): void
        {
            self::$bells[] = [$userId, $claimId, $entityName, $reason];
        }

        protected function auditWouldRevoke(object $row, string $reason): void
        {
            self::$wouldRevoke[] = [(int) $row->id, $reason];
        }

        protected function logStats(array $stats): void {}
    }
}
