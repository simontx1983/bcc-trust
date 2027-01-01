<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Onchain\Repositories\ClaimHoldRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRelationshipLogRepository as Log;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Support\ClaimKey;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What a hold on a validator key means for a claim: which hold covers a key,
 * and the record of a member who was refused because of one. Setting and
 * ending a hold is {@see ClaimHoldService}.
 *
 * @phpstan-import-type ClaimHold from ClaimHoldRepository
 */
final class ClaimHolds
{
    /** One log row per member, hold, page and day, and at most this many a day on one page. */
    private const TRIES_PER_DAY = 10;

    /**
     * The hold that covers one of these keys, or null.
     *
     * @param list<ClaimHold> $holds
     * @return ClaimHold|null
     */
    public static function covering(array $holds, ?string ...$keys): ?array
    {
        foreach ($holds as $hold) {
            foreach ($keys as $key) {
                if ($key !== null && ($hold['claim_key'] === $key || $hold['owner_key'] === $key)) {
                    return $hold;
                }
            }
        }

        return null;
    }

    /**
     * The hold that stops this proof, or null: on the validator's own key, or
     * on the key of the wallet that proves it. Read afresh; call it inside
     * the claim's locked run, so a hold is wholly before or wholly after it.
     *
     * @return ClaimHold|null
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     * @throws RelationshipRefusal when the validator can't be read
     */
    public static function onProof(int $validatorId, string $walletAddress): ?array
    {
        $holds = ClaimHoldRepository::readActive();
        if ($holds === []) {
            return null;
        }
        $row = ValidatorRepository::getByIdWithChain($validatorId);
        if ($row === null || (int) $row->id !== $validatorId) {
            throw new RelationshipRefusal('transient', 503);
        }

        return self::covering(
            $holds,
            ClaimKey::ofValidator((string) $row->chain_type, (string) $row->operator_address, (string) ($row->vote_account ?? '')),
            ClaimKey::ofWallet((string) $row->chain_type, $walletAddress)
        );
    }

    /**
     * Does the member have the held key connected?
     *
     * @param ClaimHold $hold
     * @param list<object{wallet_address: string, chain_type: string}> $wallets
     */
    public static function connected(array $hold, array $wallets): bool
    {
        foreach ($wallets as $wallet) {
            if (self::covering([$hold], ClaimKey::ofWallet((string) $wallet->chain_type, (string) $wallet->wallet_address)) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record that a member with the held key connected was refused, for staff.
     * No address is written. Never throws: the refusal stands either way.
     *
     * @param ClaimHold $hold
     */
    public static function noteTry(array $hold, int $userId, int $pageId, int $validatorId): void
    {
        try {
            $today = Log::claimHoldTries($pageId, gmdate('Y-m-d H:i:s', time() - 86400), self::TRIES_PER_DAY);
            if (count($today) >= self::TRIES_PER_DAY || in_array(['user_id' => $userId, 'hold_id' => $hold['id']], $today, true)) {
                return;
            }
            $written = RelationshipLogWriter::appendStandalone([
                'action'          => Log::CLAIM_HOLD_TRY,
                'page_id'         => $pageId,
                'subject_user_id' => $userId,
                'actor_kind'      => 'member',
                'actor_user_id'   => $userId,
                'payload'         => ['hold_id' => $hold['id'], 'validator_id' => $validatorId],
            ]);
            if ($written) {
                ClaimHoldRepository::noteTry($hold['id'], $userId, gmdate('Y-m-d H:i:s'));
            }
        } catch (\Throwable $e) {
            \BCC\Core\Log\Logger::error('[bcc-trust] a refused claim on a held key was not recorded', ['error' => $e->getMessage()]);
        }
    }
}
