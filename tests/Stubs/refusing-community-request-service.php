<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

/** A request service that accepts the verification and refuses the request with a chosen reason. */
final class CommunityRequestService
{
    public static string $reason = '';

    /**
     * @param list<int> $verify
     * @param list<int> $unverify
     * @return array{ok: bool}
     */
    public function applyVerification(array $verify, array $unverify, int $operatorId): array
    {
        return ['ok' => true];
    }

    /** @return array{ok: bool, status: string, reason: string} */
    public function request(int $collectionId, int $operatorId): array
    {
        return ['ok' => false, 'status' => 'refused', 'reason' => self::$reason];
    }
}
