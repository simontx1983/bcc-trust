<?php
/**
 * ValidatorClaimSupport — can a validator page be claimed at all, and if
 * not, why (F-515).
 *
 * The ONE answer for both readers of it:
 *   - the card: `claim_target.claimable` / `unclaimable_reason_code` /
 *     `unclaimable_hint`, and `permissions.can_claim`'s `not_claimable`
 *     ({@see \BCC\Trust\Core\Services\CardViewService});
 *   - the write: POST /pages/:id/claim refuses an unclaimable validator up
 *     front with the same code and hint ({@see ClaimService::claim()}), so
 *     the card and the write can never disagree.
 *
 * A claim proves that one of the member's linked wallets IS the validator's
 * operator ({@see ClaimService::matchValidator()}). A chain is claimable here
 * only when that proof can be made from the data BCC stores:
 *   - `cosmos`: the operator's account and valoper share the same 20 bytes
 *     under different bech32 prefixes;
 *   - `polkadot`: the stored operator address IS the stash account;
 *   - `solana` (OWNER_KEY_CHAIN_TYPES): the linked wallet is the withdraw
 *     authority of the validator's STORED vote account, read live from two
 *     endpoints ({@see SolanaVoteAuthorityFetcher}). So a Solana validator is
 *     claimable only once its vote account is on record.
 *
 * ⛔ LOCKSTEP WITH ClaimService::matchValidator(). Add a chain type to
 * CLAIMABLE_CHAIN_TYPES only once matchValidator() can prove it;
 * ValidatorClaimSupportTest fails for a claimable type it cannot prove.
 *
 * A validator whose key staff put on hold ({@see ClaimHoldService}) can't be
 * claimed either: assess() asks for that too, provable() is the rule without
 * it.
 *
 * The hint names the chain by its display name (`chains.name`), never by
 * its slug.
 *
 * @package BCC\Trust\Onchain\Services
 */

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Onchain\Repositories\ClaimHoldRepository;
use BCC\Trust\Onchain\Support\ClaimKey;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * @phpstan-type ClaimSupport array{claimable: bool, reason_code: string|null, hint: string|null}
 */
final class ValidatorClaimSupport
{
    /** Chain types whose validator operator authority matchValidator() can prove. */
    public const CLAIMABLE_CHAIN_TYPES = ['cosmos', 'polkadot'];

    /**
     * Chain types proven by the validator's owner key instead: the withdraw
     * authority of its stored vote account (ClaimService's owner-key match).
     */
    public const OWNER_KEY_CHAIN_TYPES = ['solana'];

    /**
     * Chains of a claimable type whose STORED operator address is not one an
     * operator's wallet can match. THORChain stores the node address, not
     * the node operator's address.
     */
    public const UNPROVABLE_SLUGS = ['thorchain'];

    /** The validator has no operator address on record, so there is nothing to prove against. */
    public const REASON_OPERATOR_ADDRESS_MISSING = 'operator_address_missing';

    /** Solana: the owner key is read from the validator's vote account, which is not on record yet. */
    public const REASON_VOTE_ACCOUNT_MISSING = 'vote_account_missing';

    /** EVM chains have no validator pages. */
    public const REASON_EVM_NO_VALIDATOR_PAGES = 'evm_no_validator_pages';

    /** The validator's network has stopped for good ({@see \BCC\Trust\Onchain\Support\StoppedNetworks}). */
    public const REASON_NETWORK_STOPPED = 'network_stopped';

    /** Any other chain, a claimable type whose stored address cannot be matched, or a key on hold. */
    public const REASON_OPERATOR_UNPROVABLE = 'operator_unprovable';

    /**
     * Where an operator who can't claim by wallet writes to be verified by
     * hand (F-551). The one place the address lives: change it here.
     */
    public const VERIFICATION_CONTACT_EMAIL = 'phillip@bluecollarcrypto.io';

    /**
     * Can this validator be claimed now? The full answer, for the card and
     * the write.
     *
     * @phpstan-return ClaimSupport
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure when the holds can't be read: that is not "claimable"
     */
    public static function assess(string $chainType, string $chainSlug, string $chainName, string $operatorAddress, string $voteAccount): array
    {
        $support = self::provable($chainType, $chainSlug, $chainName, $operatorAddress, $voteAccount);
        if (!$support['claimable']) {
            return $support;
        }
        $key = ClaimKey::ofValidator($chainType, $operatorAddress, $voteAccount);

        return $key !== null && ClaimHolds::covering(ClaimHoldRepository::active(), $key) !== null ? self::onHold() : $support;
    }

