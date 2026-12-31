<?php

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Onchain\Repositories\NftSelectionRepository;
use BCC\Trust\Onchain\Repositories\WalletRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Business logic for user-curated NFT selections (profile display).
 *
 * Composition:
 *   HoldingsService → live chain data (cached)
 *   NftSelectionRepository → persistence
 *   this service → ownership verification + snapshot metadata
 */
final class NftSelectionService
{
    /**
     * Build the data payload the picker modal renders from.
     *
     * Returns the user's live holdings (across all connected wallets)
     * annotated with which items are already selected. Timestamp data
     * comes from WalletRepository so the UI can render "Refreshed N ago".
     *
     * V2 Phase 1c: forwards `meta.indexer_state` and the server-pre-
     * formatted `meta.indexer_state_label` from HoldingsService so the
     * picker UI can render a "Syncing…" chip when the persistent path
     * was bypassed for an indexer reason. Per §S the human-readable
     * label is server-authoritative; the frontend renders it verbatim.
     *
     * Null when the holdings could not be read and there is no list to give:
     * a refresh (`$force`) of which any part failed, or an opening that found
     * nothing. An opening that found something shows it.
     *
     * @return array{
     *     items: list<array<string, mixed>>,
     *     truncated: bool,
     *     wallets_checked: int,
     *     wallets_truncated: int,
     *     selected_keys: array<string, bool>,
     *     refreshed_at: array<int, string>,
     *     meta: array{
     *         indexer_state: array<string, string>,
     *         indexer_state_label: array<string, string>
     *     }
     * }|null
     */
    public static function buildPickerData(int $userId, bool $force = false): ?array
    {
        $holdings = HoldingsService::getForUser($userId, $force);
        if ($holdings['read_failed'] && ($force || $holdings['items'] === [])) {
            return null;
        }
        $selected = NftSelectionRepository::selectedKeysForUser($userId);

        // Annotate each item with "already selected" state so the UI can
        // render checked checkboxes on modal open.
        $annotated = [];
        foreach ($holdings['items'] as $item) {
            $key = self::itemKey($item);
            $copy = $item;
            $copy['is_selected'] = isset($selected[$key]);
            $annotated[] = $copy;
        }

        $meta = $holdings['meta'] ?? ['indexer_state' => [], 'indexer_state_label' => []];

        return [
            'items'             => $annotated,
            'truncated'         => (bool) ($holdings['truncated'] ?? false),
            'wallets_checked'   => (int) ($holdings['wallets_checked'] ?? 0),
            'wallets_truncated' => (int) ($holdings['wallets_truncated'] ?? 0),
            'selected_keys'     => array_fill_keys(array_keys($selected), true),
            'refreshed_at'      => WalletRepository::getHoldingsRefreshForUser($userId),
            'meta'              => $meta,
        ];
    }

    /**
     * Save a selection. Fails if the user doesn't actually own this NFT
     * — checked against the (cached) holdings list. Callers can pass
     * $force=true to re-verify against chain before saving (paranoid
     * mode for anti-fraud at save time).
     *
     * @return array{ok: bool, id?: int, error?: string}
     */
    public static function saveSelection(
        int $userId,
        int $chainId,
        string $contract,
        string $tokenId,
        bool $verifyFresh = false
    ): array {
        $match = self::findOwnedToken($userId, $chainId, $contract, $tokenId, $verifyFresh);
        if ($match === null) {
            return ['ok' => false, 'error' => 'not_owned'];
        }

        $id = NftSelectionRepository::save([
            'user_id'          => $userId,
            'wallet_link_id'   => (int) $match['wallet_link_id'],
            'chain_id'         => $chainId,
            'contract_address' => $contract,
            'token_id'         => $tokenId,
            'collection_name'  => $match['collection_name'] ?? null,
            'name'             => $match['name'] ?? null,
            'image_url'        => $match['image_url'] ?? null,
            'metadata_uri'     => $match['metadata_uri'] ?? null,
            'token_standard'   => $match['token_standard'] ?? null,
        ]);

        if ($id === false) {
            return ['ok' => false, 'error' => 'db_error'];
        }

        return ['ok' => true, 'id' => (int) $id];
    }

    public static function removeSelection(int $userId, int $chainId, string $contract, string $tokenId): bool
    {
        return NftSelectionRepository::deleteByIdentity($userId, $chainId, $contract, $tokenId);
    }

    public static function removeById(int $userId, int $id): bool
    {
        return NftSelectionRepository::deleteById($id, $userId);
    }

    /**
     * @param list<int> $orderedIds
     */
    public static function reorder(int $userId, array $orderedIds): int
    {
        return NftSelectionRepository::reorder($userId, $orderedIds);
    }

    /**
     * Force-refresh holdings for the user's wallets. Each wallet read in full
     * gets its new list stored and wallet_links.last_holdings_refresh_at
     * stamped; one that could not be read keeps the list it had.
     *
     * @return array<string, mixed>|null Same shape as buildPickerData; null when a read failed.
     */
    public static function refreshHoldings(int $userId): ?array
    {
        return self::buildPickerData($userId, true);
    }

    // ── Internal ───────────────────────────────────────────────────────────

    /**
     * Locate a holdings item matching (chain, contract, token_id) among
     * the user's connected wallets. Returns the matching item (including
     * wallet_link_id) or null if the user doesn't own it.
     *
     * @return ?array<string, mixed>
     */
    private static function findOwnedToken(
        int $userId,
        int $chainId,
        string $contract,
        string $tokenId,
        bool $force
    ): ?array {
        $holdings = HoldingsService::getForUser($userId, $force);

        $targetContract = strtolower($contract);
        $targetToken    = strtolower($tokenId);

        foreach ($holdings['items'] as $item) {
            if ((int) ($item['chain_id'] ?? 0) !== $chainId) {
                continue;
            }
            if (strtolower((string) ($item['contract_address'] ?? '')) !== $targetContract) {
                continue;
            }
            if (strtolower((string) ($item['token_id'] ?? '')) !== $targetToken) {
                continue;
            }
            return $item;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function itemKey(array $item): string
    {
        return strtolower(
            ($item['chain_id'] ?? '') . '|'
            . ($item['contract_address'] ?? '') . '|'
            . ($item['token_id'] ?? '')
        );
    }

    /**
     * F-165: stored selection rows as `GET /nft-selections` emits them. The
     * image snapshot predates any image rule (it was copied raw from the
     * holdings list), so it is sanitized and moved onto the configured IPFS
     * gateway at read time, with `image_fallback_url` beside it.
     *
     * @param list<object> $rows
     * @return list<array<string, mixed>>
     */
    public static function presentSelections(array $rows): array
    {
        $items = [];
        foreach ($rows as $row) {
            $item  = get_object_vars($row);
            $image = \BCC\Trust\Onchain\ValueObjects\CollectionMetadataRules::presentImage($item['image_url'] ?? null);
            $item['image_url']          = $image['url'];
            $item['image_fallback_url'] = $image['fallback_url'];
            $items[] = $item;
        }
        return $items;
    }
}
