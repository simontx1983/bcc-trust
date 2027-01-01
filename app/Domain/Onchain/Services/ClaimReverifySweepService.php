<?php

declare(strict_types=1);

/**
 * F-14 PR B2 — the weekly re-verify of verified claims.
 *
 * Walks every verified validator/collection claim and decides, per claim:
 *
 *   KEEP     — ownership still holds;
 *   REVOKE   — ownership is DEFINITELY gone (a closed list of reasons);
 *   UNKNOWN  — anything it cannot decide for certain: a provider hiccup, a
 *              creator claim on a non-EVM chain or whose owner() cannot be
 *              read or was renounced (F-14 PR C), a Cosmos validator whose
 *              STORED operator address does not decode, any throw.
 *              UNKNOWN NEVER REVOKES; it is counted and retried next week.
 *
 * MODE (`bcc_claim_reverify_mode`, product decision 2026-11-11):
 *   report  (default) — writes nothing but an audit row
 *                       `claim_revoke_would_apply` per REVOKE decision, so an
 *                       admin can review a week's decisions first;
 *   enforce           — ClaimService::revokeClaim(), then a bell to the
 *                       claimant.
 *   ⚠ Stays on `report` while there are Solana claims, until this check
 *   knows a validator's former identity addresses.
 *
 * What counts as "gone":
 *   validator  — the validator row is gone, or the claim's wallet is no
 *                longer a VERIFIED link of the claimant on that chain, or that
 *                link no longer proves the operator address. On SOLANA the
 *                wallet is the vote account's withdraw authority (the owner
 *                key, rev 3.13 §3), re-read from two endpoints: only an
 *                answer both agree on that names a DIFFERENT withdrawer
 *                revokes (`owner_key_changed`, also counted for the health page); any answer
 *                they cannot settle is UNKNOWN. A Solana claim whose wallet IS
 *                the identity key (linked before F-515) is UNKNOWN
 *                `owner_key_legacy_identity_wallet`, never read for. A jailed,
 *                inactive or out-of-set validator is KEPT. When the link
 *                fails only because the stored Cosmos operator address does
 *                not decode, the ROW is bad, not the link: UNKNOWN
 *                `operator_address_undecodable`, logged without the address.
 *   holder     — HoldingsService::eligibilityVerdict() says INELIGIBLE across
 *                the claimant's verified wallets on the chain (any wallet that
 *                still holds keeps the badge). One SURFACE_REVOKE budget per
 *                tick; an exhausted budget stops the tick on that claim.
 *   creator    — the claim's wallet is no longer a VERIFIED link of the
 *                claimant on that chain, or the contract's owner (Solana: the
 *                mint's update authority) is a real address that is NONE of
 *                the claimant's verified wallets on that chain. On EVM a
 *                second, independent endpoint must name the same owner
 *                ({@see EvmOwnerSecondSource}); without that it is UNKNOWN.
 *                Solana has one source.
 *
 * Every REVOKE carries one of REASONS. A reason outside that list ends
 * nothing in either mode: it is logged and counted as unknown.
 *
 * Shape (F-13): a zero-wait advisory lock, a persisted id cursor, a 30 s
 * budget, one same-tick continuation on the deadline, and the cursor kept on
 * a failed read. The collaborators are protected hooks so a test subclass
 * can replace them.
 *
 * @package BCC\Trust\Onchain\Services
 */

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Core\Services\wallet\BlockchainQueryService;
use BCC\Trust\Onchain\Fetchers\SolanaFetcher;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\FormerAddressRepository;
use BCC\Trust\Onchain\Repositories\ChainRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;
use BCC\Trust\Onchain\Support\ProviderRequestBudget;
use BCC\Trust\Onchain\Support\ValidatorDisplayName;
use BCC\Trust\Onchain\ValueObjects\EligibilityVerdict;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type ReverifyRow object{id: numeric-string|int, user_id: numeric-string|int, entity_type: string, entity_id: numeric-string|int, wallet_address: string, chain_id: numeric-string|int, claim_role: string, verified_at?: string|null, verification_method?: string, entity_row_id: numeric-string|int|null, operator_address: string|null, vote_account?: string|null, contract_address: string|null, entity_name: string|null, chain_slug: string|null, chain_type: string|null}
 * @phpstan-import-type WalletWithChain from WalletRepository
 */
