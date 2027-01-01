<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Core\Security\AuditLogger;
use BCC\Trust\Core\Security\TransactionManager;
use BCC\Trust\Onchain\Repositories\CollectionRepository;
use BCC\Trust\Onchain\ValueObjects\CollectionMetadataRules;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The step between "looked up" and "community created": an administrator
 * confirms the collection they were shown, and only that one.
 *
 * Used by both boxes on NFT Discovery, one contract or a list, so there is
 * one confirmation path. It takes ONE collection per call. Where the reviewed
 * copy is kept is the caller's business; permission, method and nonce are
 * checked by the caller too.
 *
 * `pieces` is only shown, never compared: current() asks for the same
 * identity, and a collection may grow meanwhile. Null: not known. A copy
 * stored before it existed has no such key.
 *
 * @phpstan-type ReviewedCollection array{id: int, family: string, chain: int, identifier: string, name: string, image: string, pieces?: int|null}
 */
final class ReviewedCollectionService
{
    public const CREATED             = 'community_created';
    public const EXISTS              = 'community_exists';
    public const PENDING             = 'community_pending';
    public const FAILED              = 'community_failed';
    public const EXPIRED             = 'preview_expired';
    public const PREVIEW_UNAVAILABLE = 'preview_unavailable';
    public const NAME_REQUIRED       = 'name_required';

    /**
     * What the administrator is about to be shown: identity and displayed
     * metadata, never a permission to create.
     *
     * @return ReviewedCollection|null null when there is no such collection in this family
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure when the read did not run
     */
    public function snapshot(int $collectionId, string $family): ?array
    {
        $row = CollectionRepository::findForAdminDetail($collectionId);
        if ($row === null || (string) ($row->chain_type ?? '') !== $family) {
            return null;
        }

        return [
            'id'         => $collectionId,
            'family'     => $family,
            'chain'      => (int) ($row->chain_id ?? 0),
            'identifier' => (string) ($row->canonical_identifier ?? ''),
            'name'       => (string) ($row->collection_name ?? ''),
            'image'      => (string) ($row->image_url ?? ''),
            'pieces'     => isset($row->total_supply) ? (int) $row->total_supply : null,
        ];
    }

    /**
     * Read current data and require the same identity the operator reviewed.
     *
     * @param array<array-key, mixed> $reviewed
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure when the read did not run
     */
    public function current(array $reviewed, string $family): ?object
    {
        if (($reviewed['family'] ?? null) !== $family
            || !is_int($reviewed['id'] ?? null) || $reviewed['id'] <= 0) {
            return null;
        }

        $row = CollectionRepository::findForAdminDetail($reviewed['id']);
        if ($row === null || (int) ($row->id ?? 0) !== $reviewed['id']
            || (string) ($row->chain_type ?? '') !== $family
            || (int) ($row->chain_id ?? 0) !== ($reviewed['chain'] ?? null)
            || (string) ($row->canonical_identifier ?? '') !== ($reviewed['identifier'] ?? null)
            || (string) ($row->collection_name ?? '') !== ($reviewed['name'] ?? null)
            || (string) ($row->image_url ?? '') !== ($reviewed['image'] ?? null)) {
            return null;
        }

        return $row;
    }

    /**
     * Verify, request, then provision ONE reviewed collection.
     *
     * @param array<array-key, mixed> $reviewed what the operator was shown
     * @param mixed                   $rawName  used only when the collection has no name
     * @param callable(): bool        $remember keeps the reviewed copy up to date
     *                                          once a name was saved, so a retry
     *                                          reviews the name and not the old gap
     * @return self::* one outcome
     * @throws \Throwable when a read or the name could not be completed
     */
    public function createCommunity(
        array $reviewed,
        string $family,
        mixed $rawName,
        int $operator,
        callable $remember
    ): string {
        $row = $this->current($reviewed, $family);
        if ($row === null) {
            return self::EXPIRED;
        }
        $collectionId = (int) ($row->id ?? 0);

        if (trim((string) ($row->collection_name ?? '')) === '') {
            $name = CollectionMetadataRules::sanitizeName(is_string($rawName) ? $rawName : null);
            if ($name === null) {
                return self::NAME_REQUIRED;
            }
            TransactionManager::run(static function () use ($collectionId, $name, $operator): void {
                if (!CollectionRepository::applyEnrichment($collectionId, ['collection_name' => $name])
                    || AuditLogger::logChecked('admin_nftd_collection_named', $collectionId, [], 'collection', $operator) === null) {
                    throw new \RuntimeException('Collection name could not be recorded.');
                }
            });
            // A retry must review the name just saved rather than the old empty value.
            if (!$remember()) {
                return self::PREVIEW_UNAVAILABLE;
            }
        }

        $requests = new CommunityRequestService();
        $verified = $requests->applyVerification([$collectionId], [], $operator);
        if (!$verified['ok']) {
            return self::FAILED;
        }
        $request = $requests->request($collectionId, $operator);
        if (!$request['ok']) {
            return self::FAILED;
        }
        if ($request['status'] === 'exists') {
            return self::EXISTS;
        }
        $provisioned = (new GatedGroupProvisioningService())->provisionOne($collectionId);

        return match ($provisioned['status']) {
            'created' => self::CREATED,
            'exists'  => self::EXISTS,
            'busy'    => self::PENDING,
            default   => self::FAILED,
        };
    }
}
