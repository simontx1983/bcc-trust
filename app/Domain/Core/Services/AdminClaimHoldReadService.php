<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Trust\Onchain\Repositories\AdminValidatorRepository;
use BCC\Trust\Onchain\Repositories\ClaimHoldRepository as Holds;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Services\ClaimHolds;
use BCC\Trust\Onchain\Services\ClaimHoldService;
use BCC\Trust\Onchain\Services\ValidatorClaimSupport;
use BCC\Trust\Onchain\Services\ValidatorRelationshipService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What staff see about claiming holds. Every flag is decided here, by the
 * same rules the writes use ({@see ClaimHoldService}). Reads only.
 *
 * @phpstan-import-type ClaimHold from Holds
 */
final class AdminClaimHoldReadService
{
    /**
     * One validator page: is claiming on hold, and what would a hold cover?
     * Null when it is not a validator page.
     *
     * @return array<string, mixed>|null
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    public static function state(int $pageId, int $staffId): ?array
    {
        $validator = ValidatorRepository::findFirstByPageIdStrict($pageId);
        if ($validator === null) {
            return null;
        }
        $key    = ClaimHoldService::keyOf($validator);
        $holds  = Holds::readActive();
        $onPage = ClaimHoldService::onPage($holds, $pageId, $key);
        $hold   = ClaimHolds::covering($holds, $key);

        $bindings = AdminValidatorRepository::bindings();
        $pages    = $key === null ? [] : ClaimHoldService::pagesWithKey($key, $bindings);
        $owners   = ClaimRepository::ownerClaimsForPagesStrict(array_values(array_unique(
            [$pageId, ...array_map(static fn (array $page): int => (int) $page['page_id'], $pages)]
        )));

        $ownerKeyChain = in_array(strtolower(trim($validator->chain_type)), ValidatorClaimSupport::OWNER_KEY_CHAIN_TYPES, true);
        $elsewhere     = array_diff(
            array_column(array_filter($holds, static fn (array $one): bool => $one['owner_key'] !== null), 'id'),
            array_column($onPage, 'id')
        );
        $sameKey = [];
        foreach ($pages as $page) {
            if ((int) $page['page_id'] !== $pageId) {
                $sameKey[] = self::page($page) + [
                    'operator_address' => (string) $page['operator_address'],
                    'owner'            => self::ownerKind($owners[(int) $page['page_id']] ?? []),
                ];
            }
        }

        return [
            'page_id'                  => $pageId,
            'chain'                    => ['slug' => $validator->chain_slug, 'name' => $validator->chain_name],
            'operator_address'         => $validator->operator_address,
            'can_hold'                 => $key !== null,
            'owner_key_chain'          => $ownerKeyChain,
            'claimed_with_wallet'      => self::ownerKind($owners[$pageId] ?? []) === 'wallet',
            'hold'                     => $hold === null ? null : self::items([$hold], $bindings)[0],
            'same_key'                 => $sameKey,
            'hold_needs_yes'           => ClaimHoldService::holdNeedsYes($pages, $owners, $staffId),
            'link_needs_yes'           => ClaimHoldService::linkNeedsYes($onPage, $staffId),
            'owner_key_hold_elsewhere' => $ownerKeyChain && $elsewhere !== [],
        ];
    }

    /**
     * Every hold that has not ended, newest first.
     *
     * @return array{items: list<array<string, mixed>>}
     * @throws \BCC\Trust\Onchain\Repositories\RepositoryReadFailure
     */
    public static function all(): array
    {
        $holds = Holds::readActive();

        return ['items' => $holds === [] ? [] : self::items($holds, AdminValidatorRepository::bindings())];
    }

    /**
     * @param list<ClaimHold> $holds
     * @param list<array<string, mixed>> $bindings
     * @return list<array<string, mixed>>
     */
    private static function items(array $holds, array $bindings): array
    {
        $pages = [];
        foreach ($bindings as $row) {
            $pages[(int) $row['page_id']] ??= self::page($row);
        }
        $ids = [];
        foreach ($holds as $hold) {
            $ids[] = $hold['set_by'];
            $ids[] = (int) $hold['last_try_by'];
        }
        $users = AdminValidatorReadService::users($ids);

        return array_map(static fn (array $hold): array => [
            'id'            => $hold['id'],
            'page'          => $pages[$hold['page_id']] ?? ['page_id' => $hold['page_id'], 'title' => 'Deleted page', 'chain' => ['slug' => '', 'name' => '']],
            'set_by'        => $users[$hold['set_by']] ?? null,
            'set_at'        => AdminValidatorReadService::iso($hold['set_at']),
            'source'        => $hold['source'],
            'source_host'   => (string) parse_url($hold['source'], PHP_URL_HOST),
            'named_address' => $hold['named_address'],
            'note'          => $hold['note'],
            'last_try'      => $hold['last_try_at'] === null ? null : [
                'at'   => AdminValidatorReadService::iso($hold['last_try_at']),
                'user' => $users[(int) $hold['last_try_by']] ?? null,
            ],
        ], $holds);
    }

    /**
     * @param array<string, mixed> $row a row of AdminValidatorRepository::bindings()
     * @return array{page_id: int, title: string, chain: array{slug: string, name: string}}
     */
    private static function page(array $row): array
    {
        return [
            'page_id' => (int) $row['page_id'],
            'title'   => (string) $row['title'],
            'chain'   => ['slug' => (string) $row['chain_slug'], 'name' => (string) $row['chain_name']],
        ];
    }

    /**
     * @param list<array{claim_id: int, user_id: int, verification_method: string}> $claims
     * @return 'none'|'wallet'|'staff'
     */
    private static function ownerKind(array $claims): string
    {
        foreach ($claims as $claim) {
            if (ValidatorRelationshipService::lockedForStaff($claim['verification_method'])) {
                return 'wallet';
            }
        }

        return $claims === [] ? 'none' : 'staff';
    }
}