class ClaimReverifySweepService
{
    public const CRON_HOOK     = 'bcc_onchain_claim_reverify_sweep';
    public const CONTINUE_HOOK = 'bcc_onchain_claim_reverify_continue';
    public const MODE_OPTION   = 'bcc_claim_reverify_mode';

    public const KEEP    = 'keep';
    public const REVOKE  = 'revoke';
    public const UNKNOWN = 'unknown';
    public const STOP    = 'stop';

    /**
     * Every reason this check ends a claim for. Each one must be in
     * {@see ClaimService::REVOKE_REASONS}, or the revoke would refuse it.
     *
     * @var list<string>
     */
    public const REASONS = [
        'validator_row_gone', 'wallet_link_gone', 'operator_address_mismatch',
        'owner_key_changed', 'no_longer_holder', 'no_longer_owner',
    ];

    private const CURSOR_OPTION      = 'bcc_claim_reverify_cursor';
    private const LOCK               = 'claim_reverify_sweep';
    private const BATCH_SIZE         = 100;
    private const TIME_BUDGET        = 30;
    private const CONTINUATION_DELAY = 60;

    /**
     * Run one tick.
     *
     * @return array{mode: string, checked: int, kept: int, would_revoke: int, revoked: int, already_revoked: int, skipped_unknown: int, skipped_reasons: array<string, int>, stopped_on_budget: bool, continued: bool, complete: bool, locked: bool}
     */
    public function sweep(): array
    {
        $enforce = $this->enforcing();
        $stats = [
            'mode' => $enforce ? 'enforce' : 'report',
            'checked' => 0, 'kept' => 0, 'would_revoke' => 0, 'revoked' => 0, 'already_revoked' => 0,
            'skipped_unknown' => 0, 'skipped_reasons' => [],
            'stopped_on_budget' => false, 'continued' => false, 'complete' => false, 'locked' => false,
        ];

        if (!$this->acquireLock()) {
            $stats['locked'] = true;
            return $stats; // Another run is in flight.
        }

        try {
            $deadline = $this->now() + self::TIME_BUDGET;
            $cursor   = $this->readCursor();
            $budget   = $this->newBudget();
            $decidedThisTick = 0;

            while (true) {
                // A failed read THROWS: the cursor stays where it was.
                $rows = $this->listClaims($cursor, self::BATCH_SIZE);
                if ($rows === []) {
                    $this->clearCursor();
                    $stats['complete'] = true;
                    break;
                }

                foreach ($rows as $row) {
                    [$decision, $reason] = $this->decide($row, $budget);

                    if ($decision === self::STOP) {
                        if ($decidedThisTick > 0) {
                            // Budget spent: retry THIS claim on a fresh budget.
                            $this->writeCursor($cursor);
                            $this->scheduleContinuation();
                            $stats['stopped_on_budget'] = true;
                            $stats['continued'] = true;
                            $this->logStats($stats);
                            return $stats;
                        }
                        // One claim alone exhausts a fresh budget: skip it as
                        // unknown rather than loop on it every minute.
                        $decision = self::UNKNOWN;
                        $reason   = EligibilityVerdict::REASON_BUDGET_EXHAUSTED;
                    }

                    $stats['checked']++;
                    $decidedThisTick++;
                    $this->apply($row, $decision, $reason, $enforce, $stats);
                    $cursor = (int) $row->id;

                    if ($this->now() >= $deadline) {
                        $this->writeCursor($cursor);
                        $this->scheduleContinuation();
                        $stats['continued'] = true;
                        $this->logStats($stats);
                        return $stats;
                    }
                }

                if (count($rows) < self::BATCH_SIZE) {
                    $this->clearCursor();
                    $stats['complete'] = true;
                    break;
                }
            }
        } finally {
            $this->releaseLock();
        }

        $this->logStats($stats);
        return $stats;
    }

