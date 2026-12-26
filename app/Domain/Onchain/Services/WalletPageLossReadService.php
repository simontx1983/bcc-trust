<?php

declare(strict_types=1);

namespace BCC\Trust\Onchain\Services;

use BCC\Trust\Core\Support\PlainTextFields;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;

/**
 * Which of a member's own pages end with which of their wallets: the pages
 * they would no longer own after removing it. For the member alone, before
 * they decide.
 *
 * A page is named for a wallet only when all of this holds:
 *  - the member is its author and holds it by a verified operator claim on
 *    its validator;
 *  - EVERY claim of theirs that holds the page was proven by that wallet, on
 *    that chain. Another wallet, a staff link or a node key keeps the page;
 *  - nobody else holds it too (a contested page is not one they run).
 *
 * The page's team ends with its last owner, so `team_ends` says whether there
 * is one: active members, or invites that can still be accepted.
 *
 * @phpstan-import-type WalletWithChain from \BCC\Trust\Onchain\Repositories\WalletRepository
 */
final class WalletPageLossReadService
{
    /**
     * @param list<WalletWithChain> $wallets the member's own wallets
     * @return array<int, list<array{name: string, team_ends: bool}>>|null wallet link id => pages, only for wallets that end one; null when it could not be read
     */
    public static function perWallet(int $userId, array $wallets): ?array
    {
        if ($userId <= 0 || $wallets === []) {
            return [];
        }
        try {
            $pages = ClaimRepository::pagesHeldByTheirAuthorStrict($userId, time());
            $owners = $pages === [] ? [] : ClaimRepository::ownerClaimsForPagesStrict(array_keys($pages));
        } catch (RepositoryReadFailure) {
            return null; // logged where it failed
        }

        $lost = [];
        foreach ($pages as $pageId => $page) {
            $name = trim(PlainTextFields::decode($page['title']));
            if ($name === '' || $page['other_owner'] || array_diff(array_column($owners[$pageId] ?? [], 'user_id'), [$userId]) !== []) {
                continue;
            }
            foreach ($wallets as $wallet) {
                if (self::holdsAlone($wallet, $page['claims'])) {
                    $lost[(int) $wallet->id][] = ['name' => $name, 'team_ends' => $page['has_team']];
                }
            }
        }

        return $lost;
    }

    /**
     * Was every one of these claims proven by this wallet, one of them the
     * operator claim? The wallet is matched as the removal matches it.
     *
     * @param WalletWithChain $wallet
     * @param list<array{wallet_address: string, chain_id: int, claim_role: string, entity_type: string, verification_method: string}> $claims
     */
    private static function holdsAlone(object $wallet, array $claims): bool
    {
        $operator = false;
        foreach ($claims as $claim) {
            if ($claim['verification_method'] !== 'wallet'
                || $claim['wallet_address'] === ''
                || strcasecmp($claim['wallet_address'], (string) $wallet->wallet_address) !== 0
                || $claim['chain_id'] !== (int) $wallet->chain_id
            ) {
                return false;
            }
            $operator = $operator || ($claim['entity_type'] === 'validator' && $claim['claim_role'] === PageClaimRolePolicy::ROLE_OPERATOR);
        }

        return $operator;
    }
}