    /**
     * A validator whose key is on hold. One sentence for every visitor, and
     * the only place it is written; it says nothing about why.
     *
     * @phpstan-return ClaimSupport
     */
    public static function onHold(): array
    {
        return self::unclaimable(
            self::REASON_OPERATOR_UNPROVABLE,
            "Wallet claiming isn't available for this validator right now. Email " . self::VERIFICATION_CONTACT_EMAIL
            . " and we'll verify you as its operator."
        );
    }

    /**
     * Can a wallet prove this validator's operator at all? Pure; it does not
     * know about holds.
     *
     * @phpstan-return ClaimSupport
     */
    public static function provable(string $chainType, string $chainSlug, string $chainName, string $operatorAddress, string $voteAccount): array
    {
        $type = strtolower(trim($chainType));
        $name = trim($chainName);

        if (in_array($type, self::OWNER_KEY_CHAIN_TYPES, true)) {
            if (trim($operatorAddress) === '') {
                return self::unclaimable(self::REASON_OPERATOR_ADDRESS_MISSING, self::noOperatorHint());
            }
            if (trim($voteAccount) === '') {
                return self::unclaimable(
                    self::REASON_VOTE_ACCOUNT_MISSING,
                    "This validator's vote account isn't on record yet, so its owner key can't be checked. "
                    . 'Check back after the next chain refresh.'
                );
            }

            return ['claimable' => true, 'reason_code' => null, 'hint' => null];
        }
        if ($type === 'evm') {
            return self::unclaimable(
                self::REASON_EVM_NO_VALIDATOR_PAGES,
                ($name !== '' ? $name : 'This chain') . " doesn't have validator pages, so there's nothing to claim here."
            );
        }
        if (!in_array($type, self::CLAIMABLE_CHAIN_TYPES, true)
            || in_array(strtolower(trim($chainSlug)), self::UNPROVABLE_SLUGS, true)
        ) {
            return self::unclaimable(
                self::REASON_OPERATOR_UNPROVABLE,
                self::contactBcc($name !== '' ? $name : 'this chain')
            );
        }
        if (trim($operatorAddress) === '') {
            return self::unclaimable(self::REASON_OPERATOR_ADDRESS_MISSING, self::noOperatorHint());
        }

        return ['claimable' => true, 'reason_code' => null, 'hint' => null];
    }

    private static function noOperatorHint(): string
    {
        return "This validator has no operator address on record yet, so there's nothing to prove "
            . 'ownership against. Check back after the next chain refresh.';
    }

    /**
     * Where wallet claiming cannot prove an operator, BCC staff can verify
     * them by hand (the admin validator-linking screen), so the hint says
     * what to do next, and where to write (VERIFICATION_CONTACT_EMAIL),
     * rather than ending at "not available". No timing is promised.
     */
    private static function contactBcc(string $chain): string
    {
        return "Wallet claiming isn't available on {$chain} yet. Email " . self::VERIFICATION_CONTACT_EMAIL
            . " and we'll verify you as this validator's operator.";
    }

    /**
     * A validator on a stopped network: no claim is offered on its card and
     * the write refuses it with this code and hint. Staff can still verify an
     * operator by hand, so the hint says where to write, as contactBcc() does.
     *
     * @phpstan-return ClaimSupport
     */
    public static function onStoppedNetwork(string $chainName): array
    {
        $name = trim($chainName);

        return self::unclaimable(
            self::REASON_NETWORK_STOPPED,
            ($name !== '' ? $name : 'This network') . ' has stopped, so its validators can no longer be claimed with a wallet. Email '
            . self::VERIFICATION_CONTACT_EMAIL . " and we'll verify you as this validator's operator."
        );
    }

    /**
     * @phpstan-return ClaimSupport
     */
    private static function unclaimable(string $code, string $hint): array
    {
        return ['claimable' => false, 'reason_code' => $code, 'hint' => $hint];
    }
}