    /**
     * @param ReverifyRow $row
     * @return array{0: string, 1: string}
     */
    public function decide(object $row, ProviderRequestBudget $budget): array
    {
        try {
            // The wallet re-checks below apply only to claims a linked wallet
            // proved. Branch on the stored method FIRST.
            $method = (string) ($row->verification_method ?? 'wallet');
            if ($method !== 'wallet') {
                return self::decideNotWalletProven($method);
            }
            if ($row->entity_type === 'validator' && $row->claim_role === 'operator') {
                return in_array(strtolower((string) ($row->chain_type ?? '')), ValidatorClaimSupport::OWNER_KEY_CHAIN_TYPES, true)
                    ? $this->decideOwnerKey($row, $budget)
                    : $this->decideValidator($row);
            }
            if ($row->entity_type === 'collection' && $row->claim_role === 'holder') {
                return $this->decideHolder($row, $budget);
            }
            if ($row->entity_type === 'collection' && $row->claim_role === 'creator') {
                return $this->decideCreator($row, $budget);
            }
            return [self::UNKNOWN, 'unsupported_role'];
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] claim re-verify: decision failed, treated as unknown', [
                'claim_id' => (int) $row->id,
                'error'    => $e->getMessage(),
            ]);
            return [self::UNKNOWN, 'error'];
        }
    }

    /**
     * A claim no linked wallet proved is never decided by a wallet match
     * (it stores none, so every such check would read "link gone"):
     *  - staff-approved: kept; staff revoke it themselves;
     *  - a key proof (siws, solana_identity): unknown, never revoked here
     *    (their own on-chain re-check is separate);
     *  - any other method: unknown, never revoked, and counted.
     *
     * @return array{0: string, 1: string}
     */
    private static function decideNotWalletProven(string $method): array
    {
        if ($method === 'staff') {
            return [self::KEEP, ''];
        }
        if ($method === 'siws' || $method === 'solana_identity') {
            return [self::UNKNOWN, 'proof_recheck_not_here'];
        }
        \BCC\Core\Observability\DegradationMetrics::record('validator_relationships', 'unknown_verification_method');

        return [self::UNKNOWN, 'unknown_verification_method'];
    }

    /**
     * @param ReverifyRow $row
     * @return array{0: string, 1: string}
     */
    private function decideValidator(object $row): array
    {
        if ($row->entity_row_id === null) {
            return [self::REVOKE, 'validator_row_gone'];
        }

        $chainType = (string) ($row->chain_type ?? '');
        $link = null;
        // FAIL-CLOSED: a failed wallet read throws and becomes UNKNOWN.
        foreach ($this->verifiedWallets((int) $row->user_id) as $wallet) {
            if ((int) $wallet->chain_id === (int) $row->chain_id
                && self::sameAddress((string) $wallet->wallet_address, (string) $row->wallet_address, $chainType)) {
                $link = $wallet;
                break;
            }
        }
        if ($link === null) {
            return [self::REVOKE, 'wallet_link_gone'];
        }

        $operator = (string) ($row->operator_address ?? '');
        if (!ClaimService::walletProvesOperator($link, $operator, $chainType)) {
            // A stored operator address no wallet could ever match is a data
            // problem, not proof the claimant lost control: never revoke on
            // it. A wallet address that does not decode still revokes.
            if (!ClaimService::operatorAddressDecodes($operator, $chainType)) {
                \BCC\Core\Log\Logger::warning('[bcc-trust] claim re-verify: stored operator address does not decode, treated as unknown', [
                    'claim_id'      => (int) $row->id,
                    'entity_row_id' => (int) $row->entity_row_id,
                    'chain_id'      => (int) $row->chain_id,
                ]);
                return [self::UNKNOWN, 'operator_address_undecodable'];
            }
            // A linked wallet that does not decode is a data fault, not a
            // chain-side change: it keeps the reason that rings no staff.
            if (!ClaimService::operatorAddressDecodes((string) $link->wallet_address, $chainType)) {
                return [self::REVOKE, 'wallet_link_gone'];
            }
            return [self::REVOKE, 'operator_address_mismatch'];
        }

        return [self::KEEP, ''];
    }

    /**
     * A Solana owner-key claim (rev 3.13 §3). The wallet link is read
     * fail-closed, as for every validator; a link that is gone revokes. The
     * withdraw authority is then re-read from the STORED vote account and
     * identity, costing two units of the tick's budget (STOP when it cannot
     * be paid):
     *  - both endpoints agree the claim's wallet is the withdrawer: KEEP;
     *  - both agree on a DIFFERENT withdrawer: REVOKE `owner_key_changed`,
     *    with the alarm metric;
     *  - anything else (unconfigured, unavailable, disagreement, not a vote
     *    account, another identity, no vote account on record): UNKNOWN,
     *    which never revokes.
     *
     * A claim whose wallet is the validator's IDENTITY key is UNKNOWN
     * `owner_key_legacy_identity_wallet`, before any read. Until F-515 a
     * Solana validator was matched by linking its identity key as a wallet,
     * and that key is never the owner key (R5), so the read would end every
     * such claim as `owner_key_changed`: a false reason and a false alarm.
     * They are kept and counted; whether they end is a separate decision. The
     * same holds for an address this validator had as its identity before, and
     * only for a claim from that time. A later claim was matched with the
     * owner key like any other, so it is read like any other.
     *
     * @param ReverifyRow $row
     * @return array{0: string, 1: string}
     */
    private function decideOwnerKey(object $row, ProviderRequestBudget $budget): array
    {
        if ($row->entity_row_id === null) {
            return [self::REVOKE, 'validator_row_gone'];
        }

        $link = null;
        // FAIL-CLOSED: a failed wallet read throws and becomes UNKNOWN.
        foreach ($this->verifiedWallets((int) $row->user_id) as $wallet) {
            if ((int) $wallet->chain_id === (int) $row->chain_id
                && self::sameAddress((string) $wallet->wallet_address, (string) $row->wallet_address, 'solana')) {
                $link = $wallet;
                break;
            }
        }
        if ($link === null) {
            return [self::REVOKE, 'wallet_link_gone'];
        }

        $vote     = trim((string) ($row->vote_account ?? ''));
        $identity = trim((string) ($row->operator_address ?? ''));
        if (self::sameAddress($identity, (string) $row->wallet_address, 'solana') || $this->claimedAsIdentity($row)) {
            return [self::UNKNOWN, 'owner_key_legacy_identity_wallet'];
        }
        if ($vote === '' || $identity === '') {
            return [self::UNKNOWN, 'owner_key_vote_account_missing'];
        }

        if (!$budget->canSpend(2)) {
            return [self::STOP, EligibilityVerdict::REASON_BUDGET_EXHAUSTED];
        }
        $budget->spend(2);

        $answer = $this->voteAuthority($vote, $identity);
        if ($answer['ok'] !== true) {
            return [self::UNKNOWN, 'owner_key_' . $answer['reason']];
        }
        if (hash_equals($answer['withdrawer'], trim((string) $row->wallet_address))) {
            return [self::KEEP, ''];
        }
        \BCC\Core\Observability\DegradationMetrics::record('solana_vote_authority', 'owner_key_changed');

        return [self::REVOKE, 'owner_key_changed'];
    }

    /**
     * @param ReverifyRow $row
     * @return array{0: string, 1: string}
     */
    private function decideHolder(object $row, ProviderRequestBudget $budget): array
    {
        if ($row->entity_row_id === null || (string) ($row->contract_address ?? '') === '' || (string) ($row->chain_slug ?? '') === '') {
            // A holder claim on a vanished collection already earns no bonus
            // (computePageClaimBonus joins the entity); not a definite revoke.
            return [self::UNKNOWN, 'collection_unresolved'];
        }

        $verdict = $this->holdingVerdict((int) $row->user_id, (string) $row->chain_slug, (string) $row->contract_address, $budget);
        if ($verdict->isBudgetExhausted()) {
            return [self::STOP, EligibilityVerdict::REASON_BUDGET_EXHAUSTED];
        }
        if ($verdict->isEligible()) {
            return [self::KEEP, ''];
        }
        if ($verdict->isIneligible()) {
            return [self::REVOKE, 'no_longer_holder'];
        }
        return [self::UNKNOWN, $verdict->reason !== '' ? $verdict->reason : 'unknown'];
    }

    /**
     * F-14 PR C: is the collection still owned by the claimant?
     *
     * The claim's own wallet link is read fail-closed, as for validators; a
     * link that is gone is a revoke, whoever owns the contract. After that the
     * owner may be ANY of the claimant's verified wallets on the chain, as at
     * claim time, so moving a contract between one's own wallets keeps the
     * claim. Nothing is written: the claim keeps the wallet it was made with.
     *
     * Each question costs one unit of the tick's budget (STOP when it cannot
     * be paid). An unreadable, reverting or renounced (zero) owner is UNKNOWN.
     *
     * @param ReverifyRow $row
     * @return array{0: string, 1: string}
     */
    private function decideCreator(object $row, ProviderRequestBudget $budget): array
    {
        if ($row->entity_row_id === null || (string) ($row->contract_address ?? '') === '' || (string) ($row->chain_slug ?? '') === '') {
            return [self::UNKNOWN, 'collection_unresolved'];
        }

        $chainType = (string) ($row->chain_type ?? '');
        if ($chainType !== 'evm' && $chainType !== 'solana') {
            return [self::UNKNOWN, 'creator_check_unsupported_chain'];
        }

        $linked  = false;
        $wallets = [];
        // FAIL-CLOSED: a failed wallet read throws and becomes UNKNOWN.
        foreach ($this->verifiedWallets((int) $row->user_id) as $wallet) {
            if ((int) $wallet->chain_id !== (int) $row->chain_id) {
                continue;
            }
            $address   = (string) $wallet->wallet_address;
            $wallets[] = $address;
            $linked    = $linked || self::sameAddress($address, (string) $row->wallet_address, $chainType);
        }
        if (!$linked) {
            return [self::REVOKE, 'wallet_link_gone'];
        }

        if (!$budget->canSpend(1)) {
            return [self::STOP, EligibilityVerdict::REASON_BUDGET_EXHAUSTED];
        }
        $budget->spend(1);

        $slug     = (string) $row->chain_slug;
        $contract = (string) $row->contract_address;

        // F-339: Solana creatorship is the collection mint's current full
        // update authority. Same three outcomes and the same rule as EVM
        // (F-14 decision A): a renounced or unreadable authority is
        // unknown, which never revokes.
        if ($chainType === 'solana') {
            return match ($this->solanaAuthorityAmong($slug, $wallets, $contract)) {
                true    => [self::KEEP, ''],
                false   => [self::REVOKE, 'no_longer_owner'],
                default => [self::UNKNOWN, 'owner_unknown'],
            };
        }

        $owner = $this->contractOwner($slug, $contract);
        if ($owner === null) {
            return [self::UNKNOWN, 'owner_unknown'];
        }
        foreach ($wallets as $address) {
            if (self::sameAddress($address, $owner, 'evm')) {
                return [self::KEEP, ''];
            }
        }

        // Somebody else's address: only a second source naming the SAME owner
        // ends the claim.
        if (!$budget->canSpend(1)) {
            return [self::STOP, EligibilityVerdict::REASON_BUDGET_EXHAUSTED];
        }
        $budget->spend(1);

        $second = $this->secondOwner($slug, $contract);
        if ($second['ok'] !== true) {
            return [self::UNKNOWN, 'owner_second_source_' . $second['reason']];
        }

        return self::sameAddress($second['owner'], $owner, 'evm')
            ? [self::REVOKE, 'no_longer_owner']
            : [self::UNKNOWN, 'owner_second_source_disagrees'];
    }

    /**
     * @param ReverifyRow $row
     * @param array{mode: string, checked: int, kept: int, would_revoke: int, revoked: int, already_revoked: int, skipped_unknown: int, skipped_reasons: array<string, int>, stopped_on_budget: bool, continued: bool, complete: bool, locked: bool} $stats
     */
    private function apply(object $row, string $decision, string $reason, bool $enforce, array &$stats): void
    {
        if ($decision === self::KEEP) {
            $stats['kept']++;
            return;
        }
        if ($decision !== self::REVOKE) {
            $stats['skipped_unknown']++;
            $stats['skipped_reasons'][$reason] = ($stats['skipped_reasons'][$reason] ?? 0) + 1;
            return;
        }

        // Both modes, so a report shows what enforcing would do.
        if (!in_array($reason, self::REASONS, true)) {
            $stats['skipped_unknown']++;
            $stats['skipped_reasons']['unlisted_reason'] = ($stats['skipped_reasons']['unlisted_reason'] ?? 0) + 1;
            \BCC\Core\Log\Logger::warning('[bcc-trust] claim re-verify: a reason outside the list ends nothing', [
                'claim_id' => (int) $row->id,
                'reason'   => $reason,
            ]);
            return;
        }

        if (!$enforce) {
            $stats['would_revoke']++;
            $this->auditWouldRevoke($row, $reason);
            return;
        }

        try {
            if ($this->revoke((int) $row->id, $reason)) {
                $stats['revoked']++;
                $name = $row->entity_type === 'validator'
                    ? ValidatorDisplayName::shown($row->entity_name, (string) $row->operator_address)
                    : (string) $row->entity_name;
                $this->notify((int) $row->user_id, (int) $row->id, $name, $reason);
            } else {
                $stats['already_revoked']++;
            }
        } catch (\Throwable $e) {
            // Before the commit: nothing was revoked. Retried next week.
            $stats['skipped_unknown']++;
            $stats['skipped_reasons']['revoke_failed'] = ($stats['skipped_reasons']['revoke_failed'] ?? 0) + 1;
            \BCC\Core\Log\Logger::warning('[bcc-trust] claim re-verify: revoke failed', [
                'claim_id' => (int) $row->id,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /** EVM addresses are case-insensitive; every other family is exact. */
    private static function sameAddress(string $a, string $b, string $chainType): bool
    {
        $a = trim($a);
        $b = trim($b);
        if ($a === '' || $b === '') {
            return false;
        }
        return $chainType === 'evm' ? hash_equals(strtolower($a), strtolower($b)) : hash_equals($a, $b);
    }

    // ── collaborators (protected so a test subclass can replace them) ─────

    public function enforcing(): bool
    {
        return get_option(self::MODE_OPTION, 'report') === 'enforce';
    }

    protected function now(): int
    {
        return time();
    }

    protected function acquireLock(): bool
    {
        return \BCC\Core\DB\AdvisoryLock::acquire(self::lockName(), 0);
    }

    protected function releaseLock(): void
    {
        \BCC\Core\DB\AdvisoryLock::release(self::lockName());
    }

    /** `{prefix}bcc_claim_reverify_sweep` — GET_LOCK names are server-wide. */
    public static function lockName(): string
    {
        return substr(\BCC\Core\DB\DB::table(self::LOCK), 0, 64);
    }

    protected function readCursor(): int
    {
        return (int) get_option(self::CURSOR_OPTION, 0);
    }

    protected function writeCursor(int $claimId): void
    {
        update_option(self::CURSOR_OPTION, $claimId, false);
    }

    protected function clearCursor(): void
    {
        delete_option(self::CURSOR_OPTION);
    }

    protected function scheduleContinuation(): void
    {
        if (!wp_next_scheduled(self::CONTINUE_HOOK)) {
            wp_schedule_single_event(time() + self::CONTINUATION_DELAY, self::CONTINUE_HOOK);
        }
    }

    /** @return list<ReverifyRow> */
    protected function listClaims(int $afterId, int $limit): array
    {
        return ClaimRepository::listVerifiedEntityClaimsAfter($afterId, $limit);
    }

    /** @return list<WalletWithChain> verified links only, fail-closed */
    protected function verifiedWallets(int $userId): array
    {
        return WalletRepository::getForUserOrThrow($userId, null, true);
    }

    protected function newBudget(): ProviderRequestBudget
    {
        return HoldingsService::verificationBudget(HoldingsService::SURFACE_REVOKE);
    }

    protected function holdingVerdict(int $userId, string $chainSlug, string $contract, ProviderRequestBudget $budget): EligibilityVerdict
    {
        return HoldingsService::eligibilityVerdict($userId, $chainSlug, $contract, 1, $budget);
    }

    /** One owner() read on the collection's own chain; null when unknown or renounced. */
    protected function contractOwner(string $chainSlug, string $contract): ?string
    {
        $chain = ChainRepository::getBySlug($chainSlug);

        return $chain === null ? null : BlockchainQueryService::evmContractOwner($chain, $contract);
    }

    /**
     * The same question to the second source.
     *
     * @return array{ok: true, owner: string}|array{ok: false, reason: string}
     */
    protected function secondOwner(string $chainSlug, string $contract): array
    {
        $chain = ChainRepository::getBySlug($chainSlug);

        return $chain === null ? ['ok' => false, 'reason' => 'none'] : EvmOwnerSecondSource::owner($chain, $contract);
    }

    /**
     * One DAS getAsset on the collection mint (F-339), compared with every
     * wallet: true when one holds the authority, false when a different real
     * address does, null when unknown (either kind).
     *
     * @param list<string> $wallets
     */
    protected function solanaAuthorityAmong(string $chainSlug, array $wallets, string $collectionMint): ?bool
    {
        $chain = ChainRepository::getBySlug($chainSlug);
        if ($chain === null) {
            return null;
        }

        return (new SolanaCollectionAuthority(new SolanaFetcher($chain)))->isAuthorityAmong($wallets, $collectionMint);
    }

    /**
     * The vote account's withdraw authority, as two endpoints agree on it.
     *
     * @return array{ok: true, withdrawer: string, node: string}|array{ok: false, reason: string}
     */
    protected function voteAuthority(string $voteAccount, string $identity): array
    {
        return SolanaVoteAuthorityFetcher::fetch($voteAccount, $identity);
    }

    /**
     * Was the claim made while its wallet was still the validator's identity
     * address? A claim without a time, or from the very second of the change,
     * counts as made before it: that answer never ends a claim.
     *
     * @param ReverifyRow $row
     */
    private function claimedAsIdentity(object $row): bool
    {
        $left = $this->identityLeftAt((int) $row->entity_row_id, trim((string) $row->wallet_address));

        return $left !== null && strcmp((string) ($row->verified_at ?? ''), $left) <= 0;
    }

    /** When the validator last gave up this identity address (UTC), or null. A failed read throws and becomes UNKNOWN. */
    protected function identityLeftAt(int $validatorId, string $address): ?string
    {
        return FormerAddressRepository::lastLeft($validatorId, $address);
    }

    protected function revoke(int $claimId, string $reason): bool
    {
        return ClaimService::revokeClaim($claimId, $reason, 'system', null);
    }

    protected function notify(int $userId, int $claimId, string $entityName, string $reason): void
    {
        try {
            \BCC\Trust\Core\Plugin::instance()->notificationDispatcher()->onClaimBadgeRemoved($userId, $claimId, $entityName, $reason);
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::warning('[bcc-trust] claim re-verify: bell failed', [
                'claim_id' => $claimId,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param ReverifyRow $row
     */
    protected function auditWouldRevoke(object $row, string $reason): void
    {
        \BCC\Trust\Core\Security\AuditLogger::log('claim_revoke_would_apply', (int) $row->id, [
            'reason'      => $reason,
            'entity_type' => (string) $row->entity_type,
            'entity_id'   => (int) $row->entity_id,
            'role'        => (string) $row->claim_role,
            'via'         => 'reverify_sweep',
            'mode'        => 'report',
        ], 'claim', (int) $row->user_id);
    }

    /** @param array<string, mixed> $stats */
    protected function logStats(array $stats): void
    {
        \BCC\Core\Log\Logger::info('[bcc-trust] claim re-verify sweep tick', $stats);
    }
}
