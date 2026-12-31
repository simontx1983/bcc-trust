<?php

declare(strict_types=1);

namespace BCC\Trust\Core\Services;

use BCC\Trust\Core\Support\PageAccess;
use BCC\Trust\Onchain\Repositories\ClaimRepository;
use BCC\Trust\Onchain\Repositories\RepositoryReadFailure;
use BCC\Trust\Onchain\Repositories\ValidatorRepository;
use BCC\Trust\Onchain\Repositories\ValidatorTeamReadRepository as Reads;
use BCC\Trust\Onchain\Services\PageClaimRolePolicy as Policy;
use BCC\Trust\Onchain\Services\ValidatorLinkTargetCheck;
use BCC\Trust\Onchain\Support\ValidatorDisplayName;
use BCC\Trust\Onchain\Support\ValidatorSignalsComposer;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The operator dashboard's rows for one signed-in member: every validator
 * page the member OWNS through a verified operator claim, then every page the
 * member helps manage as an ACTIVE administrator or representative.
 *
 * Each row carries its own relationship (`owner` | `team_member`), the
 * validator's public signals, and, for a page, team counts. The signals are
 * the public card figures, built by the one shared composer; stake is
 * deliberately not part of this surface.
 *
 * Authority and visibility:
 *  - owned rows come from the user-scoped claim read, exactly as before;
 *  - team rows need an ACTIVE team row of the viewer's own (a pending invite
 *    is not a role), an eligible account (the team screen's own rule), a page
 *    the viewer may see (the canonical page-privacy gate) and a validator the
 *    page resolves to (the card's resolution). A page that fails any of them
 *    simply has no row;
 *  - team counts carry no identity. `pending` is withheld from a
 *    representative, who cannot see pending invites on the team screen.
 *
 * A page the viewer both owns and helps manage is one row, as the owner.
 *
 * @phpstan-import-type ValidatorCardRow from ValidatorRepository
 * @phpstan-type OwnedRow object{
 *     claim_role: string,
 *     claim_status: string,
 *     validator_id: int|numeric-string,
 *     chain_id: int|numeric-string,
 *     chain_slug?: string|null,
 *     chain_name?: string|null,
 *     chain_type?: string|null,
 *     moniker?: string|null,
 *     page_title?: string|null,
 *     operator_address: string,
 *     validator_status: string,
 *     status: string,
 *     uptime_30d: string|null,
 *     uptime_at: string|null,
 *     uptime_window_blocks: string|null,
 *     uptime_missed_blocks: string|null,
 *     commission_rate: string|null,
 *     voting_power_rank: string|null,
 *     total_stake: string|null,
 *     self_stake: string|null,
 *     delegator_count: string|null,
 *     jailed_count: string|null,
 *     fetched_at: string|null,
 *     last_indexed_at: string|null,
 *     page_id?: int|numeric-string|null,
 *     page_slug?: string|null
 * }
 * @phpstan-type FleetItem array{
 *     relationship: string,
 *     team_role: string|null,
 *     claim_role: string,
 *     claim_status: string,
 *     page_id: int|null,
 *     page_slug: string|null,
 *     chain: array{slug: string|null, name: string|null, type: string|null},
 *     validator: array{id: int, moniker: string, operator_address: string},
 *     chain_reported_status: string,
 *     signals: array<string, mixed>,
 *     team: array{active: int, pending: int|null}|null
 * }
 */
final class ValidatorFleetReadService
{
    public const RELATIONSHIP_OWNER = 'owner';
    public const RELATIONSHIP_TEAM  = 'team_member';

    public const MAX_ITEMS = 100;

    /** Pages resolved to validators per query (the card path's own page bound). */
    private const RESOLVE_CHUNK = 50;

    /**
     * The only signal keys that leave this surface. An allowlist, so a figure
     * the composer gains later (or stake) is never published by accident.
     *
     * `last_fetched_at` is deliberately absent: this endpoint has never exposed
     * `fetched_at` (three writers, so it overstates freshness; see
     * MeValidatorPagesEndpoint), and the shared composer's date is that column.
     *
     * @var list<string>
     */
    public const SIGNAL_KEYS = ['status', 'uptime_30d', 'commission_rate', 'voting_power_rank', 'delegator_count', 'jailed_count'];

    /**
     * @return list<FleetItem>
     * @throws RepositoryReadFailure when the viewer's team memberships could not be read
     */
    public static function forViewer(int $viewerId, int $limit = self::MAX_ITEMS, ?int $now = null): array
    {
        $limit = max(1, min($limit, self::MAX_ITEMS));
        $now ??= time();

        $items    = [];
        $ownedIds = [];
        foreach (ClaimRepository::listVerifiedValidatorPagesForUser($viewerId, $limit) as $row) {
            $items[] = self::ownedItem($row);
            $pageId  = isset($row->page_id) ? (int) $row->page_id : 0;
            if ($pageId > 0) {
                $ownedIds[$pageId] = true;
            }
        }

        if (count($items) < $limit) {
            foreach (self::teamItems($viewerId, $ownedIds, $limit - count($items)) as $item) {
                $items[] = $item;
            }
        }

        return self::withTeamCounts($items, $now);
    }

    /**
     * @param array<string, mixed> $composed the composer's output
     * @return array<string, mixed>
     */
    public static function signalsView(array $composed): array
    {
        return array_intersect_key($composed, array_flip(self::SIGNAL_KEYS));
    }

    /**
     * The `team` block for one row.
     *
     * @param array{active: int, pending: int}|null $counts
     * @return array{active: int, pending: int|null}|null
     */
    public static function teamBlock(?int $pageId, ?string $teamRole, ?array $counts): ?array
    {
        if ($pageId === null || $counts === null) {
            return null;
        }

        return [
            'active'  => $counts['active'],
            // A representative sees active members only on the team screen,
            // so a pending count would tell them what that screen withholds.
            'pending' => $teamRole === Policy::ROLE_REPRESENTATIVE ? null : $counts['pending'],
        ];
    }

    /**
     * @phpstan-param OwnedRow $row
     * @return FleetItem
     */
    private static function ownedItem(object $row): array
    {
        $pageId = isset($row->page_id) ? (int) $row->page_id : 0;

        return [
            'relationship' => self::RELATIONSHIP_OWNER,
            'team_role'    => null,
            // The viewer's own claim on this row (always the owner claim here).
            'claim_role'   => (string) $row->claim_role,
            'claim_status' => (string) $row->claim_status,
            // page_id 0 / page_slug null means the claim is held but the page
            // is missing: surfaced rather than dropped.
            'page_id'   => $pageId > 0 ? $pageId : null,
            'page_slug' => isset($row->page_slug) && (string) $row->page_slug !== '' ? (string) $row->page_slug : null,
            'chain' => [
                'slug' => isset($row->chain_slug) ? (string) $row->chain_slug : null,
                'name' => isset($row->chain_name) ? (string) $row->chain_name : null,
                'type' => isset($row->chain_type) ? (string) $row->chain_type : null,
            ],
            'validator' => [
                'id'               => (int) $row->validator_id,
                'moniker'          => ValidatorDisplayName::shown($row->moniker ?? null, (string) $row->operator_address, (string) ($row->page_title ?? '')),
                'operator_address' => (string) $row->operator_address,
            ],
            // ⚠ The LAST STATUS A PROVIDER REPORTED, not set membership
            // (see MeValidatorPagesEndpoint). `signals.status` is the projection.
            'chain_reported_status' => (string) $row->validator_status,
            'signals'               => self::signalsView(ValidatorSignalsComposer::compose($row)),
            'team'                  => null,
        ];
    }

    /**
     * @param array<int, true> $ownedIds pages the viewer owns (they stay one owner row)
     * @return list<FleetItem>
     */
    private static function teamItems(int $viewerId, array $ownedIds, int $room): array
    {
        // Read once, newest membership first, at the repository's own bound.
        $memberships = array_slice(Reads::activeTeams($viewerId, 0, Reads::MAX_LIMIT), 0, Reads::MAX_LIMIT);

        // One role per page; the administrator role is the wider view.
        $roleOf = [];
        foreach ($memberships as $membership) {
            $pageId = $membership['page_id'];
            if (isset($ownedIds[$pageId])) {
                continue;
            }
            if (!isset($roleOf[$pageId]) || $membership['role'] === Policy::ROLE_ADMINISTRATOR) {
                $roleOf[$pageId] = $membership['role'];
            }
        }
        if ($roleOf === [] || !ValidatorLinkTargetCheck::eligible($viewerId)) {
            return [];
        }

        $visible = PageAccess::visibleAmong(array_keys($roleOf), $viewerId);
        $pages   = $visible === [] ? [] : Reads::pages($visible);
        if ($pages === []) {
            return [];
        }

        $cardRows = [];
        foreach (array_chunk(array_keys($pages), self::RESOLVE_CHUNK) as $chunk) {
            $cardRows += ValidatorRepository::findCardRowsByPageIds($chunk);
        }

        $items = [];
        foreach ($roleOf as $pageId => $teamRole) {
            if (!isset($pages[$pageId])) {
                continue;
            }
            foreach ($cardRows[$pageId] ?? [] as $row) {
                if (count($items) >= $room) {
                    return $items;
                }
                $items[] = [
                    'relationship' => self::RELATIONSHIP_TEAM,
                    'team_role'    => $teamRole,
                    // The viewer's own team claim on the page, not an owner claim.
                    'claim_role'   => $teamRole,
                    'claim_status' => 'active',
                    'page_id'      => $pageId,
                    'page_slug'    => $pages[$pageId]['slug'] !== '' ? $pages[$pageId]['slug'] : null,
                    'chain' => [
                        'slug' => (string) $row->chain_slug,
                        'name' => (string) $row->chain_name,
                        'type' => (string) $row->chain_type,
                    ],
                    'validator' => [
                        'id'               => (int) $row->validator_id,
                        'moniker'          => ValidatorDisplayName::shown($row->moniker, (string) $row->operator_address, $pages[$pageId]['title']),
                        'operator_address' => (string) $row->operator_address,
                    ],
                    'chain_reported_status' => (string) $row->status,
                    'signals'               => self::signalsView(ValidatorSignalsComposer::compose($row)),
                    'team'                  => null,
                ];
            }
        }

        return $items;
    }

    /**
     * @param list<FleetItem> $items
     * @return list<FleetItem>
     */
    private static function withTeamCounts(array $items, int $now): array
    {
        $pageIds = [];
        foreach ($items as $item) {
            if ($item['page_id'] !== null) {
                $pageIds[$item['page_id']] = true;
            }
        }
        if ($pageIds === []) {
            return $items;
        }

        try {
            $counts = Reads::countsByPage(array_keys($pageIds), $now);
        } catch (RepositoryReadFailure) {
            // Counts are optional on a row. An unreadable count is "no
            // figures" (null), never a made-up zero.
            return $items;
        }

        foreach ($items as $i => $item) {
            if ($item['page_id'] === null) {
                continue;
            }
            $items[$i]['team'] = self::teamBlock($item['page_id'], $item['team_role'], $counts[$item['page_id']] ?? ['active' => 0, 'pending' => 0]);
        }

        return $items;
    }
}
